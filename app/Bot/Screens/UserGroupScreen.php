<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\PriceTier;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Support\AdminNav;
use App\Support\BankCards;
use App\Support\Num;
use App\Support\Pager;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Customer groups — a name and a discount.
 *
 * A group is how a shop says «my regulars pay less» without editing prices. Membership is set by
 * hand from the customer's screen.
 *
 * At most one group is the default, and the screen enforces that rather than trusting the data —
 * «somewhere» being ambiguous means a discount that depends on which row the database returned
 * first. None is a choice: deleting the default with its members sent to «بدون گروه» sends new
 * customers there too.
 */
class UserGroupScreen extends BotScreen
{
    /**
     * Change what a group takes off every price — the field that had no edit.
     *
     * It could be set once, in the ➕ wizard, and never again. That is not a missing nicety: the
     * percent applies to EVERY order a member places, forever, with no code entered and nothing on
     * the invoice naming it, and the default group is joined automatically by every new customer. A
     * shop that typed 15 while making its first group was charging 15% less than its own catalogue
     * with no way back except deleting the group — which drops every member out of it.
     */
    public function askDiscount(BotContext $context, int $groupId): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $group = UserGroup::where('tenant_id', $context->tenant->id)->find($groupId);
        if (! $group) {
            $context->bot->answerCallbackQuery(text: 'گروه یافت نشد.', show_alert: true);

            return;
        }

        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "ugdisc:{$groupId}"])]);

        $context->bot->editMessageText(
            text: "٪ تخفیف گروه «{$group->name}»\n".Ui::RULE."\n"
                ."درصد فعلی: {$group->discount_percent}٪\n\n"
                ."عدد جدید را بفرستید (۰ تا ۱۰۰). با ۰ تخفیف این گروه برداشته می‌شود.\n\n"
                .'ℹ️ این درصد خودکار از مبلغ همهٔ سفارش‌های اعضای این گروه کم می‌شود؛ مشتری کد تخفیف نمی‌زند.'
                .($group->is_default ? "\n⭐ این گروه پیش‌فرض است، پس هر مشتری تازه عضو آن می‌شود و این تخفیف را می‌گیرد." : ''),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    public function saveDiscountPercent(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $group = UserGroup::where('tenant_id', $context->tenant->id)->find((int) $payload);
        if (! $group) {
            $context->bot->sendMessage(text: 'گروه یافت نشد.', reply_markup: $this->backTo('admin:groups'));

            return;
        }

        $digits = preg_replace('/\D+/', '', Num::normalize(trim($value)));
        if ($digits === '') {
            $this->reask($context, $admin, "ugdisc:{$payload}", 'عدد نامعتبر است. یک عدد بین ۰ تا ۱۰۰ بفرستید:');

            return;
        }

        $pct = max(0, min(100, (int) $digits));
        $group->update(['discount_percent' => $pct]);

        $context->bot->sendMessage(
            text: "✅ تخفیف گروه «{$group->name}» روی {$pct}٪ تنظیم شد."
                .($pct === 0
                    ? "\nاز این پس اعضای این گروه قیمت کامل را می‌پردازند."
                    : "\n".$group->users()->count().' مشتری در این گروه هستند و مبلغ سفارش‌هایشان '.$pct.'٪ کمتر حساب می‌شود.'),
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('👥 گروه‌های کاربری', callback_data: 'admin:groups')),
        );
    }

    /**
     * Four buttons a group (percent, prices, default, delete), so the list is PAGED: at twenty
     * groups the keyboard passed Telegram's hundred-button cap and the whole screen was refused —
     * the seller who had made the most groups was the one who could no longer open any of them.
     */
    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }

        $all = UserGroup::where('tenant_id', $context->tenant->id);
        $total = (clone $all)->count();
        $page = Pager::clamp($page, $total);
        $groups = (clone $all)->withCount('users')->orderBy('sort_order')->orderBy('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($groups as $g) {
            $star = $g->is_default ? '⭐ ' : '';
            $label = "{$star}{$g->name} · {$g->discount_percent}٪ · {$g->users_count}👤";
            // The row itself now opens the percent — the field this screen is mostly about, and the
            // one a seller comes here to change. It used to open the DELETE confirmation, which is a
            // strange thing for a group's own name to do and left the discount uneditable.
            $kb->addRow(
                InlineKeyboardButton::make($label, callback_data: "ugdisc:{$g->id}"),
                InlineKeyboardButton::make('💰 قیمت پلن‌ها', callback_data: "ugpr:{$g->id}"),
            );
            // Paired on one row on purpose: this is a LIST, and giving every group three rows
            // would push a handful of groups off-screen. Safe against mis-taps because 🗑 opens
            // a confirmation screen (ugdelask) rather than deleting outright.
            $row = [];
            if (! $g->is_default) {
                $row[] = InlineKeyboardButton::make('⭐ پیش‌فرض', callback_data: "ugdefault:{$g->id}");
            }
            $row[] = InlineKeyboardButton::make('🗑 حذف', callback_data: "ugdelask:{$g->id}", style: Ui::DESTRUCTIVE);
            $kb->addRow(...$row);
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "ugpage:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('➕ گروه جدید', callback_data: 'ugadd'));
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:people'));

        // The default group's percent, spelled out. This screen showed «⭐ عباس · ۱۵٪ · ۲۰👤» and
        // that line is technically the whole story — but nobody read it as «every price in my shop
        // is 15% lower than the number on the button», which is what it means, so it arrived as a
        // bug report about mysterious discounts instead. Said in words, at the top, with the way out.
        // Asked of every group, not this page's: the warning is about the whole shop's prices.
        $default = UserGroup::where('tenant_id', $context->tenant->id)->where('is_default', true)->orderBy('id')->first();
        $auto = ($default && (int) $default->discount_percent > 0)
            ? "\n\n⚠️ گروه پیش‌فرض «{$default->name}» {$default->discount_percent}٪ تخفیف دارد: هر مشتری تازه خودکار عضو آن می‌شود، "
                ."پس مبلغ سفارش همهٔ آن‌ها {$default->discount_percent}٪ کمتر از قیمت پلن حساب می‌شود — بدون هیچ کد تخفیفی.\n"
                .'برای برداشتنش، روی نام گروه بزنید و درصد را ۰ کنید.'
            : '';

        $text = "👥 گروه‌های کاربری\n━━━━━━━━━━━━━━\n"
            .($total === 0
                ? "هنوز گروهی نساخته‌اید.\nگروه پیش‌فرض به کاربران جدید تخصیص می‌یابد و می‌توانید تخفیف گروهی تعریف کنید."
                : "⭐ = گروه پیش‌فرض · ٪ = تخفیف گروهی · 🏅 = آستانه ارتقای خودکار · 👤 = اعضا\n\n"
                    ."برای تغییر درصد تخفیف هر گروه، روی نام آن بزنید.\n"
                    ."💰 = قیمت اختصاصی هر پلن برای آن گروه (به‌جای درصد).\n\n"
                    .'گروهی که آستانهٔ خرید دارد، به‌صورت خودکار به مشتریانی داده می‌شود که مجموع خریدشان از آن عدد بگذرد (سطح هرگز پایین نمی‌آید).'
                    .$auto
                    .($total > Pager::PER_PAGE ? "\n\n📄 ".Pager::label($total, $page) : ''));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function create(BotContext $context): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['group_wizard' => []])]);
        $this->ask(
            $context, $user->fresh() ?? $user, 'groupname', "👥 گروه جدید\nنام گروه را ارسال کنید (مثلاً: مشتریان ویژه):", 1, 2, edit: true);
    }

    public function saveName(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $name = trim($input);
        if ($name === '') {
            $this->wizard->arm($admin, 'groupname');
            $context->bot->sendMessage(text: 'نام خالی است. یک نام معتبر ارسال کنید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['group_wizard' => ['name' => Ui::label($name)]])]);
        $this->ask(
            $context, $admin->fresh() ?? $admin, 'groupdisc', "👥 گروه جدید\nنام: {$name}\n\nدرصد تخفیف گروهی را ارسال کنید (۰ تا ۱۰۰، برای بدون تخفیف ۰):", 2, 2);
    }

    public function saveDiscount(BotContext $context, BotUser $admin, string $input): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $name = (string) ($admin->meta['group_wizard']['name'] ?? '');
        if ($name === '') {
            $context->bot->sendMessage(text: 'نشست منقضی شد. دوباره از «👥 گروه‌های کاربری» شروع کنید.', reply_markup: AdminNav::toRoot());

            return;
        }
        $pct = max(0, min(100, (int) preg_replace('/\D+/', '', Num::normalize($input))));

        $isFirst = ! UserGroup::where('tenant_id', $context->tenant->id)->exists();
        UserGroup::create([
            'tenant_id' => $context->tenant->id,
            'name' => $name,
            'discount_percent' => $pct,
            'is_default' => $isFirst, // first group becomes the default automatically
        ]);

        $meta = $admin->meta ?? [];
        unset($meta['group_wizard']);
        $admin->update(['meta' => $meta]);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('👥 گروه‌های کاربری', callback_data: 'admin:groups'))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'));
        $context->bot->sendMessage(text: "✅ گروه «{$name}» با تخفیف {$pct}٪ ساخته شد.".($isFirst ? "\n⭐ به‌عنوان گروه پیش‌فرض تنظیم شد." : ''), reply_markup: $kb);
    }

    public function setDefault(BotContext $context, int $groupId): void
    {
        if (! $this->requireAdmin($context, 'users')) {
            return;
        }
        $group = UserGroup::where('tenant_id', $context->tenant->id)->find($groupId);
        if (! $group) {
            $context->bot->answerCallbackQuery(text: 'این گروه پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }
        UserGroup::where('tenant_id', $context->tenant->id)->update(['is_default' => false]);
        $group->update(['is_default' => true]);
        $context->bot->answerCallbackQuery(text: "«{$group->name}» گروه پیش‌فرض شد ⭐");
        $this->index($context);
    }

    /**
     * «🗑 حذف» — where the members go, and what follows them, before anything is deleted.
     *
     * Every FK to a group is nullOnDelete, which reads as harmless and is not: a code
     * fenced to the group and its price tiers fell open to EVERY customer when the group went, and
     * its panel hides and bank cards kept pointing at a dead id. So the seller picks a destination,
     * and this screen counts what moves with it.
     */
    public function confirmDelete(BotContext $context, int $groupId): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $tenantId = $context->tenant->id;
        $group = UserGroup::where('tenant_id', $tenantId)->withCount(['users', 'planPrices'])->find($groupId);
        if (! $group) {
            $context->bot->answerCallbackQuery(text: 'این گروه پیدا نشد؛ ممکن است حذف شده باشد.');

            return;
        }
        // shortcut: the first 90 groups only (Telegram's 100-button cap); page it if a shop ever has more.
        $others = UserGroup::where('tenant_id', $tenantId)->whereKeyNot($group->id)
            ->orderBy('sort_order')->orderBy('id')->limit(90)->get();

        $codes = DiscountCode::where('tenant_id', $tenantId)->where('group_id', $group->id);
        $effects = array_filter([
            [$codes->count(), 'کد تخفیف مخصوص این گروه', 'مخصوص گروه مقصد می‌شوند', 'غیرفعال می‌شوند (برای همه باز نمی‌شوند)'],
            [PriceTier::where('tenant_id', $tenantId)->where('group_id', $group->id)->count(), 'پلهٔ قیمت پلکانی', 'به گروه مقصد می‌رسند (پله‌ای که مقصد خودش دارد، می‌ماند)', 'حذف می‌شوند'],
            [count(array_filter(BankCards::of($context->tenant), fn (array $c) => (int) ($c['group_id'] ?? 0) === $group->id)), 'کارت بانکی این گروه', 'کارت گروه مقصد می‌شوند', 'کارت عمومی می‌شوند'],
        ], fn (array $e) => $e[0] > 0);
        $list = fn (int $col) => implode('', array_map(fn (array $e) => "\n▫️ {$e[0]} {$e[1]}: {$e[$col]}", $effects));

        $text = "🗑 حذف گروه «{$group->name}»\n".Ui::RULE."\n"
            ."👤 {$group->users_count} عضو این گروه به کدام گروه منتقل شوند؟"
            .($effects !== [] && $others->isNotEmpty() ? "\n\n↪️ با انتقال به گروه دیگر:".$list(2) : '')
            .($effects !== [] ? "\n\n➖ با «بدون گروه»:".$list(3) : '')
            .($group->plan_prices_count > 0 ? "\n\n⚠️ {$group->plan_prices_count} قیمت اختصاصی پلن این گروه در هر دو حالت پاک می‌شود." : '')
            .($group->is_default ? "\n\n⭐ این گروه پیش‌فرض است: گروه مقصد پیش‌فرض می‌شود؛ با «بدون گروه» مشتری تازه در هیچ گروهی قرار نمی‌گیرد." : '');

        $kb = InlineKeyboardMarkup::make();
        foreach ($others as $other) {
            $kb->addRow(InlineKeyboardButton::make('↪️ انتقال به «'.Ui::label((string) $other->name, 30).'» و حذف', callback_data: "ugdel:{$group->id}:{$other->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('➖ بدون گروه و حذف', callback_data: "ugdel:{$group->id}:0", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:groups'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** `$targetId` 0 is «بدون گروه». */
    public function delete(BotContext $context, int $groupId, int $targetId): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $tenantId = $context->tenant->id;
        $group = UserGroup::where('tenant_id', $tenantId)->find($groupId);
        // A destination from callback data is never taken on trust, and one deleted since the screen
        // was drawn refuses the delete rather than quietly becoming «بدون گروه».
        $target = $targetId > 0 ? UserGroup::where('tenant_id', $tenantId)->whereKeyNot($groupId)->find($targetId) : null;
        if (! $group || ($targetId > 0 && ! $target)) {
            $context->bot->answerCallbackQuery(text: 'این گروه پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $moved = DB::transaction(fn () => $this->dissolve($context->tenant, $group, $target));

        $context->bot->answerCallbackQuery(text: $target
            ? "گروه حذف شد؛ {$moved} عضو به «{$target->name}» منتقل شدند."
            : "گروه حذف شد؛ {$moved} عضو بدون گروه شدند.");
        $this->index($context);
    }

    /**
     * Everything that names the group goes to `$target` — or, with no target, is closed, never opened
     * to everyone (which is what the FKs' nullOnDelete would do). Returns how many members moved.
     */
    private function dissolve(Tenant $tenant, UserGroup $group, ?UserGroup $target): int
    {
        $to = $target?->id;
        $moved = BotUser::where('tenant_id', $tenant->id)->where('group_id', $group->id)->update(['group_id' => $to]);

        $codes = DiscountCode::where('tenant_id', $tenant->id)->where('group_id', $group->id);
        if ($to) {
            $codes->update(['group_id' => $to]);
        } else {
            $codes->update(['group_id' => null, 'is_active' => false]);
        }

        $tiers = PriceTier::where('tenant_id', $tenant->id)->where('group_id', $group->id);
        if ($to) {
            // A step the destination already prices keeps its own: two tiers on one step would make
            // the price depend on which row the database returned first.
            $taken = PriceTier::where('tenant_id', $tenant->id)->where('group_id', $to)->get()
                ->map(fn (PriceTier $t) => $t->panel_type.'|'.$t->min_gb)->all();
            foreach ($tiers->get() as $tier) {
                in_array($tier->panel_type.'|'.$tier->min_gb, $taken, true) ? $tier->delete() : $tier->update(['group_id' => $to]);
            }
        } else {
            $tiers->delete();
        }

        BankCards::change($tenant, function (array &$cards) use ($group, $to): void {
            foreach ($cards as $i => $card) {
                if ((int) ($card['group_id'] ?? 0) !== $group->id) {
                    continue;
                }
                if ($to) {
                    $cards[$i]['group_id'] = $to;
                } else {
                    unset($cards[$i]['group_id']);
                }
            }
        });

        // The star follows the members: new customers land where the old ones were sent.
        if ($group->is_default) {
            $target?->update(['is_default' => true]);
        }
        $group->delete(); // plan_group_prices cascade with it

        return $moved;
    }

    // ── «💰 قیمت اختصاصی پلن‌ها» ────────────────────────────────────────────────────────────

    /**
     * The plans this group pays its own typed price for — list, ✏️ edit, 🗑 delete, ➕ add.
     *
     * A row here REPLACES the group's percent for that plan; it does not stack with it. Said on the
     * screen, because «VIP ۱۵٪» plus «VIP ۱۸۰٬۰۰۰» reads as two discounts to anybody who has not been
     * told otherwise.
     */
    public function prices(BotContext $context, int $groupId, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $group = $this->group($context, $groupId);
        if (! $group) {
            $context->bot->answerCallbackQuery(text: 'گروه یافت نشد.', show_alert: true);

            return;
        }

        $rows = PlanGroupPrice::where('tenant_id', $context->tenant->id)
            ->where('user_group_id', $group->id)
            ->with('plan')
            ->orderBy('id')
            ->get()
            // A deleted plan cascades its row away; this only guards a torn read.
            ->filter(fn (PlanGroupPrice $row) => $row->plan !== null)
            ->values();

        // Paged: a group priced on the whole catalogue — sixty plans is an ordinary shop — drew a
        // 5,000-character message with 120 buttons, which Telegram refuses outright (4096 / 100), so
        // the screen simply never appeared.
        $total = $rows->count();
        $page = Pager::clamp($page, $total);
        $rows = $rows->slice(Pager::offset($page), Pager::PER_PAGE);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ افزودن قیمت اختصاصی', callback_data: "ugpradd:{$group->id}", style: Ui::PRIMARY));
        foreach ($rows as $row) {
            $kb->addRow(
                InlineKeyboardButton::make(
                    '✏️ '.Ui::label((string) $row->plan->name, 26).' · '.number_format((int) $row->price).' ت',
                    callback_data: "ugprset:{$group->id}:{$row->plan_id}",
                ),
                InlineKeyboardButton::make('🗑', callback_data: "ugprdelask:{$group->id}:{$row->plan_id}", style: Ui::DESTRUCTIVE),
            );
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "ugprpg:{$group->id}:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:groups'));

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = '▫️ '.e(Ui::label((string) $row->plan->name, 40)).': <s>'.Ui::toman($row->plan->fromPrice()).'</s> ← <b>'.Ui::toman((int) $row->price).'</b>';
        }

        $context->bot->editMessageText(
            text: '💰 قیمت اختصاصی پلن‌ها — گروه «'.e($group->name)."»\n".Ui::RULE."\n"
                .($rows->isEmpty()
                    ? "هنوز برای هیچ پلنی قیمت اختصاصی تعیین نکرده‌اید.\n"
                    : implode("\n", $lines)."\n")
                .($total > Pager::PER_PAGE ? "\n📄 ".Pager::label($total, $page)."\n" : '')
                ."\nℹ️ اعضای این گروه برای این پلن‌ها همین قیمت را می‌پردازند و درصد تخفیف گروه ("
                .(int) $group->discount_percent.'٪) روی آن‌ها اعمال نمی‌شود؛ روی پلن‌های دیگر همان درصد می‌ماند. '
                .'کد تخفیف و کش‌بک مثل همیشه روی این قیمت اعمال می‌شوند.',
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * ➕ — which plan. One level of categories first when the catalogue is longer than a page, so a
     * shop with sixty plans is not paging through all of them; a short one goes straight to the list.
     *
     * `$cat` is «a» (every plan), «n» (plans with no category) or a category id.
     */
    public function pickPlan(BotContext $context, int $groupId, string $cat = 'a', int $page = 0): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $group = $this->group($context, $groupId);
        if (! $group) {
            $context->bot->answerCallbackQuery(text: 'گروه یافت نشد.', show_alert: true);

            return;
        }

        $all = $this->priceablePlans($context);
        $total = (clone $all)->count();
        if ($total === 0) {
            $context->bot->answerCallbackQuery(text: 'هنوز پلنی نساخته‌اید.', show_alert: true);

            return;
        }

        // The category level: only when the list would not fit one page AND there is more than one
        // shelf to choose between — a menu of one is a tap that asks nothing.
        $categoryIds = (clone $all)->distinct()->pluck('category_id')->all();
        if ($cat === 'a' && $total > Pager::PER_PAGE && count($categoryIds) > 1) {
            $this->drawCategoryPicker($context, $group, $categoryIds);

            return;
        }

        $query = match (true) {
            $cat === 'n' => (clone $all)->whereNull('category_id'),
            ctype_digit($cat) => (clone $all)->where('category_id', (int) $cat),
            default => clone $all,
        };
        $count = (clone $query)->count();
        $page = Pager::clamp($page, $count);
        $plans = $query->orderBy('sort_order')->orderBy('id')
            ->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $priced = PlanGroupPrice::mapFor((int) $context->tenant->id, (int) $group->id);

        $kb = InlineKeyboardMarkup::make();
        foreach ($plans as $plan) {
            $mark = isset($priced[(int) $plan->id]) ? '✅ ' : '';
            $kb->addRow(InlineKeyboardButton::make(
                $mark.$this->planRow($plan),
                callback_data: "ugprset:{$group->id}:{$plan->id}",
            ));
        }
        Pager::addNav($kb, $count, $page, fn (int $pg) => "ugprpick:{$group->id}:{$cat}:{$pg}");
        $kb->addRow(
            $cat !== 'a'
                ? InlineKeyboardButton::make('🔙 بازگشت', callback_data: "ugpradd:{$group->id}")
                : InlineKeyboardButton::make('🔙 بازگشت', callback_data: "ugpr:{$group->id}"),
            InlineKeyboardButton::make('❌ لغو', callback_data: "ugpr:{$group->id}"),
        );

        $context->bot->editMessageText(
            text: '💰 قیمت اختصاصی برای گروه «'.$group->name."»\n".Ui::RULE."\n"
                .'📄 '.Pager::label($count, $page)."\n"
                .'پلن را انتخاب کنید (✅ = از قبل قیمت اختصاصی دارد):',
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** @param list<int|null> $categoryIds */
    private function drawCategoryPicker(BotContext $context, UserGroup $group, array $categoryIds): void
    {
        $kb = InlineKeyboardMarkup::make();
        $categories = $this->source($context)->categories()
            ->whereIn('id', array_values(array_filter($categoryIds)))
            ->orderBy('sort_order')->orderBy('id')->get();
        foreach ($categories as $c) {
            $kb->addRow(InlineKeyboardButton::make('📂 '.Ui::label((string) $c->name, 40), callback_data: "ugprpick:{$group->id}:{$c->id}:0"));
        }
        if (in_array(null, $categoryIds, true)) {
            $kb->addRow(InlineKeyboardButton::make('📂 بدون دسته', callback_data: "ugprpick:{$group->id}:n:0"));
        }
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: "ugpr:{$group->id}"));

        $context->bot->editMessageText(
            text: '💰 قیمت اختصاصی برای گروه «'.$group->name."»\n".Ui::RULE."\nپلن در کدام دسته است؟",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** ✏️ / ➕ second step — the price, typed. Arms `ugprice:{group}:{plan}`. */
    public function askPrice(BotContext $context, int $groupId, int $planId): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $group = $this->group($context, $groupId);
        $plan = $group ? $this->priceablePlans($context)->find($planId) : null;
        if (! $group || ! $plan) {
            $context->bot->answerCallbackQuery(text: 'گروه یا پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $current = PlanGroupPrice::where('tenant_id', $context->tenant->id)
            ->where('user_group_id', $group->id)->where('plan_id', $plan->id)->value('price');

        $admin = $context->user();
        // One typed field — the group and the plan were picked by button and ride in the step token.
        $this->wizard->arm($admin, "ugprice:{$group->id}:{$plan->id}");

        $context->bot->editMessageText(
            text: '💰 قیمت اختصاصی «'.Ui::label((string) $plan->name, 40).'» برای گروه «'.$group->name."»\n".Ui::RULE."\n"
                .Ui::field('🏷', 'قیمت پلن', Ui::toman($plan->fromPrice()))."\n"
                .($current !== null ? Ui::field('💰', 'قیمت فعلی این گروه', Ui::toman((int) $current))."\n" : '')
                ."\nقیمتی را که اعضای این گروه برای این پلن می‌پردازند، به تومان بفرستید:"
                .($plan->isUnitPriced() ? "\n(این محصول تعدادی است؛ این عدد قیمت کوچک‌ترین سفارش است و برای تعداد بیشتر به همان نسبت حساب می‌شود.)" : ''),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `ugprice` (KEYED) — `$payload` is «group:plan». */
    public function savePrice(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->answeredByOwner($context, $admin, 'users')) {
            return;
        }
        [$groupId, $planId] = array_map('intval', array_pad(explode(':', $payload, 2), 2, '0'));
        $group = $this->group($context, $groupId);
        $plan = $group ? $this->priceablePlans($context)->find($planId) : null;
        if (! $group || ! $plan) {
            $this->clearPriceWizard($admin);
            $context->bot->sendMessage(text: 'گروه یا پلن پیدا نشد؛ ممکن است حذف شده باشد.', reply_markup: $this->backTo('admin:groups'));

            return;
        }

        $price = Num::wholeOrNull($value);
        if ($price === null || $price <= 0) {
            $this->reask($context, $admin, "ugprice:{$group->id}:{$plan->id}",
                '❌ مبلغ نامعتبر است. فقط عدد بفرستید (مثلاً 180000). برای برداشتن قیمت اختصاصی از دکمهٔ 🗑 در فهرست استفاده کنید:');

            return;
        }
        $price = min($price, 1_000_000_000_000);

        PlanGroupPrice::updateOrCreate(
            ['user_group_id' => $group->id, 'plan_id' => $plan->id],
            ['tenant_id' => $context->tenant->id, 'price' => $price],
        );
        $this->clearPriceWizard($admin);

        // The smallest order's price on a per-unit product — the number the admin was shown.
        $list = $plan->fromPrice();
        $note = $price > $list && $list > 0
            ? "\n⚠️ این قیمت از قیمت خود پلن (".Ui::toman($list).') بیشتر است؛ اعضای این گروه گران‌تر می‌خرند.'
            : '';

        $context->bot->sendMessage(
            text: '✅ اعضای گروه «'.$group->name.'» از این پس «'.Ui::label((string) $plan->name, 40).'» را '
                .Ui::toman($price).' می‌خرند.'.$note,
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('💰 قیمت‌های این گروه', callback_data: "ugpr:{$group->id}"))
                ->addRow(InlineKeyboardButton::make('➕ پلن دیگر', callback_data: "ugpradd:{$group->id}")),
        );
    }

    public function confirmDeletePrice(BotContext $context, int $groupId, int $planId): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        $group = $this->group($context, $groupId);
        $row = $group ? PlanGroupPrice::where('tenant_id', $context->tenant->id)
            ->where('user_group_id', $group->id)->where('plan_id', $planId)->with('plan')->first() : null;
        if (! $group || ! $row) {
            $context->bot->answerCallbackQuery(text: 'این قیمت اختصاصی پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: '🗑 قیمت اختصاصی «'.Ui::label((string) ($row->plan?->name ?? ''), 40).'» برای گروه «'.$group->name.'» برداشته شود؟'
                ."\nاز این پس اعضای این گروه برای این پلن قیمت پلن را با درصد تخفیف گروه (".(int) $group->discount_percent.'٪) می‌پردازند.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✅ بله، بردار', callback_data: "ugprdel:{$group->id}:{$planId}", style: Ui::DESTRUCTIVE),
                InlineKeyboardButton::make('❌ انصراف', callback_data: "ugpr:{$group->id}"),
            ),
        );
        $context->bot->answerCallbackQuery();
    }

    public function deletePrice(BotContext $context, int $groupId, int $planId): void
    {
        if (! $this->requireOwner($context, 'users')) {
            return;
        }
        PlanGroupPrice::where('tenant_id', $context->tenant->id)
            ->where('user_group_id', $groupId)->where('plan_id', $planId)->delete();
        $context->bot->answerCallbackQuery(text: 'قیمت اختصاصی برداشته شد.');
        $this->prices($context, $groupId);
    }

    private function group(BotContext $context, int $groupId): ?UserGroup
    {
        return UserGroup::where('tenant_id', $context->tenant->id)->find($groupId);
    }

    /**
     * Every plan a group price can be set on: the catalogue this bot sells from, minus metered plans,
     * which have a per-gigabyte rate rather than a price to replace.
     *
     * @return Builder<Plan>
     */
    private function priceablePlans(BotContext $context): Builder
    {
        return Plan::where('tenant_id', $this->source($context)->id)
            ->where(fn ($q) => $q->whereNull('billing')->orWhere('billing', '!=', 'metered'));
    }

    private function planRow(Plan $plan): string
    {
        $days = $plan->hasExpiry() && ! $plan->is_manual ? ' · '.$plan->durationLabel() : '';

        return Ui::label(($plan->is_active ? '' : '🔴 ').($plan->is_manual ? '🛍 ' : '📦 ').$plan->name.$days.' · '.number_format($plan->fromPrice()).' ت', 60);
    }

    private function clearPriceWizard(BotUser $admin): void
    {
        $meta = $admin->meta ?? [];
        unset($meta['awaiting'], $meta['awaiting_at']);
        $admin->update(['meta' => $meta]);
    }
}
