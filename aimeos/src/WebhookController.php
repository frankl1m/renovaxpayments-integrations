<?php

namespace Renovax\Aimeos;

use Aimeos\MShop;
use Illuminate\Http\Request;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Throwable;

/**
 * The "update" page of Aimeos answers 200 even if the order could not be saved, so a payment could be lost.
 * This one returns the status of the provider, and RENOVAX Payments sends the event again after a 503.
 */
class WebhookController
{
    public function __invoke(Request $request)
    {
        // Not verified yet: it only says which payment service, and so which secret, has to verify it.
        $metadata = (array) (json_decode($request->getContent(), true)['metadata'] ?? []);
        $site     = $metadata['aimeos_site'] ?? null;
        $service  = $metadata['aimeos_service'] ?? null;
        if (! is_string($site) || ! is_string($service)) {
            return response()->json(['result' => 'not_an_order_of_this_shop']);
        }

        try {
            $context = app('aimeos.context')->get(false);
            $context->setLocale(MShop::create($context, 'locale')->bootstrap($site, '', '', false, null, true));
            $context->setI18n(app('aimeos.i18n')->get(['en']));

            $manager  = MShop::create($context, 'service');
            $item     = $manager->find($service, [], null, 'payment');
            $provider = $manager->getProvider($item, 'payment');
            $response = $provider->updatePush(
                new ServerRequest('POST', $request->fullUrl(), ['X-Renovax-Signature' => (string) $request->header('X-Renovax-Signature')], $request->getContent()),
                new Response()
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json(['result' => 'temporary_error'], 503); // it will be sent again
        }

        return response()->json(['result' => (string) $response->getBody()], $response->getStatusCode());
    }
}
