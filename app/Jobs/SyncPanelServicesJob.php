<?php

namespace App\Jobs;

use App\Models\Panel;
use App\Services\PanelServiceSync;
use App\Support\AdminNotifier;
use App\Support\Num;
use App\Support\PanelFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «🔗 همگام‌سازی سرویس‌ها با پنل» — the preview, the two ways of applying it, and the quiet pass a
 * plan tick queues. See PanelServiceSync for what a pass does and what it leaves alone.
 *
 * Off the webhook for the same reason node discovery is: a 3x-ui `clients/list` on a busy panel is
 * megabytes, the attaches restart Xray, and the config refresh is a request per service.
 */
class SyncPanelServicesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Read and report; change nothing. */
    public const PREVIEW = 'preview';

    /** Add missing locations and label unlabelled clients. */
    public const ADD = 'add';

    /** ADD, plus take services off the locations their plan no longer ticks. */
    public const FULL = 'full';

    /** ADD, queued by a tick; silent unless it changed something. */
    public const AUTO = 'auto';

    /** FULL, queued by an untick on a panel whose seller switched that on; silent unless it changed something. */
    public const AUTO_FULL = 'auto_full';

    /** The passes nobody tapped a button for. */
    private const QUIET = [self::AUTO, self::AUTO_FULL];

    /** Released while another pass of the same panel runs; a failure is reported, not retried. */
    public int $tries = 6;

    public int $maxExceptions = 1;

    public int $timeout = 840;

    public function __construct(public int $panelId, public string $action = self::PREVIEW, public ?int $requestedBy = null)
    {
        // `sync` has the long timeout, and its own workers: a big panel must not hold `default`.
        $this->onQueue('sync');
    }

    /** A burst of ticks queues one pass; a tap on the button is never swallowed by a queued tick. */
    public function uniqueId(): string
    {
        return $this->panelId.':'.$this->action;
    }

    public int $uniqueFor = 900;

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('panel-services:'.$this->panelId))->releaseAfter(60)->expireAfter(900)];
    }

    public function handle(PanelServiceSync $sync): void
    {
        $panel = Panel::with('tenant')->find($this->panelId);
        if (! $panel || ! $panel->tenant || ! $panel->tenant->isOperational() || ! PanelServiceSync::available($panel)) {
            return;
        }
        // Queued by a tick two minutes ago; the seller may have switched it off since.
        if ($this->action === self::AUTO && (! PanelServiceSync::locationsSupported($panel) || ! PanelServiceSync::autoEnabled($panel))) {
            return;
        }
        // The same for an untick, and for the same reason: the switch is read when the pass runs.
        if ($this->action === self::AUTO_FULL && (! PanelServiceSync::locationsSupported($panel) || ! PanelServiceSync::autoDetachEnabled($panel))) {
            return;
        }

        try {
            if ($this->action === self::PREVIEW) {
                $preview = $sync->preview($panel);
                $this->tell($panel, self::previewText($panel, $preview), self::previewKeyboard($panel, $preview));

                return;
            }

            $result = $sync->apply($panel, detach: in_array($this->action, [self::FULL, self::AUTO_FULL], true));
        } catch (Throwable $e) {
            report($e);
            if (! in_array($this->action, self::QUIET, true) || $this->requestedBy !== null) {
                $this->tell($panel, "❌ همگام‌سازی سرویس‌های «{$panel->name}» با پنل انجام نشد.\n━━━━━━━━━━━━━━\n".PanelFailure::explain($e), self::back($panel));
            }

            return;
        }

        $changed = $result['added'] + $result['removed'] + $result['grouped'] > 0 || $result['errors'] !== [];
        if (in_array($this->action, self::QUIET, true) && ! $changed) {
            return;
        }

        $this->tell($panel, self::resultText($panel, $result, $this->action), self::back($panel));
    }

    private function tell(Panel $panel, string $text, InlineKeyboardMarkup $keyboard): void
    {
        if ($this->requestedBy !== null) {
            AdminNotifier::sendTo($panel->tenant, $this->requestedBy, $text, $keyboard);

            return;
        }

        AdminNotifier::send($panel->tenant, $text, $keyboard, stream: 'ops');
    }

    /** @param  array<string, mixed>  $p  PanelServiceSync::preview() */
    public static function previewText(Panel $panel, array $p): string
    {
        $lines = ["🔗 همگام‌سازی سرویس‌های «{$panel->name}» با پنل — پیش‌نمایش", '━━━━━━━━━━━━━━'];

        if ($p['locations']) {
            $lines[] = '📍 لوکیشن‌ها — هر سرویس با تیک‌های پلنِ فعلی‌اش مقایسه شد ('.Num::persian((string) $p['checked']).' سرویس):';
            if ($p['add'] === []) {
                $lines[] = '   ✅ هیچ سرویسی لوکیشن جاافتاده ندارد.';
            }
            foreach ($p['add'] as $ref => $ids) {
                $plans = $p['plans'][$ref] ?? [];
                $lines[] = '   ➕ «'.self::name($p, (string) $ref).'» به '.Num::persian((string) count($ids)).' سرویس اضافه می‌شود'
                    .($plans !== [] ? ' (پلن‌های '.implode('، ', array_slice($plans, 0, 4)).(count($plans) > 4 ? '…' : '').')' : '');
            }
            foreach ($p['remove'] as $ref => $ids) {
                $lines[] = '   ➖ «'.self::name($p, (string) $ref).'» روی '.Num::persian((string) count($ids)).' سرویس هست ولی پلنشان تیکش نزده';
            }

            $skipped = array_filter([
                'trial' => 'تست/اضطراری (دست نمی‌خورد)',
                'no_plan' => 'بدون پلن مشخص',
                'no_ticks' => 'پلنشان روی این سرور تیکی ندارد',
                'not_on_panel' => 'در پنل پیدا نشد',
                'last_location' => 'حذف لوکیشن، سرویس را بی‌لوکیشن می‌کرد',
            ], fn ($label, $key) => ($p['skipped'][$key] ?? 0) > 0, ARRAY_FILTER_USE_BOTH);
            foreach ($skipped as $key => $label) {
                $lines[] = '   ⏭ '.Num::persian((string) $p['skipped'][$key]).' سرویس: '.$label;
            }
        }

        if ($p['group'] !== null) {
            $g = $p['group'];
            $lines[] = '';
            $lines[] = '🏷 گروه کاربری «'.$g['name'].'»:';
            $lines[] = $g['assign'] === []
                ? '   ✅ همهٔ کلاینت‌های این سرور گروه دارند.'
                : '   ➕ '.Num::persian((string) count($g['assign'])).' کلاینت به این گروه می‌رود';
            if ($g['foreign'] > 0) {
                $lines[] = '   ⏭ '.Num::persian((string) $g['foreign']).' کلاینت گروه دیگری دارد که دستی در پنل گذاشته شده؛ دست نمی‌خورد.';
            }
        }

        $lines[] = '';
        $lines[] = 'شناسهٔ کلاینت‌ها، لینک اشتراک و حجم مصرفی عوض نمی‌شود؛ لوکیشن تازه خودش در همان لینک اشتراک ظاهر می‌شود.';

        return implode("\n", $lines);
    }

    /** @param  array<string, mixed>  $p */
    public static function previewKeyboard(Panel $panel, array $p): InlineKeyboardMarkup
    {
        $adds = array_sum(array_map('count', $p['add']));
        $groups = $p['group'] !== null ? count($p['group']['assign']) : 0;
        $removes = array_sum(array_map('count', $p['remove']));

        $kb = InlineKeyboardMarkup::make();
        if ($adds + $groups > 0) {
            $kb->addRow(InlineKeyboardButton::make('✅ اعمال (افزودن لوکیشن‌ها و گروه)', callback_data: "svcsyncgo:{$panel->id}:add"));
        }
        if ($removes > 0) {
            $kb->addRow(InlineKeyboardButton::make('➖ حذف لوکیشن‌های اضافه هم…', callback_data: "svcsyncrm:{$panel->id}"));
        }

        return $kb->addRow(InlineKeyboardButton::make('🧩 لوکیشن‌های این پنل', callback_data: "panelloc:{$panel->id}"));
    }

    /** @param  array<string, mixed>  $r  PanelServiceSync::apply() */
    public static function resultText(Panel $panel, array $r, string $action): string
    {
        $p = $r['preview'];
        $lines = [
            (in_array($action, self::QUIET, true) ? '🔄 همگام‌سازی خودکار' : '✅ همگام‌سازی')." سرویس‌های «{$panel->name}» با پنل",
            '━━━━━━━━━━━━━━',
        ];
        foreach ($p['add'] as $ref => $ids) {
            $lines[] = '➕ «'.self::name($p, (string) $ref).'» → '.Num::persian((string) count($ids)).' سرویس';
        }
        if (in_array($action, [self::FULL, self::AUTO_FULL], true)) {
            foreach ($p['remove'] as $ref => $ids) {
                $lines[] = '➖ «'.self::name($p, (string) $ref).'» از '.Num::persian((string) count($ids)).' سرویس برداشته شد';
            }
        }
        if ($r['grouped'] > 0) {
            $lines[] = '🏷 '.Num::persian((string) $r['grouped']).' کلاینت به گروه «'.$p['group']['name'].'» رفت';
        }
        if ($r['added'] + $r['removed'] + $r['grouped'] === 0 && $r['errors'] === []) {
            $lines[] = 'چیزی برای تغییر نبود؛ همه چیز با پنل یکی است.';
        }
        if ($r['refreshed'] > 0) {
            $lines[] = '🔁 کانفیگ‌های ذخیره‌شدهٔ '.Num::persian((string) $r['refreshed']).' سرویس هم تازه شد.';
        }
        if ($r['errors'] !== []) {
            $lines[] = '';
            $lines[] = '⚠️ '.Num::persian((string) count($r['errors'])).' خطا از پنل:';
            foreach (array_slice($r['errors'], 0, 5) as $error) {
                $lines[] = '   • '.mb_substr($error, 0, 160);
            }
        }
        if ($action === self::AUTO) {
            $lines[] = '';
            $lines[] = 'این کار بعد از تیک‌زدن لوکیشن روی پلن انجام شد. خاموش‌کردنش: «پنل ← تنظیمات پیشرفته».';
        }
        if ($action === self::AUTO_FULL) {
            $lines[] = '';
            $lines[] = 'این کار بعد از برداشتن تیک لوکیشن از پلن انجام شد. خاموش‌کردنش: «پنل ← تنظیمات پیشرفته».';
        }

        return implode("\n", $lines);
    }

    private static function name(array $p, string $ref): string
    {
        return $p['names'][$ref] ?? ('اینباند '.$ref);
    }

    private static function back(Panel $panel): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('🧩 لوکیشن‌های این پنل', callback_data: "panelloc:{$panel->id}"),
        );
    }
}
