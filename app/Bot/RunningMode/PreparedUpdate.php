<?php

namespace App\Bot\RunningMode;

use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\RunningMode\RunningMode;
use SergiX44\Nutgram\Telegram\Types\Common\Update;

/**
 * Hand Nutgram an update we have already hydrated, without giving up `run()`.
 *
 * ── The bug this exists to fix ───────────────────────────────────────────────────────────────
 *
 * The webhook controller hydrated the update from the Laravel request and called
 * `$bot->processUpdate($update)` directly, for a good reason: Nutgram's own Webhook mode reads
 * `php://input`, which Octane/FrankenPHP has already consumed, so it blocks.
 *
 * But `processUpdate()` is not the entry point. `run()` is, and `run()` calls `preflight()` first —
 * which is where `applyGlobalMiddleware()` attaches every global middleware to the registered
 * handlers. Calling `processUpdate()` on its own skips that step entirely, so EVERY global
 * middleware in BotHandlers::register() was silently inert in production:
 *
 *   • the ban gate — a banned customer was served the full shop menu
 *   • the `bot` master switch — «ربات موقتاً خاموش است» never appeared; the bot kept trading
 *   • flood control
 *   • the sales-disabled check on stale callback buttons
 *   • the hidden-menu-button check
 *
 * Nothing failed loudly, because a middleware that never runs looks exactly like one whose
 * condition is never met.
 *
 * ── Why a RunningMode rather than reaching for preflight() ───────────────────────────────────
 *
 * `preflight()` is protected, and calling it by reflection would tie this app to a vendor internal
 * that is free to change. A RunningMode is the extension point `run()` is built around: it is
 * handed the bot and decides where updates come from. This one already has the update, so it hands
 * it straight over — and `run()` does the preflight on the way in, which is the whole point.
 */
class PreparedUpdate implements RunningMode
{
    public function __construct(private readonly Update $update) {}

    public function processUpdates(Nutgram $bot): void
    {
        $bot->processUpdate($this->update);
    }
}
