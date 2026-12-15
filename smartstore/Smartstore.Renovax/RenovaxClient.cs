// RENOVAX Payments API client.
// The same file ships with nopCommerce, Smartstore and GrandNode: edit the one in nopcommerce/ and copy it
// over the others (dotnet run --project nopcommerce/tests checks that they match).
#nullable disable
using System;
using System.Collections.Generic;
using System.Globalization;
using System.Linq;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Net.Mail;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.RegularExpressions;
using System.Threading.Tasks;

namespace Renovax.Payments;

public class RenovaxException : Exception
{
    public RenovaxException(string message) : base(message)
    {
    }
}

public class RenovaxClient
{
    public const string DefaultApiBase = "https://payments.renovax.net";

    private readonly HttpClient _http;
    private readonly string _apiBase;
    private readonly string _token;
    private readonly string _userAgent;

    public RenovaxClient(HttpClient http, string apiBase, string token, string userAgent)
    {
        _http = http;
        _apiBase = string.IsNullOrWhiteSpace(apiBase) ? DefaultApiBase : apiBase.Trim().TrimEnd('/');
        _token = token?.Trim() ?? "";
        _userAgent = userAgent;
    }

    /// <summary>
    /// Invoice the customer can pay now. The payload needs amount, currency and client_remote_id.
    /// The API always answers with the first invoice of a client_remote_id, even if it expired or has
    /// another amount, so a new id is derived from it: a double click still gets a single new invoice.
    /// </summary>
    public async Task<JsonObject> PayableInvoiceAsync(JsonObject payload)
    {
        var baseId = Text(payload, "client_remote_id");
        for (var attempt = 0; attempt < 40; attempt++)
        {
            var invoice = await RequestAsync("/api/v1/merchant/invoices", payload);
            if (Text(invoice, "id") == "" || Text(invoice, "pay_url") == "")
                throw new RenovaxException("RENOVAX Payments returned an incomplete response.");
            if (IsReusable(invoice, payload))
                return invoice;

            // Starting again each day keeps the search short for an invoice that stays unpaid for months.
            payload["client_remote_id"] = baseId + "-" + DateTime.UtcNow.ToString("yyyyMMdd", CultureInfo.InvariantCulture)
                + (attempt == 0 ? "" : "-" + Hex(SHA256.HashData(Encoding.UTF8.GetBytes(Text(invoice, "id") + "|" + Text(payload, "amount"))))[..16]);
        }

        throw new RenovaxException("Too many expired invoices for " + baseId);
    }

    public static bool IsReusable(JsonObject invoice, JsonObject payload)
    {
        var same = Math.Abs(Number(invoice, "amount") - Number(payload, "amount")) < 0.005m
            && SameCurrency(Text(invoice, "currency"), Text(payload, "currency"));
        switch (Text(invoice, "status"))
        {
            case "pending":
                return same && (Text(invoice, "expires_at") == ""
                    || DateTimeOffset.Parse(Text(invoice, "expires_at"), CultureInfo.InvariantCulture) > DateTimeOffset.UtcNow);
            case "confirmed":
                return same; // already paid: its page says so, and a second charge is avoided
            case "partially_paid" or "authorized" or "under_review" or "receipt_review" or "held":
                return true;
            default:
                return false;
        }
    }

    /// <summary>The amount is in the currency that was received, which may not be the order currency; null refunds everything.</summary>
    public async Task RefundAsync(string invoiceId, decimal? amount = null)
    {
        var body = new JsonObject();
        if (amount != null)
            body["amount"] = Money(amount.Value);
        var result = await RequestAsync("/api/v1/merchant/invoices/" + Uri.EscapeDataString(invoiceId) + "/refund", body);
        if (Text(result, "status") != "success")
            throw new RenovaxException("RENOVAX Payments refund failed: " + (Text(result, "message") is { Length: > 0 } message ? message : "unknown error"));
    }

    /// <returns>The event, or null if the signature is not valid.</returns>
    public static JsonObject VerifyWebhook(byte[] rawBody, string signatureHeader, string secret)
    {
        secret = secret?.Trim() ?? "";
        var provided = signatureHeader?.Trim() ?? "";
        if (provided.StartsWith("sha256=", StringComparison.Ordinal))
            provided = provided[7..];
        var expected = Hex(HMACSHA256.HashData(Encoding.UTF8.GetBytes(secret), rawBody));
        if (secret == "" || !CryptographicOperations.FixedTimeEquals(Encoding.UTF8.GetBytes(expected), Encoding.UTF8.GetBytes(provided)))
            return null;

        return Parse(rawBody);
    }

    /// <summary>Whether a verified event says the invoice was paid in full.</summary>
    public static bool IsPaid(JsonObject e)
        => Text(e, "event_type") is "invoice.paid" or "invoice.overpaid"
            && Text(e, "status") == "confirmed"
            && Text(e, "invoice_id") != "";

    /// <summary>Whether the paid invoice covers the amount: the order may have changed after the invoice was created.</summary>
    public static bool Covers(JsonObject e, decimal amount, string currency)
        => SameCurrency(Text(e, "invoice_currency"), currency) && Number(e, "invoice_amount") > amount - 0.005m;

    public static bool SameCurrency(string a, string b)
        => !string.IsNullOrEmpty(a) && string.Equals(a, b, StringComparison.OrdinalIgnoreCase);

    /// <summary>What the customer sent, for order notes: "10.00 USDT", or its value in the invoice currency if known.</summary>
    public static string Received(JsonObject e)
        => Text(e, "amount_received_fiat") is { Length: > 0 } fiat
            ? fiat + " " + Text(e, "invoice_currency")
            : (Text(e, "amount_received") is { Length: > 0 } amount ? amount : "?") + " " + Text(e, "currency");

    /// <summary>
    /// Adds the buyer data to the payload, limited to what the API accepts: a value it rejects would block the payment.
    /// Addresses use the API keys. An incomplete address is dropped, keeping name and phone.
    /// </summary>
    public static void AddBuyer(JsonObject payload, string email, Dictionary<string, string> billing, Dictionary<string, string> shipping = null)
    {
        foreach (var (type, address) in new[] { ("billing", billing), ("shipping", shipping) })
        {
            if (address == null)
                continue;

            var clean = new JsonObject();
            foreach (var (key, max) in Limits)
            {
                var value = Cut(address.GetValueOrDefault(key), max);
                if (key == "country")
                    value = Regex.IsMatch(address.GetValueOrDefault(key)?.Trim() ?? "", @"^[A-Za-z]{2}\z") ? value.ToUpperInvariant() : "";
                if (value != "")
                    clean[key] = value;
            }
            if (!new[] { "address_line1", "city", "postal_code", "country" }.All(clean.ContainsKey))
            {
                foreach (var key in Limits.Keys.Where(key => key is not ("first_name" or "last_name" or "phone")))
                    clean.Remove(key);
            }
            if (clean.Count > 0)
                payload[type] = clean;
        }

        var buyer = payload["billing"] as JsonObject;
        var name = (Text(buyer, "first_name") + " " + Text(buyer, "last_name")).Trim();
        if (name != "")
            payload["customer_name"] = Cut(name, 150);
        email = email?.Trim() ?? "";
        if (MailAddress.TryCreate(email, out var parsed) && parsed.Address == email && parsed.Host.Contains('.') && email.All(c => c < 128))
            payload["customer_email"] = email;
    }

    /// <summary>The invariant culture matters: a Spanish or German shop would send "10,00".</summary>
    public static string Money(decimal amount) => amount.ToString("0.00", CultureInfo.InvariantCulture);

    /// <summary>A value of a JSON object as text: the API sends some numbers as strings. Missing or null gives "".</summary>
    public static string Text(JsonObject json, string key)
        => json?[key] is JsonValue value ? value.ToString() : "";

    public static decimal Number(JsonObject json, string key)
        => decimal.TryParse(Text(json, key), NumberStyles.Float, CultureInfo.InvariantCulture, out var number) ? number : 0;

    private static readonly Dictionary<string, int> Limits = new()
    {
        ["first_name"] = 80, ["last_name"] = 80, ["phone"] = 30, ["address_line1"] = 200, ["address_line2"] = 200,
        ["city"] = 100, ["state"] = 100, ["postal_code"] = 20, ["country"] = 2,
    };

    private static string Cut(string value, int max)
        => string.Concat((value ?? "").ReplaceLineEndings(" ").Trim().EnumerateRunes().Take(max));

    private static string Hex(byte[] bytes) => Convert.ToHexString(bytes).ToLowerInvariant();

    private static JsonObject Parse(byte[] json)
    {
        try
        {
            return JsonNode.Parse(json) as JsonObject;
        }
        catch (JsonException)
        {
            return null;
        }
    }

    private async Task<JsonObject> RequestAsync(string path, JsonObject body)
    {
        if (_token == "")
            throw new RenovaxException("RENOVAX Payments: the Bearer Token is not configured.");

        using var request = new HttpRequestMessage(HttpMethod.Post, _apiBase + path);
        request.Content = new StringContent(body.ToJsonString(), Encoding.UTF8, "application/json");
        request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", _token);
        request.Headers.Accept.ParseAdd("application/json");
        request.Headers.UserAgent.ParseAdd(_userAgent);

        int code;
        JsonObject data;
        try
        {
            using var timeout = new System.Threading.CancellationTokenSource(TimeSpan.FromSeconds(20));
            using var response = await _http.SendAsync(request, timeout.Token);
            code = (int)response.StatusCode;
            data = Parse(await response.Content.ReadAsByteArrayAsync(timeout.Token));
        }
        catch (Exception exception) when (exception is HttpRequestException or OperationCanceledException)
        {
            throw new RenovaxException("RENOVAX Payments could not be reached: " + exception.Message);
        }
        if (code is < 200 or >= 300 || data == null)
        {
            var message = Text(data, "message") is { Length: > 0 } text ? text : Text(data, "error");
            throw new RenovaxException($"RENOVAX Payments error (HTTP {code})" + (message == "" ? "" : ": " + message));
        }

        return data;
    }
}
