<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Services\Provisioning\ProvisioningService;
use App\Support\BotText;
use App\Support\CodeGuesses;
use App\Support\OfferCode;
use App\Support\Ui;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Adopting a service the customer already had, bought somewhere else.
 *
 * A shop switching to this bot has customers holding configs it never issued. Without this they stay
 * invisible — no expiry warning, no usage, no renewal — and the shop keeps two systems until the last
 * of them lapses.
 *
 * The customer pastes their config; the bot pulls the identifier out of it, finds the account on one
 * of the shop's own panels, and claims it for them. Only accounts on THIS shop's panels can be
 * adopted, which is the whole security boundary: without it, a pasted config would be a way to claim
 * a stranger's service by knowing its uuid.
 */
class ImportServiceScreen extends BotScreen
{
    /** Prompt the customer to paste a config/subscription they already own (not bought here). */
    public function askConfig(BotContext $context): void
    {
        if (! $context->tenant->switch('import_config', true)) {
            $context->bot->answerCallbackQuery(text: 'این قابلیت غیرفعال است.', show_alert: true);

            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'importcfg'])]);
        $importText = BotText::get($context->tenant, 'import_prompt');
        $context->bot->editMessageText(text: $importText, reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public const BAD_INPUT = '❌ لینک معتبر نیست. لینک کامل کانفیگ (vless / vmess / trojan / ss) را از داخل برنامهٔ خود کپی کنید و دوباره بفرستید. فقط نام کاربری کافی نیست:';

    public const MISMATCH = '❌ این لینک با سرویس پیدا‌شده مطابقت ندارد. لینک کانفیگ کامل و جدید را از برنامهٔ خودتان کپی کنید و دوباره بفرستید:';

    public const NO_PROOF = '❌ این سرور امکان تأیید مالکیت سرویس را ندارد. لطفاً از «🆘 پشتیبانی» بخواهید سرویس را به حساب شما اضافه کنند.';

    public const NOT_FOUND = '❌ سرویسی با این مشخصات روی سرورهای ما پیدا نشد. مشخصات را بررسی و دوباره ارسال کنید:';

    public const ALREADY_YOURS = 'این سرویس از قبل در حساب شما ثبت شده است.';

    public const NOT_ADDABLE = '❌ این سرویس قابل افزودن نیست.';

    public const ADDED = '✅ سرویس شما پیدا و به حسابتان افزوده شد. اکنون می‌توانید آن را تمدید و مدیریت کنید.';

    /** Adopt a config that lives on one of the tenant's own panels into the buyer's account. */
    public function save(BotContext $context, BotUser $user, string $input): void
    {
        if (! $context->tenant->switch('import_config', true)) {
            return;
        }

        $result = $this->adopt($context->tenant, $user, $input);

        match ($result['code']) {
            'invalid' => $this->retry($context, $user, self::BAD_INPUT),
            'notfound' => $this->retry($context, $user, self::NOT_FOUND),
            'mismatch' => $this->retry($context, $user, self::MISMATCH),
            'yours', 'taken', 'blocked', 'noproof' => $context->bot->sendMessage(text: $result['message'], reply_markup: $this->backTo('menu:services')),
            default => $context->bot->sendMessage(
                text: $result['message'],
                reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('📦 مشاهده سرویس', callback_data: "svc:{$result['account']->id}")),
            ),
        };
    }

    private function retry(BotContext $context, BotUser $user, string $text): void
    {
        $this->wizard->arm($user, 'importcfg');
        $context->bot->sendMessage(text: $text, reply_markup: $this->stepKeyboard($user));
    }

    /**
     * Find the pasted service on the shop's own panels and attach it to this customer — the whole
     * rule, without Telegram, so the bot and the mini app cannot disagree about who may take what.
     *
     * The switch is the caller's to check (the bot answers silently, the app with a 403). The
     * security boundary is here: only a service on THIS shop's panels, for this buyer's audience,
     * that nothing in the bot already tracks. A pasted config is no secret — it is forwarded, posted
     * and screenshotted — so without that last check knowing somebody's config string would be
     * enough to take their service.
     *
     * The tracked-service lookup runs across tenants: a reseller's sub-bot searches its PARENT's
     * panels, where the parent's own customers' services live under the parent's tenant id, and a
     * lookup scoped to the sub-bot would find none of them and hand a stranger's service over.
     *
     * @return array{code: 'invalid'|'blocked'|'notfound'|'mismatch'|'noproof'|'yours'|'taken'|'added', message: string, account: ?Account}
     */
    public function adopt(Tenant $tenant, BotUser $user, string $input): array
    {
        $identifier = $this->identifierIn($input);
        if ($identifier === null || $this->secretsIn($input) === []) {
            return ['code' => 'invalid', 'message' => self::BAD_INPUT, 'account' => null];
        }

        // Every «not found» / «not yours» is a free probe of which usernames exist on the shop's
        // panels; see CodeGuesses.
        $source = OfferCode::source($tenant);
        if (CodeGuesses::blocked('import', $source, $user)) {
            return ['code' => 'blocked', 'message' => CodeGuesses::BLOCKED_TEXT, 'account' => null];
        }

        // Only search panels this buyer is allowed to be on.
        $isReseller = $user->activeReseller() !== null;
        $allowed = $isReseller ? ['all', 'reseller'] : ['all', 'customer'];
        $panels = OfferCode::source($tenant)->panels()
            ->where('status', 'active')
            ->get()
            ->filter(fn ($p) => in_array($p->audience ?? 'all', $allowed, true));

        foreach ($panels as $panel) {
            try {
                $result = app(PanelAdapterFactory::class)->make($panel)->getAccount($identifier);
            } catch (Throwable) {
                continue; // not on this panel
            }

            // A name proves nothing: it is guessable, and a pasted config is forwarded and screenshotted
            // too — but only the holder has the secret INSIDE it (client UUID / password). The secret in
            // what was pasted must be one the panel itself reports for this account. Checked before
            // anything else about the account is said, so a stranger learns nothing from the answer.
            $proof = $this->proves($input, $result);
            if ($proof === null) {
                return ['code' => 'noproof', 'message' => self::NO_PROOF, 'account' => null];
            }
            if ($proof === false) {
                CodeGuesses::miss('import', $source, $user);

                return ['code' => 'mismatch', 'message' => self::MISMATCH, 'account' => null];
            }

            // Never let someone hijack a config already tracked by the bot (e.g. a real purchase).
            $owned = Account::acrossTenants()->where('panel_id', $panel->id)
                ->where('external_id', $result->externalId)->first();
            if ($owned) {
                if ($owned->bot_user_id === $user->id) {
                    return ['code' => 'yours', 'message' => self::ALREADY_YOURS, 'account' => $owned];
                }
                CodeGuesses::miss('import', $source, $user);

                return ['code' => 'taken', 'message' => self::NOT_ADDABLE, 'account' => null];
            }

            $subToken = Str::random(32);
            $subBase = rtrim((string) config('services.telegram.webhook_base_url'), '/');
            $botSub = $subBase ? "{$subBase}/sub/{$subToken}" : null;
            $subUrl = ($result->subscriptionUrl && str_starts_with($result->subscriptionUrl, 'http')) ? $result->subscriptionUrl : $botSub;

            // Every account in the bot belongs to an order — `accounts.order_id` is NOT NULL, because
            // an order is what renew, top-up and the stats read to know what an account IS. An
            // adopted config was never bought here, so it gets the shape the other system-minted
            // fulfilments use: zero-amount, already active, no plan behind it (and therefore not a
            // sale, so it stays out of revenue).
            //
            // Without one the INSERT failed outright — «Field 'order_id' doesn't have a default
            // value» — so «افزودن سرویس قبلی» threw on the last line of a successful panel probe and
            // the customer was told nothing at all. It had never worked.
            $order = Order::create([
                'tenant_id' => $tenant->id,
                'bot_user_id' => $user->id,
                'plan_id' => null,
                'reseller_id' => $user->activeReseller()?->id,
                'type' => 'new',
                'status' => 'active',
                'amount' => 0,
                'currency' => $tenant->currency ?? 'IRT',
                'meta' => ['imported' => true, 'panel_id' => $panel->id],
            ]);

            $account = Account::create([
                'order_id' => $order->id,
                'tenant_id' => $tenant->id,
                'bot_user_id' => $user->id,
                'panel_id' => $panel->id,
                // An adopted config was created outside the bot: we found the panel it lives on by
                // probing, but which node/inbound it belongs to is not something the panel tells
                // us, so it stays unattributed rather than guessing.
                'location_id' => null,
                'external_id' => $result->externalId,
                'sub_token' => $subToken,
                'subscription_url' => $subUrl,
                'configs' => $result->configs,
                'data_limit_gb' => $result->dataLimitGb,
                'used_traffic_bytes' => $result->usedTrafficBytes,
                'expires_at' => $result->expiresAt,
                'status' => $this->normalizeStatus($result->status),
                'last_sync_at' => now(),
                'meta' => ['imported' => true],
            ]);
            AuditLog::record($tenant->id, 'account.imported', (int) $user->telegram_id, $account, ['external_id' => $result->externalId]);

            return ['code' => 'added', 'message' => self::ADDED, 'account' => $account];
        }

        CodeGuesses::miss('import', $source, $user);

        return ['code' => 'notfound', 'message' => self::NOT_FOUND, 'account' => null];
    }

    private function normalizeStatus(?string $status): string
    {
        return ProvisioningService::normalizeStatus($status);
    }

    /** The secrets a pasted config link carries: client UUID / password. Empty when it carries none. */
    private function secretsIn(string $input): array
    {
        $input = trim($input);
        $out = [];
        if (str_starts_with($input, 'vmess://')) {
            $json = json_decode((string) base64_decode(substr($input, 8), true), true);
            if (is_array($json) && is_string($json['id'] ?? null)) {
                $out[] = $json['id'];
            }
        } elseif (preg_match('#^(?:vless|trojan|ss)://([^@/?\#]+)@#', $input, $m) === 1) {
            $user = rawurldecode($m[1]);
            $out[] = $user;
            $decoded = base64_decode($user, true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                $out[] = substr($decoded, strpos($decoded, ':') + 1);   // ss: method:password
            }
        }

        // Too short to be a secret (a guessable id) proves nothing.
        return array_values(array_filter($out, fn ($v) => is_string($v) && strlen($v) >= 8));
    }

    /**
     * Does the pasted link hold a secret the panel reports for this account?
     *
     * @return bool|null true = matches; false = does not; null = the panel's links carry no secret to compare
     */
    private function proves(string $input, \App\Panels\Data\AccountResult $account): ?bool
    {
        $hay = [(string) $account->subscriptionUrl];
        foreach ($account->configs as $c) {
            $c = (string) $c;
            $hay[] = $c;
            if (str_starts_with($c, 'vmess://')) {
                $hay[] = (string) base64_decode(substr($c, 8), true);
            }
        }
        $hay = trim(implode("\n", $hay));
        if ($hay === '') {
            return null;
        }

        foreach ($this->secretsIn($input) as $secret) {
            if (str_contains($hay, $secret)) {
                return true;
            }
        }

        return false;
    }

    /** Pull the panel-side identity (3x-ui email / PasarGuard username) out of a pasted config. */
    private function identifierIn(string $input): ?string
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }

        // vmess:// is base64-encoded JSON; the remark is `ps`.
        if (str_starts_with($input, 'vmess://')) {
            $decoded = json_decode((string) base64_decode(substr($input, 8), true), true);
            $id = is_array($decoded) ? ($decoded['ps'] ?? $decoded['email'] ?? null) : null;

            return is_string($id) && $id !== '' ? mb_substr($id, 0, 64) : null;
        }

        // vless/trojan/ss carry the identity in the #fragment (the 3x-ui client email).
        if (preg_match('#^(vless|trojan|ss)://#', $input) && str_contains($input, '#')) {
            $frag = rawurldecode(substr(strrchr($input, '#'), 1));

            return $frag !== '' ? mb_substr($frag, 0, 64) : null;
        }

        // A bare username is no longer accepted: it proves nothing (see proves()).

        return null;
    }
}
