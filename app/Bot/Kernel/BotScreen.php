<?php

namespace App\Bot\Kernel;

use App\Bot\Screens\ResellerMenuScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminPanelScope;
use App\Support\BuyGate;
use App\Support\OfferCode;
use App\Support\OnboardingGate;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The small vocabulary every screen needs, so a screen can be about its own domain.
 *
 * Guards and WizardState arrive by constructor injection — the point of the exercise — and what is
 * added here is the handful of rendering moves that would otherwise be copied into every screen:
 * refusing a tap, drawing a wizard's cancel/back row, and going back somewhere.
 *
 * ── How the owner guard avoids a circular dependency ────────────────────────────────────────
 *
 * requireOwner() refuses a reseller by DRAWING their own admin menu — a redirect, not a rejection —
 * so it needs a screen. Naming ResellerMenuScreen here would be circular if it were eager, but the
 * container resolves it at call time, so the edge only exists when a reseller actually reaches for an
 * owner-only section. That indirection is what makes the ~30 owner-guarded admin domains migratable;
 * before ResellerMenuScreen existed, none of them could move.
 */
abstract class BotScreen implements Screen
{
    public function __construct(
        protected readonly Guards $guards,
        protected readonly WizardState $wizard,
        protected readonly StepRenderer $steps,
    ) {}

    /**
     * Stop unless this person may be here, telling them why if not.
     *
     * Returns a bool rather than throwing because a refused tap is not an error — it is an ordinary
     * outcome that ends the handler, and the caller reads better as `if (! $this->requireAdmin(…))`.
     */
    protected function requireAdmin(BotContext $context, ?string $scope = null): bool
    {
        $verdict = $this->guards->admin($context->tenant, $context->telegramId(), $scope);

        if ($verdict->allowed) {
            return true;
        }

        if ($alert = $verdict->alert()) {
            $context->bot->answerCallbackQuery(text: $alert, show_alert: true);
        }

        return false;
    }

    /**
     * Stop unless this person owns the SHOP, not merely this bot.
     *
     * A reseller running their own white-label bot is an admin of it, but the owner's catalog, panels
     * and retail pricing are not theirs to edit. They are redirected to their own menu rather than
     * refused, which is why this cannot be expressed as an alert.
     */
    protected function requireOwner(BotContext $context, ?string $scope = null): bool
    {
        $verdict = $this->guards->owner($context->tenant, $context->telegramId(), $scope);

        if ($verdict->allowed) {
            return true;
        }

        if ($verdict->reason === Verdict::RESELLER_NOT_OWNER) {
            app(ResellerMenuScreen::class)->show($context);

            return false;
        }

        if ($alert = $verdict->alert()) {
            $context->bot->answerCallbackQuery(text: $alert, show_alert: true);
        }

        return false;
    }

    /**
     * Stop when the owner limited this admin to some panels (AdminPanelScope) and the view shows the
     * whole shop — a breakdown that cannot be narrowed to their servers would tell them exactly what
     * the limit hides.
     */
    protected function requireWholeShopView(BotContext $context): bool
    {
        if (! AdminPanelScope::restricted($context->tenant, $context->telegramId())) {
            return true;
        }

        $context->bot->answerCallbackQuery(
            text: 'این گزارش کل فروشگاه را نشان می‌دهد. شما فقط آمار پنل‌هایی را می‌بینید که مدیر ربات برایتان باز کرده است.',
            show_alert: true,
        );

        return false;
    }

    /**
     * Stop unless this person is a FULL admin — no scopes, no delegation.
     *
     * The third guard, and the narrowest. A scoped admin can be trusted with the section they were
     * given; the things behind this one — adding another admin, changing who holds which scope — are
     * how a scoped admin would grant themselves the rest.
     */
    protected function requireFullAdmin(BotContext $context): bool
    {
        $verdict = $this->guards->fullAdmin($context->tenant, $context->telegramId());

        if ($verdict->allowed) {
            return true;
        }

        if ($alert = $verdict->alert()) {
            $context->bot->answerCallbackQuery(text: $alert, show_alert: true);
        }

        return false;
    }

    /**
     * May the person TYPING this answer still do what the step was armed for?
     *
     * The text-step twin of requireAdmin()/requireOwner(), asked of the typist with the entry's own
     * scope. `isAdmin()` alone — what most steps ask — lets an answer through from an admin whose
     * scope was narrowed after the step was armed (the step sits armed for half an hour), so a
     * support-only admin could still set a group's price or read a customer's purchases. Silent on
     * refusal, like every text step: there is no callback to alert, and the step is already disarmed.
     */
    protected function answeredByAdmin(BotContext $context, BotUser $typist, string $scope): bool
    {
        return $this->guards->hasScope($context->tenant, (int) $typist->telegram_id, $scope);
    }

    /** answeredByAdmin() for an owner-only section: a reseller's own bot is refused too. */
    protected function answeredByOwner(BotContext $context, BotUser $typist, string $scope): bool
    {
        return $this->guards->owner($context->tenant, (int) $typist->telegram_id, $scope)->allowed;
    }

    /**
     * Ask one step of a wizard from inside a screen.
     *
     * The reason StepRenderer exists: a screen that owns a wizard needs to arm a step and draw its
     * prompt, and reaching back to `BotHandlers::askStep()` to do it would defeat the extraction.
     */
    protected function ask(
        BotContext $context,
        BotUser $user,
        string $state,
        string $prompt,
        int $step = 0,
        int $total = 0,
        bool $edit = false,
        ?string $parseMode = null,
        array $extraRows = [],
    ): void {
        $this->steps->ask($context->bot, $user, $state, $prompt, $step, $total, $edit, $parseMode, $extraRows);
    }

    /** Ask the same step again after a rejected answer, without disturbing the trail. */
    protected function reask(BotContext $context, BotUser $user, string $state, string $message): void
    {
        $this->steps->reask($context->bot, $user, $state, $message);
    }

    /** The controls for where this user is standing — used by the retry prompts. */
    protected function stepKeyboard(BotUser $user): InlineKeyboardMarkup
    {
        return $this->steps->keyboardFor($user);
    }

    protected function cancelRow(bool $hasBack): InlineKeyboardMarkup
    {
        return $this->steps->keyboard($hasBack);
    }

    /**
     * Stop unless this shop's terms of entry are met — invited, channels joined, phone shared.
     *
     * Sits beside requireAdmin/requireOwner because it is read the same way at the top of a method,
     * but it answers a different question: those are «may this person do this», this is «has this
     * person done what the seller asks of everyone». BuyGate draws the way forward when it refuses,
     * so a customer is never left holding a bot that has quietly stopped selling to them.
     *
     * The invite check is here as well as on `/start` for the reason every other gate is checked on
     * the action: callback data lives in a message on somebody's phone forever, so a shop that closes
     * its doors today is still one tap from a storefront somebody opened last month.
     */
    protected function requireBuyer(BotContext $context, string $section = 'buy'): bool
    {
        return BuyGate::invited($context->bot, $context->tenant, $context->user())
            // Rules and required channels, as one gate screen (Support\OnboardingGate).
            && OnboardingGate::passes($context->bot, $context->tenant, $context->user(), OnboardingGate::BUY, ['tap' => 'menu:buy'])
            && BuyGate::sharedPhone($context->bot, $context->tenant, $context->user(), $section);
    }

    /**
     * Stop at the onboarding gate's `start` stage — the rules, and the channels in a shop that asks
     * for them «at start» — drawing it when owed.
     *
     * For the customer screens that are using the bot without buying anything (the wallet, the
     * account, the invite link). The main menu has always asked this, but a «👛 کیف پول» left in an
     * old message or on the bottom keyboard went straight past it. `$resume` is where to come back to
     * once through; a screen that acts (a transfer, a charge) resumes on its section, never on the act.
     * Admins are never stopped (see OnboardingGate::passes).
     */
    protected function requireEntry(BotContext $context, string $resume): bool
    {
        return OnboardingGate::passes($context->bot, $context->tenant, $context->user(), OnboardingGate::START, ['tap' => $resume]);
    }

    /**
     * One of THIS customer's services, refused politely if it is not theirs.
     *
     * Every service action names its subject with an id from callback data, so the ownership clause
     * is the only thing between a customer and a stranger's service. Kept here rather than repeated
     * per screen for the same reason the guards are: a rule that has to be remembered at each call
     * site is a rule that will be forgotten at one of them.
     */
    protected function account(BotContext $context, int $id): ?Account
    {
        $account = Account::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $context->user()->id)
            ->find($id);

        if (! $account) {
            $context->bot->answerCallbackQuery(text: 'سرویس یافت نشد.', show_alert: true);
        }

        return $account;
    }

    /** A single «back to X» row, the most common keyboard in the bot. */
    protected function backTo(string $callback, string $label = '🔙 بازگشت'): InlineKeyboardMarkup
    {
        return new InlineKeyboardMarkup()->addRow(
            new InlineKeyboardButton($label, callback_data: $callback),
        );
    }

    /**
     * Whose catalogue this shop is showing — itself, or the seller above it.
     *
     * A reseller's bot sells the parent's plans, prices and policies; only the customers and the
     * wallet are its own. So «which tenant» has two answers depending on the question, and a screen
     * that reads `$context->tenant` where it meant this shows a reseller an empty shop.
     */
    protected function source(BotContext $context): Tenant
    {
        return OfferCode::source($context->tenant);
    }

    /**
     * Delete the message a secret was typed into: a key left in the chat is on every device that account is signed into.
     *
     * Best-effort — Telegram lets a bot delete a private message for 48 hours — and never worth failing a save over.
     */
    protected function forgetTyped(BotContext $context): void
    {
        try {
            $context->bot->deleteMessage($context->bot->chatId(), (int) $context->bot->messageId());
        } catch (\Throwable) {
        }
    }
}
