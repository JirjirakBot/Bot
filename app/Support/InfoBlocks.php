<?php

namespace App\Support;

use App\Models\Category;
use App\Models\InfoBlock;
use App\Models\Plan;
use Illuminate\Support\Collection;

/**
 * How a plan's (and its category's) info blocks reach the customer.
 *
 * Three renderings of one list, because the three places draw text three different ways:
 *
 *  · `invoiceHtml()` — the bot invoice, an HTML-parsed message. Everything is escaped AROUND the
 *    seller's premium-emoji tags, and the whole set sits in one `<blockquote expandable>` so a plan
 *    with a dozen FAQs costs the invoice three lines until the customer opens it.
 *  · `plain()` — a no-parse-mode message (the ready-product invoice): raw text, which the outgoing
 *    normaliser escapes itself.
 *  · `payload()` — the mini app, which has no entities at all: premium-emoji tags are stripped to
 *    their glyph and the page escapes on render.
 *
 * The plan's own blocks come first, then its category's — the specific before the general.
 *
 * ── Message length ───────────────────────────────────────────────────────────────────────────
 *
 * Telegram refuses a message over 4096 characters, and the invoice already carries the plan, the
 * price breakdown and the tax lines. So the bot renderings have a BUDGET: each body is cut at
 * BODY_CUT glyphs, and blocks stop being added once the total would pass BUDGET, with a line saying
 * how many were left out. Counted as a reader sees it (PremiumEmoji::truncate), so a cut never
 * lands inside a `<tg-emoji>` tag.
 */
final class InfoBlocks
{
    public const BUDGET = 1400;

    public const BODY_CUT = 260;

    /** @return Collection<int,InfoBlock> the plan's blocks, then its category's */
    public static function forPlan(?Plan $plan): Collection
    {
        if (! $plan) {
            return collect();
        }
        $own = $plan->relationLoaded('infoBlocks') ? $plan->infoBlocks : $plan->infoBlocks()->get();
        $category = $plan->category;
        $shelf = $category
            ? ($category->relationLoaded('infoBlocks') ? $category->infoBlocks : $category->infoBlocks()->get())
            : collect();

        return $own->concat($shelf)->values();
    }

    /** The invoice's HTML block — '' when there is nothing to show. */
    /**
     * @param  int  $budget  glyphs the blocks may take — the invoice passes what its other lines leave
     *                       under Telegram's 4096, since a plan's description and a long order form
     *                       share the same message (InvoiceView)
     */
    public static function invoiceHtml(?Plan $plan, int $budget = self::BUDGET): string
    {
        return self::render(self::forPlan($plan), html: true, budget: min(self::BUDGET, $budget));
    }

    /** The same for a message sent with no parse mode. */
    public static function plain(?Plan $plan): string
    {
        return self::render(self::forPlan($plan), html: false);
    }

    /**
     * For the mini app: glyphs instead of tags, nothing escaped (the page escapes).
     *
     * @param  iterable<InfoBlock>  $blocks
     * @return list<array{type:string,icon:string,label:string,title:string,body:string}>
     */
    public static function payload(iterable $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $out[] = [
                'type' => (string) $block->type,
                'icon' => $block->emoji(),
                'label' => $block->typeLabel(),
                'title' => PremiumEmoji::strip((string) $block->title),
                'body' => PremiumEmoji::strip((string) $block->body),
            ];
        }

        return $out;
    }

    /** @param  Collection<int,InfoBlock>  $blocks */
    private static function render(Collection $blocks, bool $html, int $budget = self::BUDGET): string
    {
        if ($blocks->isEmpty()) {
            return '';
        }

        $esc = fn (string $s): string => $html ? PremiumEmoji::escapeAround($s) : $s;
        $parts = [];
        $used = 0;
        $shown = 0;

        foreach ($blocks as $block) {
            $title = trim((string) $block->title);
            $body = trim((string) $block->body);
            $cutBody = PremiumEmoji::truncate($body, self::BODY_CUT);
            if (mb_strlen(PremiumEmoji::strip($cutBody)) < mb_strlen(PremiumEmoji::strip($body))) {
                $cutBody = rtrim($cutBody).'…';
            }

            $piece = $block->emoji().' '.($html ? '<b>'.$esc($title).'</b>' : $title)."\n".$esc($cutBody);
            $cost = mb_strlen(PremiumEmoji::strip($piece));
            // The first block always fits the default budget (a title and a cut body are far under it);
            // under a smaller one passed by a crowded invoice, nothing is shown past what fits.
            if ($used + $cost > $budget) {
                break;
            }
            $parts[] = $piece;
            $used += $cost;
            $shown++;
        }

        $left = $blocks->count() - $shown;
        if ($shown === 0) {
            return '';   // no room at all: a quote holding only «… و N مورد دیگر» says nothing
        }
        if ($left > 0) {
            $parts[] = '… و '.Num::persian((string) $left).' مورد دیگر';
        }

        $text = implode("\n\n", $parts);

        return $html ? '<blockquote expandable>'.$text.'</blockquote>' : $text;
    }
}
