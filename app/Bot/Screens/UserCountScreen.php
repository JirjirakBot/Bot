<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PricingService;
use App\Services\Provisioning\ProvisioningService;
use App\Support\CategoryTree;
use App\Support\CustomerNotice;
use App\Support\CustomServiceLimits;
use App\Support\CustomServiceName;
use App\Support\InvoiceView;
use App\Support\Num;
use App\Support\OrderPricing;
use App\Support\Pager;
use App\Support\PaymentKeyboard;
use App\Support\Ui;
use App\Support\UserCount;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «👥 تعداد کاربر» — all three sides of it: the seller deciding where it is offered, the customer
 * choosing a count on a plan's invoice, and an admin setting one service's count by hand.
 *
 * The rule (who may be offered what, at what price) lives in Support\UserCount; the custom-build
 * step lives with the rest of that wizard in CustomServiceScreen. This is the rule with buttons on it.
 */
class UserCountScreen extends BotScreen
{
    private const PLANS_PER_PAGE = 10;

    // ── the seller ──────────────────────────────────────────────────────────────────────────

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $s = UserCount::settings($context->tenant);
        $range = UserCount::range($context->tenant);
        $per = UserCount::perUser($context->tenant);
        $name = CustomServiceName::of($context->tenant);

        $kb = new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton(
                ($s['custom'] ? '🟢' : '🔴').' پرسیدن در «'.Ui::label($name, 24).'»',
                callback_data: 'ucntcustom',
                style: $s['custom'] ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))
            ->addRow(new InlineKeyboardButton(
                ($s['buy'] ? '🟢' : '🔴').' روی فاکتور همهٔ پلن‌ها',
                callback_data: 'ucntbuy',
                style: $s['buy'] ? Ui::CONFIRM : Ui::DESTRUCTIVE,
            ))
            ->addRow(new InlineKeyboardButton(
                '📦 پلن‌های انتخابی ('.Num::persian((string) count($s['plans'])).')',
                callback_data: 'ucntplans:0',
            ))
            ->addRow(new InlineKeyboardButton('👥 کاربر اضافه بعد از خرید', callback_data: 'ucntafter'))
            ->addRow(new InlineKeyboardButton('📏 محدودهٔ تعداد کاربر', callback_data: 'cslimits'))
            ->addRow(new InlineKeyboardButton('👤 قیمت هر کاربر اضافه: '.Ui::toman($per), callback_data: 'setval:price_per_user'))
            ->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:tiers'));

        $context->bot->editMessageText(
            text: Ui::screen('👥 تعداد کاربر هنگام خرید',
                'مشتری هنگام خرید خودش انتخاب می‌کند سرویس چند کاربر (دستگاه هم‌زمان) داشته باشد.',
                '',
                Ui::field('📏', 'محدودهٔ مجاز', CustomServiceLimits::usersRange(['min_users' => $range['min'], 'max_users' => $range['max']])),
                Ui::field('🎁', 'کاربرِ شاملِ قیمت در «'.$name.'»', Num::persian((string) $range['base'])),
                Ui::field('👤', 'هر کاربر اضافه', Ui::toman($per)),
                '',
                'ℹ️ روی پلن‌ها، تعداد پایه همان «حداکثر اتصال هم‌زمان» خود پلن است و هر کاربر بیشتر، قیمت بالا را اضافه می‌کند.',
                'ℹ️ فقط روی سرورهایی پرسیده می‌شود که پنلشان محدودیت کاربر را اجرا می‌کند؛ روی بقیه گزینه‌ای نمایش داده نمی‌شود.',
                'ℹ️ تعداد انتخاب‌شده با تمدید حفظ می‌شود و دوباره هزینه نمی‌گیرد — مثل «خرید کاربر اضافه».',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `ucntcustom` / `ucntbuy` — flip one switch. */
    public function toggle(BotContext $context, string $which): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        if (! in_array($which, ['custom', 'buy'], true)) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $now = ! UserCount::settings($context->tenant)[$which];
        UserCount::save($context->tenant, [$which => $now]);
        AuditLog::record($context->tenant->id, 'user_count.toggled', $context->telegramId(), $context->tenant, [$which => $now]);

        $context->bot->answerCallbackQuery(text: $now ? 'روشن شد ✅' : 'خاموش شد');
        $this->index($context);
    }

    /** `ucntplans:{page}` — every plan the chooser could apply to, each with its own switch. */
    public function plans(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $query = $this->plansQuery($context);
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total, self::PLANS_PER_PAGE);
        $on = UserCount::settings($context->tenant);

        $kb = new InlineKeyboardMarkup;
        foreach ($query->skip(Pager::offset($page, self::PLANS_PER_PAGE))->take(self::PLANS_PER_PAGE)->get() as $plan) {
            $enabled = $on['buy'] || in_array((int) $plan->id, $on['plans'], true);
            $kb->addRow(new InlineKeyboardButton(
                ($enabled ? '🟢 ' : '🔴 ').Ui::label($plan->name, 30).' · '.Num::persian((string) (int) $plan->ip_limit).' کاربر',
                callback_data: "ucntplan:{$plan->id}:{$page}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "ucntplans:{$p}", self::PLANS_PER_PAGE);
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: 'admin:usercount'));

        $context->bot->editMessageText(
            text: Ui::screen('📦 پلن‌های انتخاب تعداد کاربر',
                $total === 0
                    ? 'هیچ پلنی با «حداکثر اتصال هم‌زمان» محدود ندارید؛ این گزینه فقط روی چنین پلن‌هایی معنا دارد.'
                    : 'روی هر پلن بزنید تا انتخاب تعداد کاربر روی فاکتورش روشن یا خاموش شود.',
                $on['buy'] ? '⚠️ «روی فاکتور همهٔ پلن‌ها» روشن است، پس همه روشن‌اند؛ این فهرست وقتی به کار می‌آید که آن کلید خاموش باشد.' : '',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `ucntplan:{planId}:{page}` — one plan in or out. */
    public function togglePlan(BotContext $context, int $planId, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $plan = $this->plansQuery($context)->whereKey($planId)->first();
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $now = UserCount::togglePlan($context->tenant, (int) $plan->id);
        AuditLog::record($context->tenant->id, 'user_count.plan_toggled', $context->telegramId(), $plan, ['enabled' => $now]);
        $context->bot->answerCallbackQuery(text: $now ? 'روی این پلن روشن شد ✅' : 'روی این پلن خاموش شد');
        $this->plans($context, $page);
    }

    // ── the seller, after the purchase ──────────────────────────────────────────────────────

    /** `ucntafter` — «👥 کاربر اضافه» on running services: everywhere, on picked plans, or off. */
    public function after(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $s = UserCount::settings($context->tenant);
        $per = UserCount::perUser($context->tenant);
        $picked = $s['after'] === UserCount::AFTER_PICKED;
        // Counted against what still exists: a deleted plan leaves its id in the list.
        $plans = $this->plansQuery($context)->whereKey($s['after_plans'])->count();
        $cats = count(array_intersect($s['after_cats'], array_map(fn (array $row) => (int) $row[0]->id, $this->afterCategoryRows($context))));

        $kb = new InlineKeyboardMarkup;
        foreach ([
            UserCount::AFTER_ALL => 'همهٔ سرویس‌های دارای سقف کاربر',
            UserCount::AFTER_PICKED => 'فقط دسته‌ها و پلن‌های انتخابی',
            UserCount::AFTER_OFF => 'خاموش',
        ] as $mode => $label) {
            $kb->addRow(new InlineKeyboardButton(($s['after'] === $mode ? '✅ ' : '').$label, callback_data: "ucntafter:{$mode}"));
        }
        if ($picked) {
            $kb->addRow(
                new InlineKeyboardButton('🗂 دسته‌ها ('.Num::persian((string) $cats).')', callback_data: 'ucntac:0'),
                new InlineKeyboardButton('📦 پلن‌ها ('.Num::persian((string) $plans).')', callback_data: 'ucntap:0'),
            );
        }
        $kb->addRow(new InlineKeyboardButton('👤 قیمت هر کاربر اضافه: '.Ui::toman($per), callback_data: 'setval:price_per_user'))
            ->addRow(new InlineKeyboardButton('🔙 تعداد کاربر', callback_data: 'admin:usercount'));

        $context->bot->editMessageText(
            text: Ui::screen('👥 کاربر اضافه بعد از خرید',
                'مشتری از صفحهٔ سرویس خودش، با دکمهٔ «👥 کاربر اضافه»، تعداد کاربر سرویس فعالش را بیشتر می‌کند.',
                '',
                Ui::field('👤', 'هر کاربر اضافه', Ui::toman($per)),
                match (true) {
                    $s['after'] === UserCount::AFTER_OFF => '',
                    $per <= 0 => '⚠️ قیمت هر کاربر اضافه تعیین نشده؛ تا قیمت نگذارید این دکمه به هیچ مشتری نشان داده نمی‌شود.',
                    $picked && $plans + $cats === 0 => '⚠️ هنوز دسته یا پلنی انتخاب نکرده‌اید؛ دکمه به هیچ مشتری نشان داده نمی‌شود.',
                    default => '',
                },
                '',
                'ℹ️ فقط سرویسی این دکمه را دارد که «حداکثر اتصال هم‌زمان» محدود داشته باشد و پنلش آن را اجرا کند. سرویسی که سقف کاربر ندارد، چیزی برای اضافه کردن ندارد.',
                $picked ? 'ℹ️ اکانت تست و «سرویس دلخواه» پلن ندارند، پس در حالت انتخابی این دکمه را ندارند.' : '',
                'ℹ️ کاربر اضافه یک بار پرداخت می‌شود و با تمدید سرویس می‌ماند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `ucntafter:{all|picked|off}` */
    public function setAfter(BotContext $context, string $mode): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        if (in_array($mode, UserCount::AFTER_MODES, true) && UserCount::settings($context->tenant)['after'] !== $mode) {
            UserCount::save($context->tenant, ['after' => $mode]);
            AuditLog::record($context->tenant->id, 'user_count.after_changed', $context->telegramId(), $context->tenant, ['after' => $mode]);
        }
        $this->after($context);
    }

    /** `ucntap:{page}` — the plans with a finite count, each in or out. */
    public function afterPlans(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $query = $this->plansQuery($context)->with('category');
        $total = (clone $query)->count();
        $page = Pager::clamp($page, $total, self::PLANS_PER_PAGE);
        $s = UserCount::settings($context->tenant);
        $covered = CategoryTree::withDescendants($s['after_cats'], CategoryTree::parents((int) $context->tenant->id));

        $kb = new InlineKeyboardMarkup;
        foreach ($query->skip(Pager::offset($page, self::PLANS_PER_PAGE))->take(self::PLANS_PER_PAGE)->get() as $plan) {
            $mark = in_array((int) $plan->id, $s['after_plans'], true) ? '🟢 ' : (in_array((int) $plan->category_id, $covered, true) ? '🗂 ' : '🔴 ');
            $kb->addRow(new InlineKeyboardButton(
                $mark.Ui::label($plan->name, 24).($plan->category ? ' · '.Ui::label($plan->category->name, 14) : '').' · '.Num::persian((string) (int) $plan->ip_limit).' کاربر',
                callback_data: "ucntapt:{$plan->id}:{$page}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "ucntap:{$p}", self::PLANS_PER_PAGE);
        $kb->addRow(new InlineKeyboardButton('🔙 کاربر اضافه بعد از خرید', callback_data: 'ucntafter'));

        $context->bot->editMessageText(
            text: Ui::screen('📦 پلن‌های دارای «کاربر اضافه»',
                $total === 0
                    ? 'هیچ پلنی با «حداکثر اتصال هم‌زمان» محدود ندارید. اول روی صفحهٔ پلن، «🔌 اتصال هم‌زمان» را تعیین کنید.'
                    : 'روی هر پلن بزنید تا روشن یا خاموش شود.',
                $covered !== [] ? '🗂 یعنی این پلن از راه دسته‌اش روشن است.' : '',
                $total > 0 ? 'ℹ️ پلنی که در این فهرست نیست، سقف کاربر ندارد.' : '',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `ucntapt:{planId}:{page}` */
    public function toggleAfterPlan(BotContext $context, int $planId, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $plan = $this->plansQuery($context)->whereKey($planId)->first();
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد یا دیگر سقف کاربر ندارد.', show_alert: true);

            return;
        }
        $now = UserCount::toggleAfter($context->tenant, 'after_plans', (int) $plan->id);
        AuditLog::record($context->tenant->id, 'user_count.after_plan_toggled', $context->telegramId(), $plan, ['enabled' => $now]);
        $this->afterPlans($context, $page);
    }

    /** `ucntac:{page}` — the categories holding such a plan at any depth; one switch covers all inside. */
    public function afterCategories(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $rows = $this->afterCategoryRows($context);
        $page = Pager::clamp($page, count($rows), self::PLANS_PER_PAGE);
        $s = UserCount::settings($context->tenant);
        $covered = CategoryTree::withDescendants($s['after_cats'], CategoryTree::parents((int) $context->tenant->id));

        $kb = new InlineKeyboardMarkup;
        foreach (array_slice($rows, Pager::offset($page, self::PLANS_PER_PAGE), self::PLANS_PER_PAGE) as [$category, $nested]) {
            $mark = in_array((int) $category->id, $s['after_cats'], true) ? '🟢 ' : (in_array((int) $category->id, $covered, true) ? '🗂 ' : '🔴 ');
            $kb->addRow(new InlineKeyboardButton(
                ($nested ? '↳ ' : '').$mark.Ui::label($category->name, 30),
                callback_data: "ucntact:{$category->id}:{$page}",
            ));
        }
        Pager::addNav($kb, count($rows), $page, fn (int $p) => "ucntac:{$p}", self::PLANS_PER_PAGE);
        $kb->addRow(new InlineKeyboardButton('🔙 کاربر اضافه بعد از خرید', callback_data: 'ucntafter'));

        $context->bot->editMessageText(
            text: Ui::screen('🗂 دسته‌های دارای «کاربر اضافه»',
                $rows === []
                    ? 'هیچ دسته‌ای پلنی با «حداکثر اتصال هم‌زمان» محدود ندارد. اول روی صفحهٔ پلن، «🔌 اتصال هم‌زمان» را تعیین کنید.'
                    : 'روی هر دسته بزنید تا همهٔ پلن‌های محدود داخلش، حتی پلن‌هایی که بعداً می‌سازید، روشن یا خاموش شوند.',
                $rows !== [] && count($covered) > count($s['after_cats']) ? '🗂 یعنی از راه دستهٔ بالاترش روشن است.' : '',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** `ucntact:{categoryId}:{page}` */
    public function toggleAfterCategory(BotContext $context, int $categoryId, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $row = array_find($this->afterCategoryRows($context), fn (array $r) => (int) $r[0]->id === $categoryId);
        if ($row === null) {
            $context->bot->answerCallbackQuery(text: 'این دسته پیدا نشد یا دیگر پلنی با سقف کاربر ندارد.', show_alert: true);

            return;
        }
        $now = UserCount::toggleAfter($context->tenant, 'after_cats', $categoryId);
        AuditLog::record($context->tenant->id, 'user_count.after_category_toggled', $context->telegramId(), $row[0], ['enabled' => $now]);
        $this->afterCategories($context, $page);
    }

    /**
     * Categories with a finite-count plan in them or below them, in tree order.
     *
     * @return list<array{0:Category,1:bool}>
     */
    private function afterCategoryRows(BotContext $context): array
    {
        $parents = CategoryTree::parents((int) $context->tenant->id);
        $wanted = [];
        foreach ($this->plansQuery($context)->whereNotNull('category_id')->pluck('category_id')->unique() as $id) {
            $wanted += array_fill_keys(CategoryTree::path((int) $id, $parents), true);
        }

        return $wanted === [] ? [] : CategoryTree::rows(
            Category::where('tenant_id', $context->tenant->id)->whereKey(array_keys($wanted))->orderBy('sort_order')->orderBy('id')->get(),
        );
    }

    /** Plans that have a finite count to start from — the only ones the chooser can apply to. */
    private function plansQuery(BotContext $context)
    {
        return Plan::where('tenant_id', $context->tenant->id)
            ->where('is_manual', false)
            ->where('ip_limit', '>', 0)
            ->orderBy('sort_order')->orderBy('id');
    }

    // ── the customer, on a plan's invoice ───────────────────────────────────────────────────

    /** `ousers:{orderId}` — the counts on offer, each with what it adds to the invoice. */
    public function pick(BotContext $context, int $orderId): void
    {
        [$order, $choice] = $this->choosable($context, $orderId);
        if (! $order) {
            return;
        }

        $current = UserCount::chosen($order) ?? $choice['base'];
        $buttons = [];
        foreach (UserCount::choices($choice['base'], $choice['max']) as $n) {
            $add = ($n - $choice['base']) * $choice['per'];
            $buttons[] = new InlineKeyboardButton(
                ($n === $current ? '✅ ' : '').Num::persian((string) $n).($add > 0 ? ' (+'.number_format($add).')' : ''),
                callback_data: "ouset:{$order->id}:{$n}",
            );
        }
        $kb = new InlineKeyboardMarkup;
        foreach (array_chunk($buttons, 3) as $row) {
            $kb->addRow(...$row);
        }
        $kb->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: "orderback:{$order->id}"));

        $context->bot->editMessageText(
            text: Ui::screen('👥 تعداد کاربر',
                'چند دستگاه هم‌زمان از این سرویس استفاده کنند؟',
                '',
                Ui::field('🎁', 'شامل قیمت پلن', Num::persian((string) $choice['base']).' کاربر'),
                Ui::field('👤', 'هر کاربر بیشتر', Ui::toman($choice['per'])),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * `ouset:{orderId}:{n}` — set the count and re-total the invoice.
     *
     * The charge for the previous choice is taken off exactly as it was added (it is stored on the
     * order), so re-picking never compounds, and the total goes through OrderPricing::reprice — the
     * same path every re-total uses — so a discount code already on the invoice is re-applied to
     * the new base instead of being silently dropped or computed off a stale one.
     */
    public function set(BotContext $context, int $orderId, int $users): void
    {
        [$order, $choice] = $this->choosable($context, $orderId);
        if (! $order) {
            return;
        }
        if ($users < $choice['base'] || $users > $choice['max']) {
            $context->bot->answerCallbackQuery(text: 'این تعداد در دسترس نیست؛ یکی از گزینه‌های روی صفحه را انتخاب کنید.', show_alert: true);

            return;
        }

        // The whole re-total runs under the order's lock, and is refused while a receipt is on it.
        // A card receipt (or a wallet TXID) filed against this invoice is money the customer says
        // they SENT for the old total; retiring it below would take it out of the review queue — the
        // reviewer's approval then finds nothing pending and the transfer is stranded. The receipt is
        // decided first, as ExemptCheckout and the free checkout already do. The lock also keeps a
        // count change from landing on an order an approval is flipping to paid at the same moment.
        $buyer = $context->user();
        $refusal = DB::transaction(function () use ($order, $choice, $users, $buyer): ?string {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending') {
                return 'این فاکتور دیگر باز نیست.';
            }
            if ($locked->payments()->awaitingReview()->exists()) {
                return 'رسید پرداخت شما برای این فاکتور در حال بررسی است؛ تا مشخص شدن نتیجه، تعداد کاربر قابل تغییر نیست.';
            }

            $meta = $locked->meta ?? [];
            $oldCharge = (int) ($meta['users_charge'] ?? 0);
            $oldList = (int) ($meta['users_list'] ?? 0);
            $extra = $users - $choice['base'];
            $list = $extra * $choice['per'];
            $charge = app(PricingService::class)->forBuyer($buyer, $list);

            $base = (int) ($meta['base_amount'] ?? $locked->amount) - $oldCharge + $charge;
            // The list price the invoice's «قیمت پلن» line reads moves by the same users, so a group or
            // reseller discount already shown stays the size it was rather than vanishing under them.
            if (is_array($meta['quote'] ?? null) && isset($meta['quote']['list'])) {
                $meta['quote']['list'] = max(0, (int) $meta['quote']['list'] - $oldList + $list);
            }
            if ($extra > 0) {
                $meta['ip_limit'] = $users;
                $meta['users_extra'] = $extra;
                $meta['users_charge'] = $charge;
                $meta['users_list'] = $list;
            } else {
                unset($meta['ip_limit'], $meta['users_extra'], $meta['users_charge'], $meta['users_list']);
            }

            $before = (int) $locked->amount;
            [$amount, $meta] = OrderPricing::reprice($locked, $base, $meta);
            $locked->update(['amount' => $amount, 'meta' => $meta]);
            // An invoice raised for the old total (a gateway link, a card transfer) asks for the wrong
            // figure now; retired, the next tap draws one at the real total.
            if ($amount !== $before) {
                OrderPricing::retirePendingPayments($locked);
            }

            return null;
        });
        if ($refusal !== null) {
            $context->bot->answerCallbackQuery(text: $refusal, show_alert: true);

            return;
        }

        $order->refresh();
        $context->bot->editMessageText(
            text: InvoiceView::text($order),
            reply_markup: PaymentKeyboard::forOrder($context->tenant, $order->id, (string) ($order->meta['payment_back'] ?? 'menu:buy')),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery(text: '👥 '.Num::persian((string) $users).' کاربر ✅');
    }

    /**
     * The caller's own pending order and the chooser it qualifies for — asked on the ACTION, not
     * only where the button is drawn: `ouset:` sits on the invoice for as long as the chat does, and
     * the seller can close the chooser, the plan's count can change, or the order can turn into a
     * gift in between.
     *
     * @return array{0:?Order,1:?array{base:int,max:int,per:int}}
     */
    private function choosable(BotContext $context, int $orderId): array
    {
        $order = Order::where('tenant_id', $context->tenant->id)
            ->where('bot_user_id', $context->user()->id)
            ->whereKey($orderId)
            ->where('status', 'pending')
            ->first();
        $choice = $order ? UserCount::planChoice($context->tenant, $order) : null;
        if (! $order || ! $choice) {
            $context->bot->answerCallbackQuery(text: 'انتخاب تعداد کاربر برای این فاکتور در دسترس نیست.', show_alert: true);

            return [null, null];
        }

        return [$order, $choice];
    }

    // ── an admin, on one service ────────────────────────────────────────────────────────────

    /** `asvcusers:{id}` — ask for the new count. Owner-scoped like every other action on the card. */
    public function askService(BotContext $context, int $accountId): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $account = $this->serviceFor($context, $accountId);
        if (! $account) {
            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, "asvcusers:{$account->id}");
        $context->bot->editMessageText(
            text: Ui::screen('👥 تعداد کاربر سرویس '.Ui::label($account->displayName(), 40),
                Ui::field('📌', 'الان', (int) ($account->ip_limit ?? 0) > 0 ? Num::persian((string) $account->ip_limit).' کاربر' : 'نامحدود'),
                '',
                'تعداد جدید را به عدد بفرستید (۱ تا ۱۰۰). روی پنل همان لحظه اعمال می‌شود و به مشتری خبر داده می‌شود.',
            ),
            reply_markup: $this->stepKeyboard($admin),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `asvcusers` (KEYED): the service is the payload, the count is the answer. */
    public function saveService(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, 'users')) {
            return;
        }
        $account = Account::where('tenant_id', $context->tenant->id)->with('panel')->find((int) $payload);
        if (! $account || ! $account->panel?->supportsIpLimit()) {
            $this->wizard->clear($admin);
            $context->bot->sendMessage(text: 'این سرویس پیدا نشد یا پنلش تعداد کاربر را پشتیبانی نمی‌کند.', reply_markup: $this->backTo('admin:users', '🔙 بازگشت'));

            return;
        }
        $n = Num::hasFraction($value) ? null : Num::wholeOrNull($value);
        if ($n === null || $n < 1 || $n > 100) {
            $this->reask($context, $admin, "asvcusers:{$account->id}", '❌ یک عدد صحیح بین ۱ تا ۱۰۰ بفرستید:');

            return;
        }

        $before = $account->ip_limit;
        try {
            $updated = app(ProvisioningService::class)->setIpLimit($account, $n);
        } catch (Throwable $e) {
            report($e);
            $this->wizard->arm($admin, "asvcusers:{$account->id}");
            $context->bot->sendMessage(text: '❌ پنل این تغییر را نپذیرفت. کمی بعد دوباره تلاش کنید.', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $this->wizard->clear($admin);
        if (! $updated) {
            $context->bot->sendMessage(text: 'این سرویس پنلی ندارد که بتوان تعداد کاربرش را تغییر داد.', reply_markup: $this->backTo("asvc:{$account->id}", '🔙 بازگشت'));

            return;
        }

        self::recordServiceLimit($context->tenant, $context->bot, (int) $admin->telegram_id, $updated, $before, $n);

        $context->bot->sendMessage(
            text: '✅ تعداد کاربر سرویس '.$updated->displayName().': '.Num::persian((string) $n),
            reply_markup: $this->backTo("asvc:{$account->id}", '🔙 بازگشت'),
        );
    }

    /**
     * Audit and announce a service's new user count — what follows a successful panel write, the bot's
     * wizard leaves the record and tells the customer the same sentence.
     */
    public static function recordServiceLimit(Tenant $tenant, ?Nutgram $bot, int $actorId, Account $updated, mixed $before, int $n): void
    {
        AuditLog::record($tenant->id, 'service.ip_limit_set', $actorId, $updated, [
            'before' => $before, 'after' => $n,
        ]);
        if ($bot !== null) {
            CustomerNotice::tell($bot, $updated->botUser, '👥 تعداد کاربر هم‌زمان سرویس '.$updated->displayName().' به '.Num::persian((string) $n).' تغییر کرد.');
        }
    }

    /** The service, scoped to this shop, on a panel that enforces the count — or null, having said so. */
    private function serviceFor(BotContext $context, int $accountId): ?Account
    {
        $account = Account::where('tenant_id', $context->tenant->id)->with('panel')->find($accountId);
        if (! $account) {
            $context->bot->answerCallbackQuery(text: 'این سرویس پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return null;
        }
        if (! $account->panel?->supportsIpLimit()) {
            $context->bot->answerCallbackQuery(text: 'پنل این سرویس محدودیت تعداد کاربر را اجرا نمی‌کند.', show_alert: true);

            return null;
        }

        return $account;
    }
}
