using System.ComponentModel.DataAnnotations;
using Nop.Web.Framework.Models;
using Nop.Web.Framework.Mvc.ModelBinding;

namespace Nop.Plugin.Payments.Renovax.Models;

public record ConfigurationModel : BaseNopModel
{
    public int ActiveStoreScopeConfiguration { get; set; }

    public string WebhookUrl { get; set; }

    [NopResourceDisplayName("Plugins.Payments.Renovax.ApiBaseUrl")]
    [Required, Url]
    public string ApiBaseUrl { get; set; }
    public bool ApiBaseUrl_OverrideForStore { get; set; }

    [NopResourceDisplayName("Plugins.Payments.Renovax.BearerToken")]
    [DataType(DataType.Password)]
    public string BearerToken { get; set; }
    public bool BearerToken_OverrideForStore { get; set; }

    [NopResourceDisplayName("Plugins.Payments.Renovax.WebhookSecret")]
    [DataType(DataType.Password)]
    public string WebhookSecret { get; set; }
    public bool WebhookSecret_OverrideForStore { get; set; }

    [NopResourceDisplayName("Plugins.Payments.Renovax.InvoiceMinutes")]
    [Range(1, 1440)]
    public int InvoiceMinutes { get; set; }
    public bool InvoiceMinutes_OverrideForStore { get; set; }
}
