<?php

namespace App\Console\Commands;

use App\Support\PlatformHealth;
use Illuminate\Console\Command;

/**
 * The container health probe: exit 0 when this instance can actually serve a request.
 *
 * ── Why not curl the health endpoint ────────────────────────────────────────────────────────
 *
 * `/up` is the right check and the wrong transport. FrankenPHP redirects HTTP to HTTPS, and
 * nothing listens on 443 inside the container — TLS is terminated by the proxy in front of it — so
 * an in-container `curl http://127.0.0.1/up` gets a 308 pointing at a port that refuses
 * connections. Worse, `curl -f` treats a 3xx as SUCCESS: the probe passes on the redirect without
 * ever reaching the application, which is the same blindness as the `fsockopen` check it replaced.
 * A probe that cannot fail is not a probe.
 *
 * So the question is asked in-process instead, which is also how the horizon container has always
 * done it (`php artisan horizon:status`). No HTTP, no TLS, no proxy topology to be right about.
 *
 * ── What it asks ────────────────────────────────────────────────────────────────────────────
 *
 * Whether Redis accepts a WRITE. On this installation cache, session and queue all live there, so
 * a Redis that has lost its disk is an application that cannot take an order — and it answers PING
 * perfectly well while doing it, which is exactly how a full disk kept every container green
 * through a long outage. See PlatformHealth.
 */
class HealthCommand extends Command
{
    protected $signature = 'bot:health';

    protected $description = 'Exit non-zero when this instance cannot serve requests (container health probe)';

    public function handle(): int
    {
        if ($reason = PlatformHealth::redis()) {
            $this->error('unhealthy: redis is not writable: '.$reason);

            return self::FAILURE;
        }

        $this->info('ok');

        return self::SUCCESS;
    }
}
