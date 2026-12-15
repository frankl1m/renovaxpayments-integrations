using System.Text.Json.Nodes;
using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using Microsoft.Extensions.Logging;
using Renovax.Payments;
using Smartstore.Core.Checkout.Orders;
using Smartstore.Core.Checkout.Payment;
using Smartstore.Core.Common.Services;
using Smartstore.Core.Data;
using Smartstore.Core.Identity;
using Smartstore.Threading;
using Smartstore.Web.Controllers;

namespace Smartstore.Renovax.Controllers;

/// <summary>Signed webhook. RENOVAX Payments sends an event again after a 5xx answer.</summary>
public class RenovaxWebhookController(
    SmartDbContext db,
    ICurrencyService currencyService,
    IDistributedLockProvider lockProvider,
    IOrderProcessingService orderProcessingService,
    RenovaxSettings settings) : ModuleController
{
    [HttpPost, IgnoreAntiforgeryToken, WebhookEndpoint]
    [Route("renovax/webhook")]
    public async Task<IActionResult> Webhook()
    {
        if (settings.WebhookSecret.IsEmpty())
        {
            return StatusCode(503, new { error = "webhook_secret_not_configured" });
        }

        using var body = new MemoryStream();
        await Request.Body.CopyToAsync(body);
        var e = RenovaxClient.VerifyWebhook(body.ToArray(), Request.Headers["X-Renovax-Signature"], settings.WebhookSecret);
        if (e == null)
        {
            return Unauthorized(new { error = "invalid_signature" });
        }

        // Other shops can share the merchant: only the GUID says that the order is from this one.
        if (!Guid.TryParse(RenovaxClient.Text(e["metadata"] as JsonObject, RenovaxProvider.OrderGuidKey), out var orderGuid))
        {
            return Ok(new { ignored = "not_a_smartstore_invoice" });
        }

        try
        {
            var taken = await lockProvider.GetLock("renovax-" + orderGuid).TryAcquireAsync(TimeSpan.FromSeconds(10));
            if (!taken.Success)
            {
                return StatusCode(503, new { error = "order_busy" });
            }

            await using (taken.Value)
            {
                var order = await db.Orders.FirstOrDefaultAsync(x => x.OrderGuid == orderGuid && x.PaymentMethodSystemName == RenovaxProvider.SystemName);
                if (order == null || order.Deleted)
                {
                    return Ok(new { result = "order_not_found" });
                }

                await ApplyAsync(order, e, Request.Headers["X-Renovax-Event-Id"]);
                return Ok(new { result = "ok" });
            }
        }
        catch (Exception ex)
        {
            Logger.Error(ex, "RENOVAX Payments webhook: " + ex.Message);
            return StatusCode(503, new { error = "order_not_updated" });
        }
    }

    private async Task ApplyAsync(Order order, JsonObject e, string eventId)
    {
        var type = RenovaxClient.Text(e, "event_type");
        var invoice = RenovaxClient.Text(e, "invoice_id");
        if (eventId.HasValue() && order.AuthorizationTransactionResult == eventId)
        {
            return;
        }

        if (type == "invoice.expired")
        {
            // The order stays pending: the customer can pay it from its page, with a new invoice.
            if (order.PaymentStatus == PaymentStatus.Pending && order.AuthorizationTransactionId == invoice)
            {
                await SaveAsync(order, eventId, $"the invoice {invoice} expired without payment.");
            }
            return;
        }
        if (type is not ("invoice.paid" or "invoice.overpaid" or "invoice.partial" or "invoice.partial_settled"))
        {
            return;
        }

        var received = RenovaxClient.Received(e);
        if (order.PaymentStatus is PaymentStatus.Paid or PaymentStatus.PartiallyRefunded or PaymentStatus.Refunded)
        {
            if (order.CaptureTransactionId != invoice)
            {
                await SaveAsync(order, eventId, $"received ANOTHER payment for this order ({received}, invoice {invoice}). Refund it from the RENOVAX Payments panel if it is not due.");
            }
            return;
        }

        // Order totals are in the primary currency, and so are the invoices.
        if (!RenovaxClient.IsPaid(e) || !RenovaxClient.Covers(e, order.OrderTotal, currencyService.PrimaryCurrency.CurrencyCode))
        {
            await SaveAsync(order, eventId, $"received {received} (invoice {invoice}, status {RenovaxClient.Text(e, "status")}), which does not cover the order. Review it before shipping.");
            return;
        }
        if (!order.CanMarkOrderAsPaid())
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

    private Task SaveAsync(Order order, string eventId, string note)
    {
        db.OrderNotes.Add(order, "RENOVAX Payments " + note);
        order.AuthorizationTransactionResult = eventId;
        return db.SaveChangesAsync();
    }
}
