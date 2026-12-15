using System.Text.Json.Nodes;
using Grand.Business.Core.Enums.Checkout;
using Grand.Business.Core.Interfaces.Checkout.Orders;
using Grand.Business.Core.Interfaces.Checkout.Payments;
using Grand.Business.Core.Interfaces.Common.Configuration;
using Grand.Business.Core.Interfaces.Common.Directory;
using Grand.Business.Core.Interfaces.Common.Localization;
using Grand.Business.Core.Utilities.Checkout;
using Grand.Domain.Common;
using Grand.Domain.Orders;
using Grand.Domain.Payments;
using Grand.Infrastructure;
using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.Mvc.ViewFeatures;
using Microsoft.Extensions.Logging;
using Renovax.Payments;

namespace Payments.Renovax;

/// <summary>
/// Redirects to the RENOVAX Payments checkout. The payment transaction keeps: AuthorizationTransactionId, the last
/// invoice; AuthorizationTransactionResult, the last webhook event; CaptureTransactionId, the invoice that was paid;
/// CaptureTransactionResult, the currency received.
/// </summary>
public class RenovaxPaymentProvider(
    IContextAccessor contextAccessor,
    ICountryService countryService,
    IHttpClientFactory httpClientFactory,
    IHttpContextAccessor httpContextAccessor,
    ILogger<RenovaxPaymentProvider> logger,
    IOrderService orderService,
    IPaymentTransactionService paymentTransactionService,
    ISettingService settingService,
    ITempDataDictionaryFactory tempDataFactory,
    ITranslationService translationService,
    RenovaxPaymentSettings currentSettings) : IPaymentProvider
{
    public const string ProviderSystemName = "Payments.Renovax";
    public const string ConfigurationPage = "/Admin/Renovax/Configure";
    public const string OrderGuidKey = "grandnode_order_guid";

    public string ConfigurationUrl => ConfigurationPage;
    public string SystemName => ProviderSystemName;
    public string FriendlyName => translationService.GetResource("Plugins.Payments.Renovax.FriendlyName");
    public int Priority => currentSettings.DisplayOrder;
    public IList<string> LimitedToStores => new List<string>();
    public IList<string> LimitedToGroups => new List<string>();
    public PaymentMethodType PaymentMethodType => PaymentMethodType.Redirection;
    public string LogoURL => "/Plugins/Payments.Renovax/logo.png";

    /// <summary>Called after placing the order and from the button to retry the payment of its page.</summary>
    public async Task<string> PostRedirectPayment(PaymentTransaction paymentTransaction)
    {
        var order = await orderService.GetOrderByGuid(paymentTransaction.OrderGuid);
        var store = contextAccessor.StoreContext.CurrentHost.Url.TrimEnd('/');
        var orderUrl = $"{store}/orderdetails/{order.Id}";
        try
        {
            // GrandNode keeps order totals, and the amounts of refunds, in the currency of the customer.
            var settings = await settingService.LoadSetting<RenovaxPaymentSettings>(order.StoreId);
            var payload = new JsonObject {
                ["amount"] = RenovaxClient.Money((decimal)order.OrderTotal),
                ["currency"] = order.CustomerCurrencyCode,
                ["client_remote_id"] = "grandnode-" + order.OrderGuid,
                ["description"] = "Order " + order.OrderNumber,
                ["success_url"] = $"{store}/checkout/completed/{order.Id}",
                ["cancel_url"] = orderUrl,
                ["order_url"] = orderUrl,
                ["expires_in_minutes"] = Math.Clamp(settings.InvoiceMinutes, 1, 1440),
                ["metadata"] = new JsonObject { [OrderGuidKey] = order.OrderGuid.ToString() }
            };
            RenovaxClient.AddBuyer(payload, order.CustomerEmail ?? order.BillingAddress?.Email,
                await GetAddress(order.BillingAddress),
                order.PickUpInStore ? null : await GetAddress(order.ShippingAddress));

            var invoice = await Client(settings).PayableInvoiceAsync(payload);
            paymentTransaction.AuthorizationTransactionId = RenovaxClient.Text(invoice, "id");
            await paymentTransactionService.UpdatePaymentTransaction(paymentTransaction);
            return RenovaxClient.Text(invoice, "pay_url");
        }
        catch (RenovaxException ex)
        {
            // The order is already placed: its page has the button to try again.
            logger.LogError(ex, "RENOVAX Payments, order {OrderNumber}: {Message}", order.OrderNumber, ex.Message);
            // The key and the type that BaseController uses for its notifications.
            tempDataFactory.GetTempData(httpContextAccessor.HttpContext)["grand.notifications.Error"] =
                new List<string> { translationService.GetResource("Plugins.Payments.Renovax.PaymentError") };
            return orderUrl;
        }
    }

    public async Task<RefundPaymentResult> Refund(RefundPaymentRequest refundPaymentRequest)
    {
        var result = new RefundPaymentResult();
        var transaction = refundPaymentRequest.PaymentTransaction;
        var amount = refundPaymentRequest.AmountToRefund;
        var full = amount >= transaction.TransactionAmount;
        // The API refunds in the currency the customer paid with (e.g. USDT): when it is not the order currency only
        // a full refund, which needs no amount, is possible.
        if (string.IsNullOrEmpty(transaction.CaptureTransactionId))
            result.AddError("RENOVAX Payments has no payment for this order.");
        else if (!full && !RenovaxClient.SameCurrency(transaction.CaptureTransactionResult, transaction.CurrencyCode))
            result.AddError($"The customer paid in {transaction.CaptureTransactionResult}: only a full refund is possible from here. Make this refund in the RENOVAX Payments panel.");
        else
            try
            {
                var settings = await settingService.LoadSetting<RenovaxPaymentSettings>(transaction.StoreId);
                await Client(settings).RefundAsync(transaction.CaptureTransactionId, full ? null : (decimal)amount);
                result.NewTransactionStatus = full || transaction.RefundedAmount + amount >= transaction.TransactionAmount
                    ? TransactionStatus.Refunded
                    : TransactionStatus.PartiallyRefunded;
            }
            catch (RenovaxException ex)
            {
                result.AddError(ex.Message);
            }

        // The partial refund window of GrandNode does not show the error: leave it in the order too.
        if (!result.Success && await orderService.GetOrderByGuid(transaction.OrderGuid) is { } order)
            await orderService.InsertOrderNote(new OrderNote {
                OrderId = order.Id,
                Note = "RENOVAX Payments refund FAILED: " + string.Join(" ", result.Errors)
            });

        return result;
    }

    private RenovaxClient Client(RenovaxPaymentSettings settings)
        => new(httpClientFactory.CreateClient(), settings.ApiBaseUrl, settings.BearerToken, "RenovaxGrandNode/1.0.0");

    private async Task<Dictionary<string, string>> GetAddress(Address address)
    {
        if (address == null)
            return null;

        var country = string.IsNullOrEmpty(address.CountryId) ? null : await countryService.GetCountryById(address.CountryId);
        return new Dictionary<string, string> {
            ["first_name"] = address.FirstName,
            ["last_name"] = address.LastName,
            ["phone"] = address.PhoneNumber,
            ["address_line1"] = address.Address1,
            ["address_line2"] = address.Address2,
            ["city"] = address.City,
            ["state"] = country?.StateProvinces.FirstOrDefault(x => x.Id == address.StateProvinceId)?.Name,
            ["postal_code"] = address.ZipPostalCode,
            ["country"] = country?.TwoLetterIsoCode
        };
    }

    public Task<PaymentTransaction> InitPaymentTransaction() => Task.FromResult<PaymentTransaction>(null);

    public Task<ProcessPaymentResult> ProcessPayment(PaymentTransaction paymentTransaction)
        => Task.FromResult(new ProcessPaymentResult());

    public Task PostProcessPayment(PaymentTransaction paymentTransaction) => Task.CompletedTask;

    public Task<bool> HidePaymentMethod(IList<ShoppingCartItem> cart) => Task.FromResult(false);

    public Task<double> GetAdditionalHandlingFee(IList<ShoppingCartItem> cart) => Task.FromResult(0.0);

    public Task<CapturePaymentResult> Capture(PaymentTransaction paymentTransaction)
    {
        var result = new CapturePaymentResult();
        result.AddError("Capture method not supported");
        return Task.FromResult(result);
    }

    public Task<VoidPaymentResult> Void(PaymentTransaction paymentTransaction)
    {
        var result = new VoidPaymentResult();
        result.AddError("Void method not supported");
        return Task.FromResult(result);
    }

    public Task CancelPayment(PaymentTransaction paymentTransaction) => Task.CompletedTask;

    public Task<bool> CanRePostRedirectPayment(PaymentTransaction paymentTransaction) => Task.FromResult(true);

    public Task<IList<string>> ValidatePaymentForm(IDictionary<string, string> model)
        => Task.FromResult<IList<string>>(new List<string>());

    public Task<PaymentTransaction> SavePaymentInfo(IDictionary<string, string> model)
        => Task.FromResult<PaymentTransaction>(null);

    /// <summary>Not used: there is no payment form (SkipPaymentInfo).</summary>
    public Task<string> GetControllerRouteName() => Task.FromResult("");

    public Task<bool> SkipPaymentInfo() => Task.FromResult(true);

    public Task<string> Description()
        => Task.FromResult(translationService.GetResource("Plugins.Payments.Renovax.Description"));

    public Task<bool> SupportCapture() => Task.FromResult(false);

    public Task<bool> SupportPartiallyRefund() => Task.FromResult(true);

    public Task<bool> SupportRefund() => Task.FromResult(true);

    public Task<bool> SupportVoid() => Task.FromResult(false);
}
