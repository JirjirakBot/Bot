<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Provisioning\TenantProvisioner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Finish connecting a tenant's bot when Telegram stopped answering half-way through.
 *
 * A token change stores the new token and then asks Telegram to point the bot at this server. On
 * one occasion Telegram answered the first question and not the second: the shop was left holding a
 * new token with no webhook, and stayed dark after Telegram came back, until somebody ran
 * `bot:set-webhook` by hand at midnight. This is that somebody: it tries again every five minutes
 * for an hour and stops the moment the webhook is set.
 */
class ArmTenantBotJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** An hour of five-minute steps. */
    public int $tries = 12;

    public int $timeout = 120;

    public const RETRY_SECONDS = 300;

    /**
     * @param  string  $tokenFingerprint  the token this was queued for, hashed — never the token
     */
    public function __construct(public int $tenantId, public string $tokenFingerprint)
    {
        $this->onQueue('default');
    }

    public static function fingerprint(string $token): string
    {
        return hash('sha256', trim($token));
    }

    public function handle(TenantProvisioner $provisioner): void
    {
        $tenant = Tenant::find($this->tenantId);
        // Gone, taken dark on purpose, or on a different token by now: this try is nobody's any more.
        if (! $tenant || $tenant->status !== 'active' || self::fingerprint((string) $tenant->bot_token) !== $this->tokenFingerprint) {
            return;
        }

        $armed = $provisioner->armTenantBot($tenant);

        if ($armed['ok']) {
            Log::info('Bot webhook set after Telegram had stopped answering', ['tenant_id' => $tenant->id, 'attempt' => $this->attempts()]);

            return;
        }

        // Telegram is answering now, and the answer is no — a revoked token, a refused address.
        // Asking eleven more times changes nothing; a person has to.
        if (! $armed['unanswered']) {
            Log::warning('Bot webhook not set: Telegram answered and refused', ['tenant_id' => $tenant->id, 'error' => mb_substr((string) $armed['error'], 0, 200)]);

            return;
        }

        if ($this->attempts() < $this->tries) {
            $this->release(self::RETRY_SECONDS);

            return;
        }

        Log::warning('Bot webhook still not set after an hour of tries; run bot:set-webhook for this tenant', ['tenant_id' => $tenant->id]);
    }
}
