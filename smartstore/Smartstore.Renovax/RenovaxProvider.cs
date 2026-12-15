using System.Text.Json.Nodes;
using Microsoft.AspNetCore.Mvc;
using Microsoft.Extensions.Logging;
using Microsoft.Extensions.Logging.Abstractions;
using Renovax.Payments;
using Smartstore.Core;
using Smartstore.Core.Checkout.Orders;
using Smartstore.Core.Checkout.Payment;
using Smartstore.Core.Common;
using Smartstore.Core.Common.Services;
using Smartstore.Core.Configuration;
using Smartstore.Core.Data;
using Smartstore.Core.Logging;
using Smartstore.Core.Widgets;
using Smartstore.Engine.Modularity;
using Smartstore.Http;

namespace Smartstore.Renovax;

/// <summary>
/// Redirects to the RENOVAX Payments checkout. The order fields keep: AuthorizationTransactionId, the last invoice;
/// AuthorizationTransactionResult, the last webhook event; CaptureTransactionId, the invoice that was paid;
/// CaptureTransactionResult, the currency received.
/// </summary>
[SystemName(SystemName)]
[FriendlyName("RENOVAX Payments")]
[Order(1)]
[PaymentMethod(PaymentMethodType.Redirection)]
public class RenovaxProvider(
    SmartDbContext db,
    ICurrencyService currencyService,
    IHttpClientFactory httpClientFactory,
    INotifier notifier,
    ISettingFactory settingFactory,
    Lazy<IUrlHelper> urlHelper) : PaymentMethodBase, IConfigurable
{
    public const string SystemName = "Payments.Renovax";
    public const string OrderGuidKey = "smartstore_order_guid";

    public ILogger Logger { get; set; } = NullLogger.Instance;

    public override bool SupportRefund => true;

    public override bool SupportPartiallyRefund => true;

    public RouteInfo GetConfigurationRoute()
        => new("Configure", "RenovaxAdmin", new { area = "Admin" });

    public override Widget GetPaymentInfoWidget() => null;

    public override Task<bool> CanRePostProcessPaymentAsync(Order order) => Task.FromResult(true);

    public override Task<ProcessPaymentResult> ProcessPaymentAsync(ProcessPaymentRequest processPaymentRequest)
        => Task.FromResult(new ProcessPaymentResult { NewPaymentStatus = PaymentStatus.Pending });

    /// <summary>Called after placing the order and from the button to complete the payment of its page.</summary>
    public override async Task PostProcessPaymentAsync(PostProcessPaymentRequest postProcessPaymentRequest)
    {
        var order = postProcessPaymentRequest.Order;
        var orderUrl = PageUrl("Details", "Order", new { area = string.Empty, id = order.Id });
        try
        {
            // Smartstore keeps order totals, and the amounts of refunds, in the primary currency.
            var settings = await settingFactory.LoadSettingsAsync<RenovaxSettings>(order.StoreId);
            var payload = new JsonObject
            {
                ["amount"] = RenovaxClient.Money(order.OrderTotal),
                ["currency"] = currencyService.PrimaryCurrency.CurrencyCode,
                ["client_remote_id"] = "smartstore-" + order.OrderGuid,
                ["description"] = "Order " + order.GetOrderNumber(),
                ["success_url"] = PageUrl("Completed", "Checkout", new { area = string.Empty }),
                ["cancel_url"] = orderUrl,
                ["order_url"] = orderUrl,
                ["expires_in_minutes"] = Math.Clamp(settings.InvoiceMinutes, 1, 1440),
                ["metadata"] = new JsonObject { [OrderGuidKey] = order.OrderGuid.ToString() }
            };
            await db.LoadReferenceAsync(order, x => x.Customer);
            await db.LoadReferenceAsync(order, x => x.BillingAddress);
            await db.LoadReferenceAsync(order, x => x.ShippingAddress);
            RenovaxClient.AddBuyer(payload, order.BillingAddress?.Email ?? order.Customer?.Email,
                await GetAddressAsync(order.BillingAddress), await GetAddressAsync(order.ShippingAddress));

            var invoice = await Client(settings).PayableInvoiceAsync(payload);
            order.AuthorizationTransactionId = RenovaxClient.Text(invoice, "id");
            await db.SaveChangesAsync();
            postProcessPaymentRequest.RedirectUrl = RenovaxClient.Text(invoice, "pay_url");
        }
        catch (RenovaxException ex)
        {
            // The order is already placed: its page has the button to try again.
            Logger.Error(ex, "RENOVAX Payments, order {0}: {1}", order.GetOrderNumber(), ex.Message);
            notifier.Error(T("Plugins.Smartstore.Renovax.PaymentError"));
            postProcessPaymentRequest.RedirectUrl = orderUrl;
        }
    }

    public override async Task<RefundPaymentResult> RefundAsync(RefundPaymentRequest refundPaymentRequest)
    {
        var order = refundPaymentRequest.Order;
        var amount = refundPaymentRequest.AmountToRefund.Amount;
        var full = amount >= order.OrderTotal;
        if (order.CaptureTransactionId.IsEmpty())
        {
            throw new PaymentException(T("Plugins.Smartstore.Renovax.NoPayment"));
        }
        // The API refunds in the currency the customer paid with (e.g. USDT): when it is not the order currency only
        // a full refund, which needs no amount, is possible.
        if (!full && !RenovaxClient.SameCurrency(order.CaptureTransactionResult, currencyService.PrimaryCurrency.CurrencyCode))
        {
            throw new PaymentException(T("Plugins.Smartstore.Renovax.OnlyFullRefund", order.CaptureTransactionResult));
        }

        try
        {
            var settings = await settingFactory.LoadSettingsAsync<RenovaxSettings>(order.StoreId);
            await Client(settings).RefundAsync(order.CaptureTransactionId, full ? null : amount);
        }
        catch (RenovaxException ex)
        {
            throw new PaymentException(ex.Message);
        }

        return new RefundPaymentResult
        {
            NewPaymentStatus = refundPaymentRequest.IsPartialRefund ? PaymentStatus.PartiallyRefunded : PaymentStatus.Refunded
        };
    }

    private RenovaxClient Client(RenovaxSettings settings)
        => new(httpClientFactory.CreateClient(), settings.ApiBaseUrl, settings.BearerToken, "RenovaxSmartstore/1.0.0");

    private string PageUrl(string action, string controller, object values)
        => urlHelper.Value.Action(action, controller, values, urlHelper.Value.ActionContext.HttpContext.Request.Scheme);

    private async Task<Dictionary<string, string>> GetAddressAsync(Address address)
    {
        if (address == null)
        {
            return null;
        }

        await db.LoadReferenceAsync(address, x => x.Country);
        await db.LoadReferenceAsync(address, x => x.StateProvince);

        return new()
        {
            ["first_name"] = address.FirstName,
            ["last_name"] = address.LastName,
            ["phone"] = address.PhoneNumber,
            ["address_line1"] = address.Address1,
            ["address_line2"] = address.Address2,
            ["city"] = address.City,
            ["state"] = address.StateProvince?.Name,
            ["postal_code"] = address.ZipPostalCode,
            ["country"] = address.Country?.TwoLetterIsoCode
        };
    }
}
