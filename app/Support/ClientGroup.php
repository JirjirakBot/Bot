<?php

namespace App\Support;

use App\Models\Panel;

/**
 * Which «گروه کاربری» a server's clients carry on the panel.
 *
 * By default the server's own name in the bot, because that is the line a seller drew when they
 * added the same 3x-ui twice — once as «اشتراک VIP» and once as «اشتراک نامحدود» — and it is the line
 * they then could not see from inside the panel. A seller can name it differently, or switch it off.
 *
 * `meta['client_group']`:
 *   · absent    → the server's name (follows a rename)
 *   · a string  → that name
 *   · false     → off: new clients get no group and the sync leaves groups alone
 *
 * `meta['client_group_history']` keeps every name this server's clients were given before, so the
 * sync can move them onto the current one. A group the bot never set — the seller's own label from
 * the panel — is not in it, and is never overwritten.
 */
final class ClientGroup
{
    public const META = 'client_group';

    public const HISTORY = 'client_group_history';

    /** 3x-ui stores the label in an indexed column; long enough for any server name the bot allows. */
    public const MAX = 64;

    /** Panel families that carry a client group. */
    public static function supports(?Panel $panel): bool
    {
        return $panel !== null && $panel->type === '3x-ui';
    }

    /** The label new clients get, or null when it is switched off. */
    public static function nameFor(?Panel $panel): ?string
    {
        if (! self::supports($panel)) {
            return null;
        }

        $meta = $panel->meta ?? [];
        if (array_key_exists(self::META, $meta) && ($meta[self::META] === false || $meta[self::META] === null)) {
            return null;
        }

        $name = is_string($meta[self::META] ?? null) && trim($meta[self::META]) !== ''
            ? $meta[self::META]
            : (string) $panel->name;

        $name = trim(mb_substr(Ui::clean($name), 0, self::MAX));

        return $name !== '' ? $name : null;
    }

    /** Was the name set by hand, rather than following the server's name? */
    public static function isCustom(Panel $panel): bool
    {
        return is_string($panel->meta[self::META] ?? null) && trim($panel->meta[self::META]) !== '';
    }

    public static function enabled(Panel $panel): bool
    {
        return self::nameFor($panel) !== null;
    }

    /** Names this server's clients may still carry from before — the sync's to replace. */
    public static function previous(Panel $panel): array
    {
        return array_values(array_filter(array_map('strval', (array) ($panel->meta[self::HISTORY] ?? [])), fn ($n) => $n !== ''));
    }

    /**
     * Meta after the label changes to `$next` (null = follow the server name, false = off). Remembers
     * the outgoing name — on a switch-off too, so switching back on can still reclaim the clients
     * that carry it.
     *
     * @return array<string, mixed>
     */
    public static function metaAfter(Panel $panel, string|false|null $next): array
    {
        $meta = $panel->meta ?? [];
        $before = self::nameFor($panel);

        if ($next === null) {
            unset($meta[self::META]);
        } else {
            $meta[self::META] = $next === false ? false : trim(mb_substr(Ui::clean($next), 0, self::MAX));
        }

        $after = self::nameFor((clone $panel)->forceFill(['meta' => $meta]));
        if ($before !== null && $before !== $after) {
            $meta[self::HISTORY] = self::remembering($panel, $before);
        }

        return $meta;
    }

    /**
     * A rename, from wherever it happens — the bot's «✏️ نام», the Filament consoles, the provisioner.
     * Called from Panel::updating, so no edit path can forget it: a label that follows the server's
     * name moves with it, and the old name goes into the history for the next sync to replace.
     */
    public static function rememberRename(Panel $panel): void
    {
        if (! $panel->isDirty('name') || ! self::supports($panel) || self::isCustom($panel)) {
            return;
        }
        if (array_key_exists(self::META, $panel->meta ?? []) && $panel->meta[self::META] === false) {
            return;
        }

        $old = trim(mb_substr(Ui::clean((string) $panel->getOriginal('name')), 0, self::MAX));
        if ($old === '' || $old === self::nameFor($panel)) {
            return;
        }

        $panel->meta = array_merge($panel->meta ?? [], [self::HISTORY => self::remembering($panel, $old)]);
    }

    /** @return list<string> the history with `$name` added — the last ten, oldest first */
    private static function remembering(Panel $panel, string $name): array
    {
        return array_values(array_slice(array_unique([...self::previous($panel), $name]), -10));
    }
}
