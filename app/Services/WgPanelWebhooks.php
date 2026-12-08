<?php

namespace App\Services;

use App\Models\Panel;
use App\Panels\PanelAdapterFactory;
use App\Panels\WgPanel\WgPanelAdapter;
use App\Panels\WgPanel\WgPanelRequestFailed;
use App\Support\PublicUrl;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The bot's webhook on a shop's WGPanel: registered with the panel's own API, verified when it calls.
 *
 * What the panel promises (and this relies on): a key receives events only for the accounts it created,
 * each delivery is signed `X-Jirjirak-Signature: t=…,v1=hex(HMAC(secret, t.body))`, non-2xx is retried
 * after 1m, 5m, 30m, 2h and 6h, and a target on a private address is refused — so the URL given to the
 * panel is the bot's PUBLIC one (TELEGRAM_WEBHOOK_BASE_URL, as every other callback in the app).
 *
 * The id and the secret live on the panel row: `meta.wg_webhook` holds `id`, `url`, `secret` (encrypted
 * with the app key — the panel shows it once, at creation) and `at`; `meta.wg_webhook_status` is the last
 * registration outcome, which the panel screen shows. It is additive: a panel with no webhook (an older
 * panel, a key without the permission) keeps being polled exactly as before.
 */
final class WgPanelWebhooks
{
    public const OK = 'ok';

    /** The key lacks the `webhooks` permission (HTTP 403). */
    public const FORBIDDEN = 'forbidden';

    /** The panel has no webhook routes (an older version: 404/405). */
    public const UNSUPPORTED = 'unsupported';

    /** The bot has no public https address to give the panel. */
    public const NO_URL = 'no_url';

    public const FAILED = 'failed';

    /** What the customer is told about. Created/deleted are the bot's own doing; reseller.* are not about a customer. */
    public const EVENTS = [
        'account.quota_80', 'account.quota_exhausted', 'account.expiring_soon', 'account.expired',
        'account.suspended', 'account.enabled',
    ];

    public function __construct(private PanelAdapterFactory $factory) {}

    /** The address the panel posts to, or null while the bot has no public https base. */
    public static function url(Panel $panel): ?string
    {
        $base = PublicUrl::base();

        return str_starts_with($base, 'https://') ? "{$base}/webhooks/wgpanel/{$panel->id}" : null;
    }

    public static function status(Panel $panel): ?string
    {
        $status = $panel->meta['wg_webhook_status'] ?? null;

        return is_string($status) ? $status : null;
    }

    public static function webhookId(Panel $panel): ?string
    {
        $id = $panel->meta['wg_webhook']['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** The signing secret, or null when none is stored (or the app key it was stored under is gone). */
    public static function secret(Panel $panel): ?string
    {
        $stored = $panel->meta['wg_webhook']['secret'] ?? null;
        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    public static function active(Panel $panel): bool
    {
        return self::status($panel) === self::OK && self::webhookId($panel) !== null && self::secret($panel) !== null;
    }

    /**
     * Register (or repair) the webhook and store what the panel answered. Safe to repeat — a retry after a
     * lost answer finds the endpoint by its address and rotates its secret instead of adding a second.
     *
     * @return self::OK|self::FORBIDDEN|self::UNSUPPORTED|self::NO_URL|self::FAILED
     */
    public function register(Panel $panel): string
    {
        $url = self::url($panel);
        if ($url === null) {
            return $this->record($panel, self::NO_URL);
        }

        $adapter = $this->adapter($panel);

        try {
            $mine = null;
            foreach ($adapter->listWebhooks() as $hook) {
                if ($hook['id'] === self::webhookId($panel) || ($hook['url'] ?? null) === $url) {
                    $mine = $hook;
                    break;
                }
            }

            if ($mine !== null) {
                $hasSecret = self::secret($panel) !== null && $mine['id'] === self::webhookId($panel);
                $secret = $hasSecret ? null : (string) ($adapter->rotateWebhookSecret($mine['id'])['secret'] ?? '');
                if (! $hasSecret && $secret === '') {
                    return $this->record($panel, self::FAILED);
                }
                if (($mine['url'] ?? null) !== $url || ! ($mine['enabled'] ?? true) || ! self::sameEvents($mine['events'] ?? [])) {
                    $adapter->updateWebhook($mine['id'], ['url' => $url, 'events' => self::EVENTS, 'enabled' => true]);
                }

                return $this->record($panel, self::OK, $mine['id'], $secret, $url);
            }

            $created = $adapter->createWebhook($url, self::EVENTS, 'Jirjirak bot #'.$panel->id);
            $id = (string) ($created['id'] ?? '');
            $secret = (string) ($created['secret'] ?? '');
            if ($id === '' || $secret === '') {
                return $this->record($panel, self::FAILED);
            }

            return $this->record($panel, self::OK, $id, $secret, $url);
        } catch (WgPanelRequestFailed $e) {
            return $this->record($panel, self::classify($e), error: $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->record($panel, self::FAILED, error: $e->getMessage());
        }
    }

    /** Take the webhook off the panel and forget it here. Best-effort: a panel that cannot be reached keeps it. */
    public function unregister(Panel $panel): bool
    {
        $id = self::webhookId($panel);
        if ($id === null) {
            return true;
        }

        if (! $this->deleteOnly($panel)) {
            return false;
        }

        $panel->stampMeta(['wg_webhook' => null, 'wg_webhook_status' => null, 'wg_webhook_error' => null]);

        return true;
    }

    /** Only the remote delete, for a panel row that no longer exists to be saved. */
    public function deleteOnly(Panel $panel): bool
    {
        $id = self::webhookId($panel);
        if ($id === null) {
            return true;
        }

        try {
            $this->adapter($panel)->deleteWebhook($id);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    /** 403 → the key lacks the permission; a route the panel does not have → an older panel. */
    public static function classify(WgPanelRequestFailed $e): string
    {
        return match (true) {
            $e->status === 403 => self::FORBIDDEN,
            WgPanelAdapter::lacksRoute($e) => self::UNSUPPORTED,
            default => self::FAILED,
        };
    }

    /** The seller-facing sentence for an outcome — what to do, in Persian. */
    public static function hint(?string $status): ?string
    {
        return match ($status) {
            self::OK => '✅ اعلان لحظهٔ پنل فعال است؛ هشدار حجم و انقضا همان لحظه برای مشتری ارسال می‌شود. بررسی دوره‌ای هم به‌عنوان پشتیبان کار می‌کند.',
            self::FORBIDDEN => "برای فعال‌شدن اعلان لحظه‌ای، در پنل وایرگارد به صفحهٔ «کلیدهای API» بروید، دسترسی «webhooks» را به همین کلید اضافه کنید، بعد «🔄 تلاش مجدد» را بزنید.\n\nتا آن موقع هشدارها مثل قبل با بررسی دوره‌ای ارسال می‌شوند.",
            self::UNSUPPORTED => "نسخهٔ این پنل وایرگارد هنوز اعلان لحظه‌ای (وب‌هوک) ندارد. بعد از به‌روزرسانی پنل، «🔄 تلاش مجدد» را بزنید.\n\nتا آن موقع هشدارها مثل قبل با بررسی دوره‌ای ارسال می‌شوند.",
            self::NO_URL => 'آدرس عمومی ربات (https) تنظیم نشده، پس پنل جایی برای ارسال اعلان ندارد. TELEGRAM_WEBHOOK_BASE_URL را روی آدرس https عمومی ربات بگذارید، بعد «🔄 تلاش مجدد» را بزنید.',
            self::FAILED => 'ثبت اعلان لحظه‌ای روی پنل انجام نشد؛ چند دقیقه بعد «🔄 تلاش مجدد» را بزنید. تا آن موقع هشدارها با بررسی دوره‌ای ارسال می‌شوند.',
            default => null,
        };
    }

    private function adapter(Panel $panel): WgPanelAdapter
    {
        $adapter = $this->factory->make($panel);
        if (! $adapter instanceof WgPanelAdapter) {
            throw new \InvalidArgumentException("Panel #{$panel->id} is not a WGPanel.");
        }

        return $adapter;
    }

    private static function sameEvents(mixed $events): bool
    {
        $have = is_array($events) ? array_values($events) : [];
        sort($have);
        $want = self::EVENTS;
        sort($want);

        return $have === $want;
    }

    /**
     * Only these keys are written: the row in hand was read before the panel calls, and a sync may have
     * stamped the same column since (`wg_v3`, which the subscription page depends on).
     *
     * @return string the status, for the caller to return
     */
    private function record(Panel $panel, string $status, ?string $id = null, ?string $secret = null, ?string $url = null, ?string $error = null): string
    {
        $keys = ['wg_webhook_status' => $status, 'wg_webhook_error' => $error !== null ? mb_substr($error, 0, 300) : null];

        if ($status === self::OK && $id !== null) {
            $keys['wg_webhook'] = [
                'id' => $id,
                // A secret that was not just handed over (an existing registration kept as it is) stays.
                'secret' => $secret !== null && $secret !== '' ? Crypt::encryptString($secret) : ($panel->meta['wg_webhook']['secret'] ?? null),
                'url' => $url,
                'at' => now()->toIso8601String(),
            ];
        }
        $panel->stampMeta($keys);

        if ($status !== self::OK && ! in_array($status, [self::FORBIDDEN, self::UNSUPPORTED, self::NO_URL], true)) {
            Log::warning('WGPanel webhook registration failed', ['panel' => $panel->id, 'status' => $status, 'error' => $error]);
        }

        return $status;
    }
}
