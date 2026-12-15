using System.Text.Json.Nodes;
using Grand.Business.Core.Commands.Checkout.Orders;
using Grand.Business.Core.Interfaces.Checkout.Orders;
using Grand.Business.Core.Interfaces.Checkout.Payments;
using Grand.Domain.Orders;
using Grand.Domain.Payments;
using Grand.Mediator;
using Microsoft.AspNetCore.Mvc;
using Microsoft.Extensions.Logging;
using Renovax.Payments;

namespace Payments.Renovax.Controllers;

/// <summary>Signed webhook. RENOVAX Payments sends an event again after a 5xx answer.</summary>
[IgnoreAntiforgeryToken]
public class RenovaxWebhookController(
    ILogger<RenovaxWebhookController> logger,
    IMediator mediator,
    IOrderService orderService,
    IPaymentTransactionService paymentTransactionService,
    RenovaxPaymentSettings settings) : Controller
{
    // shortcut: the lock only covers this process, use a distributed one if the shop runs on several servers.
    private static readonly SemaphoreSlim[] Locks = Enumerable.Range(0, 64).Select(_ => new SemaphoreSlim(1, 1)).ToArray();

    [HttpPost]
    public async Task<IActionResult> Index()
    {
        if (string.IsNullOrWhiteSpace(settings.WebhookSecret))
            return StatusCode(503, new { error = "webhook_secret_not_configured" });

        using var body = new MemoryStream();
        await Request.Body.CopyToAsync(body);
        var e = RenovaxClient.VerifyWebhook(body.ToArray(), Request.Headers["X-Renovax-Signature"], settings.WebhookSecret);
        if (e == null)
            return Unauthorized(new { error = "invalid_signature" });

        // Other shops can share the merchant: only the GUID says that the order is from this one.
        if (!Guid.TryParse(RenovaxClient.Text(e["metadata"] as JsonObject, RenovaxPaymentProvider.OrderGuidKey), out var orderGuid))
            return Ok(new { ignored = "not_a_grandnode_invoice" });

        var orderLock = Locks[(uint)orderGuid.GetHashCode() % Locks.Length];
        if (!await orderLock.WaitAsync(TimeSpan.FromSeconds(10)))
            return StatusCode(503, new { error = "order_busy" });
        try
        {
            var order = await orderService.GetOrderByGuid(orderGuid);
            var transaction = await paymentTransactionService.GetOrderByGuid(orderGuid);
            if (order == null || order.Deleted || transaction?.PaymentMethodSystemName != RenovaxPaymentProvider.ProviderSystemName)
                return Ok(new { result = "order_not_found" });

            await Apply(order, transaction, e, Request.Headers["X-Renovax-Event-Id"]);
            return Ok(new { result = "ok" });
        }
        catch (Exception ex)
        {
            logger.LogError(ex, "RENOVAX Payments webhook: {Message}", ex.Message);
            return StatusCode(503, new { error = "order_not_updated" });
        }
        finally
        {
            orderLock.Release();
        }
    }

    private async Task Apply(Order order, PaymentTransaction transaction, JsonObject e, string eventId)
    {
        var type = RenovaxClient.Text(e, "event_type");
        var invoice = RenovaxClient.Text(e, "invoice_id");
        if (!string.IsNullOrEmpty(eventId) && transaction.AuthorizationTransactionResult == eventId)
            return;

        if (type == "invoice.expired")
        {
            // The order stays pending: the customer can pay it from its page, with a new invoice.
            if (transaction.TransactionStatus == TransactionStatus.Pending && transaction.AuthorizationTransactionId == invoice)
                await Save(order, transaction, eventId, $"the invoice {invoice} expired without payment.");
            return;
        }
        if (type is not ("invoice.paid" or "invoice.overpaid" or "invoice.partial" or "invoice.partial_settled"))
            return;

        var received = RenovaxClient.Received(e);
        if (transaction.TransactionStatus is TransactionStatus.Paid or TransactionStatus.PartiallyRefunded or TransactionStatus.Refunded)
        {
            if (transaction.CaptureTransactionId != invoice)
                await Save(order, transaction, eventId, $"received ANOTHER payment for this order ({received}, invoice {invoice}). Refund it from the RENOVAX Payments panel if it is not due.");
            return;
        }

        if (!RenovaxClient.IsPaid(e) || !RenovaxClient.Covers(e, (decimal)order.OrderTotal, order.CustomerCurrencyCode))
        {
            await Save(order, transaction, eventId, $"received {received} (invoice {invoice}, status {RenovaxClient.Text(e, "status")}), which does not cover the order. Review it before shipping.");
            return;
        }
        if (order.OrderStatusId == (int)OrderStatusSystem.Cancelled
            || transaction.TransactionStatus is TransactionStatus.Canceled or TransactionStatus.Voided)
        {
            await Save(order, transaction, eventId, $"received {received} (invoice {invoice}) but the order is cancelled. Refund it from the RENOVAX Payments panel or process it by hand.");
            return;
        }

        // Refunds need the invoice that got the money, which may not be the last one, and its currency.
        transaction.CaptureTransactionId = invoice;
        transaction.CaptureTransactionResult = RenovaxClient.Text(e, "currency");
        await mediator.Send(new MarkAsPaidCommand { PaymentTransaction = transaction });
        var hash = RenovaxClient.Text(e, "tx_hash");
        await Save(order, transaction, eventId, (type == "invoice.overpaid" ? "OVERPAID: " : "paid: ") + received + $", invoice {invoice}"
            + (hash == "" ? "." : $", transaction {hash}."));
    }

    private async Task Save(Order order, PaymentTransaction transaction, string eventId, string note)
    {
        await orderService.InsertOrderNote(new OrderNote { OrderId = order.Id, Note = "RENOVAX Payments " + note });
        transaction.AuthorizationTransactionResult = eventId;
        await paymentTransactionService.UpdatePaymentTransaction(transaction);
    }
}
