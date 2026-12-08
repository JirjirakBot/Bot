<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The FAQ and app-link lists of «📚 مدیریت راهنما» (`branding.faqs`, `branding.apps`), each entry
 * with a short id of its own.
 *
 * The admin's ✏️ and 🗑 — and the «✅ بله، حذف کن» behind the 🗑 — named an entry by its POSITION.
 * Delete one, and every later entry moves up a slot, so a confirm still on screen for the entry
 * that used to be third now deleted whichever one is third today: a different question, gone, with
 * «حذف شد» said over it. A position is not an entry; this id is. Like BroadcastButton::uid() it
 * starts with a letter, so it can never be mistaken for the bare index older messages still carry —
 * and those are refused as stale rather than guessed at.
 *
 * Entries written before ids existed get theirs the first time the admin list is drawn (or anything
 * on it changes), written back under the tenant row's lock. The customer side never writes: it
 * addresses an entry by its id when it has one and by its position until then (see ref()), and the
 * storefront and the mini app read `q`/`a`/`name`/`url` as they always have — an `id` beside them is
 * a key they never look at.
 */
final class HelpEntries
{
    public const FAQS = 'faqs';

    public const APPS = 'apps';

    /**
     * FAQ categories, `branding.faq_categories`: [{id, name, emoji, color}], in the order they are
     * shown. A question names its category by `cat` (the category's id). A question with no `cat` —
     * every question written before categories existed — or one whose category has since been
     * deleted is «بدون دسته»: nothing is migrated or rewritten, so no entry and no id can be lost.
     */
    public const CATEGORIES = 'faq_categories';

    /** The callback token for «بدون دسته» — never a real id, which always starts with «h». */
    public const NONE = 'none';

    /**
     * Where a client app runs — the customer's help groups its download buttons by this. An app
     * saved before platforms existed is «other», and sorts last.
     */
    public const PLATFORMS = [
        'android' => ['🤖', 'اندروید'],
        'ios' => ['🍏', 'آیفون (iOS)'],
        'windows' => ['🪟', 'ویندوز'],
        'macos' => ['💻', 'مک'],
        'linux' => ['🐧', 'لینوکس'],
        'other' => ['📥', 'سایر'],
    ];

    private const ID = '/^h[a-z0-9]{5}$/';

    public static function isId(string $ref): bool
    {
        return preg_match(self::ID, $ref) === 1;
    }

    /** A fresh id, unused among `$taken`. */
    public static function newId(array $taken = []): string
    {
        do {
            $id = 'h'.str_pad(base_convert((string) random_int(0, 36 ** 5 - 1), 10, 36), 5, '0', STR_PAD_LEFT);
        } while (in_array($id, $taken, true));

        return $id;
    }

    /**
     * The list with an id on every entry — written back only when one had to be given.
     *
     * @return list<array<string, mixed>>
     */
    public static function withIds(Tenant $tenant, string $key): array
    {
        $list = self::stored($tenant, $key);
        if (self::stamp($list) === $list) {
            return $list;
        }

        return self::mutate($tenant, $key, fn (array $list) => $list);
    }

    /**
     * Change the stored list under the tenant row's lock, read afresh inside it: two admins editing
     * the help at once each read the list before the other wrote it, and the second write dropped
     * the first one's entry. Every entry leaves with an id. `$tenant` is refreshed to what was written.
     *
     * @param  callable(list<array<string, mixed>>): list<array<string, mixed>>  $change
     * @return list<array<string, mixed>>
     */
    public static function mutate(Tenant $tenant, string $key, callable $change): array
    {
        $written = DB::transaction(function () use ($tenant, $key, $change): array {
            $locked = Tenant::whereKey($tenant->id)->lockForUpdate()->first() ?? $tenant;
            $list = self::stamp(array_values($change(self::stamp(self::stored($locked, $key)))));
            $branding = $locked->branding ?? [];
            $branding[$key] = $list;
            $locked->update(['branding' => $branding]);

            return $list;
        });
        $tenant->refresh();

        return $written;
    }

    /** Where the entry with this id sits now, or null — a bare index is never an id. */
    public static function indexOf(array $list, string $ref): ?int
    {
        if (! self::isId($ref)) {
            return null;
        }
        foreach ($list as $i => $entry) {
            if (is_array($entry) && ($entry['id'] ?? null) === $ref) {
                return (int) $i;
            }
        }

        return null;
    }

    /** What a customer's button names an entry by: its id, or its position until it has one. */
    public static function ref(mixed $entry, int|string $index): string
    {
        $id = is_array($entry) ? (string) ($entry['id'] ?? '') : '';

        return self::isId($id) ? $id : (string) $index;
    }

    /**
     * The entry a customer's `faq:{ref}` names — by id, or (a legacy button, or an entry without
     * one yet) by position.
     *
     * @return array<string, mixed>|null
     */
    public static function find(array $list, string $ref): ?array
    {
        $i = self::indexOf($list, $ref);
        if ($i === null && ctype_digit($ref)) {
            $i = (int) $ref;
        }
        $entry = $i === null ? null : ($list[$i] ?? null);

        return is_array($entry) ? $entry : null;
    }

    /**
     * The list as stored, never written — the customer side reads through this.
     *
     * @return list<array<string, mixed>>
     */
    public static function read(Tenant $tenant, string $key): array
    {
        return self::stored($tenant, $key);
    }

    // ── categories ──────────────────────────────────────────────────────

    /**
     * The category a question is in — its `cat` when that category still exists, else NONE.
     *
     * @param  list<array<string, mixed>>  $categories
     */
    public static function categoryOf(array $faq, array $categories): string
    {
        $cat = (string) ($faq['cat'] ?? '');

        return $cat !== '' && self::indexOf($categories, $cat) !== null ? $cat : self::NONE;
    }

    /**
     * The categories a CUSTOMER is offered: each one that has a question, in the admin's order, then
     * «بدون دسته» when anything is uncategorised. Empty categories are not offered — a button that
     * opens nothing is a dead end.
     *
     * @return list<array{id: string, name: string, emoji: string, color: string, count: int}>
     */
    public static function customerCategories(Tenant $tenant): array
    {
        $categories = self::read($tenant, self::CATEGORIES);
        $counts = [];
        foreach (self::read($tenant, self::FAQS) as $faq) {
            $cat = self::categoryOf($faq, $categories);
            $counts[$cat] = ($counts[$cat] ?? 0) + 1;
        }

        $out = [];
        foreach ($categories as $category) {
            $id = (string) ($category['id'] ?? '');
            if (($counts[$id] ?? 0) > 0) {
                $out[] = self::categoryView($category, $counts[$id]);
            }
        }
        if (($counts[self::NONE] ?? 0) > 0) {
            $out[] = self::categoryView(['id' => self::NONE, 'name' => 'سایر سؤال‌ها', 'emoji' => '📂', 'color' => ''], $counts[self::NONE]);
        }

        return $out;
    }

    /**
     * Whether the customer's help opens on categories. With one group or none, a screen of
     * categories is an extra tap in front of the same questions — so they are shown directly, as
     * they always were.
     */
    public static function usesCategories(Tenant $tenant): bool
    {
        return count(self::customerCategories($tenant)) > 1;
    }

    /** @return array{id: string, name: string, emoji: string, color: string, count: int} */
    private static function categoryView(array $category, int $count): array
    {
        return [
            'id' => (string) ($category['id'] ?? ''),
            'name' => (string) ($category['name'] ?? ''),
            'emoji' => (string) ($category['emoji'] ?? ''),
            'color' => (string) ($category['color'] ?? ''),
            'count' => $count,
        ];
    }

    /** «🔌 اتصال» — a category as a label; the emoji is optional. */
    public static function categoryLabel(array $category): string
    {
        return trim(((string) ($category['emoji'] ?? '')).' '.((string) ($category['name'] ?? '')));
    }

    // ── apps ────────────────────────────────────────────────────────────

    public static function platformOf(array $app): string
    {
        $platform = (string) ($app['platform'] ?? '');

        return isset(self::PLATFORMS[$platform]) ? $platform : 'other';
    }

    /** «🤖 اندروید» */
    public static function platformLabel(string $platform): string
    {
        [$icon, $name] = self::PLATFORMS[$platform] ?? self::PLATFORMS['other'];

        return "{$icon} {$name}";
    }

    /**
     * The apps a customer is shown: the ones that have a link, grouped by platform.
     *
     * @return list<array<string, mixed>>
     */
    public static function customerApps(Tenant $tenant): array
    {
        return self::byPlatform(array_values(array_filter(
            (array) ($tenant->branding[self::APPS] ?? []),
            fn ($a) => is_array($a) && ! empty($a['url']),
        )));
    }

    /**
     * The apps grouped by platform — Android first, «other» last — keeping the admin's own order
     * inside each group (PHP's sort is stable).
     *
     * @param  list<array<string, mixed>>  $apps
     * @return list<array<string, mixed>>
     */
    public static function byPlatform(array $apps): array
    {
        $rank = array_flip(array_keys(self::PLATFORMS));
        usort($apps, fn (array $a, array $b) => $rank[self::platformOf($a)] <=> $rank[self::platformOf($b)]);

        return $apps;
    }

    /** The Telegram button style an app or a category was given, or null — CustomGateways' vocabulary. */
    public static function style(array $entry): ?string
    {
        return CustomGateways::style(['color' => (string) ($entry['color'] ?? '')]);
    }

    /**
     * The list with the entry `$id` moved one place up or down — unchanged at an edge or for an id
     * that is not there.
     *
     * @param  list<array<string, mixed>>  $list
     * @return list<array<string, mixed>>
     */
    public static function move(array $list, string $id, string $direction): array
    {
        $i = self::indexOf($list, $id);
        $j = $i === null ? null : ($direction === 'up' ? $i - 1 : $i + 1);
        if ($i === null || $j < 0 || $j >= count($list)) {
            return $list;
        }
        [$list[$i], $list[$j]] = [$list[$j], $list[$i]];

        return $list;
    }

    /** @return list<array<string, mixed>> */
    private static function stored(Tenant $tenant, string $key): array
    {
        return array_values(array_filter((array) ($tenant->branding[$key] ?? []), 'is_array'));
    }

    /**
     * Every entry with a well-formed id unique in the list; any other gets a fresh one.
     *
     * @param  list<array<string, mixed>>  $list
     * @return list<array<string, mixed>>
     */
    private static function stamp(array $list): array
    {
        $seen = [];
        foreach ($list as $entry) {
            $id = (string) ($entry['id'] ?? '');
            if (self::isId($id)) {
                $seen[] = $id;
            }
        }
        $taken = [];
        foreach ($list as $i => $entry) {
            $id = (string) ($entry['id'] ?? '');
            if (! self::isId($id) || in_array($id, $taken, true)) {
                $id = self::newId([...$seen, ...$taken]);
                $list[$i]['id'] = $id;
            }
            $taken[] = $id;
        }

        return $list;
    }
}
