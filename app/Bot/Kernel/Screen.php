<?php

namespace App\Bot\Kernel;

/**
 * A bot screen: an ordinary object, resolved from the container, handed the update's context.
 *
 * This is what Stage 2 was for. A screen declares what it needs in its constructor instead of
 * reaching for `self::` on a 17 000-line class, so it can be built with fakes and tested without a
 * Nutgram — and it cannot quietly acquire a dependency on every other screen in the bot, which is
 * how the god object grew in the first place.
 *
 * Deliberately one class per DOMAIN with a method per callback, rather than one class per callback.
 * The bot has 472 registrations; 472 single-method classes would trade one navigation problem for
 * another, and the methods of a domain genuinely share state (the prize list, the plan being edited)
 * that constructor injection can hold for them.
 */
interface Screen
{
    //
}
