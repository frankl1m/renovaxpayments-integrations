using Microsoft.AspNetCore.Mvc;
using Nop.Core;
using Nop.Plugin.Payments.Renovax.Infrastructure;
using Nop.Plugin.Payments.Renovax.Models;
using Nop.Services.Configuration;
using Nop.Services.Helpers;
using Nop.Services.Localization;
using Nop.Services.Messages;
using Nop.Services.Security;
using Nop.Web.Framework;
using Nop.Web.Framework.Controllers;
using Nop.Web.Framework.Mvc.Filters;

namespace Nop.Plugin.Payments.Renovax.Controllers;

[AuthorizeAdmin]
[Area(AreaNames.ADMIN)]
[AutoValidateAntiforgeryToken]
public class PaymentRenovaxController(ILocalizationService localizationService,
    INotificationService notificationService,
    ISettingService settingService,
    IStoreContext storeContext,
    IWebHelper webHelper) : BasePaymentController
{
    [CheckPermission(StandardPermission.Configuration.MANAGE_PAYMENT_METHODS)]
    public async Task<IActionResult> Configure()
    {
        var storeScope = await storeContext.GetActiveStoreScopeConfigurationAsync();
        var settings = await settingService.LoadSettingAsync<RenovaxSettings>(storeScope);

        // The token and the secret are not sent back to the page: an empty field keeps the saved value.
        var model = new ConfigurationModel
        {
            ActiveStoreScopeConfiguration = storeScope,
            WebhookUrl = webHelper.GetStoreLocation() + RouteProvider.WEBHOOK_PATH,
            ApiBaseUrl = settings.ApiBaseUrl,
            InvoiceMinutes = settings.InvoiceMinutes
        };
        if (storeScope > 0)
        {
            model.ApiBaseUrl_OverrideForStore = await settingService.SettingExistsAsync(settings, x => x.ApiBaseUrl, storeScope);
            model.BearerToken_OverrideForStore = await settingService.SettingExistsAsync(settings, x => x.BearerToken, storeScope);
            model.WebhookSecret_OverrideForStore = await settingService.SettingExistsAsync(settings, x => x.WebhookSecret, storeScope);
            model.InvoiceMinutes_OverrideForStore = await settingService.SettingExistsAsync(settings, x => x.InvoiceMinutes, storeScope);
        }

        return View("~/Plugins/Payments.Renovax/Views/Configure.cshtml", model);
    }

    [HttpPost]
    [CheckPermission(StandardPermission.Configuration.MANAGE_PAYMENT_METHODS)]
    public async Task<IActionResult> Configure(ConfigurationModel model)
    {
        if (!ModelState.IsValid)
            return await Configure();

        var storeScope = await storeContext.GetActiveStoreScopeConfigurationAsync();
        var settings = await settingService.LoadSettingAsync<RenovaxSettings>(storeScope);

        settings.ApiBaseUrl = model.ApiBaseUrl.Trim();
        settings.InvoiceMinutes = model.InvoiceMinutes;
        if (!string.IsNullOrWhiteSpace(model.BearerToken))
            settings.BearerToken = model.BearerToken.Trim();
        if (!string.IsNullOrWhiteSpace(model.WebhookSecret))
            settings.WebhookSecret = model.WebhookSecret.Trim();

        await settingService.SaveSettingOverridablePerStoreAsync(settings, x => x.ApiBaseUrl, model.ApiBaseUrl_OverrideForStore, storeScope, false);
        await settingService.SaveSettingOverridablePerStoreAsync(settings, x => x.BearerToken, model.BearerToken_OverrideForStore, storeScope, false);
        await settingService.SaveSettingOverridablePerStoreAsync(settings, x => x.WebhookSecret, model.WebhookSecret_OverrideForStore, storeScope, false);
        await settingService.SaveSettingOverridablePerStoreAsync(settings, x => x.InvoiceMinutes, model.InvoiceMinutes_OverrideForStore, storeScope, false);
        await settingService.ClearCacheAsync();

        notificationService.SuccessNotification(await localizationService.GetResourceAsync("Admin.Plugins.Saved"));

        return RedirectToAction(nameof(Configure));
    }
}
