using Grand.Business.Core.Interfaces.Common.Configuration;
using Grand.Business.Core.Interfaces.Common.Localization;
using Grand.Infrastructure.Plugins;

namespace Payments.Renovax;

public class RenovaxPaymentPlugin(
    ILanguageService languageService,
    IPluginTranslateResource pluginTranslateResource,
    ISettingService settingService) : BasePlugin, IPlugin
{
    private const string Prefix = "Plugins.Payments.Renovax.";

    private static readonly (string Name, string English, string Spanish)[] Resources =
    [
        ("FriendlyName", "Crypto, card, PayPal and more", "Cripto, tarjeta, PayPal y más"),
        ("Description", "Pay with crypto, card, PayPal, PIX and more", "Paga con cripto, tarjeta, PayPal, PIX y más"),
        ("PaymentError", "The payment could not be started. Your order is saved: try again from this page or contact us.", "No se pudo iniciar el pago. Tu pedido está guardado: inténtalo de nuevo desde esta página o contáctanos."),
        ("Instructions", "In RENOVAX Payments, edit your merchant, create an API token, copy the webhook secret and set this webhook URL:", "En RENOVAX Payments edita tu comercio, crea un token de API, copia el webhook secret y pon esta URL de webhook:"),
        ("SecretsHint", "The token and the secret are not shown: leave them empty to keep the saved ones.", "El token y el secreto no se muestran: déjalos vacíos para conservar los guardados."),
        ("BearerToken", "Bearer Token", "Bearer Token"),
        ("WebhookSecret", "Webhook Secret", "Webhook Secret"),
        ("InvoiceMinutes", "Minutes to pay (1 to 1440)", "Minutos para pagar (de 1 a 1440)"),
        ("ApiBaseUrl", "API URL (leave the default value)", "URL de la API (deja el valor por defecto)"),
        ("DisplayOrder", "Display order", "Orden de aparición")
    ];

    public override string ConfigurationUrl() => RenovaxPaymentProvider.ConfigurationPage;

    public override async Task Install()
    {
        await settingService.SaveSetting(new RenovaxPaymentSettings());

        var spanish = (await languageService.GetAllLanguages(true))
            .Select(x => x.LanguageCulture)
            .Where(x => x.StartsWith("es", StringComparison.OrdinalIgnoreCase))
            .Distinct().ToList();
        foreach (var resource in Resources)
        {
            await pluginTranslateResource.AddOrUpdatePluginTranslateResource(Prefix + resource.Name, resource.English);
            foreach (var culture in spanish)
                await pluginTranslateResource.AddOrUpdatePluginTranslateResource(Prefix + resource.Name, resource.Spanish, languageCulture: culture);
        }

        await base.Install();
    }

    public override async Task Uninstall()
    {
        await settingService.DeleteSetting<RenovaxPaymentSettings>();
        foreach (var resource in Resources)
            await pluginTranslateResource.DeletePluginTranslationResource(Prefix + resource.Name);

        await base.Uninstall();
    }
}
