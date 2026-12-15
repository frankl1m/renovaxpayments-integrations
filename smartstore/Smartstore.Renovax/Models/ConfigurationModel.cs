using System.ComponentModel.DataAnnotations;
using Smartstore.Web.Modelling;

namespace Smartstore.Renovax.Models;

[LocalizedDisplay("Plugins.Smartstore.Renovax.")]
public class ConfigurationModel : ModelBase
{
    [LocalizedDisplay("*WebhookUrl")]
    public string WebhookUrl { get; set; }

    [LocalizedDisplay("*BearerToken")]
    [DataType(DataType.Password)]
    public string BearerToken { get; set; }

    [LocalizedDisplay("*WebhookSecret")]
    [DataType(DataType.Password)]
    public string WebhookSecret { get; set; }

    [LocalizedDisplay("*InvoiceMinutes")]
    [Range(1, 1440)]
    public int InvoiceMinutes { get; set; }

    [LocalizedDisplay("*ApiBaseUrl")]
    [Required, Url]
    public string ApiBaseUrl { get; set; }
}
