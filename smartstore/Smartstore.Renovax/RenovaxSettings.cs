using Renovax.Payments;
using Smartstore.Core.Configuration;

namespace Smartstore.Renovax;

public class RenovaxSettings : ISettings
{
    public string ApiBaseUrl { get; set; } = RenovaxClient.DefaultApiBase;

    public string BearerToken { get; set; }

    public string WebhookSecret { get; set; }

    /// <summary>How long an invoice can be paid, from 1 to 1440 minutes.</summary>
    public int InvoiceMinutes { get; set; } = 15;
}
