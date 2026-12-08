<?php

namespace App\Jobs;

use App\Models\Reseller;
use App\Support\OutboundUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Delivers one event to a reseller's own endpoint, signed.
 *
 * Provisioning is asynchronous, so a reseller's storefront gets a 202 from POST /services and no
 * config. Without this they would have to poll — and poll every order, indefinitely, because a
 * panel that is slow or down makes "how long until it appears" unanswerable. The webhook is what
 * turns the API from something you can script into something you can build a shop on.
 *
 * ── Signing ──────────────────────────────────────────────────────────────────────────────────
 *
 * The body is HMAC-SHA256'd with the reseller's `webhook_secret` and sent as `X-Signature`, with the
 * timestamp signed alongside it (`t.body`) and repeated in `X-Timestamp`. Signing the timestamp too
 * is what makes the signature replayable-once rather than forever: a receiver that rejects an old
 * `X-Timestamp` cannot have that check bypassed, because changing the value invalidates the MAC.
 *
 * A reseller with no secret set gets no webhooks at all rather than unsigned ones. An unsigned POST
 * that says "this service is now paid for" is a forgery anybody can write.
 */
class ResellerWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Retried, with a backoff, because the receiver is somebody else's website — a deploy, a
     * restart or a five-minute outage must not lose the one notification that tells them a paid
     * service is ready.
     */
    public int $tries = 5;

    public array $backoff = [10, 60, 300, 900];

    public function __construct(
        public int $resellerId,
        public string $event,
        public array $payload,
    ) {
        $this->onQueue('bulk');
    }

    public function handle(): void
    {
        $reseller = Reseller::find($this->resellerId);
        $url = (string) ($reseller->webhook_url ?? '');
        $secret = (string) ($reseller->webhook_secret ?? '');

        // Nothing configured, no secret to sign with, or the reseller has since been switched off:
        // drop it silently rather than retrying five times against a dead configuration.
        if (! $reseller || ! $reseller->api_enabled || $url === '' || $secret === '' || ! str_starts_with($url, 'http')) {
            return;
        }
        // The address a RESELLER typed, posted to from inside our network. Checked again at send time
        // (resolved, every address public — OutboundUrl), because a name that was public when it was
        // saved can point at 127.0.0.1 or the metadata service tomorrow. Refused quietly: retrying a
        // forbidden destination five times is not going to make it allowed.
        if (OutboundUrl::normalise($url)[1] !== null) {
            return;
        }

        $timestamp = (string) now()->getTimestamp();
        $body = json_encode([
            'event' => $this->event,
            'sent_at' => now()->toIso8601String(),
            'data' => $this->payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'X-Signature' => $signature,
                'X-Timestamp' => $timestamp,
                'X-Event' => $this->event,
            ])
                // Short: this is an outbound call to an unknown host inside a queue worker, and a
                // receiver that hangs must not hold a worker slot for a minute.
                ->timeout(10)
                ->connectTimeout(5)
                // No redirects: a public receiver answering 302 → http://10.0.0.5/ would walk the POST
                // straight past the check above.
                ->withOptions(['allow_redirects' => false])
                ->withBody($body, 'application/json')
                ->post($url);

            // A 4xx is the receiver saying "don't send this again" — retrying is pointless and
            // hammers somebody else's server. Only 5xx and transport failures are worth another go.
            if ($response->serverError()) {
                $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
            }
        } catch (Throwable $e) {
            report($e);
            throw $e; // let the queue apply the backoff
        }
    }
}
