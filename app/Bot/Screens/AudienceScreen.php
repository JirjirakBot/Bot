<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\CustomerSegment;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\UserGroup;
use App\Support\Num;
use App\Support\Pager;
use App\Support\Segment;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🎯 هدف‌گیری دقیق‌تر» — choosing an audience that is a ROW rather than one of five fixed lists.
 *
 * Support\Segment could already resolve «everyone in this customer group» and «everyone on this
 * server», and has been able to for as long as campaigns and outage notices have existed. The
 * broadcast screen offered five buttons and no way to reach any of it, so the most valuable messages
 * a shop can send — to the people who bought one plan, to a saved audience you built from rules — could not be sent at all.
 *
 * ── One picker, not one per consumer ────────────────────────────────────────────────────────
 *
 * Several screens ask «who», and each then does something different with the answer: a broadcast
 * composes a message, a mass forward captures one, a written broadcast is re-addressed. Rather than
 * give each its own copy of four lists, the picker carries WHO IS ASKING in the callback (`bc` /
 * `fwd` / `bcaud`) and hands the finished segment back to them.
 * Adding another consumer is a row in CONSUMERS.
 *
 * ── Every list is counted before it is offered ──────────────────────────────────────────────
 *
 * Each row shows how many people it actually addresses. An audience of zero is the one thing a
 * seller must not discover after pressing send, and it is common here: a plan nobody has bought yet,
 * an advert that has not run, a group with no members. They are still listed — a count of zero is an
 * answer — but the number is on the button rather than behind it.
 */
class AudienceScreen extends BotScreen
{
    /**
     * Who may ask for an audience, and where the answer goes: the method handed the segment, the
     * title and callback of the 🔙 button, and — for a consumer that is editing something already
     * composed — a ❌ لغو that leaves without choosing. `bcaud` is «👥 تغییر گیرندگان» on the
     * broadcast confirm panel: the answer re-addresses the written draft instead of starting one,
     * and cancelling must return to that draft from any depth of this picker, not only the top.
     */
    private const CONSUMERS = [
        'bc' => [BroadcastScreen::class, 'pickSegment', '📢 پیام همگانی', 'admin:broadcast', null],
        'fwd' => [BroadcastScreen::class, 'pickForwardSegment', '↪️ فوروارد همگانی', 'admin:forward', null],
        'bcaud' => [BroadcastScreen::class, 'repickSegment', '👥 تغییر گیرندگان', 'bcaud', 'bcaudback'],
    ];

    /**
     * The four row-addressed audiences: the model, the segment prefix, and how each row reads.
     *
     * `scope` narrows the list to what is worth targeting — a hidden plan or a retired advert is
     * still a real audience, so nothing is excluded for being inactive; the ordering just puts the
     * live ones first.
     *
     * @var array<string, array{model:class-string, prefix:string, title:string, blurb:string, empty:string, where?:array<string,string>}>
     */
    private const KINDS = [
        // A saved rule-based audience (CustomerSegments). Archived ones are left out of the list: they
        // resolve to nobody, so offering one would draw a confirmation for a broadcast to zero people.
        'aud' => [
            'model' => CustomerSegment::class,
            'prefix' => 'aud:',
            'title' => '👥 یک مخاطب ذخیره‌شده',
            'blurb' => 'گروهی که با شرط ساخته‌اید، در لحظهٔ ارسال دوباره حساب می‌شود.',
            'empty' => 'هنوز مخاطبی نساخته‌اید؛ از «📣 تبلیغات و هدیه ← 👥 مخاطب‌ها» بسازید.',
            'where' => ['status' => CustomerSegment::ACTIVE],
        ],
        'plan' => [
            'model' => Plan::class,
            'prefix' => 'plan:',
            'title' => '📦 خریداران یک پلن',
            'blurb' => 'کسانی که این محصول را واقعاً خریده‌اند — برای وقتی پلن عوض می‌شود یا نسخهٔ بهتری از همان دارید.',
            'empty' => 'هنوز پلنی نساخته‌اید.',
        ],
        'group' => [
            'model' => UserGroup::class,
            'prefix' => 'group:',
            'title' => '🏷 یک گروه مشتری',
            'blurb' => 'اعضای یک گروه — مثلاً مشتریان ویژه.',
            'empty' => 'هنوز گروه مشتری نساخته‌اید.',
        ],
        'panel' => [
            'model' => Panel::class,
            'prefix' => 'panel:',
            'title' => '🖥 کاربران یک سرور',
            'blurb' => 'کسانی که سرویس فعالشان روی این سرور است — برای خبر قطعی یا جابه‌جایی.',
            'empty' => 'هنوز سروری اضافه نکرده‌اید.',
        ],
    ];

    /** The kinds menu: what precise audiences exist, with the size of each list beside it. */
    public function index(BotContext $context, string $for): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! isset(self::CONSUMERS[$for])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        [, , , $back] = self::CONSUMERS[$for];

        $kb = InlineKeyboardMarkup::make();
        foreach (self::KINDS as $kind => $spec) {
            $count = $spec['model']::where('tenant_id', $context->tenant->id)->when(isset($spec['where']), fn ($q) => $q->where($spec['where']))->count();
            $kb->addRow(InlineKeyboardButton::make(
                $spec['title'].' ('.Num::persian((string) $count).')',
                callback_data: "audk:{$for}:{$kind}",
            ));
        }

        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $back));
        $this->addCancel($kb, $for);

        $lines = ['به‌جای «همه کاربران»، دقیقاً همان گروهی را انتخاب کنید که این پیام برایشان معنی دارد.', ''];
        foreach (self::KINDS as $spec) {
            $lines[] = '• '.$spec['title'].' — '.$spec['blurb'];
        }
        $lines[] = '';
        $lines[] = 'ℹ️ عدد کنار هر مورد، تعداد گزینه‌های آن دسته است؛ تعداد نفرات را در مرحلهٔ بعد می‌بینید.';

        $context->bot->editMessageText(text: Ui::screen('🎯 هدف‌گیری دقیق‌تر', ...$lines), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /** One kind's rows, each with the number of people it addresses. */
    public function rows(BotContext $context, string $for, string $kind, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'marketing') || ! isset(self::CONSUMERS[$for]) || ! isset(self::KINDS[$kind])) {
            $context->bot->answerCallbackQuery();

            return;
        }

        $spec = self::KINDS[$kind];
        $base = $spec['model']::where('tenant_id', $context->tenant->id)->when(isset($spec['where']), fn ($q) => $q->where($spec['where']));
        $total = (clone $base)->count();
        $page = Pager::clamp($page, $total);
        $rows = $base->orderBy('id')->offset(Pager::offset($page))->limit(Pager::PER_PAGE)->get();

        $kb = InlineKeyboardMarkup::make();
        foreach ($rows as $row) {
            $seg = $spec['prefix'].$row->id;
            // Counted per row rather than in one query: these lists are a page long by construction
            // (Pager::PER_PAGE), and the alternative is a different aggregate per kind — four
            // hand-written joins to save a handful of counts on a screen an admin opens by choice.
            $people = Segment::users($context->tenant, $seg)->count();
            $kb->addRow(InlineKeyboardButton::make(
                Ui::label((string) $row->name, 34).' · '.Num::persian((string) $people).' نفر',
                callback_data: "audp:{$for}:{$kind}:{$row->id}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "audkp:{$for}:{$kind}:{$pg}");
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aud:{$for}"));
        $this->addCancel($kb, $for);

        $context->bot->editMessageText(
            text: Ui::screen(
                $spec['title'],
                $total === 0 ? $spec['empty'] : $spec['blurb'],
                '',
                $total === 0 ? '' : 'عدد جلوی هر گزینه، تعداد کسانی است که پیام را می‌گیرند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** The consumer's ❌ لغو, where it has one (see CONSUMERS). */
    private function addCancel(InlineKeyboardMarkup $kb, string $for): void
    {
        $cancel = self::CONSUMERS[$for][4] ?? null;
        if ($cancel !== null) {
            $kb->addRow(InlineKeyboardButton::make('❌ لغو (بازگشت به پیش‌نمایش)', callback_data: $cancel));
        }
    }

    /** A row was chosen: hand the finished segment to whoever asked for it. */
    public function pick(BotContext $context, string $for, string $kind, int $id): void
    {
        // Checked HERE and not only in the screen this hands over to. Both consumers refuse a
        // non-admin, but by then this method has already counted the audience and can have answered
        // «این گزینه پیدا نشد» or «هنوز کسی نیست» — which tells a stranger whether a given plan or
        // advert exists in the shop. Every callback carries its own guard, for exactly this reason.
        if (! $this->requireAdmin($context, 'marketing')) {
            return;
        }
        if (! isset(self::CONSUMERS[$for]) || ! isset(self::KINDS[$kind]) || $id < 1) {
            $context->bot->answerCallbackQuery();

            return;
        }

        // Re-scoped to this tenant before the id is trusted: it arrives from callback data, and an
        // audience is the one argument in this screen that decides who receives a message.
        $exists = self::KINDS[$kind]['model']::where('tenant_id', $context->tenant->id)->when(isset(self::KINDS[$kind]['where']), fn ($q) => $q->where(self::KINDS[$kind]['where']))->whereKey($id)->exists();
        if (! $exists) {
            $context->bot->answerCallbackQuery(text: 'این گزینه پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
            $this->rows($context, $for, $kind);

            return;
        }

        $this->handOver($context, $for, self::KINDS[$kind]['prefix'].$id);
    }

    /**
     * Pass the chosen segment to the screen that asked, refusing an empty audience first.
     *
     * A broadcast to nobody is not an error the sender finds out about: the job runs, reports «۰ نفر»
     * and the admin is left wondering whether it worked. Saying so HERE, while they are still
     * choosing, is the only moment it is useful.
     */
    private function handOver(BotContext $context, string $for, string $seg): void
    {
        if (Segment::users($context->tenant, $seg)->count() === 0) {
            $context->bot->answerCallbackQuery(
                text: 'در این گروه هنوز کسی نیست، پس پیامی هم فرستاده نمی‌شود. گروه دیگری انتخاب کنید.',
                show_alert: true,
            );

            return;
        }

        [$screen, $method] = self::CONSUMERS[$for];
        app($screen)->{$method}($context, $seg);
    }
}
