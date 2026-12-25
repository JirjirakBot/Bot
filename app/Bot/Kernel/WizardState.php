<?php

namespace App\Bot\Kernel;

use App\Models\BotUser;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Where a multi-step conversation has got to — the state, not the screens.
 *
 * Every wizard in the bot is driven by a few keys on `bot_users.meta`: `awaiting` names the step the
 * next message belongs to, `awaiting_at` stamps when it was armed, and `step_trail` records the
 * prompts already shown so «back» can replay one. handleFallback reads `awaiting` and dispatches on
 * the segment before the first colon.
 *
 * The same split as Guards applies, for the same reason. The wizard helpers on BotHandlers moved
 * state AND drew screens — askStep() arms a step and renders its prompt, wizardBack() pops the trail
 * and re-renders. Only the first half can leave the bot layer: rendering a prompt needs Nutgram, and
 * navigateAfterCancel() is a 105-arm match over every destination screen in the bot, which is
 * rendering by definition. So the state lives here, pure and testable, and the drawing stays there.
 *
 * Nothing here touches Nutgram. Given a BotUser you can arm a step, expire it, walk the trail and
 * work out where a cancel should land, with no bot and no update.
 */
final class WizardState
{
    /**
     * Keys that hold a conversation IN FLIGHT and must not outlive it.
     *
     * Cancelling, finishing or abandoning a wizard clears these. They are enumerated because their
     * names cannot be derived — unlike the `*_wizard` payloads, which are cleaned by convention in
     * withoutTransient().
     */
    public const TRANSIENT_KEYS = [
        'awaiting',
        'awaiting_at',
        'awaiting_payment',
        'channel_reply',
        'pending_broadcast',
        'pending_forward',
        'pending_post',
        'pending_transfer',
        'step_trail',
    ];

    /** How long an armed step stays live before it is treated as abandoned. */
    public const TTL_MINUTES = 30;

    /** The step the user's next message belongs to, or null when nothing is in flight. */
    public function awaiting(BotUser $user): ?string
    {
        $awaiting = $user->meta['awaiting'] ?? null;

        return is_string($awaiting) && $awaiting !== '' ? $awaiting : null;
    }

    /**
     * The router key for an armed step — the segment before the first colon.
     *
     * `giftrecip:42` dispatches on `giftrecip`, with `42` as its context. Splitting here rather than
     * at each call site is what lets a wizard carry an id without every arm having to parse one.
     */
    public function routeKey(BotUser $user): ?string
    {
        $awaiting = $this->awaiting($user);

        return $awaiting === null ? null : strtok($awaiting, ':');
    }

    /** The context after the first colon, when the step carries one. */
    public function routeContext(BotUser $user): ?string
    {
        $awaiting = $this->awaiting($user);

        if ($awaiting === null || ! str_contains($awaiting, ':')) {
            return null;
        }

        return substr($awaiting, strpos($awaiting, ':') + 1);
    }

    /**
     * Arm a step. The timestamp is deliberately NOT written here.
     *
     * BotUser's saving observer stamps `awaiting_at`, and only when `awaiting` actually CHANGES — so a
     * step that re-arms itself after rejecting input keeps its original stamp and cannot be held open
     * indefinitely by retrying a bad value. Setting the stamp here would refresh it on every retry and
     * quietly defeat the expiry.
     */
    public function arm(BotUser $user, string $state): void
    {
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => $state])]);
    }

    /**
     * Put the armed step down WITHOUT touching the answers behind it.
     *
     * `clear()` is the wrong tool for going back one step: it drops every `*_wizard` payload too, so
     * a customer stepping back from «تعداد دلخواه» to the preset buttons would lose the product and
     * the quantity they had already chosen. This unsets only what `arm()` set.
     *
     * Leaving the step armed is not an option either — a screen redrawn without disarming leaves a
     * question nobody can see still listening, and the next thing the customer types anywhere in the
     * bot is swallowed as its answer. That is the failure ServiceFormScreen's own cancel comment
     * describes as «a form that follows them around the shop».
     */
    public function disarm(BotUser $user): void
    {
        $meta = $user->meta ?? [];
        unset($meta['awaiting'], $meta['awaiting_at']);

        $user->update(['meta' => $meta]);
    }

    /**
     * Has the armed step been sitting long enough to count as abandoned?
     *
     * An unstamped step never expires: `awaiting_at` was added after the fact, so a conversation
     * armed by an older release has no timestamp, and treating that as expired would drop a live
     * wizard out from under whoever was mid-way through it.
     */
    public function hasExpired(BotUser $user): bool
    {
        $armedAt = $user->meta['awaiting_at'] ?? null;

        if (! is_string($armedAt) || $armedAt === '') {
            return false;
        }

        try {
            return Carbon::parse($armedAt)->addMinutes(self::TTL_MINUTES)->isPast();
        } catch (Throwable) {
            return false;
        }
    }

    /** Drop every in-flight key, leaving the durable ones (phone, notes, trial_used) alone. */
    public function withoutTransient(array $meta): array
    {
        foreach (self::TRANSIENT_KEYS as $key) {
            unset($meta[$key]);
        }

        // Every wizard payload, by convention rather than by roll-call — so a wizard added tomorrow
        // is cleaned up by a cancel written today. This list used to be enumerated by hand, and a
        // new wizard nobody remembered to add sat in meta forever and could misroute a later cancel.
        foreach (array_keys($meta) as $key) {
            if (is_string($key) && str_ends_with($key, '_wizard')) {
                unset($meta[$key]);
            }
        }

        return $meta;
    }

    /** Clear the conversation on a user outright. */
    public function clear(BotUser $user): void
    {
        $user->update(['meta' => $this->withoutTransient($user->meta ?? [])]);
    }

    /**
     * @return list<array{s:string,p:string,n:int,t:int,m?:string}>
     */
    public function trail(BotUser $user): array
    {
        $trail = $user->meta['step_trail'] ?? [];

        return array_values(array_filter(
            is_array($trail) ? $trail : [],
            fn ($entry) => is_array($entry) && isset($entry['s']),
        ));
    }

    /**
     * Record a BUTTON step on the trail — a picker rather than a question.
     *
     * The distinction is what «back» has to do to return here. A typed step is replayed by re-asking
     * its prompt, which push() stores; a picker has no prompt worth storing, because redrawing it
     * means re-running the handler that built the buttons — the panel list, the node grid — against
     * whatever exists NOW. So the entry is marked `nav` and carries a callback target instead, and
     * the replayer dispatches it rather than printing anything.
     */
    public function pushNav(BotUser $user, string $target, int $step = 0, int $total = 0): void
    {
        $trail = $this->push($this->trail($user), $target, '', $step, $total);
        $trail[count($trail) - 1]['nav'] = true;

        $user->update(['meta' => array_merge($user->meta ?? [], ['step_trail' => $trail])]);
    }

    /**
     * Record a prompt on the trail so «back» can replay it.
     *
     * Re-arming a state already on the trail TRUNCATES to it rather than appending: a wizard that
     * loops — a rejected value re-asking the same step — would otherwise grow the trail without
     * bound, and «back» would walk through every failed attempt.
     *
     * @param  list<mixed>  $trail
     * @return list<array{s:string,p:string,n:int,t:int,m?:string}>
     */
    public function push(
        array $trail,
        string $state,
        string $prompt,
        int $step = 0,
        int $total = 0,
        ?string $parseMode = null,
    ): array {
        $trail = array_values(array_filter($trail, fn ($entry) => is_array($entry) && isset($entry['s'])));

        foreach ($trail as $i => $entry) {
            if ($entry['s'] === $state) {
                $trail = array_slice($trail, 0, $i);
                break;
            }
        }

        $entry = ['s' => $state, 'p' => $prompt, 'n' => $step, 't' => $total];
        if ($parseMode !== null) {
            // Replaying a prompt that carries markup as plain text would show the admin the tags.
            $entry['m'] = $parseMode;
        }
        $trail[] = $entry;

        return array_values($trail);
    }

    /**
     * Where a cancelled wizard should land — the screen its work belonged to.
     *
     * Keyed off the `*_wizard` payload still in meta rather than off the `awaiting` state, because
     * the payload survives a step being cleared and identifies the whole conversation, not the
     * position within it. Dropping someone on the main menu after they abandon a half-built plan
     * loses their place; this returns them to the plan list.
     */
    public function cancelDestination(array $meta, string $default): string
    {
        return match (true) {
            isset($meta['panel_node_wizard']) => isset($meta['panel_node_wizard']['panel_id'])
                ? 'panelloc:'.$meta['panel_node_wizard']['panel_id']
                : 'admin:panels',
            isset($meta['bulkgift_wizard']) => 'admin:bulkgift',
            isset($meta['sgift_wizard']) => 'admin:servicegifts',
            isset($meta['masswallet_wizard']) => 'admin:masscredit',
            isset($meta['cashback_wizard']) => 'admin:cashback',
            isset($meta['canned_wizard']) => 'admin:canned',
            isset($meta['maintenance_wizard']) => 'admin:maintenance',
            isset($meta['disc_wizard']) => 'admin:discounts',
            isset($meta['planfield_wizard']) => isset($meta['planfield_wizard']['plan'])
                ? 'pform:'.$meta['planfield_wizard']['plan']
                : 'admin:manual',
            isset($meta['plan_wizard']) => 'admin:plans',
            isset($meta['panel_wizard']) => 'admin:panels',
            // «🎁 تغییر محصول» on an existing code carries the code: back to it, not to the list.
            isset($meta['gift_wizard']) => (int) ($meta['gift_wizard']['edit_id'] ?? 0) > 0
                ? 'gift:'.(int) $meta['gift_wizard']['edit_id']
                : 'admin:gift',
            isset($meta['help_wizard']) => 'admin:help',
            isset($meta['card_wizard']) => 'admin:paycard',
            isset($meta['ocwallet_wizard']) => 'admin:offlinecrypto',
            isset($meta['migration_wizard']) => 'admin:migrate',
            // The extra-field/header wizards carry the gateway they belong to; the add wizard has
            // no gateway yet and falls back to the list.
            isset($meta['cg_wizard']) => isset($meta['cg_wizard']['gw'])
                ? (($meta['cg_wizard']['kind'] ?? 'extra') === 'headers' ? 'cgh:' : 'cgx:').$meta['cg_wizard']['gw']
                : 'admin:customgw',
            // «➖ کسر از اعتبار»: ❌ انصراف on its confirmation, where no step is armed any more.
            isset($meta['resdebit_wizard']) => (int) ($meta['resdebit_wizard']['reseller_id'] ?? 0) > 0
                ? 'adminres:'.(int) $meta['resdebit_wizard']['reseller_id']
                : 'admin:resellers',
            isset($meta['group_wizard']) => 'admin:groups',
            // The reseller application form (applicant), a refusal's held reason, and a form question being added.
            isset($meta['resapp_wizard']) => 'rapphome',
            isset($meta['resreject_wizard']) => (int) ($meta['resreject_wizard']['app'] ?? 0) > 0
                ? 'rapp:'.(int) $meta['resreject_wizard']['app']
                : 'rapps',
            isset($meta['resform_wizard']) => 'rform',
            isset($meta['manual_wizard']) => 'admin:manual',
            isset($meta['tier_wizard']) => 'admin:tiers',
            isset($meta['topup_tier_wizard']) => 'admin:tptiers',
            isset($meta['global_discount_wizard']) => 'admin:discounts',
            isset($meta['rlevel_wizard']) => 'rlvls',
            isset($meta['cat_wizard']) => 'admin:cats',
            isset($meta['custom_wizard']) => 'menu:buy',
            default => $default,
        };
    }

    /**
     * Fields the user has actually ANSWERED and would lose by cancelling.
     *
     * A count rather than a flag, because the caller asks a confirmation only when there is something
     * to lose: the presence of a `*_wizard` payload proves nothing, since the first step writes an
     * empty one before asking anything.
     *
     * The ignored keys are the wizard's own bookkeeping — which item is being edited, which panel the
     * locations belong to, a carried-over default. Counting those would make «are you sure?» appear
     * before the admin had typed a single thing.
     */
    public function answersAtRisk(BotUser $user): int
    {
        $ignored = ['default_dur', 'edit_i', 'edit_ref', 'panel_id', 'panel_id_for_locs', 'location_ids', 'category_id', 'type', 'gw', 'kind', 'role_id', 'all_groups', 'reseller_id', 'visibility', 'account', 'q_ids', 'q_pos', 'q_trail', 'app', 'sg_nonce', 'sg_customer', 'sg_plan', 'sg_location', 'sg_gb', 'sg_days', 'sg_note', 'auto_name', 'skip', 'like', 'https_assumed'];
        $answers = 0;

        foreach ($user->meta ?? [] as $key => $payload) {
            if (! is_string($key) || ! str_ends_with($key, '_wizard') || ! is_array($payload)) {
                continue;
            }
            foreach ($payload as $field => $value) {
                // An empty pick list (a group picker nobody has tapped yet) is no answer either.
                if (in_array($field, $ignored, true) || $value === null || $value === '' || $value === []) {
                    continue;
                }
                $answers++;
            }
        }

        return $answers;
    }
}
