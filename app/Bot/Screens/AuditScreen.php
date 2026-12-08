<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Pager;
use App\Support\Ui;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📜 رویدادها» — the record the bot has always kept and never shown anybody.
 *
 * `AuditLog::record()` is called from 149 places: every price change, every wallet adjustment, every
 * plan deleted, every admin scope edited, every refund decided. The only thing that ever READ it was
 * the Filament web console — a surface most sellers never open, and one a scoped support agent has no
 * account for at all. So inside the bot, where the shop is actually run, «کیف پول این مشتری را کی
 * دستی شارژ کرد؟» had no answer, and for a shop with two or three admins that is the question that
 * ends partnerships.
 *
 * ── Read-only, and deliberately shallow ─────────────────────────────────────────────────────
 *
 * This is a feed, not a forensics tool: who, what, when, and which record — in the shop's own words.
 * It does not diff, does not export and does not undo. Anything that needs more than that is what
 * the web console is for; what was missing here was simply being able to LOOK.
 *
 * ── Who may read it ─────────────────────────────────────────────────────────────────────────
 *
 * Full admins only (`requireFullAdmin`), not a scope. A scoped agent seeing the finance trail would
 * be a way around the scope they were given — the log names amounts, customers and decisions from
 * every corner of the shop, so gating it by any single scope would leak the others.
 */
class AuditScreen extends BotScreen
{
    /**
     * Actions grouped the way an operator asks about them, not the way they are stored.
     *
     * The keys are prefixes because that is how the action names were already built — `expense.*`,
     * `menu.*`, `plan.*` — which is a piece of luck worth spending: a filter that matches on prefix
     * keeps working as new actions are recorded under an existing family.
     *
     * Each family is named up to and including its dot, so a family cannot swallow a neighbour that
     * merely starts with the same letters: a bare `account` also matched `accounting_period.*`, and
     * a month-end close showed up under «آدم‌ها». The few without a dot (`refund`, `expense`) are the
     * ones that genuinely have several spellings (`refund_request.`, `expense_category.`).
     *
     * @var array<string,array{label:string, prefixes:list<string>}>
     */
    private const FILTERS = [
        'all' => ['label' => '📜 همه', 'prefixes' => []],
        'money' => ['label' => '💰 پول', 'prefixes' => [
            'wallet.', 'refund', 'payment.', 'payment_cashback.', 'deposit.',
            'plans.bulk_price', 'plans.gb_price', 'plan.price_changed', 'order.', 'stars.',
            'price_floor.',
        ]],
        'catalog' => ['label' => '🗂 کاتالوگ', 'prefixes' => [
            'plan.', 'plans.', 'category.', 'panel.', 'panel_node.', 'price_floor.', 'manual_config.', 'provision.',
        ]],
        'people' => ['label' => '👥 آدم‌ها', 'prefixes' => [
            'user.', 'admins.', 'ticket.', 'reseller.', 'account.', 'service.', 'replacement.',
            'manual_config.', 'api_key.',
        ]],
    ];

    /** How an action reads to somebody who did not write the code that recorded it. */
    private const LABELS = [
        'ticket.assigned' => '🎫 واگذاری تیکت',
        'ticket.released' => '🔓 آزادسازی تیکت',
        'ticket.api_reply' => '🔌 پاسخ تیکت از API',
        'ticket.api_closed' => '🔌 بستن تیکت از API',
        'api_key.created' => '🔑 ساخت کلید API',
        'api_key.revoked' => '🗑 باطل کردن کلید API',
        'plans.bulk_price' => '💱 تغییر گروهی قیمت',
        'plans.gb_price' => '📏 قیمت‌گذاری گروهی بر اساس هر گیگ',
        'plans.bulk_toggle' => '🔁 فعال/غیرفعال گروهی پلن',
        'category.cloned' => '📋 کپی دسته',
        'account.imported' => '➕ افزودن سرویس قبلی',
        'admins.scopes' => '🛡 تغییر دسترسی ادمین',
        'admins.exemptions' => '🆓 تغییر معافیت ادمین',
        'reseller.exemptions' => '🆓 تغییر معافیت نماینده',
        'order.exempt' => '🆓 دریافت رایگان (معاف)',
        'order.exempt_trial' => '🆓 تست خارج از سهمیه (معاف)',
        'service.disruption_reported' => '⚠️ گزارش اختلال',
        'wallet.zeroed' => '🗑 صفر کردن کیف پول',
        'wallet.mass_credit' => '💸 افزایش گروهی کیف پول',
        'wallet.mass_debit' => '➖ کاهش گروهی کیف پول',
        'wallet.mass_zero' => '🗑 صفر کردن همگانی کیف پول',
    ];

    public function index(BotContext $context, int $page = 0, string $filter = 'all'): void
    {
        // Full admins only — see the class note. requireFullAdmin() draws its own refusal.
        if (! $this->requireFullAdmin($context)) {
            return;
        }

        $filter = isset(self::FILTERS[$filter]) ? $filter : 'all';
        $prefixes = self::FILTERS[$filter]['prefixes'];

        $query = AuditLog::where('tenant_id', $context->tenant->id)
            ->when($prefixes !== [], fn ($q) => $q->where(function ($q) use ($prefixes) {
                foreach ($prefixes as $prefix) {
                    $q->orWhere('action', 'like', $prefix.'%');
                }
            }));

        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total);
        $rows = $query->latest('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        // One lookup for the whole page rather than one per row: the actor is a Telegram id, and a
        // feed of eight rows is usually two or three people.
        $actors = BotUser::where('tenant_id', $context->tenant->id)
            ->whereIn('telegram_id', $rows->pluck('actor_id')->filter()->unique()->all())
            ->get()->keyBy('telegram_id');

        $lines = [];
        if ($rows->isEmpty()) {
            $lines[] = $filter === 'all'
                ? 'هنوز رویدادی ثبت نشده است.'
                : 'در این دسته رویدادی ثبت نشده است.';
        } else {
            foreach ($rows as $row) {
                $who = $this->actorLabel($row, $actors);
                $lines[] = $this->actionLabel((string) $row->action);
                $lines[] = '   👤 '.$who.' · 🗓 '.Jalali::dateTime($row->created_at);
                if (($subject = $this->subjectLabel($row)) !== null) {
                    $lines[] = '   '.$subject;
                }
            }
        }

        if (($nav = Pager::label($total, $page)) !== '' && $total > Pager::PER_PAGE) {
            $lines[] = '';
            $lines[] = "📄 {$nav}";
        }

        $kb = InlineKeyboardMarkup::make();
        Pager::addNav($kb, $total, $page, fn (int $p) => "audit:{$filter}:{$p}");

        $tabs = [];
        foreach (self::FILTERS as $key => $meta) {
            $tabs[] = InlineKeyboardButton::make(
                ($key === $filter ? '✅ ' : '').$meta['label'],
                callback_data: "audit:{$key}:0",
            );
        }
        foreach (array_chunk($tabs, 2) as $pair) {
            $kb->addRow(...$pair);
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:tools'));

        $context->bot->editMessageText(
            text: Ui::screen('📜 رویدادهای فروشگاه — '.self::FILTERS[$filter]['label'], ...$lines),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Who did it — by name when this shop has ever seen them, by id otherwise.
     *
     * `actor_id` is a Telegram id (see AuditLog::record), and an admin who has used the bot has a
     * BotUser row. One that does not is either the system (`null`) or somebody who has been removed
     * since — and the bare number is the honest answer there rather than a guess.
     *
     * @param  Collection<int, BotUser>  $actors
     */
    private function actorLabel(AuditLog $row, $actors): string
    {
        $id = (int) ($row->actor_id ?? 0);
        if ($id <= 0) {
            return 'سیستم';
        }

        $name = trim((string) ($actors->get($id)?->first_name ?? ''));

        return $name !== '' ? $name.' ('.$id.')' : (string) $id;
    }

    /** The action in Persian where it has a name, and its raw key where it does not. */
    private function actionLabel(string $action): string
    {
        return self::LABELS[$action] ?? '• '.$action;
    }

    /**
     * Which record it happened to, when the row names one.
     *
     * `subject_type` is a class name, which means nothing to a seller — the last segment is the
     * thing they recognise («Plan», «Account»), and the id is what makes it findable.
     */
    private function subjectLabel(AuditLog $row): ?string
    {
        $type = (string) ($row->subject_type ?? '');
        $id = (int) ($row->subject_id ?? 0);
        if ($type === '' || $id <= 0) {
            return null;
        }

        $model = class_basename($type);
        $names = [
            'Plan' => '📦 پلن', 'Account' => '🔑 سرویس', 'Panel' => '🖥 سرور', 'Ticket' => '🎫 تیکت',
            'BotUser' => '👤 مشتری', 'Order' => '🧾 سفارش', 'Category' => '📂 دسته', 'Tenant' => '🏪 فروشگاه',
        ];

        return ($names[$model] ?? $model).' #'.Num::persian((string) $id);
    }
}
