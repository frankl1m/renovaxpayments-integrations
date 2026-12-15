using Grand.Infrastructure.Endpoints;
using Microsoft.AspNetCore.Builder;
using Microsoft.AspNetCore.Routing;

namespace Payments.Renovax;

public class EndpointProvider : IEndpointProvider
{
    public const string WebhookPath = "Plugins/Renovax/Webhook";

    public void RegisterEndpoint(IEndpointRouteBuilder endpointRouteBuilder)
    {
        endpointRouteBuilder.MapControllerRoute("Plugin.Payments.Renovax.Webhook", WebhookPath,
            new { controller = "RenovaxWebhook", action = "Index", area = "" });
    }

    public int Priority => 0;
}
