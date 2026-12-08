<?php

namespace App\Support;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\ResellerApplicationQuestion;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * A reseller application, from the form to the decision.
 *
 * ── What it was, and why that was not enough ────────────────────────────────────────────────
 *
 * One tap filed it, and the owner got a name, a Telegram id and «✅ / ❌». Nothing in between: no
 * way to ask «تا حالا فروش داشتی؟», no way for the applicant to add anything, and a rejection that
 * said «با پشتیبانی تماس بگیرید» — and then locked them out for good, because the rejected row was
 * what «شما قبلاً درخواست داده‌اید» found.
 *
 * Now an application is:
 *  • the shop's form, answered one question at a time (ResellerApplyScreen) — mostly buttons, so the
 *    answers can be read at a glance and compared;
 *  • a ticket, opened with those answers, where the owner and the applicant talk before the decision
 *    — in the shop's ticket queue, and still open when the shop's general tickets are switched off,
 *    because this is a conversation the owner started by taking applications;
 *  • a decision with a reason, and a say in whether and when they may apply again.
 *
 * ── The `resellers` row ─────────────────────────────────────────────────────────────────────
 *
 * A pending application still has its `resellers` row, exactly as before: the owner sets terms on its
 * card while it waits (ResellerProgram::markOwnerSet), the reseller list shows it as ⏳, and approval
 * is ResellerProgram::activate() on it. What changed is what a refusal does to it: the row is
 * soft-deleted rather than left `suspended`, so the person is no longer a reseller-who-was-stopped,
 * and the application row carries the decision.
 */
final class ResellerApplications
{
    /** The ticket subject — also what the customer's own ticket list shows for it. */
    public const SUBJECT = '🤝 درخواست نمایندگی';

    /** Where the ticket says which application it belongs to. */
    public const TICKET_KEY = 'reseller_application';

    /** A form longer than this is a questionnaire, and applicants abandon it. */
    public const MAX_QUESTIONS = 12;

    public const ANSWER_MAX = 500;

    /** The «🆕 اولین بارمه» answer that makes «روزی چند فروش» pointless — the FIRST option of `experience`. */
    public const SKIPS_DAILY = 0;

    /**
     * What a shop's form starts with, the first time anybody looks at it.
     *
     * The phone question is there but OFF (the owner's decision: «فروشگاه خودش انتخاب کنه و دیفالت
     * خاموش باشه»), so a shop that wants it flips one switch rather than building it.
     *
     * @var list<array{key:string, label:string, type:string, options?:list<string>, required:bool, active:bool}>
     */
    public const DEFAULTS = [
        ['key' => 'experience', 'label' => 'سابقهٔ فروش VPN یا کانفیگ دارید؟', 'type' => 'choice',
            'options' => ['🆕 نه، اولین بارمه', '🔁 قبلاً فروخته‌ام', '🟢 الان دارم می‌فروشم'], 'required' => true, 'active' => true],
        ['key' => 'daily', 'label' => 'حدوداً روزی چند فروش دارید؟', 'type' => 'choice',
            'options' => ['۱ تا ۵', '۵ تا ۲۰', '۲۰ تا ۵۰', 'بیشتر از ۵۰'], 'required' => true, 'active' => true],
        ['key' => 'channel', 'label' => 'کجا می‌فروشید (یا می‌خواهید بفروشید)؟', 'type' => 'choice',
            'options' => ['📣 کانال یا گروه تلگرام', '📸 اینستاگرام', '👥 آشنایان و حضوری', '🌐 سایت', '🔹 جای دیگر'], 'required' => true, 'active' => true],
        ['key' => 'skill', 'label' => 'با کانفیگ و V2Ray چقدر آشنایی دارید؟', 'type' => 'choice',
            'options' => ['آشنا نیستم', 'کمی', 'کامل'], 'required' => true, 'active' => true],
        ['key' => 'link', 'label' => 'لینک کانال یا پیج فروشتان را بفرستید (اگر دارید):', 'type' => 'text', 'required' => false, 'active' => true],
        ['key' => 'phone', 'label' => 'شمارهٔ تماس شما', 'type' => 'phone', 'required' => false, 'active' => false],
        ['key' => 'note', 'label' => 'توضیح دیگری دارید؟ (مثلاً چرا می‌خواهید نماینده شوید)', 'type' => 'text', 'required' => false, 'active' => true],
    ];

    // ── the form ────────────────────────────────────────────────────────────────────────────

    /**
     * Every question on this shop's form, in order — seeded with DEFAULTS the first time.
     *
     * Seeded once and remembered (`form_seeded`), so an owner who deletes every question gets the
     * empty form they made, not the defaults back.
     *
     * @return Collection<int, ResellerApplicationQuestion>
     */
    public static function questions(Tenant $tenant): Collection
    {
        if (! ResellerProgram::forTenant($tenant)['form_seeded']) {
            DB::transaction(function () use ($tenant): void {
                $fresh = Tenant::whereKey($tenant->id)->lockForUpdate()->first();
                if ($fresh === null || ResellerProgram::forTenant($fresh)['form_seeded']) {
                    return;
                }
                if (! ResellerApplicationQuestion::where('tenant_id', $tenant->id)->exists()) {
                    foreach (self::DEFAULTS as $i => $q) {
                        ResellerApplicationQuestion::create([
                            'tenant_id' => $tenant->id,
                            'key' => $q['key'],
                            'label' => $q['label'],
                            'type' => $q['type'],
                            'options' => $q['options'] ?? null,
                            'is_required' => $q['required'],
                            'is_active' => $q['active'],
                            'sort_order' => $i + 1,
                        ]);
                    }
                }
                ResellerProgram::save($fresh, ['form_seeded' => true]);
            });
            $tenant->refresh();
        }

        return ResellerApplicationQuestion::where('tenant_id', $tenant->id)
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return Collection<int, ResellerApplicationQuestion> */
    public static function activeQuestions(Tenant $tenant): Collection
    {
        return self::questions($tenant)->where('is_active', true)->values();
    }

    // ── who may apply ───────────────────────────────────────────────────────────────────────

    /**
     * Is this shop taking reseller applications, right now?
     *
     * Asked on the intro screen, on the button, and again on «✅ ارسال درخواست», because each of those
     * outlives the answer: a button sits in a message from last week, and a shop that has since
     * switched «درخواست نمایندگی» off must not get an application from somebody scrolling up. The
     * button is inside «👤 حساب کاربری» (not a menu button any more), so the switch is its own:
     * «⚙️ تنظیمات نمایندگی» → «پذیرش درخواست نمایندگی». A shop that had hidden the old menu button keeps
     * applications closed — see closed().
     */
    public static function open(Tenant $tenant): bool
    {
        return $tenant->type !== 'reseller' && ! self::closed($tenant);
    }

    /** Branding key of the «پذیرش درخواست» switch: true = closed. */
    public const CLOSED_KEY = 'reseller_apply_closed';

    /** Has the shop closed applications — now, or by hiding the old «🤝 درخواست نمایندگی» menu button? */
    public static function closed(Tenant $tenant): bool
    {
        $branding = (array) ($tenant->branding ?? []);
        if (array_key_exists(self::CLOSED_KEY, $branding)) {
            return (bool) $branding[self::CLOSED_KEY];
        }

        return in_array('reseller', (array) ($branding['main_menu_layout']['hidden'] ?? []), true);
    }

    public static function setClosed(Tenant $tenant, bool $closed): void
    {
        $branding = (array) ($tenant->branding ?? []);
        $branding[self::CLOSED_KEY] = $closed;
        $tenant->update(['branding' => $branding]);
        $tenant->refresh();
    }

    /** This person's most recent application here, whatever became of it. */
    public static function latest(Tenant $tenant, BotUser $user): ?ResellerApplication
    {
        return ResellerApplication::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->latest('id')->first();
    }

    /**
     * The application behind a pending `resellers` row — made on the spot for one filed before
     * applications had a file of their own, so the old ⏳ rows get the same card and the same flow.
     */
    public static function forPendingReseller(Reseller $reseller): ?ResellerApplication
    {
        if ($reseller->status !== 'pending' || ! $reseller->parent_tenant_id || ! $reseller->bot_user_id) {
            return null;
        }

        return ResellerApplication::where('tenant_id', $reseller->parent_tenant_id)
            ->where('reseller_id', $reseller->id)->where('status', ResellerApplication::PENDING)->latest('id')->first()
            ?? ResellerApplication::create([
                'tenant_id' => $reseller->parent_tenant_id,
                'bot_user_id' => $reseller->bot_user_id,
                'reseller_id' => $reseller->id,
                'status' => ResellerApplication::PENDING,
                'created_at' => $reseller->created_at ?? now(),
            ]);
    }

    /**
     * Give every pending `resellers` row that has no file one — `$tenantId` null for every shop.
     *
     * A row filed before applications had files (or by any path that writes a pending row directly)
     * would otherwise be missing from «📥 در انتظار», its badge and the reminder until somebody happened
     * to open its card. Cheap when there is nothing to adopt: one query that finds no rows.
     */
    public static function adoptPending(?int $tenantId = null): void
    {
        Reseller::where('status', 'pending')
            ->whereNotNull('parent_tenant_id')
            ->when($tenantId !== null, fn ($q) => $q->where('parent_tenant_id', $tenantId))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('reseller_applications')
                ->whereColumn('reseller_applications.reseller_id', 'resellers.id')
                ->where('reseller_applications.status', ResellerApplication::PENDING))
            ->limit(200)
            ->get()
            ->each(fn (Reseller $r) => self::forPendingReseller($r));
    }

    /**
     * Why this person may not apply yet — the shop's «🚪 شرط درخواست» — or null when they may.
     *
     * Told to them in their own words BEFORE they start, with where they stand: a form they cannot
     * finish is worse than a line saying what is missing.
     */
    public static function ineligibility(Tenant $tenant, BotUser $user): ?string
    {
        $program = ResellerProgram::forTenant($tenant);
        $missing = [];

        if ($program['gate_orders'] > 0) {
            $bought = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->sales()->count();
            if ($bought < $program['gate_orders']) {
                $missing[] = '🛒 حداقل '.Num::persian((string) $program['gate_orders']).' خرید از فروشگاه (شما: '.Num::persian((string) $bought).')';
            }
        }
        if ($program['gate_days'] > 0) {
            $days = $user->created_at ? (int) floor($user->created_at->diffInDays(now(), true)) : 0;
            if ($days < $program['gate_days']) {
                $missing[] = '🗓 حداقل '.Num::persian((string) $program['gate_days']).' روز عضویت در ربات (شما: '.Num::persian((string) $days).' روز)';
            }
        }

        return $missing === [] ? null : "برای ثبت درخواست نمایندگی این شرط‌ها لازم است:\n".implode("\n", $missing);
    }

    /**
     * Why a tap on «ثبت درخواست» or «ارسال» may not go ahead right now — or null when it may.
     *
     * The five answers the bot gives on that tap, in its order, as [slug, sentence]: the bot shows the
     * sentence, the mini app answers with both. One place, so the two doors cannot disagree about who
     * may apply (the number gate, «📱 احراز شماره», is a separate question each door asks itself).
     *
     * @return array{0:string, 1:string}|null
     */
    public static function applyRefusal(Tenant $tenant, BotUser $user): ?array
    {
        return match (true) {
            ! self::open($tenant) => ['off', 'این بخش در حال حاضر غیرفعال است.'],
            $user->reseller !== null => ['exists', 'شما قبلاً درخواست داده‌اید.'],
            (bool) self::latest($tenant, $user)?->blocksReapply() => ['blocked', 'فعلاً امکان ثبت درخواست دوباره ندارید.'],
            self::ineligibility($tenant, $user) !== null => ['ineligible', 'هنوز شرایط ثبت درخواست را ندارید.'],
            default => null,
        };
    }

    /** The sentence for a required question that was passed over. */
    public const REQUIRED = 'جواب این سؤال لازم است.';

    /** The sentence for a button answer that is no longer one of the question's options. */
    public const OPTION_GONE = 'این گزینه دیگر وجود ندارد.';

    /** A typed answer as the form keeps it: cleaned, and no longer than ANSWER_MAX. */
    public static function cleanAnswer(string $text): string
    {
        return mb_substr(Ui::clean($text), 0, self::ANSWER_MAX);
    }

    /** The text of option `$index` of a button question, or null when there is no such option. */
    public static function choiceAt(ResellerApplicationQuestion $question, int $index): ?string
    {
        return $question->type === ResellerApplicationQuestion::CHOICE ? ($question->choices()[$index] ?? null) : null;
    }

    /**
     * Whether a question is passed over given what was answered so far.
     *
     * «روزی چند فروش دارید؟» is pointless for somebody who just said they have never sold — the one
     * rule between questions, found by key so it survives the owner rewording either.
     *
     * @param  array<string, mixed>  $answers  the form's answers, each {key, q, a, o}
     */
    public static function skipsQuestion(ResellerApplicationQuestion $question, array $answers): bool
    {
        $experience = null;
        foreach ($answers as $row) {
            if (is_array($row) && ($row['key'] ?? null) === 'experience') {
                $experience = $row['o'] ?? null;
            }
        }

        return $question->key === 'daily' && $experience === self::SKIPS_DAILY;
    }

    /**
     * What follows a filed application: approved on the spot when «⚡️ تأیید خودکار» finds every
     * criterion met, otherwise announced to the admins with its card.
     */
    public static function afterFiled(Nutgram $bot, ResellerApplication $app): void
    {
        $app = $app->fresh() ?? $app;
        if (! ResellerAutoApproval::attempt($bot, $app)) {
            self::announce($app->tenant ?? Tenant::findOrFail($app->tenant_id), $app->fresh() ?? $app);
        }
    }

    /** What a person who was turned down is told instead of the form, while the decision still stands. */
    public static function blockedText(ResellerApplication $app): string
    {
        $lines = ['❌ درخواست نمایندگی قبلی شما تأیید نشد.'];
        if ($app->reject_reason) {
            $lines[] = '📝 دلیل: '.$app->reject_reason;
        }
        $lines[] = '';
        $lines[] = $app->permanent
            ? 'امکان ثبت درخواست دوباره وجود ندارد.'
            : 'از '.Jalali::date($app->reapply_after).' می‌توانید دوباره درخواست بدهید.';

        return implode("\n", $lines);
    }

    // ── filing it ───────────────────────────────────────────────────────────────────────────

    /**
     * File the application: the pending `resellers` row, its file, and the ticket it is talked over in.
     *
     * Under the customer's row lock and re-checked inside it, like ResellerProgram::enroll():
     * `resellers.bot_user_id` has no unique index, so a double-tapped «✅ ارسال» (two update_ids, two
     * workers) would otherwise file two applications — two alerts, and two rows for one person once
     * both were approved. Null when this person already has a row.
     *
     * @param  list<array{key:?string, q:string, a:?string}>  $answers
     */
    public static function submit(Tenant $tenant, BotUser $user, array $answers): ?ResellerApplication
    {
        $app = DB::transaction(function () use ($tenant, $user, $answers): ?ResellerApplication {
            BotUser::whereKey($user->id)->lockForUpdate()->first();
            if (Reseller::where('bot_user_id', $user->id)->exists()) {
                return null;
            }

            $reseller = Reseller::create([
                'bot_user_id' => $user->id,
                'parent_tenant_id' => $tenant->id,
                'tier' => 'bronze',
                'status' => 'pending',
                'credit' => 0,
                'discount_percent' => 0,
            ]);

            return ResellerApplication::create([
                'tenant_id' => $tenant->id,
                'bot_user_id' => $user->id,
                'reseller_id' => $reseller->id,
                'status' => ResellerApplication::PENDING,
                'answers' => $answers,
            ]);
        });

        if ($app !== null) {
            $ticket = self::ticketFor($app);
            $ticket->post('user', self::answersText($app));
        }

        return $app;
    }

    /**
     * The ticket this application is talked over in — opened on first need.
     *
     * Opened by submit() with the answers as its first message; for an application filed before
     * there were tickets, by whichever side first taps «💬 گفتگو».
     */
    public static function ticketFor(ResellerApplication $app): Ticket
    {
        if ($app->ticket_id && ($ticket = Ticket::where('tenant_id', $app->tenant_id)->find($app->ticket_id))) {
            return $ticket;
        }

        $ticket = Ticket::create([
            'tenant_id' => $app->tenant_id,
            'bot_user_id' => $app->bot_user_id,
            'subject' => self::SUBJECT,
            'status' => 'open',
            'last_message_at' => now(),
            'meta' => [self::TICKET_KEY => $app->id],
        ]);
        $app->update(['ticket_id' => $ticket->id]);

        return $ticket;
    }

    /** The application a ticket belongs to, when it is one of these. */
    public static function ofTicket(Ticket $ticket): ?ResellerApplication
    {
        $id = (int) (($ticket->meta ?? [])[self::TICKET_KEY] ?? 0);

        return $id > 0 ? ResellerApplication::where('tenant_id', $ticket->tenant_id)->find($id) : null;
    }

    // ── deciding it ─────────────────────────────────────────────────────────────────────────

    /**
     * Approve: the shop's defaults (or what the owner set on the card), through ResellerProgram::activate.
     *
     * A trial is the same activation as N2 with `$trialDays` on the clock: when they run out the
     * reseller is expired, buys at retail like any lapsed N2, and the owner extends them from the card
     * («⏳ +۳۰ روز») or lets them lapse.
     *
     * @return string|null why it could not be done, or null
     */
    public static function approve(Nutgram $bot, ResellerApplication $app, int $adminId, ?int $trialDays = null, bool $auto = false): ?string
    {
        $tenant = $app->tenant;
        if (! $app->isPending() || ! $tenant) {
            return 'این درخواست قبلاً بررسی شده است.';
        }
        $reseller = $app->reseller;
        if (! $reseller || $reseller->trashed() || $reseller->status !== 'pending') {
            return 'ردیف این درخواست پیدا نشد؛ ممکن است حذف شده باشد.';
        }

        // «⚡️ تأیید خودکار» (ResellerAutoApproval): no admin decided, so no admin id is recorded.
        $actor = $auto ? null : $adminId;
        if (! self::close($app, ResellerApplication::APPROVED, $actor, ['trial_days' => $trialDays])) {
            return 'این درخواست قبلاً بررسی شده است.';
        }
        ResellerProgram::activate($reseller, $tenant);
        if ($trialDays !== null) {
            $reseller->update(['tier' => 'advanced', 'expires_at' => now()->addDays($trialDays)]);
        }
        AuditLog::record($tenant->id, 'reseller.approved', $actor, $reseller, ($trialDays !== null ? ['trial_days' => $trialDays] : []) + ($auto ? ['auto' => true] : []));

        self::noteOnTicket($app, $trialDays !== null
            ? '✅ درخواست به‌صورت آزمایشی '.Num::persian((string) $trialDays).' روزه تأیید شد.'
            : ($auto ? '✅ درخواست به‌صورت خودکار تأیید شد.' : '✅ درخواست تأیید شد.'), $actor);

        CustomerNotice::tell($bot, $app->botUser, $trialDays !== null
            ? '🎉 درخواست نمایندگی شما به‌صورت آزمایشی تأیید شد!'."\n"
                .'به مدت '.Num::persian((string) $trialDays).' روز (تا '.Jalali::date($reseller->fresh()?->expires_at).') با قیمت ویژه خرید کنید؛ ادامهٔ همکاری بعد از این دوره با تصمیم مدیر است.'
            : '🎉 درخواست نمایندگی شما تأیید شد! از این پس می‌توانید با قیمت ویژه خرید کنید.');

        return null;
    }

    /**
     * Turn it down, with an optional reason the applicant is told, and their way back.
     *
     * `$days` null and `$permanent` false = they may apply again whenever they like.
     */
    public static function reject(Nutgram $bot, ResellerApplication $app, int $adminId, ?string $reason, ?int $days, bool $permanent): ?string
    {
        if (! $app->isPending()) {
            return 'این درخواست قبلاً بررسی شده است.';
        }

        $reason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null;
        if (! self::close($app, ResellerApplication::REJECTED, $adminId, [
            'reject_reason' => $reason,
            'permanent' => $permanent,
            'reapply_after' => ! $permanent && $days !== null && $days > 0 ? now()->addDays($days) : null,
        ])) {
            return 'این درخواست قبلاً بررسی شده است.';
        }

        $reseller = $app->reseller;
        if ($reseller && ! $reseller->trashed()) {
            // Logged on the row as before — SalesDigestCommand and the audit screen read it there.
            AuditLog::record($app->tenant_id, 'reseller.rejected', $adminId, $reseller, array_filter(['reason' => $reason]));
            if ($reseller->status === 'pending') {
                $reseller->delete();
            }
        }
        self::noteOnTicket($app, '❌ درخواست رد شد.'.($reason ? "\n📝 دلیل: {$reason}" : ''), $adminId);

        CustomerNotice::tell($bot, $app->botUser, self::rejectionNotice($app), InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main')));

        return null;
    }

    /** What the applicant is told when turned down — the reason, and whether and when they may try again. */
    public static function rejectionNotice(ResellerApplication $app): string
    {
        $lines = ['❌ متأسفانه درخواست نمایندگی شما تأیید نشد.'];
        if ($app->reject_reason) {
            $lines[] = '📝 دلیل: '.$app->reject_reason;
        }
        $lines[] = match (true) {
            $app->permanent => '',
            $app->reapply_after !== null => 'از '.Jalali::date($app->reapply_after).' می‌توانید دوباره درخواست بدهید.',
            default => 'هر وقت شرایطتان تغییر کرد می‌توانید دوباره درخواست بدهید.',
        };

        return trim(implode("\n", $lines));
    }

    /** The applicant takes it back: the row goes, the ticket closes, and the owner is told. */
    public static function withdraw(ResellerApplication $app): bool
    {
        if (! $app->isPending() || ! self::close($app, ResellerApplication::WITHDRAWN, null)) {
            return false;
        }

        $reseller = $app->reseller;
        if ($reseller && ! $reseller->trashed() && $reseller->status === 'pending') {
            $reseller->delete();
        }
        self::noteOnTicket($app, '↩️ متقاضی درخواستش را پس گرفت.', null);

        $user = $app->botUser;
        try {
            AdminNotifier::send(
                $app->tenant,
                '↩️ درخواست نمایندگی #'.$app->id.' را متقاضی پس گرفت.'."\n".'کاربر: '.($user?->first_name ?? '-').' ('.($user?->telegram_id ?? '-').')',
                null,
                'resellers',
            );
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }

    /** «🔓 اجازهٔ درخواست دوباره» on a decided file: whatever the rejection said, they may apply now. */
    public static function release(ResellerApplication $app): void
    {
        $app->update(['permanent' => false, 'reapply_after' => null]);
    }

    /**
     * A pending row that stopped being pending some other way — approved from its card, added by hand
     * («➕ افزودن نماینده»), or deleted («🗑 حذف نماینده») — closes its file to match.
     */
    public static function settleFor(Reseller $reseller, string $status, ?int $adminId): void
    {
        $apps = ResellerApplication::where('tenant_id', $reseller->parent_tenant_id)
            ->where('reseller_id', $reseller->id)->where('status', ResellerApplication::PENDING)->get();
        foreach ($apps as $app) {
            if (! self::close($app, $status, $adminId)) {
                continue;
            }
            self::noteOnTicket($app, $status === ResellerApplication::APPROVED ? '✅ درخواست تأیید شد.' : '🗑 درخواست از فهرست نمایندگان حذف شد.', $adminId);
        }
    }

    /**
     * Decide it — only if nobody else just did.
     *
     * A conditional UPDATE rather than read-then-write: two admins tapping ✅ and ❌ on the same alert
     * (or one admin's double tap, two workers) both read «pending», and both went on to act — an
     * applicant approved AND told they were turned down. The row changes from `pending` once; whoever
     * loses gets false and does nothing.
     *
     * @param  array<string, mixed>  $extra
     */
    private static function close(ResellerApplication $app, string $status, ?int $adminId, array $extra = []): bool
    {
        $claimed = ResellerApplication::whereKey($app->id)
            ->where('status', ResellerApplication::PENDING)
            ->update(array_merge([
                'status' => $status,
                'decided_by' => $adminId,
                'decided_at' => now(),
                'updated_at' => now(),
            ], $extra)) === 1;

        $app->refresh();

        return $claimed;
    }

    /**
     * The decision, written into the conversation and the conversation closed.
     *
     * Posted as the shop's message but not DELIVERED — the applicant gets the decision as its own
     * notice, with its reason; this keeps the thread reading to its end for whoever opens it later.
     */
    private static function noteOnTicket(ResellerApplication $app, string $text, ?int $adminId): void
    {
        if (! $app->ticket_id) {
            return;
        }
        $ticket = Ticket::where('tenant_id', $app->tenant_id)->find($app->ticket_id);
        if (! $ticket) {
            return;
        }
        $ticket->post('admin', $text, [], $adminId);
        $ticket->update(['status' => 'closed']);
    }

    // ── telling the owner ───────────────────────────────────────────────────────────────────

    /** The answers, one per line, as the alert and the ticket's first message show them. */
    public static function answersText(ResellerApplication $app): string
    {
        $lines = [];
        foreach ($app->answerList() as $row) {
            $lines[] = '❓ '.$row['q'];
            $lines[] = '   ↳ '.($row['a'] ?? '— (رد شد)');
        }

        return $lines === [] ? 'بدون فرم ثبت شده است.' : "📋 پاسخ‌های فرم:\n".implode("\n", $lines);
    }

    /**
     * Who this person already is in the shop — what the owner would otherwise look up by hand.
     *
     * A customer of forty purchases who says «اولین بارمه» and a two-day-old account are different
     * applications, and nothing on the old alert told them apart.
     *
     * @return list<string>
     */
    public static function profileLines(Tenant $tenant, BotUser $user): array
    {
        $sales = Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->sales();
        $count = (clone $sales)->count();
        $sum = (int) (clone $sales)->sum('amount');
        $active = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->where('status', 'active')->count();
        $invited = BotUser::where('tenant_id', $tenant->id)->where('referrer_id', $user->id)->count();
        $days = $user->created_at ? (int) floor($user->created_at->diffInDays(now(), true)) : null;
        $referrer = $user->referrer_id ? BotUser::where('tenant_id', $tenant->id)->find($user->referrer_id) : null;

        $lines = [
            Ui::field('🗓', 'عضو از', $user->created_at ? Jalali::date($user->created_at).' ('.Num::persian((string) $days).' روز)' : '—'),
            Ui::field('🛒', 'خریدها', $count > 0 ? Num::persian((string) $count).' خرید · '.Ui::toman($sum) : 'هنوز خریدی نداشته'),
            Ui::field('📦', 'سرویس فعال', Num::persian((string) $active)),
            Ui::field('👛', 'کیف پول', Ui::toman((int) $user->wallet_balance)),
            Ui::field('🤝', 'معرف', $referrer ? ($referrer->first_name ?: (string) $referrer->telegram_id) : '—'),
            Ui::field('👥', 'زیرمجموعه', Num::persian((string) $invited)),
        ];
        if ($user->phone) {
            $lines[] = Ui::field('📱', 'شماره', (string) $user->phone);
        }

        return $lines;
    }

    /** The header line naming the applicant — name, @username and id. */
    public static function whoLine(?BotUser $user): string
    {
        if (! $user) {
            return '👤 —';
        }
        $handle = $user->username ? ' @'.ltrim((string) $user->username, '@') : '';

        return '👤 '.($user->first_name ?: '-').$handle.' ('.$user->telegram_id.')';
    }

    public static function statusLabel(ResellerApplication $app): string
    {
        return match ($app->status) {
            ResellerApplication::PENDING => '⏳ در انتظار بررسی',
            ResellerApplication::APPROVED => $app->trial_days ? '🧪 تأیید آزمایشی ('.Num::persian((string) $app->trial_days).' روز)' : '✅ تأیید شده',
            ResellerApplication::REJECTED => $app->permanent ? '⛔ رد قطعی' : '❌ رد شده',
            ResellerApplication::WITHDRAWN => '↩️ پس‌گرفته',
            default => $app->status,
        };
    }

    /** The alert a new application raises in the «🤝 نمایندگان» stream. */
    public static function announce(Tenant $tenant, ResellerApplication $app): void
    {
        $user = $app->botUser;
        if (! $user) {
            return;
        }

        $text = Ui::screen('🤝 درخواست نمایندگی جدید #'.$app->id,
            self::whoLine($user),
            '',
            self::answersText($app),
            '',
            '📊 سابقه در فروشگاه:',
            ...self::profileLines($tenant, $user),
            ...(($auto = ResellerAutoApproval::cardLines($tenant, $app)) !== null ? ['', ...$auto] : []),
        );

        try {
            AdminNotifier::send($tenant, Ui::clip($text, 3900), self::alertKeyboard($tenant, $app), 'resellers');
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function alertKeyboard(Tenant $tenant, ResellerApplication $app): InlineKeyboardMarkup
    {
        $trial = ResellerProgram::forTenant($tenant)['trial_days'];
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('✅ تأیید', callback_data: "rappok:{$app->id}", style: Ui::CONFIRM),
                InlineKeyboardButton::make('❌ رد', callback_data: "rapprej:{$app->id}", style: Ui::DESTRUCTIVE),
            )
            ->addRow(InlineKeyboardButton::make('🧪 تأیید آزمایشی '.Num::persian((string) $trial).' روزه', callback_data: "rapptr:{$app->id}"));
        if ($app->ticket_id) {
            $kb->addRow(NoticeAction::button('💬 گفتگو با متقاضی', "aticket:{$app->ticket_id}"));
        }
        $kb->addRow(NoticeAction::button('📋 پرونده و تنظیم شرایط', "rapp:{$app->id}"));

        return $kb;
    }
}
