async function submitWixEvent(event) {
  const headers = { 'Content-Type': 'application/json', 'User-Agent': 'RenovaxPayments/1.0' };
  const auth = await fetch('https://www.wixapis.com/oauth/access', {
    method: 'POST', headers, signal: AbortSignal.timeout(4000),
    body: JSON.stringify({ grant_type: 'client_credentials', scope: 'CASHIER.GET_ACCESS',
      client_id: process.env.WIX_APP_ID, client_secret: process.env.WIX_APP_SECRET }),
  });
  if (!auth.ok) throw new Error('Wix authorization HTTP ' + auth.status);
  const { access_token } = await auth.json();
  if (!access_token) throw new Error('Missing Wix access token');
  const response = await fetch('https://www.wixapis.com/payments/v1/provider-platform-events', {
    method: 'POST', headers: { ...headers, Authorization: access_token },
    signal: AbortSignal.timeout(4000), body: JSON.stringify({ event }),
  });
  if (response.status !== 200) throw new Error('Wix Submit Event HTTP ' + response.status);
}
module.exports = { submitWixEvent };
