// Run: dotnet run --project nopcommerce/tests  (checks the shared C# client and that every copy of it is the same)
using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Http;
using System.Runtime.CompilerServices;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json.Nodes;
using System.Threading;
using System.Threading.Tasks;
using Renovax.Payments;

static void Check(bool ok, string what)
{
    if (!ok)
    {
        Console.Error.WriteLine("FAIL: " + what);
        Environment.Exit(1);
    }
}
static string Here([CallerFilePath] string path = "") => Path.GetDirectoryName(path);
static JsonObject Json(string json) => (JsonObject)JsonNode.Parse(json.Replace('\'', '"'));

CultureInfo.CurrentCulture = new CultureInfo("es-ES"); // decimal comma

var root = Path.GetFullPath(Path.Combine(Here(), "../.."));
var copies = new[] { "nopcommerce", "smartstore", "grandnode" }.Select(folder => Path.Combine(root, folder))
    .Where(Directory.Exists).SelectMany(folder => Directory.GetFiles(folder, "RenovaxClient.cs", SearchOption.AllDirectories)).ToList();
Check(copies.Select(File.ReadAllText).Select(text => text.Replace("\r", "")).Distinct().Count() == 1, "the copies of RenovaxClient.cs differ");

Check(RenovaxClient.Money(1234.5m) == "1234.50", "Money with a decimal comma culture");
Check(RenovaxClient.Number(Json("{'a':'10.50000000','b':10.5}"), "a") == 10.5m, "Number from a string");
Check(RenovaxClient.Number(Json("{'b':10.5}"), "b") == 10.5m, "Number from a number");

var order = Json("{'amount':'10.00','currency':'USD'}");
var soon = DateTime.UtcNow.AddMinutes(10).ToString("o");
foreach (var (expected, invoice) in new[]
{
    (true, "{'status':'pending','amount':'10.00000000','currency':'USD','expires_at':'" + soon + "'}"),
    (false, "{'status':'pending','amount':'10','currency':'USD','expires_at':'2020-01-01T00:00:00+00:00'}"),
    (false, "{'status':'pending','amount':'12','currency':'USD','expires_at':'" + soon + "'}"),
    (false, "{'status':'pending','amount':'10','currency':'EUR','expires_at':'" + soon + "'}"),
    (false, "{'status':'expired','amount':'10','currency':'USD'}"),
    (true, "{'status':'confirmed','amount':10,'currency':'USD'}"),
    (false, "{'status':'confirmed','amount':'4','currency':'USD'}"),
    (true, "{'status':'under_review','amount':'4','currency':'USD'}"),
})
    Check(RenovaxClient.IsReusable(Json(invoice), order) == expected, "IsReusable " + invoice);

var paid = Json("{'event_type':'invoice.paid','status':'confirmed','invoice_id':'x','invoice_amount':'10.00000000','invoice_currency':'USD'}");
Check(RenovaxClient.IsPaid(paid), "IsPaid");
Check(!RenovaxClient.IsPaid(Json("{'event_type':'invoice.paid','status':'under_review','invoice_id':'x'}")), "IsPaid needs confirmed");
Check(RenovaxClient.Covers(paid, 10m, "usd") && !RenovaxClient.Covers(paid, 10.01m, "USD") && !RenovaxClient.Covers(paid, 10m, "EUR"), "Covers");
Check(!RenovaxClient.Covers(new JsonObject(), 0m, ""), "Covers without currency");

var raw = Encoding.UTF8.GetBytes("{\"a\":\"ñ\"}");
var signature = "sha256=" + Convert.ToHexString(HMACSHA256.HashData(Encoding.UTF8.GetBytes("s"), raw)).ToLowerInvariant();
Check(RenovaxClient.VerifyWebhook(raw, signature, " s ") != null, "valid signature");
Check(RenovaxClient.VerifyWebhook(raw, signature, "other") == null && RenovaxClient.VerifyWebhook(raw, null, "s") == null, "invalid signature");
Check(RenovaxClient.VerifyWebhook(raw, "sha256=" + Convert.ToHexString(HMACSHA256.HashData(Array.Empty<byte>(), raw)).ToLowerInvariant(), "") == null, "empty secret");

var payload = new JsonObject();
RenovaxClient.AddBuyer(payload, " a@example.com ",
    new() { ["first_name"] = new string('ñ', 90), ["last_name"] = "B", ["address_line1"] = "Street 1", ["city"] = "Madrid", ["postal_code"] = "28001", ["country"] = "es" },
    new() { ["first_name"] = "C", ["address_line1"] = "Street 2", ["country"] = "Spain" });
Check(RenovaxClient.Text(payload, "customer_email") == "a@example.com", "email");
Check(((string)payload["billing"]["first_name"]).Length == 80 && (string)payload["billing"]["country"] == "ES", "billing limits");
Check(payload["shipping"].AsObject().Count == 1, "incomplete address keeps only the name");
payload = new JsonObject();
RenovaxClient.AddBuyer(payload, "not-an-email", new());
Check(payload.Count == 0, "no buyer data");

// Fake API: idempotent by client_remote_id, like the real one.
var invoices = new Dictionary<string, JsonObject>();
var api = new FakeApi(request =>
{
    if (request.url.EndsWith("/refund"))
        return request.body.ContainsKey("amount") ? "{\"status\":\"failed\",\"message\":\"no\"}" : "{\"status\":\"success\"}";
    var key = (string)request.body["client_remote_id"];
    if (!invoices.TryGetValue(key, out var invoice))
        invoices[key] = invoice = new JsonObject { ["id"] = "i" + invoices.Count, ["status"] = "pending", ["amount"] = (string)request.body["amount"],
            ["currency"] = "USD", ["expires_at"] = soon, ["pay_url"] = "https://payments.example/" };
    return invoice.ToJsonString();
});
var client = new RenovaxClient(new HttpClient(api), "https://api.example/", "token", "Test/1.0");
async Task<string> Pay(string amount)
    => RenovaxClient.Text(await client.PayableInvoiceAsync(new JsonObject { ["amount"] = amount, ["currency"] = "USD", ["client_remote_id"] = "o1" }), "id");
Check(await Pay("10.00") == "i0" && await Pay("10.00") == "i0", "same invoice on a double click");
invoices["o1"]["status"] = "expired";
Check(await Pay("10.00") == "i1" && await Pay("10.00") == "i1", "a single new invoice after it expires");
Check(await Pay("12.00") == "i2" && await Pay("12.00") == "i2", "a new invoice for another amount");
await client.RefundAsync("i0");
var failed = false;
try { await client.RefundAsync("i0", 1.5m); } catch (RenovaxException) { failed = true; }
Check(failed, "a refund without success throws");

Console.WriteLine("ok client, " + copies.Count + " copies");

class FakeApi(Func<(string url, JsonObject body), string> answer) : HttpMessageHandler
{
    protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken token)
        => new(HttpStatusCode.OK) { Content = new StringContent(answer((request.RequestUri.ToString(), (JsonObject)JsonNode.Parse(await request.Content.ReadAsStringAsync(token))))) };
}
