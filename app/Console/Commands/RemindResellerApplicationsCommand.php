<?php

namespace App\Console\Commands;

use App\Models\ResellerApplication;
use App\Models\Tenant;
use App\Support\AdminNotifier;
use App\Support\NoticeAction;
use App\Support\Num;
use App\Support\ResellerApplications;
use App\Support\ResellerProgram;
use App\Support\Ui;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «⏰ یادآوری» — an application nobody has decided brings itself back up.
 *
 * The alert for a new application lands in a busy stream and scrolls away; the applicant meanwhile
 * sees «در حال بررسی» for as long as nobody looks. Once an application has waited the shop's
 * `remind_hours` (24 by default, 0 = never), the stream is told how many are waiting and since when,
 * with the list one tap away — one message per shop, not one per application, and again only after
 * another `remind_hours` without a decision.
 */
class RemindResellerApplicationsCommand extends Command
{
    protected $signature = 'bot:reseller-application-reminders';

    protected $description = 'Remind shops of reseller applications left waiting for a decision';

    public function handle(): int
    {
        // Pending rows filed before applications had files are reminded about too.
        ResellerApplications::adoptPending();

        $byTenant = ResellerApplication::with('tenant')
            // A suspended shop keeps its rows' statuses; reminding it would message staff of a shop that is off.
            ->forActiveTenant()
            ->where('status', ResellerApplication::PENDING)
            ->whereHas('reseller', fn ($r) => $r->whereNull('deleted_at')->where('status', 'pending'))
            ->orderBy('id')
            ->get()
            ->groupBy('tenant_id');

        $sent = 0;
        foreach ($byTenant as $apps) {
            $tenant = $apps->first()->tenant;
            if (! $tenant instanceof Tenant || ! $tenant->bot_token || ! $tenant->switch('bot', true)) {
                continue;
            }
            $hours = ResellerProgram::forTenant($tenant)['remind_hours'];
            if ($hours <= 0) {
                continue;
            }

            $due = $apps->filter(fn (ResellerApplication $a) => $a->created_at !== null
                && $a->created_at->lte(now()->subHours($hours))
                && ($a->reminded_at === null || $a->reminded_at->lte(now()->subHours($hours))));
            if ($due->isEmpty()) {
                continue;
            }

            $oldest = $due->min('created_at');
            $waited = (int) floor($oldest->diffInHours(now(), true));
            try {
                $reached = AdminNotifier::send($tenant, Ui::screen('⏰ درخواست نمایندگی بی‌جواب',
                    Ui::field('📥', 'در انتظار تصمیم', Num::persian((string) $apps->count())),
                    Ui::field('⏳', 'قدیمی‌ترین', Num::persian((string) $waited).' ساعت'),
                    '',
                    'متقاضی تا تصمیم شما فقط «در حال بررسی» می‌بیند. تأیید، رد یا یک سؤال در گفتگو کافی است.',
                ), InlineKeyboardMarkup::make()->addRow(NoticeAction::button('📥 درخواست‌های در انتظار', 'rapps')), 'resellers');
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            // Stamped only once somebody was told (quiet hours hold the stream; a shop may have no
            // admin reachable) — otherwise the reminder is owed again next hour, not next window.
            if ($reached === 0) {
                continue;
            }
            ResellerApplication::whereIn('id', $due->pluck('id'))->update(['reminded_at' => now()]);
            $sent++;
        }

        $this->info("reseller application reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
