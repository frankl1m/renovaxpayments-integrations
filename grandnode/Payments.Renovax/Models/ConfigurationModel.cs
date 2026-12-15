using System.ComponentModel.DataAnnotations;
using Grand.Infrastructure.ModelBinding;
using Grand.Infrastructure.Models;

namespace Payments.Renovax.Models;

public class ConfigurationModel : BaseModel
{
    [GrandResourceDisplayName("Plugins.Payments.Renovax.BearerToken")]
    [DataType(DataType.Password)]
    public string BearerToken { get; set; }

    [GrandResourceDisplayName("Plugins.Payments.Renovax.WebhookSecret")]
    [DataType(DataType.Password)]
    public string WebhookSecret { get; set; }

    [GrandResourceDisplayName("Plugins.Payments.Renovax.InvoiceMinutes")]
    [Range(1, 1440)]
    public int InvoiceMinutes { get; set; }

    [GrandResourceDisplayName("Plugins.Payments.Renovax.ApiBaseUrl")]
    [Required, Url]
    public string ApiBaseUrl { get; set; }

    [GrandResourceDisplayName("Plugins.Payments.Renovax.DisplayOrder")]
    public int DisplayOrder { get; set; }
}
