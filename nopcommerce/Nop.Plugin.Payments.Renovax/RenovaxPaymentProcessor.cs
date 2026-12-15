using System.Text.Json.Nodes;
using Microsoft.AspNetCore.Http;
using Nop.Core;
using Nop.Core.Domain.Directory;
using Nop.Core.Domain.Orders;
using Nop.Core.Domain.Payments;
using Nop.Core.Http;
using Nop.Services.Common;
using Nop.Services.Configuration;
using Nop.Services.Customers;
using Nop.Services.Directory;
using Nop.Services.Helpers;
using Nop.Services.Localization;
using Nop.Services.Logging;
using Nop.Services.Messages;
using Nop.Services.Orders;
using Nop.Services.Payments;
using Nop.Services.Plugins;
using Renovax.Payments;

namespace Nop.Plugin.Payments.Renovax;

/// <summary>
/// Redirects to the RENOVAX Payments checkout. The order fields keep: AuthorizationTransactionId, the last invoice;
/// AuthorizationTransactionResult, the last webhook event; CaptureTransactionId, the invoice that was paid;
/// CaptureTransactionResult, the currency received.
/// </summary>
public class RenovaxPaymentProcessor(CurrencySettings currencySettings,
    IAddressService addressService,
    ICountryService countryService,
    ICurrencyService currencyService,
    ICustomerService customerService,
    IHttpClientFactory httpClientFactory,
    IHttpContextAccessor httpContextAccessor,
    ILanguageService languageService,
    ILocalizationService localizationService,
    ILogger logger,
    INotificationService notificationService,
    IOrderService orderService,
    ISettingService settingService,
    IStateProvinceService stateProvinceService,
    IWebHelper webHelper) : BasePlugin, IPaymentMethod
{
    public const string SYSTEM_NAME = "Payments.Renovax";
    public const string ORDER_GUID_KEY = "nop_order_guid";
    private const string RESOURCES = "Plugins.Payments.Renovax";

    /// <summary>nopCommerce keeps order totals, and the amounts of refunds, in the primary store currency.</summary>
    private async Task<string> GetCurrencyCodeAsync()
        => (await currencyService.GetCurrencyByIdAsync(currencySettings.PrimaryStoreCurrencyId)).CurrencyCode;

    private RenovaxClient Client(RenovaxSettings settings)
        => new(httpClientFactory.CreateClient(NopHttpDefaults.DefaultHttpClient), settings.ApiBaseUrl, settings.BearerToken, "RenovaxNopCommerce/1.0.0");

    private async Task<Dictionary<string, string>> GetAddressAsync(int? addressId)
    {
        if (await addressService.GetAddressByIdAsync(addressId ?? 0) is not { } address)
            return null;

        return new()
        {
            ["first_name"] = address.FirstName,
            ["last_name"] = address.LastName,
            ["phone"] = address.PhoneNumber,
            ["address_line1"] = address.Address1,
            ["address_line2"] = address.Address2,
            ["city"] = address.City,
            ["state"] = (await stateProvinceService.GetStateProvinceByAddressAsync(address))?.Name ?? address.County,
            ["postal_code"] = address.ZipPostalCode,
            ["country"] = (await countryService.GetCountryByAddressAsync(address))?.TwoLetterIsoCode
        };
    }

    public Task<ProcessPaymentResult> ProcessPaymentAsync(ProcessPaymentRequest processPaymentRequest)
        => Task.FromResult(new ProcessPaymentResult());

    /// <summary>Called after placing the order and from the "Retry payment" button of its page.</summary>
    public async Task PostProcessPaymentAsync(PostProcessPaymentRequest postProcessPaymentRequest)
    {
        var order = postProcessPaymentRequest.Order;
        var settings = await settingService.LoadSettingAsync<RenovaxSettings>(order.StoreId);
        var store = webHelper.GetStoreLocation();
        var orderUrl = $"{store}orderdetails/{order.Id}";
        var response = httpContextAccessor.HttpContext.Response;
        try
        {
            var payload = new JsonObject
            {
                ["amount"] = RenovaxClient.Money(order.OrderTotal),
                ["currency"] = await GetCurrencyCodeAsync(),
                ["client_remote_id"] = "nop-" + order.OrderGuid,
                ["description"] = "Order " + order.CustomOrderNumber,
                ["success_url"] = $"{store}checkout/completed/{order.Id}",
                ["cancel_url"] = orderUrl,
                ["order_url"] = orderUrl,
                ["expires_in_minutes"] = Math.Clamp(settings.InvoiceMinutes, 1, 1440),
                ["metadata"] = new JsonObject { [ORDER_GUID_KEY] = order.OrderGuid.ToString() }
            };
            var billing = await addressService.GetAddressByIdAsync(order.BillingAddressId);
            var customer = await customerService.GetCustomerByIdAsync(order.CustomerId);
            RenovaxClient.AddBuyer(payload, billing?.Email ?? customer?.Email,
                await GetAddressAsync(order.BillingAddressId),
                order.PickupInStore ? null : await GetAddressAsync(order.ShippingAddressId));

            var invoice = await Client(settings).PayableInvoiceAsync(payload);
            order.AuthorizationTransactionId = RenovaxClient.Text(invoice, "id");
            await orderService.UpdateOrderAsync(order);
            response.Redirect(RenovaxClient.Text(invoice, "pay_url"));
        }
        catch (RenovaxException exception)
        {
            // The order is already placed: its page has the button to try again.
            await logger.ErrorAsync($"Order {order.CustomOrderNumber}: {exception.Message}", exception);
            notificationService.ErrorNotification(await localizationService.GetResourceAsync(RESOURCES + ".PaymentError"));
            response.Redirect(orderUrl);
        }
    }

    public async Task<RefundPaymentResult> RefundAsync(RefundPaymentRequest refundPaymentRequest)
    {
        var result = new RefundPaymentResult();
        var order = refundPaymentRequest.Order;
        var full = refundPaymentRequest.AmountToRefund >= order.OrderTotal;
        if (string.IsNullOrEmpty(order.CaptureTransactionId))
        {
            result.AddError("RENOVAX Payments has no payment for this order.");
            return result;
        }
        // The API refunds in the currency the customer paid with (e.g. USDT): when it is not the order currency only
        // a full refund, which needs no amount, is possible.
        if (!full && !RenovaxClient.SameCurrency(order.CaptureTransactionResult, await GetCurrencyCodeAsync()))
        {
            result.AddError($"The customer paid in {order.CaptureTransactionResult}: only a full refund is possible from here. Make this refund in the RENOVAX Payments panel.");
            return result;
        }

        try
        {
            var settings = await settingService.LoadSettingAsync<RenovaxSettings>(order.StoreId);
            await Client(settings).RefundAsync(order.CaptureTransactionId, full ? null : refundPaymentRequest.AmountToRefund);
            result.NewPaymentStatus = refundPaymentRequest.IsPartialRefund ? PaymentStatus.PartiallyRefunded : PaymentStatus.Refunded;
        }
        catch (RenovaxException exception)
        {
            result.AddError(exception.Message);
        }

        return result;
    }

    public Task<bool> HidePaymentMethodAsync(IList<ShoppingCartItem> cart) => Task.FromResult(false);

    public Task<decimal> GetAdditionalHandlingFeeAsync(IList<ShoppingCartItem> cart) => Task.FromResult(decimal.Zero);

    public Task<bool> CanRePostProcessPaymentAsync(Order order) => Task.FromResult(true);

    public Task<IList<string>> ValidatePaymentFormAsync(IFormCollection form) => Task.FromResult<IList<string>>([]);

    public Task<ProcessPaymentRequest> GetPaymentInfoAsync(IFormCollection form) => Task.FromResult(new ProcessPaymentRequest());

    public Task<string> GetPaymentMethodDescriptionAsync() => localizationService.GetResourceAsync(RESOURCES + ".Description");

    /// <summary>Not used: there is no payment form (SkipPaymentInfo).</summary>
    public Type GetPublicViewComponent() => null;

    public Task<CapturePaymentResult> CaptureAsync(CapturePaymentRequest capturePaymentRequest)
        => Task.FromResult(new CapturePaymentResult { Errors = ["Capture method not supported"] });

    public Task<VoidPaymentResult> VoidAsync(VoidPaymentRequest voidPaymentRequest)
        => Task.FromResult(new VoidPaymentResult { Errors = ["Void method not supported"] });

    public Task<ProcessPaymentResult> ProcessRecurringPaymentAsync(ProcessPaymentRequest processPaymentRequest)
        => Task.FromResult(new ProcessPaymentResult { Errors = ["Recurring payment not supported"] });

    public Task<CancelRecurringPaymentResult> CancelRecurringPaymentAsync(CancelRecurringPaymentRequest cancelPaymentRequest)
        => Task.FromResult(new CancelRecurringPaymentResult { Errors = ["Recurring payment not supported"] });

    public bool SupportCapture => false;

    public bool SupportPartiallyRefund => true;

    public bool SupportRefund => true;

    public bool SupportVoid => false;

    public RecurringPaymentType RecurringPaymentType => RecurringPaymentType.NotSupported;

    public PaymentMethodType PaymentMethodType => PaymentMethodType.Redirection;

    public bool SkipPaymentInfo => true;

    public override string GetConfigurationPageUrl() => $"{webHelper.GetStoreLocation()}Admin/PaymentRenovax/Configure";

    public override async Task InstallAsync()
    {
        await settingService.SaveSettingAsync(new RenovaxSettings());

        await localizationService.AddOrUpdateLocaleResourceAsync(new Dictionary<string, string>
        {
            [RESOURCES + ".Description"] = "Pay with crypto, card, PayPal, PIX and more",
            [RESOURCES + ".PaymentError"] = "The payment could not be started. Your order is saved: try again with the \"Retry payment\" button or contact us.",
            [RESOURCES + ".Instructions"] = "In RENOVAX Payments, edit your merchant, create an API token, copy the webhook secret and set this webhook URL:",
            [RESOURCES + ".BearerToken"] = "Bearer Token",
            [RESOURCES + ".BearerToken.Hint"] = "Merchants > Edit > API Tokens. Leave it empty to keep the saved one.",
            [RESOURCES + ".WebhookSecret"] = "Webhook Secret",
            [RESOURCES + ".WebhookSecret.Hint"] = "Shown when you edit the merchant. Leave it empty to keep the saved one.",
            [RESOURCES + ".InvoiceMinutes"] = "Minutes to pay",
            [RESOURCES + ".InvoiceMinutes.Hint"] = "How long an invoice can be paid, from 1 to 1440. After that the customer can retry from the order page.",
            [RESOURCES + ".ApiBaseUrl"] = "API URL",
            [RESOURCES + ".ApiBaseUrl.Hint"] = "Leave the default value."
        });

        var spanish = new Dictionary<string, string>
        {
            [RESOURCES + ".Description"] = "Paga con cripto, tarjeta, PayPal, PIX y más",
            [RESOURCES + ".PaymentError"] = "No se pudo iniciar el pago. Tu pedido está guardado: inténtalo de nuevo con el botón de reintentar el pago o contáctanos.",
            [RESOURCES + ".Instructions"] = "En RENOVAX Payments edita tu comercio, crea un token de API, copia el webhook secret y pon esta URL de webhook:",
            [RESOURCES + ".BearerToken"] = "Bearer Token",
            [RESOURCES + ".BearerToken.Hint"] = "Merchants > Editar > API Tokens. Déjalo vacío para conservar el guardado.",
            [RESOURCES + ".WebhookSecret"] = "Webhook Secret",
            [RESOURCES + ".WebhookSecret.Hint"] = "Aparece al editar el comercio. Déjalo vacío para conservar el guardado.",
            [RESOURCES + ".InvoiceMinutes"] = "Minutos para pagar",
            [RESOURCES + ".InvoiceMinutes.Hint"] = "Cuánto tiempo se puede pagar una factura, de 1 a 1440. Después el cliente puede reintentar desde la página del pedido.",
            [RESOURCES + ".ApiBaseUrl"] = "URL de la API",
            [RESOURCES + ".ApiBaseUrl.Hint"] = "Deja el valor por defecto."
        };
        foreach (var language in await languageService.GetAllLanguagesAsync(true))
        {
            if (language.LanguageCulture.StartsWith("es", StringComparison.OrdinalIgnoreCase))
                await localizationService.AddOrUpdateLocaleResourceAsync(spanish, language.Id);
        }

        await base.InstallAsync();
    }

    public override async Task UninstallAsync()
    {
        await settingService.DeleteSettingAsync<RenovaxSettings>();
        await localizationService.DeleteLocaleResourcesAsync(RESOURCES);

        await base.UninstallAsync();
    }
}
