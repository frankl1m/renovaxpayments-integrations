using Microsoft.AspNetCore.Mvc;
using Smartstore.Core.Security;
using Smartstore.Engine.Modularity;
using Smartstore.Renovax.Models;
using Smartstore.Web.Controllers;
using Smartstore.Web.Modelling.Settings;

namespace Smartstore.Renovax.Controllers;

[Area("Admin")]
public class RenovaxAdminController(IProviderManager providerManager) : ModuleController
{
    [LoadSetting, AuthorizeAdmin]
    public IActionResult Configure(RenovaxSettings settings)
    {
        ViewBag.Provider = providerManager.GetProvider(RenovaxProvider.SystemName).Metadata;

        // The token and the secret are not sent back to the page: an empty field keeps the saved value.
        return View(new ConfigurationModel
        {
            WebhookUrl = Url.Action(nameof(RenovaxWebhookController.Webhook), "RenovaxWebhook", new { area = string.Empty }, Request.Scheme),
            ApiBaseUrl = settings.ApiBaseUrl,
            InvoiceMinutes = settings.InvoiceMinutes
        });
    }

    [HttpPost, SaveSetting, AuthorizeAdmin]
    public IActionResult Configure(ConfigurationModel model, RenovaxSettings settings)
    {
        if (!ModelState.IsValid)
        {
            return Configure(settings);
        }

        ModelState.Clear();
        settings.ApiBaseUrl = model.ApiBaseUrl.Trim();
        settings.InvoiceMinutes = model.InvoiceMinutes;
        if (model.BearerToken.HasValue())
        {
            settings.BearerToken = model.BearerToken.Trim();
        }
        if (model.WebhookSecret.HasValue())
        {
            settings.WebhookSecret = model.WebhookSecret.Trim();
        }

        return RedirectToAction(nameof(Configure));
    }
}
