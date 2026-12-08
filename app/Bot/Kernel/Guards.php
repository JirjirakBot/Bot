<?php

namespace App\Bot\Kernel;

use App\Models\Tenant;

/**
 * Who may open what — as a decision, separate from telling anyone about it.
 *
 * ── Why this had to split to move ───────────────────────────────────────────────────────────
 *
 * The guards on BotHandlers both decided AND rendered. `guardAdmin()` answered a rejected tap with
 * an alert; `guardOwner()` rejected a reseller by drawing the entire reseller admin menu. That is
 * workable inside one class and impossible across a boundary: a Guards service that rendered the
 * reseller menu would depend on a screen that depends on guards.
 *
 * So the decision lives here and returns a Verdict, and the caller renders the refusal. Which also
 * makes authority testable directly — «may this admin open the panels section» is now a question
 * with an answer, rather than something you infer from whether a fake bot received an alert.
 *
 * Scope semantics worth stating once, because two of them are load-bearing for existing tenants:
 *
 *  • A tenant with NO `admin_scopes` entry grants every scope. Every shop already in the database
 *    predates the feature, and their admins must keep exactly the access they had.
 *  • A scope of `null` means «any admin will do» — the caller is not asking about a section.
 */
final class Guards
{
    /** The sections an admin's access can be narrowed to. Keys are stored in branding. */
    public const SCOPES = [
        'tickets' => '🆘 پشتیبانی و تیکت‌ها',
        'catalog' => '📦 پلن‌ها و دسته‌ها',
        'panels' => '🖥 پنل‌ها و لوکیشن‌ها',
        'finance' => '💰 مالی و پرداخت‌ها',
        'marketing' => '📣 بازاریابی و تست رایگان',
        'users' => '👥 کاربران و نمایندگان',
        'stats' => '📈 آمار و گزارش‌ها',
        'settings' => '⚙️ تنظیمات ربات',
    ];

    public function isAdmin(Tenant $tenant, int $telegramId): bool
    {
        return in_array(
            $telegramId,
            array_map('intval', $tenant->branding['admin_ids'] ?? []),
            true,
        );
    }

    /**
     * Anyone this shop has ever recognised as staff — used ONLY to decide whether an update is
     * worth processing at all, never to grant a power.
     *
     * `admin_ids` and `admin_scopes` are two lists that describe the same people, and nothing in the
     * database keeps them agreeing. Anything that writes one and not the other — a hand-edited
     * branding blob, a restore from a backup taken mid-edit, a scope row that outlived its id —
     * leaves somebody who is an admin by one list and a stranger by the other.
     *
     * That disagreement is harmless everywhere except one place: the `bot` master switch. Every
     * other gate answers «no» and the person carries on as a customer, but the master switch answers
     * «no» to the whole bot — so an admin who has fallen out of `admin_ids` cannot reach the setting
     * that would let them back in, and the shop is dark with nobody able to turn the lights on. This
     * union is the escape hatch: broad enough that the state cannot lock its own owner out, and
     * powerless on its own, because every admin screen still asks isAdmin() for itself.
     */
    public function isStaff(Tenant $tenant, int $telegramId): bool
    {
        if ($this->isAdmin($tenant, $telegramId)) {
            return true;
        }

        $scoped = $tenant->branding['admin_scopes'] ?? [];

        return is_array($scoped) && isset($scoped[(string) $telegramId]);
    }

    /**
     * Does this admin hold at least ONE of these scopes?
     *
     * For the hubs, which gather several sections: a hub is worth showing if any of what is behind it
     * is reachable, and worth hiding entirely if none is. Hiding beats listing-and-refusing, because
     * a menu where half the buttons say no teaches an operator not to trust the other half.
     *
     * @param  list<string>  $scopes
     */
    public function hasAnyScope(Tenant $tenant, int $telegramId, array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if ($this->hasScope($tenant, $telegramId, $scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The scopes granted to one admin — all of them when nothing is recorded.
     *
     * @return list<string>
     */
    public function scopesFor(Tenant $tenant, int $telegramId): array
    {
        $stored = $tenant->branding['admin_scopes'][(string) $telegramId] ?? null;

        if (! is_array($stored)) {
            return array_keys(self::SCOPES);
        }

        // Intersected with the known scopes so a stale or hand-edited key cannot grant something
        // that no longer exists.
        return array_values(array_intersect(array_keys(self::SCOPES), $stored));
    }

    public function hasScope(Tenant $tenant, int $telegramId, ?string $scope): bool
    {
        if (! $this->isAdmin($tenant, $telegramId)) {
            return false;
        }

        return $scope === null || in_array($scope, $this->scopesFor($tenant, $telegramId), true);
    }

    /** An admin with every scope — the only one who may edit the other admins. */
    public function isFullAdmin(Tenant $tenant, int $telegramId): bool
    {
        return $this->isAdmin($tenant, $telegramId)
            && count($this->scopesFor($tenant, $telegramId)) === count(self::SCOPES);
    }

    /**
     * May this person open a section reserved for admins?
     *
     * Takes a tenant and an id rather than a BotContext on purpose. Those two values are all
     * authority depends on, and asking for less means Guards has no dependency on the bot layer at
     * all — it can be exercised, and reasoned about, without a Nutgram anywhere near it.
     */
    public function admin(Tenant $tenant, int $telegramId, ?string $scope = null): Verdict
    {
        if (! $this->isAdmin($tenant, $telegramId)) {
            return Verdict::deny(Verdict::NOT_ADMIN);
        }

        if (! $this->hasScope($tenant, $telegramId, $scope)) {
            return Verdict::deny(Verdict::OUT_OF_SCOPE, self::SCOPES[$scope] ?? '');
        }

        return Verdict::allow();
    }

    /**
     * May this person open a section that belongs to the SHOP OWNER only?
     *
     * A reseller running their own white-label bot is an admin of it, but the owner's catalog,
     * panels and retail pricing are not theirs to edit — they are shown their own reseller menu
     * instead, which is why the refusal carries its own reason rather than an alert.
     */
    public function owner(Tenant $tenant, int $telegramId, ?string $scope = null): Verdict
    {
        $verdict = $this->admin($tenant, $telegramId, $scope);

        if (! $verdict->allowed) {
            return $verdict;
        }

        return $tenant->type === 'reseller'
            ? Verdict::deny(Verdict::RESELLER_NOT_OWNER)
            : Verdict::allow();
    }

    /** The stricter admin check for managing other admins. */
    public function fullAdmin(Tenant $tenant, int $telegramId): Verdict
    {
        $verdict = $this->admin($tenant, $telegramId);

        if (! $verdict->allowed) {
            return $verdict;
        }

        return $this->isFullAdmin($tenant, $telegramId)
            ? Verdict::allow()
            : Verdict::deny(Verdict::NOT_FULL_ADMIN);
    }
}
