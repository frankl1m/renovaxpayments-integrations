-- disable renovax payment provider
UPDATE payment_provider
   SET renovax_bearer_token = NULL,
       renovax_webhook_secret = NULL;
