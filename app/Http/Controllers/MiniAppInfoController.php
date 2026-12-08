<?php

namespace App\Http\Controllers;

use App\Bot\Kernel\Guards;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BotText;
use App\Support\HelpEntries;
use App\Support\Jalali;
use App\Support\MainMenuLayout;
use App\Support\MiniApp;
use App\Support\MiniAppInvoice;
use App\Support\OfferCode;
use App\Support\PhoneGate;
use App\Support\PremiumEmoji;
use App\Support\PurchaseReport;
use App\Support\Ui;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * The mini app's information pages: «📚 راهنما و آموزش» and «🧾 گزارش خرید».
 *
 * Both are read-only. The help page serves what the seller wrote (`branding.faqs`, `branding.apps`)
 * through the same HelpEntries the bot's help screen reads; the purchase report is PurchaseReport
 * itself — the same filter (money orders and trials, never a cancelled or zero-amount bookkeeping
 * one), the same totals, the same CSV — so the app and the bot cannot disagree about what a customer
 * bought. The plain order list is MiniAppCheckoutController::orders and is not repeated here.
 */
class MiniAppInfoController extends MiniAppController
{
    /** Report rows per page — the mini app's page size, not the bot's ten-line message. */
    private const REPORT_PER_PAGE = 20;

    /** How long a CSV link stays good: long enough to be tapped, short enough not to be a credential for ever. */
    private const CSV_LINK_MINUTES = 30;

    /**
     * Whether the shop has this main-menu button hidden from this customer, as a 403 — or null.
     *
     * The bot refuses a tap on a button the seller removed from the menu with «این بخش در حال حاضر
     * غیرفعال است.» and lets the shop's own admins through (BotHandlers::menuButtonForCallback); the
     * mini app asks the same question of the same layout, with the same exemption.
     */
    protected function menuOff(Tenant $tenant, BotUser $user, string $button): ?JsonResponse
    {
        if ($this->menuHidden($tenant, $user, $button)) {
            return response()->json(['error' => 'این بخش در حال حاضر غیرفعال است.', 'offered' => false], 403);
        }

        return null;
    }

    protected function menuHidden(Tenant $tenant, BotUser $user, string $button): bool
    {
        return ! app(Guards::class)->isAdmin($tenant, (int) $user->telegram_id)
            && ! MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), $button);
    }

    // ── help ────────────────────────────────────────────────────────────

    /**
     * The help page: FAQ categories with their counts, every question with its answer, and the app
     * download links grouped by platform.
     *
     * One payload rather than a page per category — the list is the seller's own handful of entries,
     * the same ones the bot pages ten at a time. Custom-emoji tags are stripped to their glyph (a web
     * page cannot draw Telegram's), line breaks are kept; the client must render text, not HTML.
     * An answer in the bot is text only, so there is no media to show here; a customer's connection
     * tutorial link is the shop's «دکمهٔ کانال آموزش», which rides on the delivery message, not on help.
     */
    public function help(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        if ($this->menuHidden($tenant, $user, 'help')) {
            return response()->json(['ok' => true, 'offered' => false, 'empty' => true, 'usesCategories' => false, 'categories' => [], 'questions' => [], 'appGroups' => []]);
        }

        // The seller's content, as the bot reads it: a reseller's sub-bot shows its parent's help.
        $src = OfferCode::source($tenant);
        $categories = HelpEntries::read($src, HelpEntries::CATEGORIES);

        $questions = [];
        foreach ((array) ($src->branding['faqs'] ?? []) as $i => $faq) {
            if (! is_array($faq)) {
                continue;
            }
            $questions[] = [
                'id' => HelpEntries::ref($faq, $i),
                'category' => HelpEntries::categoryOf($faq, $categories),
                'question' => PremiumEmoji::strip((string) ($faq['q'] ?? '')),
                'answer' => PremiumEmoji::strip((string) ($faq['a'] ?? '')),
            ];
        }

        $groups = [];
        foreach (HelpEntries::customerApps($src) as $app) {
            $url = (string) $app['url'];
            // A button url is the seller's text and ends up in an href: only links a phone opens.
            if (! preg_match('#^(https?|tg)://#i', $url)) {
                continue;
            }
            $platform = HelpEntries::platformOf($app);
            $groups[$platform] ??= [
                'platform' => $platform,
                'label' => PremiumEmoji::strip(HelpEntries::platformLabel($platform)),
                'apps' => [],
            ];
            $groups[$platform]['apps'][] = [
                'name' => PremiumEmoji::strip((string) ($app['name'] ?? 'App')),
                'url' => $url,
            ];
        }

        $empty = $questions === [] && $groups === [];

        return response()->json([
            'ok' => true,
            'offered' => true,
            'empty' => $empty,
            // The shop's own wording for the page, the way the bot's header and empty state read.
            'text' => PremiumEmoji::strip(BotText::get($tenant, $empty ? 'help_empty' : 'help_header')),
            'usesCategories' => HelpEntries::usesCategories($src),
            'categories' => array_map(fn (array $c) => [
                'id' => $c['id'],
                'name' => PremiumEmoji::strip($c['name']),
                'emoji' => PremiumEmoji::strip($c['emoji']),
                'count' => $c['count'],
            ], HelpEntries::customerCategories($src)),
            'questions' => $questions,
            'appGroups' => array_values($groups),
        ]);
    }

    // ── purchase report ─────────────────────────────────────────────────

    /**
     * «🧾 گزارش بازهٔ زمانی»: the customer's own purchases over a range, with totals.
     *
     * The range is a bot preset (`7d`, `30d`, `month`, `prev` — the Jalali months) or a custom
     * `from`/`to`, each a Jalali or ISO date typed as the bot takes it; both ends are whole Tehran
     * days. Scoped to the caller by tenant AND user inside PurchaseReport::query — no id comes from
     * the request. `csvUrl` is a short-lived signed link the app opens as a download.
     */
    public function purchaseReport(Request $request, string $slug): JsonResponse
    {
        if (! $auth = $this->auth($request, $slug)) {
            return $this->deny($request, $slug);
        }
        [$tenant, $user] = $auth;

        $range = $this->rangeOf($request);
        if (! $range[0] instanceof Carbon) {
            return response()->json(['error' => $range[0], 'code' => $range[1]], 422);
        }
        [$from, $to] = $range;

        $totals = PurchaseReport::totals($user, $from, $to);
        $page = max(0, (int) $request->input('page'));
        $rows = PurchaseReport::page($user, $from, $to, $page, self::REPORT_PER_PAGE)
            ->map(fn ($order) => MiniAppInvoice::summary($order) + [
                // What the history screen calls it — it knows a panel seat from a service, a top-up from a trial.
                'what' => PremiumEmoji::strip(PurchaseReport::what($order)),
                'statusLabel' => Ui::orderStatus((string) $order->status),
                'trial' => (bool) ($order->meta['trial'] ?? false),
            ])->all();

        return response()->json([
            'ok' => true,
            'range' => [
                'from' => PurchaseReport::key($from),
                'to' => PurchaseReport::key($to),
                'fromJ' => Jalali::date($from),
                'toJ' => Jalali::date($to),
                'label' => PurchaseReport::rangeLabel($from, $to),
            ],
            'count' => $totals['count'],
            // Money that moved on purchases; a wallet top-up is beside it, never inside it (PurchaseReport).
            'paid' => $totals['paid'],
            'paidCount' => $totals['paid_count'],
            'topups' => $totals['topups'],
            'orders' => $rows,
            'page' => $page,
            'more' => ($page + 1) * self::REPORT_PER_PAGE < $totals['count'],
            'total' => $totals['count'],
            'csvUrl' => $totals['count'] > 0 ? $this->csvLink($tenant, $user, $from, $to) : null,
            'csvLimit' => PurchaseReport::FILE_LIMIT,
        ]);
    }

    /**
     * The range a report request names, or [sentence, code] when it names none.
     *
     * @return array{0:Carbon,1:Carbon}|array{0:string,1:string}
     */
    private function rangeOf(Request $request): array
    {
        $preset = self::text($request, 'preset');
        if ($preset !== '') {
            return PurchaseReport::preset($preset) ?? ['بازهٔ نامعتبر.', 'range'];
        }

        $from = PurchaseReport::parseDay(mb_substr(self::text($request, 'from'), 0, 20));
        $to = PurchaseReport::parseDay(mb_substr(self::text($request, 'to'), 0, 20));
        if ($from === null || $to === null) {
            return ['تاریخ نامعتبر است.', 'date'];
        }
        if ($refusal = PurchaseReport::orderRefusal($from, $to)) {
            return [$refusal, 'order'];
        }

        return [$from, $to->copy()->endOfDay()];
    }

    private function csvLink(Tenant $tenant, BotUser $user, Carbon $from, Carbon $to): string
    {
        return URL::temporarySignedRoute(
            'miniapp.purchaseReportCsv',
            now()->addMinutes(self::CSV_LINK_MINUTES),
            ['slug' => $tenant->slug, 'from' => PurchaseReport::key($from), 'to' => PurchaseReport::key($to), 'u' => $user->id],
            absolute: false,
        );
    }

    /**
     * The report as a CSV download, through a signed GET.
     *
     * A file the webview opens cannot carry initData, so it is authorised the way ticketFile() is: the
     * signature proves the link was minted for THIS customer by an authenticated call, and everything
     * else is re-checked here — the shop still offers the app, the customer is not banned or
     * phone-locked, and the rows are PurchaseReport's, scoped by tenant and customer, never by an id
     * in the URL. Same content as the bot's file: BOM first, capped at FILE_LIMIT rows.
     */
    public function purchaseReportCsv(Request $request, string $slug, string $from, string $to): Response|JsonResponse
    {
        if (! $request->hasValidSignature(false)) {
            return response()->json(['error' => 'لینک نامعتبر یا منقضی است.'], 403);
        }
        $tenant = Tenant::where('slug', $slug)->first();
        if (! $tenant || ! $tenant->isOperational() || ! MiniApp::offered($tenant)) {
            return response()->json(['error' => 'یافت نشد.'], 404);
        }
        $user = BotUser::where('tenant_id', $tenant->id)->find((int) $request->query('u'));
        if (! $user || $user->is_banned || PhoneGate::lockedFor($tenant, $user)) {
            return response()->json(['error' => 'دسترسی ندارید.'], 403);
        }

        $start = PurchaseReport::fromKey($from);
        $end = PurchaseReport::fromKey($to);
        if ($start === null || $end === null || PurchaseReport::orderRefusal($start, $end) !== null) {
            return response()->json(['error' => 'بازهٔ نامعتبر.'], 422);
        }
        $end = $end->copy()->endOfDay();
        if (PurchaseReport::query($user, $start, $end)->doesntExist()) {
            return response()->json(['error' => 'در این بازه خریدی نیست.'], 404);
        }

        return response(PurchaseReport::csv($user, $start, $end), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="purchases-'.$from.'-'.$to.'.csv"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
