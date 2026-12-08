<?php

namespace App\Support;

use App\Models\BotUser;
use App\Models\Tenant;

/**
 * «📜 قوانین» — the terms a customer accepts before using the shop.
 *
 * Stored on `branding['rules']` as `{enabled, text, version, reaccept}`. The VERSION is the whole
 * mechanism: a customer is pending while the version they accepted (`bot_users.rules_accepted_version`)
 * is older than the shop's. Editing the text bumps it only when the shop asked for that
 * («پذیرش مجدد پس از ویرایش») — fixing a typo should not stop every customer at the door, but
 * changing the refund clause should.
 *
 * ── Whose rules ─────────────────────────────────────────────────────────────────────────────
 *
 * The shop's own, when it has written any. A reseller's bot that has not falls back to the seller
 * above it, the way its help content does (OfferCode::source): it sells that seller's services, so
 * that seller's terms are the ones that apply. Acceptance is stored on the customer row, which is
 * per bot, so the fallback needs no second column.
 */
final class ShopRules
{
    public const KEY = 'rules';

    /** Whose rules the customer's accepted version belongs to — see acceptedVersion(). */
    public const HOLDER_META = 'rules_holder';

    /** Leaves room under Telegram's 4096 for the title and the join lines the gate adds. */
    public const MAX_LENGTH = 3500;

    /**
     * The tenant whose rules apply here.
     */
    public static function holder(Tenant $tenant): Tenant
    {
        if (trim((string) (($tenant->branding ?? [])[self::KEY]['text'] ?? '')) !== '') {
            return $tenant;
        }

        $source = OfferCode::source($tenant);

        return $source->id === $tenant->id ? $tenant : $source;
    }

    /** @return array{enabled: bool, text: string, version: int, reaccept: bool} */
    public static function config(Tenant $tenant): array
    {
        return self::shape((array) ((self::holder($tenant)->branding ?? [])[self::KEY] ?? []));
    }

    /** This shop's OWN settings, never the inherited ones — what its admin screen edits. */
    public static function own(Tenant $tenant): array
    {
        return self::shape((array) (($tenant->branding ?? [])[self::KEY] ?? []));
    }

    /** Is the gate up: switched on, with something to accept? */
    public static function active(Tenant $tenant): bool
    {
        $config = self::config($tenant);

        return $config['enabled'] && $config['text'] !== '';
    }

    public static function version(Tenant $tenant): int
    {
        return self::config($tenant)['version'];
    }

    /** Has this customer still to accept the rules now in force? Admins are the caller's question. */
    public static function pending(Tenant $tenant, BotUser $user): bool
    {
        return self::active($tenant) && self::acceptedVersion($tenant, $user) < self::version($tenant);
    }

    /**
     * The version of THESE rules this customer accepted — 0 when what they accepted was another shop's.
     *
     * A version number means something only beside the shop that wrote it. On a reseller's bot the
     * rules in force switch between the seller's and the reseller's own the moment the reseller writes
     * (or deletes) a text, and the two count from 1 independently: a customer who accepted the seller's
     * v3 would otherwise be taken to have accepted the reseller's brand-new v1 as well, and never be
     * shown it. So the acceptance remembers whose rules it was (meta.rules_holder). A row accepted
     * before that was recorded is read as the current holder's, which is what it was until now.
     */
    public static function acceptedVersion(Tenant $tenant, BotUser $user): int
    {
        $holder = ($user->meta ?? [])[self::HOLDER_META] ?? null;
        if ($holder !== null && (int) $holder !== (int) self::holder($tenant)->id) {
            return 0;
        }

        return (int) ($user->rules_accepted_version ?? 0);
    }

    /**
     * Record acceptance of `$version` of the rules now in force at `$tenant`. Never moves backwards: a
     * stale button from an older screen must not un-accept a newer version the customer agreed to.
     */
    public static function accept(BotUser $user, int $version, ?Tenant $tenant = null): void
    {
        $current = $tenant !== null ? self::acceptedVersion($tenant, $user) : (int) ($user->rules_accepted_version ?? 0);
        if ($version <= $current) {
            return;
        }

        $fill = ['rules_accepted_version' => $version, 'rules_accepted_at' => now()];
        if ($tenant !== null) {
            $fill['meta'] = array_merge($user->meta ?? [], [self::HOLDER_META => (int) self::holder($tenant)->id]);
        }
        $user->forceFill($fill)->save();
    }

    /**
     * Write the text. The first text is version 1; an edit is a new version only if the shop asked
     * for re-acceptance on edits.
     */
    public static function saveText(Tenant $tenant, string $text): array
    {
        $config = self::own($tenant);
        // Text where there was none — the first ever, one written after «🗑 حذف», or a reseller's own
        // over the seller's it had been inheriting — is ALWAYS a version nobody has accepted: above
        // this shop's last one and above the inherited one its customers may have agreed to. Else an
        // acceptance of the deleted (or the parent's) wording would count for this one.
        $fresh = $config['text'] === '';
        $inherited = $fresh ? self::config($tenant)['version'] : 0;
        $config['text'] = mb_substr(trim($text), 0, self::MAX_LENGTH);
        if ($fresh) {
            $config['version'] = max($config['version'], $inherited) + 1;
        } elseif ($config['reaccept']) {
            $config['version']++;
        }

        return self::put($tenant, $config);
    }

    /** «🔁 همه دوباره بپذیرند» — a new version without an edit. */
    public static function bump(Tenant $tenant): array
    {
        $config = self::own($tenant);
        $config['version'] = max(1, $config['version'] + 1);

        return self::put($tenant, $config);
    }

    /** Why the gate cannot be switched on yet, or null. Asked by every screen that flips it. */
    public static function cannotEnable(Tenant $tenant): ?string
    {
        return self::own($tenant)['text'] === '' ? 'ابتدا متن قوانین را بنویسید.' : null;
    }

    public static function setEnabled(Tenant $tenant, bool $on): array
    {
        return self::put($tenant, array_merge(self::own($tenant), ['enabled' => $on]));
    }

    public static function setReaccept(Tenant $tenant, bool $on): array
    {
        return self::put($tenant, array_merge(self::own($tenant), ['reaccept' => $on]));
    }

    /**
     * Remove the text and take the gate down. The version is KEPT, so rules written later are a new
     * version and nobody's acceptance of the deleted text counts for them.
     */
    public static function clear(Tenant $tenant): array
    {
        return self::put($tenant, array_merge(self::own($tenant), ['text' => '', 'enabled' => false]));
    }

    /** How many of this bot's customers have accepted the version now in force. */
    public static function acceptedCount(Tenant $tenant): int
    {
        $version = self::version($tenant);

        return $version < 1 ? 0 : BotUser::where('tenant_id', $tenant->id)->where('rules_accepted_version', '>=', $version)->count();
    }

    /** @return array{enabled: bool, text: string, version: int, reaccept: bool} */
    private static function shape(array $raw): array
    {
        return [
            'enabled' => (bool) ($raw['enabled'] ?? false),
            'text' => trim((string) ($raw['text'] ?? '')),
            'version' => max(0, (int) ($raw['version'] ?? 0)),
            'reaccept' => (bool) ($raw['reaccept'] ?? true),
        ];
    }

    private static function put(Tenant $tenant, array $config): array
    {
        $config = self::shape($config);
        $branding = $tenant->branding ?? [];
        $branding[self::KEY] = $config;
        $tenant->update(['branding' => $branding]);

        return $config;
    }
}
