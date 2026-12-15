using Grand.Business.Core.Interfaces.Common.Configuration;
using Grand.Business.Core.Interfaces.Common.Localization;
using Grand.Business.Core.Interfaces.Common.Security;
using Grand.Domain.Permissions;
using Grand.Web.Common.Controllers;
using Grand.Web.Common.Filters;
using Grand.Web.Common.Helpers;
using Grand.Web.Common.Security.Authorization;
using Microsoft.AspNetCore.Mvc;
using Payments.Renovax.Models;

namespace Payments.Renovax.Areas.Admin.Controllers;

[AuthorizeAdmin]
[Area("Admin")]
[PermissionAuthorize(PermissionSystemName.PaymentMethods)]
public class RenovaxController(
    IAdminStoreService adminStoreService,
    IPermissionService permissionService,
    ISettingService settingService,
    ITranslationService translationService) : BasePaymentController
{
    public async Task<IActionResult> Configure()
    {
        if (!await permissionService.Authorize(StandardPermission.ManagePaymentMethods))
            return AccessDeniedView();

        var settings = await settingService.LoadSetting<RenovaxPaymentSettings>(await adminStoreService.GetActiveStore());

        // The token and the secret are not sent back to the page: an empty field keeps the saved value.
        return View(new ConfigurationModel {
            ApiBaseUrl = settings.ApiBaseUrl,
            InvoiceMinutes = settings.InvoiceMinutes,
            DisplayOrder = settings.DisplayOrder
        });
    }

    [HttpPost]
    [AutoValidateAntiforgeryToken]
    public async Task<IActionResult> Configure(ConfigurationModel model)
    {
        if (!await permissionService.Authorize(StandardPermission.ManagePaymentMethods))
            return AccessDeniedView();
        if (!ModelState.IsValid)
            return View(model);

        var storeScope = await adminStoreService.GetActiveStore();
        var settings = await settingService.LoadSetting<RenovaxPaymentSettings>(storeScope);
        settings.ApiBaseUrl = model.ApiBaseUrl.Trim();
        settings.InvoiceMinutes = model.InvoiceMinutes;
        settings.DisplayOrder = model.DisplayOrder;
        if (!string.IsNullOrWhiteSpace(model.BearerToken))
            settings.BearerToken = model.BearerToken.Trim();
        if (!string.IsNullOrWhiteSpace(model.WebhookSecret))
            settings.WebhookSecret = model.WebhookSecret.Trim();

        await settingService.SaveSetting(settings, storeScope);
        await settingService.ClearCache();

        Success(translationService.GetResource("Admin.Plugins.Saved"));
        return RedirectToAction(nameof(Configure));
    }
}
