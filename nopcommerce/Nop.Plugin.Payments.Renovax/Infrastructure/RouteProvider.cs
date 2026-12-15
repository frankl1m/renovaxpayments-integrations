using Microsoft.AspNetCore.Builder;
using Microsoft.AspNetCore.Routing;
using Nop.Web.Framework.Mvc.Routing;

namespace Nop.Plugin.Payments.Renovax.Infrastructure;

public class RouteProvider : IRouteProvider
{
    public const string WEBHOOK_PATH = "Plugins/Renovax/Webhook";

    public void RegisterRoutes(IEndpointRouteBuilder endpointRouteBuilder)
    {
        endpointRouteBuilder.MapControllerRoute("Plugin.Payments.Renovax.Webhook", WEBHOOK_PATH,
            new { controller = "RenovaxWebhook", action = "Index" });
    }

    public int Priority => 0;
}
