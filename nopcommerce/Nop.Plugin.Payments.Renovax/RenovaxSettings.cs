using Nop.Core.Configuration;
using Renovax.Payments;

namespace Nop.Plugin.Payments.Renovax;

public class RenovaxSettings : ISettings
{
    public string ApiBaseUrl { get; set; } = RenovaxClient.DefaultApiBase;

    public string BearerToken { get; set; }

    public string WebhookSecret { get; set; }

    public int InvoiceMinutes { get; set; } = 15;
}
