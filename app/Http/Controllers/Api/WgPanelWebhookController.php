<?php

namespace App\Http\Controllers\Api;

use App\Jobs\HandleWgPanelEventJob;
use App\Models\Panel;
use App\Panels\WgPanel\WebhookSignature;
use App\Services\WgPanelWebhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * «Something happened to a customer's service» — pushed by the shop's own WGPanel.
 *
 * It answers FAST and does nothing else: the panel waits 10 seconds for a 2xx and retries anything else
 * after 1m, 5m, 30m, 2h and 6h, so the work (a Telegram message per event) goes to the queue.
 *
 *  1. Verified before anything is believed — the signature over the raw body under the secret stored on
 *     THAT panel's row, constant-time, timestamp within five minutes. An unknown panel, one with no secret
 *     and a bad signature all answer the same 401, so the route is no oracle for which panel ids exist.
 *  2. Deduplicated by event id. The panel delivers at-least-once; a retry of an event already queued is
 *     answered 2xx at once so it stops retrying, and queues nothing.
 *  3. Queued, with the id released again if queueing itself fails, so the panel's next retry can still land.
 *
 * Whether a customer is told is the job's decision (HandleWgPanelEventJob) — and it is the same
 * once-per-service-and-reminder record the scheduled jobs use, so a poll and a webhook never both send.
 */
class WgPanelWebhookController
{
    /** How long an event id is remembered: past the panel's last retry (6h after the first) with room to spare. */
    private const SEEN_DAYS = 2;

    public function __invoke(Request $request, string $panel): JsonResponse
    {
        $row = ctype_digit($panel) ? Panel::query()->where('type', 'wgpanel')->find((int) $panel) : null;
        $secret = $row ? WgPanelWebhooks::secret($row) : null;

        if ($row === null || $secret === null
            || ! WebhookSignature::valid($secret, $request->header('X-Jirjirak-Signature'), $request->getContent())) {
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        $event = json_decode($request->getContent(), true);
        $id = is_array($event) ? ($event['id'] ?? null) : null;
        $type = is_array($event) ? ($event['type'] ?? null) : null;
        if (! is_string($id) || $id === '' || ! is_string($type) || $type === '') {
            // Signed but not an event we understand: 2xx, or the panel keeps retrying it for hours.
            return response()->json(['ok' => true, 'ignored' => 'not_an_event']);
        }

        $seen = "wgpanel:event:{$row->id}:{$id}";
        if (! Cache::add($seen, true, now()->addDays(self::SEEN_DAYS))) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        try {
            HandleWgPanelEventJob::dispatch($row->id, $event);
        } catch (Throwable $e) {
            Cache::forget($seen);

            throw $e;
        }

        return response()->json(['ok' => true]);
    }
}
