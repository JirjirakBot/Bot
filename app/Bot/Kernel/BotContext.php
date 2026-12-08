<?php

namespace App\Bot\Kernel;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\BroadcastReach;
use App\Support\OfferCode;
use SergiX44\Nutgram\Nutgram;

/**
 * Who is asking, and on whose shop — resolved once per update.
 *
 * Stage 2 of the handler refactor starts here, because `($bot, $tenant)` threaded through 574 static
 * methods is what forced everything else to be static too. A screen that receives a context instead
 * can be an ordinary object with constructor dependencies, which is the whole point.
 *
 * ── Why the memo stopped being static ───────────────────────────────────────────────────────
 *
 * `BotHandlers::user()` cached the resolved BotUser in two static properties and invalidated them by
 * comparing update ids — a hand-rolled request scope, needed only because a static method has no
 * other place to put per-update state. Under Octane those statics outlive the request, so the
 * correctness of every `user()` call rested on that id comparison being right.
 *
 * A context is created per update and discarded with it, so the same cache is just a private field.
 * Nothing to invalidate, nothing to leak between tenants, and the Octane hazard disappears rather
 * than being managed.
 */
final class BotContext
{
    private ?BotUser $user = null;

    public function __construct(
        public readonly Nutgram $bot,
        public readonly Tenant $tenant,
    ) {}

    public function telegramId(): int
    {
        return (int) $this->bot->userId();
    }

    /**
     * The customer or admin behind this update, created on first sight.
     *
     * Kept here rather than in a repository because the first-sight path has two side effects that
     * belong to «a person arrived»: joining the tenant's default group, and telling the admins. A
     * caller that wanted the row without those would be asking a different question.
     */
    public function user(): BotUser
    {
        if ($this->user !== null) {
            return $this->user;
        }

        $from = $this->bot->user();

        $fresh = ['username' => $from?->username, 'first_name' => $from?->first_name];

        // `bot_users.language` has existed since the table did and nothing ever wrote it, so every
        // row said «fa» whoever the customer was — a column that answers a question by lying. The
        // one place the answer arrives is `from.language_code` on the update, and it is worth having:
        // support needs to know before the conversation starts that this customer does not read
        // Persian. Written only when Telegram actually sends one, because the column is NOT NULL with
        // a default and blanking it would replace a known answer with a guess. Clamped to the
        // column's 8 characters («zh-hans» is the longest tag in practice).
        //
        // Nothing localises on it today, which is what makes populating it safe rather than a
        // silent UI switch for existing customers.
        if (($lang = trim((string) ($from?->language_code ?? ''))) !== '') {
            $fresh['language'] = mb_substr($lang, 0, 8);
        }

        $user = BotUser::updateOrCreate(
            ['tenant_id' => $this->tenant->id, 'telegram_id' => $this->telegramId()],
            $fresh,
        );

        if ($user->wasRecentlyCreated) {
            $defaultGroup = UserGroup::where('tenant_id', $this->tenant->id)
                ->where('is_default', true)
                ->value('id');

            if ($defaultGroup && ! $user->group_id) {
                $user->forceFill(['group_id' => $defaultGroup])->save();
            }
        }

        // Proof that we may write to this person: a 403 on a broadcast marks somebody unreachable,
        // and an update FROM them is the only evidence that ever arrives to say otherwise. Cheap — a
        // no-op unless the mark is actually there.
        BroadcastReach::reachable($user);

        return $this->user = $user;
    }

    /**
     * True exactly once, for the update on which this person was first seen.
     *
     * «Exactly once» is the requirement, not a nicety. `wasRecentlyCreated` stays true for the
     * model's whole lifetime, so a caller that announced on it would fire again on every later
     * `user()` call in the same update — and user() is called several times in most handlers. The
     * old static memo got this right by accident, because its early return skipped the announcement
     * block; here it is explicit.
     */
    public function claimNewMemberAnnouncement(): bool
    {
        if ($this->announcedNewMember || ! $this->user()->wasRecentlyCreated) {
            return false;
        }

        return $this->announcedNewMember = true;
    }

    private bool $announcedNewMember = false;

    /**
     * The tenant whose catalog, prices and policies apply — the parent seller for a reseller sub-bot.
     *
     * Delegates to OfferCode::source() so there is exactly one definition of «source tenant» in the
     * codebase; grace and emergency configs resolve policy through it.
     */
    public function source(): Tenant
    {
        return OfferCode::source($this->tenant);
    }

    public function isReseller(): bool
    {
        return $this->tenant->type === 'reseller';
    }

    public function isAdmin(): bool
    {
        return in_array(
            $this->telegramId(),
            array_map('intval', $this->tenant->branding['admin_ids'] ?? []),
            true,
        );
    }

    /** Forget the cached user — for a handler that has just changed the row underneath it. */
    public function forgetUser(): void
    {
        $this->user = null;
    }
}
