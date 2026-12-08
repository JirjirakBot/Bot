<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * How much of a web request's time an outbound call may still spend.
 *
 * A web request here is killed at PHP's `max_execution_time` — thirty seconds — and the Telegram
 * client's own timeout was the same thirty. So on the evening Telegram answered «Bad Gateway» for
 * nine minutes , a webhook whose reply hung did not end in an exception the
 * controller could catch and answer 200 to: it ended in «Maximum execution time of 30 seconds
 * exceeded», a dead worker, and Telegram delivering the same update again into the same wall —
 * seven times, thirty seconds apart.
 *
 * The limit is on the REQUEST, not on one call, so the answer is a budget rather than a shorter
 * timeout: each call may take what is left of the request, less a reserve for the code that still
 * has to run after it. A handler that makes three calls into a hanging Telegram spends the budget
 * on the first and is refused the other two, instead of each of them waiting its own thirty.
 *
 * Only where a request was stamped (StartRequestBudget). A queue worker and a console command have
 * no such limit — their PHP runs with `max_execution_time = 0` — and get null: nothing to bound.
 */
final class RequestBudget
{
    public const ATTRIBUTE = 'request_budget_started_at';

    /** Seconds kept back for the handler's own work after its last outbound call. */
    public const RESERVE = 5.0;

    /** With less than this left, a call is not started at all. */
    public const MIN_CALL = 1.0;

    /** Set by cap(): the moment after which this request makes no further outbound call. */
    public const DEADLINE = 'request_budget_deadline';

    public static function start(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, microtime(true));
    }

    /** Seconds this kind of request may run for: the configured figure, else PHP's own limit. */
    public static function limit(): float
    {
        return (float) (config('services.telegram.request_limit') ?? ini_get('max_execution_time'));
    }

    /**
     * Hold everything this request still asks of Telegram to `$seconds` from now.
     *
     * For an endpoint whose CALLER gives up sooner than PHP would: an API caller waits ten
     * seconds for a token change, so a Telegram that takes twenty-five to fail is a caller that has
     * already left with the wrong answer. Only ever tightens — the request's own limit still holds.
     */
    public static function cap(Request $request, float $seconds): void
    {
        $deadline = microtime(true) + max(0.0, $seconds);
        $existing = $request->attributes->get(self::DEADLINE);

        $request->attributes->set(self::DEADLINE, is_float($existing) ? min($existing, $deadline) : $deadline);
    }

    /** Seconds a call started now may take, or null where nothing bounds it. */
    public static function remaining(): ?float
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');
        $now = microtime(true);
        $left = [];

        $startedAt = $request->attributes->get(self::ATTRIBUTE);
        $limit = self::limit();
        if (is_float($startedAt) && $limit > 0) {
            $left[] = $limit - self::RESERVE - ($now - $startedAt);
        }
        $deadline = $request->attributes->get(self::DEADLINE);
        if (is_float($deadline)) {
            $left[] = $deadline - $now;
        }

        return $left === [] ? null : max(0.0, min($left));
    }
}
