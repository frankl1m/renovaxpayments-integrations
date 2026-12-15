using System.Text.Json.Nodes;
using Microsoft.AspNetCore.Mvc;
using Nop.Core.Caching;
using Nop.Core.Domain.Directory;
using Nop.Core.Domain.Orders;
using Nop.Core.Domain.Payments;
using Nop.Services.Directory;
using Nop.Services.Logging;
using Nop.Services.Orders;
using Renovax.Payments;

namespace Nop.Plugin.Payments.Renovax.Controllers;

/// <summary>Signed webhook. RENOVAX Payments sends an event again after a 5xx answer.</summary>
[IgnoreAntiforgeryToken]
public class RenovaxWebhookController(CurrencySettings currencySettings,
    ICurrencyService currencyService,
    ILocker locker,
    ILogger logger,
    IOrderProcessingService orderProcessingService,
    IOrderService orderService,
    RenovaxSettings settings) : Controller
{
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
        if (!Guid.TryParse(RenovaxClient.Text(e["metadata"] as JsonObject, RenovaxPaymentProcessor.ORDER_GUID_KEY), out var orderGuid))
            return Ok(new { ignored = "not_a_nopcommerce_invoice" });

        try
        {
            var found = false;
            var locked = await locker.PerformActionWithLockAsync("renovax-" + orderGuid, TimeSpan.FromMinutes(2), async () =>
            {
                var order = await orderService.GetOrderByGuidAsync(orderGuid);
                found = order != null && !order.Deleted && order.PaymentMethodSystemName == RenovaxPaymentProcessor.SYSTEM_NAME;
                if (found)
                    await ApplyAsync(order, e, Request.Headers["X-Renovax-Event-Id"]);
            });

            return locked
                ? Ok(new { result = found ? "ok" : "order_not_found" })
                : StatusCode(503, new { error = "order_busy" });
        }
        catch (Exception exception)
        {
            await logger.ErrorAsync("RENOVAX Payments webhook: " + exception.Message, exception);
            return StatusCode(503, new { error = "order_not_updated" });
        }
    }

    private async Task ApplyAsync(Order order, JsonObject e, string eventId)
    {
        var type = RenovaxClient.Text(e, "event_type");
        var invoice = RenovaxClient.Text(e, "invoice_id");
        if (!string.IsNullOrEmpty(eventId) && order.AuthorizationTransactionResult == eventId)
            return;

        if (type == "invoice.expired")
        {
            // The order stays pending: the customer can pay it from its page, with a new invoice.
            if (order.PaymentStatus == PaymentStatus.Pending && order.AuthorizationTransactionId == invoice)
                await SaveAsync(order, eventId, $"the invoice {invoice} expired without payment.");
            return;
        }
        if (type is not ("invoice.paid" or "invoice.overpaid" or "invoice.partial" or "invoice.partial_settled"))
            return;

        var received = RenovaxClient.Received(e);
        if (order.PaymentStatus is PaymentStatus.Paid or PaymentStatus.PartiallyRefunded or PaymentStatus.Refunded)
        {
            if (order.CaptureTransactionId != invoice)
                await SaveAsync(order, eventId, $"received ANOTHER payment for this order ({received}, invoice {invoice}). Refund it from the RENOVAX Payments panel if it is not due.");
            return;
        }

        // Order totals are in the primary store currency, and so are the invoices.
        var currency = await currencyService.GetCurrencyByIdAsync(currencySettings.PrimaryStoreCurrencyId);
        if (!RenovaxClient.IsPaid(e) || !RenovaxClient.Covers(e, order.OrderTotal, currency.CurrencyCode))
        {
            await SaveAsync(order, eventId, $"received {received} (invoice {invoice}, status {RenovaxClient.Text(e, "status")}), which does not cover the order. Review it before shipping.");
            return;
        }
        if (!orderProcessingService.CanMarkOrderAsPaid(order))
        {
            await SaveAsync(order, eventId, $"received {received} (invoice {invoice}) but the order is cancelled. Refund it from the RENOVAX Payments panel or process it by hand.");
            return;
        }

        // Refunds need the invoice that got the money, which may not be the last one, and its currency.
        order.CaptureTransactionId = invoice;
        order.CaptureTransactionResult = RenovaxClient.Text(e, "currency");
        await orderProcessingService.MarkOrderAsPaidAsync(order);
        var hash = RenovaxClient.Text(e, "tx_hash");
        await SaveAsync(order, eventId, (type == "invoice.overpaid" ? "OVERPAID: " : "paid: ") + received + $", invoice {invoice}"
            + (hash == "" ? "." : $", transaction {hash}."));
    }

    private async Task SaveAsync(Order order, string eventId, string note)
    {
        await orderService.InsertOrderNoteAsync(new OrderNote
        {
            OrderId = order.Id,
            Note = "RENOVAX Payments " + note,
            CreatedOnUtc = DateTime.UtcNow
        });
        order.AuthorizationTransactionResult = eventId;
        await orderService.UpdateOrderAsync(order);
    }
}
