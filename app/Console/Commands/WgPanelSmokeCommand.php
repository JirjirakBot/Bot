<?php

namespace App\Console\Commands;

use App\Models\Panel;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\WgPanel\WgPanelAdapter;
use App\Support\QrService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * End-to-end check of a shop's «WGPanel جیرجیرک», with the key that shop gave its bot: create a
 * throwaway account, fetch its .conf, render the QR, renew, suspend, delete — and always delete it
 * again if a step in between fails. It only ever touches the account it created (a key cannot see
 * accounts it did not make).
 *
 *   php artisan wgpanel:smoke <panel id>
 *
 * It also REPORTS (never fails on) which newer panel features the panel has: rate-limit headers, cursor
 * paging, the subscription page, «on hold» (proven with one real held account), `reset_strategy`, and
 * webhooks — yes, 403 (the key lacks the `webhooks` permission) or 404 (an older panel).
 */
class WgPanelSmokeCommand extends Command
{
    protected $signature = 'wgpanel:smoke
        {panel : Id of the wgpanel panel a shop added in its bot}
        {--qr= : Also save the rendered QR PNG to this path}';

    protected $description = 'Create, configure, renew, suspend and delete a throwaway account on a shop\'s WGPanel';

    public function handle(): int
    {
        $panel = Panel::query()->where('type', 'wgpanel')->find((int) $this->argument('panel'));
        if (! $panel) {
            $this->error('Panel '.$this->argument('panel').' is not a wgpanel panel.');

            return self::FAILURE;
        }
        $adapter = new WgPanelAdapter($panel);
        $tag = 'jj-smoke-'.Str::lower(Str::random(6));
        $id = null;

        try {
            $this->step('health', fn () => $adapter->health()->reachable ?: throw new RuntimeException((string) $adapter->health()->error));

            $spec = new AccountSpec(label: $tag, protocols: ['wireguard'], dataLimitGb: 1.0, expiresAt: now()->addDay(),
                locationRef: WgPanelAdapter::DEFAULT_LOCATION, ipLimit: 1, reference: "smoke:{$tag}");
            $made = $adapter->createAccount($spec);
            $id = $made->externalId;
            $this->line("✔ create         {$id}, {$made->dataLimitGb} GB until {$made->expiresAt?->toDateTimeString()}, sub ".($made->subscriptionUrl ? 'yes' : 'no'));

            $again = $adapter->createAccount($spec);
            $this->step('idempotent', fn () => $again->externalId === $id ?: throw new RuntimeException("a retried create made {$again->externalId}"));

            $this->features($adapter, $id);

            $files = $adapter->configFiles($id);
            $conf = $files[0]->contents ?? '';
            $this->step('config', fn () => str_contains($conf, '[Interface]') && str_contains($conf, '[Peer]') ?: throw new RuntimeException('no wg-quick config'));
            preg_match('/^\s*Endpoint\s*=\s*(\S+)/mi', $conf, $ep);
            $this->line('  file '.$files[0]->filename.', Endpoint '.($ep[1] ?? '?'));

            $png = QrService::png($conf);
            $this->step('qr', fn () => str_starts_with($png, "\x89PNG") ?: throw new RuntimeException('not a PNG'));
            if ($this->option('qr')) {
                file_put_contents((string) $this->option('qr'), $png);
            }

            $before = $adapter->getAccount($id);
            $renewed = $adapter->renew($id, 1, 2);
            $this->step('renew', fn () => abs(($renewed->dataLimitGb ?? 0) - 2.0) < 0.001
                && $renewed->expiresAt?->getTimestamp() - $before->expiresAt?->getTimestamp() === 2 * 86400
                ?: throw new RuntimeException("renew gave {$renewed->dataLimitGb} GB until {$renewed->expiresAt}"));

            // The bot's own renewal writes absolute values; these are what ProvisioningService calls.
            $until = now()->addDays(10)->startOfSecond();
            $extended = $adapter->extend($id, $until);
            $this->step('extend', fn () => $extended->expiresAt?->getTimestamp() === $until->getTimestamp() ?: throw new RuntimeException("expiry {$extended->expiresAt}"));

            $capped = $adapter->setDataLimit($id, 3.5);
            $this->step('set limit', fn () => abs(($capped->dataLimitGb ?? 0) - 3.5) < 0.001 ?: throw new RuntimeException("limit {$capped->dataLimitGb}"));

            $reset = $adapter->resetTraffic($id);
            $this->step('reset', fn () => $reset->usedTrafficBytes === 0 && abs(($reset->dataLimitGb ?? 0) - 3.5) < 0.001
                ?: throw new RuntimeException("used {$reset->usedTrafficBytes}, limit {$reset->dataLimitGb}"));

            // Does PATCH read `null` as «clear», the way the spec's nullable fields suggest?
            $unlimited = $adapter->setDataLimit($id, null);
            $this->step('unlimited', fn () => $unlimited->dataLimitGb === null ?: throw new RuntimeException("PATCH data_quota_gb=null left {$unlimited->dataLimitGb} GB"));

            $two = $adapter->setIpLimit($id, 2);
            $this->step('device limit', fn () => $two->ipLimit === 2 ?: throw new RuntimeException("device_limit {$two->ipLimit}"));
            $none = $adapter->setIpLimit($id, 0);
            $this->step('no dev limit', fn () => $none->ipLimit === 0 ?: throw new RuntimeException("PATCH device_limit=null left {$none->ipLimit}"));

            $rotated = $adapter->revokeSubscription($id);
            $this->step('rotate sub', fn () => $rotated->subscriptionUrl !== null && $rotated->subscriptionUrl !== $made->subscriptionUrl
                ?: throw new RuntimeException('the link did not change'));

            $this->step('devices', fn () => $adapter->getOnlineIpCount($id) !== null ?: throw new RuntimeException('no device count'));
            $this->step('bulk read', fn () => array_keys($adapter->getAccounts([$id])) === [$id] && $adapter->unreadable() === []
                ?: throw new RuntimeException('the list did not carry the account'));

            $off = $adapter->setEnabled($id, false);
            $this->step('suspend', fn () => $off->status === 'disabled' ?: throw new RuntimeException("status {$off->status}"));

            $on = $adapter->setEnabled($id, true);
            $this->step('enable', fn () => $on->status === 'active' ?: throw new RuntimeException("status {$on->status}"));

            $adapter->deleteAccount($id);
            $id = null;
            $this->step('delete', function () use ($adapter, $made) {
                try {
                    $adapter->getAccount($made->externalId);
                } catch (PanelRequestFailed $e) {
                    return $e->isNotFound() ?: throw $e;
                }
                throw new RuntimeException('still readable after delete');
            });
            $this->step('gone in bulk', fn () => $adapter->getAccounts([$made->externalId]) === [] && $adapter->unreadable() === []
                ?: throw new RuntimeException('a deleted account still reads as live'));
        } catch (Throwable $e) {
            $this->error('✘ '.$e->getMessage());

            return self::FAILURE;
        } finally {
            if ($id !== null) {
                try {
                    $adapter->deleteAccount($id);
                    $this->line("  cleaned up {$id}");
                } catch (Throwable $e) {
                    $this->error("  could not delete {$id}: ".$e->getMessage());
                }
            }
        }

        $this->info('WGPanel end-to-end check passed.');

        return self::SUCCESS;
    }

    /**
     * Which of the newer panel features this panel has — reported, never failed on: an older panel is a
     * supported panel, and each missing one is a documented fallback in the bot.
     */
    private function features(WgPanelAdapter $adapter, string $accountId): void
    {
        $f = $adapter->probeFeatures($accountId);
        $yes = fn (?bool $v, string $on, string $off = 'no — older panel, the bot falls back') => $v === null ? '? could not tell' : ($v ? "yes {$on}" : $off);

        $this->line('· features this panel reports');
        $this->line('  rate limit     '.$yes($f['rate_limit_headers'], $f['rate_limit'] !== null ? "(X-RateLimit-Limit {$f['rate_limit']})" : '', 'no headers — the bot still retries a 429'));
        $this->line('  cursor paging  '.$yes($f['cursor'], '(next_cursor)', 'no — the bot pages by offset'));
        $this->line('  sub page       '.$yes($f['subscription_path'], '(subscription_path'.($f['subscription_url'] ? ' + absolute subscription_url' : ', subscription_url null').')', 'no — no «📱 صفحه‌ی اشتراک» button'));
        $this->line('  on hold        '.$yes($f['on_hold'], '(start on first connection)', 'no — plans start counting at purchase'));
        $this->line('  reset strategy '.$yes($f['reset_strategy'], '(scheduled quota reset)', 'no — periodic plans are not offered'));
        $this->line('  webhooks       '.match ($f['webhooks']) {
            'ok' => 'yes — the key may register one',
            'forbidden' => 'no (403) — add the `webhooks` permission to the API key, then retry',
            'unsupported' => 'no (404) — older panel, the bot keeps polling',
            default => '? the panel answered with an error',
        });

        if ($f['on_hold'] === true) {
            $this->heldCheck($adapter);
        }
    }

    /** One real held account, to prove `on_hold` is honoured and not merely echoed. Always removed again. */
    private function heldCheck(WgPanelAdapter $adapter): void
    {
        $held = null;
        try {
            $r = $adapter->createAccount(new AccountSpec(label: 'jj-hold-'.Str::lower(Str::random(5)), protocols: ['wireguard'], dataLimitGb: 1.0, expiresAt: null,
                locationRef: WgPanelAdapter::DEFAULT_LOCATION, holdDays: 3, reference: 'smoke-hold:'.Str::lower(Str::random(8))));
            $held = $r->externalId;
            $this->step('on-hold create', fn () => $r->notStarted && $r->holdDays === 3 && $r->expiresAt === null
                ?: throw new RuntimeException('held account came back started: '.json_encode($r->raw)));
        } finally {
            if ($held !== null) {
                $adapter->deleteAccount($held);
            }
        }
    }

    private function step(string $name, callable $check): void
    {
        $check();
        $this->line('✔ '.str_pad($name, 14).' ok');
    }
}
