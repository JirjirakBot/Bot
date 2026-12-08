<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Tenant;
use App\Payments\Providers\VarizaProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Variza's one-URL-per-seller webhook: `/webhooks/variza/{tenant}`.
 *
 * Variza posts every paid link to the single `callback_url` in the seller's profile, with the invoice's `slug`
 * only in the body. This finds the payment of THIS shop by that slug and hands the request, untouched, to the
 * ordinary payment callback (PaymentCallbackController), whose provider checks the signature, the invoice and
 * the amount. Nothing here believes the body: an unknown slug is answered 200 (a retry would only repeat it).
 */
class VarizaWebhookController
{
    public function __invoke(Request $request, int $tenant, PaymentCallbackController $callback)
    {
        // The body is anyone's: a non-string slug (an array, a number) is no slug, not a 500.
        $given = $request->json('slug');
        $slug = is_string($given) ? $given : '';
        $payment = $slug === '' ? null : Payment::query()->where('tenant_id', $tenant)->where('rail', 'variza')->where('external_ref', $slug)->first();

        if ($payment === null) {
            if ($slug !== '') {
                app(VarizaProvider::class)->noteUnknownInvoice(Tenant::query()->find($tenant), (string) $request->getContent(), (string) $request->header('X-Webhook-Signature'), $slug);
            }

            return new JsonResponse(['ok' => true]);
        }

        return $callback($request, 'variza', $payment);
    }
}
