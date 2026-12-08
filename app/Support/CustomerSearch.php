<?php

namespace App\Support;

use App\Models\BotUser;
use Illuminate\Database\Eloquent\Builder;

/**
 * «🔍 جستجوی مشتری» — one query for every screen that finds a customer of ONE bot: the shop's own
 * admin search and a reseller's search over their own bot's customers.
 *
 * What it matches, and why each:
 *  - Telegram id, the WHOLE query a number (punctuation aside). Matching «whatever digits the string
 *    contains» turned «ali123» into a search for customer #123.
 *  - Phone, on the last nine digits — «۰۹۱۲…», «+98912…» and «912…» are the same number.
 *  - Username and first name, as substrings.
 *  - The admin's note on the customer and the names of their services (two letters at least): what an
 *    operator actually remembers about someone.
 *  - A subscription link — a URL, or a bare token of 12+ characters — on its credential segment,
 *    against each service's current link, the links «تعویض لینک» replaced, and the bot's own
 *    `sub_token`: what a customer forwards when «this link gives 404». See LinkTrace.
 */
final class CustomerSearch
{
    /** @return Builder<BotUser> */
    public static function query(int $tenantId, string $query): Builder
    {
        $q = trim(ltrim($query, '@'));
        $normalized = Num::normalize($q);
        $isNumber = trim(preg_replace('/[\d\s+()\-]/u', '', $normalized) ?? '') === '';
        $digits = $isNumber ? (preg_replace('/\D+/', '', $normalized) ?? '') : '';
        $tail = mb_strlen($digits) >= 9 ? mb_substr($digits, -9) : null;

        // «%» and «_» typed by the operator are LETTERS, not wildcards: a lone «%» listed every
        // customer, and «_» matched any one character. ESCAPE '!' is understood by MySQL and SQLite.
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
        $grammar = (new BotUser)->getConnection()->getQueryGrammar();
        $note = $grammar->wrap('meta->admin_note');
        $label = $grammar->wrap('meta->label');
        $pastLinks = $grammar->wrap('meta->past_links');
        $link = LinkTrace::needle($q);

        return BotUser::where('tenant_id', $tenantId)
            ->where(function ($w) use ($q, $like, $digits, $tail, $note, $label, $link, $pastLinks) {
                $w->whereRaw("username LIKE ? ESCAPE '!'", [$like])->orWhereRaw("first_name LIKE ? ESCAPE '!'", [$like]);
                if ($digits !== '') {
                    $w->orWhere('telegram_id', $digits);
                }
                if ($tail !== null) {
                    $w->orWhere('phone', 'like', "%{$tail}");
                }
                if (mb_strlen($q) >= 2) {
                    $w->orWhereRaw("{$note} LIKE ? ESCAPE '!'", [$like])
                        ->orWhereHas('accounts', function ($a) use ($like, $label, $link, $pastLinks) {
                            $a->whereRaw("external_id LIKE ? ESCAPE '!'", [$like])
                                ->orWhereRaw("{$label} LIKE ? ESCAPE '!'", [$like]);
                            // In the same EXISTS as the service's name (a link is 12+ characters, so
                            // always inside this branch): a second one walked every customer's
                            // services again, once per customer, on every link-shaped search.
                            if ($link !== null) {
                                $linkLike = LinkTrace::contains($link);
                                $a->orWhereRaw("subscription_url LIKE ? ESCAPE '!'", [$linkLike])
                                    ->orWhereRaw("{$pastLinks} LIKE ? ESCAPE '!'", [$linkLike])
                                    ->orWhere('sub_token', $link);
                            }
                        });
                }
            });
    }
}
