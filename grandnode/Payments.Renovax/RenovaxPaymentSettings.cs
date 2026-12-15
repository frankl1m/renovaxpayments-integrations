using Grand.Domain.Configuration;
using Renovax.Payments;

namespace Payments.Renovax;

public class RenovaxPaymentSettings : ISettings
{
    public string ApiBaseUrl { get; set; } = RenovaxClient.DefaultApiBase;

    public string BearerToken { get; set; }

    public string WebhookSecret { get; set; }

    /// <summary>How long an invoice can be paid, from 1 to 1440 minutes.</summary>
    public int InvoiceMinutes { get; set; } = 15;

    public int DisplayOrder { get; set; }
}
