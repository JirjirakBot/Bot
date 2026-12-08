<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Location;
use App\Models\Panel;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Migration\ShopImport;
use App\Services\Migration\SourceDetector;
use App\Support\BackupFile;
use App\Support\Num;
use App\Support\TelegramSender;
use App\Support\Ui;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Runs a shop migration off the webhook, and tells the admin what happened.
 *
 * Twenty-seven thousand rows is minutes of work, and Telegram gives a webhook seconds — so this can
 * only ever be a job. It rides the `bulk` queue for the same reason the broadcasts do: a migration
 * must never sit in front of a customer who has just paid and is waiting for a config.
 *
 * No retries. The import is idempotent, so a retry would be SAFE — but a run that failed half way
 * has already told the admin, and a silent second attempt would either succeed while they are
 * mid-panic or fail again for the same reason. Re-running is one tap, and it is theirs to make.
 */
class ShopImportJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Long enough for a large shop; the work is bounded by the file, not by the network. */
    public int $timeout = 1800;

    public int $uniqueFor = 1800;

    public function uniqueId(): string
    {
        return 'shop-import:'.$this->tenantId;
    }

    /**
     * @param  array<int|string,array{panel_id:int,location_id:?int}>  $serverMap
     * @param  array<int|string,array{plan_id:int}>  $planMap  optional — see MigrationScreen
     */
    public function __construct(
        public int $tenantId,
        public string $path,
        public string $sourceKey,
        public array $serverMap,
        public int $adminChatId,
        public array $planMap = [],
    ) {
        $this->onQueue('bulk');
    }

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);

        if (! $tenant || ! is_readable($this->path)) {
            return;
        }

        // bot:purge sweeps uploads by age, and a mapping session can outlast its window. A running
        // import re-opens the dump on every pass, so the file is marked fresh for as long as it is used.
        @touch($this->path);

        try {
            $source = SourceDetector::make($this->sourceKey, BackupFile::open($this->path));
            $import = new ShopImport($tenant, $source, $this->sourceKey, ...$this->liveMaps($tenant));
            $counts = $import->run();

            AuditLog::record($tenant->id, 'migration.'.$this->sourceKey, $this->adminChatId, $tenant, $counts);
            $this->tell($tenant, $this->report($counts, $import->firstError));
        } catch (Throwable $e) {
            report($e);

            // The message says what was already written, because a migration that stops half way is
            // not undone by saying nothing — the seller needs to know the rows are there and that
            // running it again will finish rather than double them.
            $this->tell($tenant, Ui::screen(
                '❌ انتقال ناتمام ماند',
                'بخشی از داده‌ها منتقل شد و بقیه نه.',
                '',
                'خطا: '.mb_substr($e->getMessage(), 0, 200),
                '',
                'می‌توانید همان فایل را دوباره بفرستید — رکوردهای منتقل‌شده تکراری نمی‌شوند و ادامهٔ کار انجام می‌شود.',
            ));
        } finally {
            // The dump holds every customer's phone number and the shop's whole sales history. It
            // has served its purpose the moment the import ends, either way.
            @unlink($this->path);
        }
    }

    public function failed(Throwable $e): void
    {
        @unlink($this->path);
    }

    /**
     * The maps as they stand NOW, against this shop's panels and plans.
     *
     * The admin chose them minutes ago on a screen that checked each id — but the job runs later, and
     * a panel or plan deleted in between made every service on it fail the foreign key, one by one.
     * A target that is gone is dropped here instead: its services count as unmapped (the report says
     * so, and a re-run with the panel re-added fixes it) and a product whose plan is gone imports
     * without one.
     *
     * @return array{0:array<string,array>,1:array<string,array>}
     */
    private function liveMaps(Tenant $tenant): array
    {
        $panels = Panel::where('tenant_id', $tenant->id)->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $plans = Plan::where('tenant_id', $tenant->id)->pluck('id')->map(fn ($id) => (int) $id)->flip();

        $servers = array_filter(
            $this->serverMap,
            fn ($t) => ! empty($t['skip']) || (isset($t['panel_id']) && $panels->has((int) $t['panel_id'])),
        );

        // A location has a foreign key too, and must still belong to the panel it was chosen under.
        // One that is gone is not a reason to lose the server — its services go onto the panel with
        // no location, which is what an unlocated import is anyway.
        $locations = Location::where('tenant_id', $tenant->id)->pluck('panel_id', 'id');
        foreach ($servers as $key => $target) {
            $location = $target['location_id'] ?? null;
            if ($location !== null && (int) ($locations[(int) $location] ?? 0) !== (int) ($target['panel_id'] ?? -1)) {
                $servers[$key]['location_id'] = null;
            }
        }
        $products = array_filter(
            $this->planMap,
            fn ($t) => isset($t['plan_id']) && $plans->has((int) $t['plan_id']),
        );

        return [$servers, $products];
    }

    /** @param  array<string,int>  $c */
    private function report(array $c, ?string $firstError = null): string
    {
        $lines = [
            Ui::field('👤', 'مشتریان', Num::persian((string) $c['users']).' نفر'),
            Ui::field('👛', 'تراکنش‌های کیف پول', Num::persian((string) $c['wallet']).' مورد'),
            Ui::field('📦', 'سرویس‌ها', Num::persian((string) $c['services']).' مورد'),
            Ui::field('💳', 'پرداخت‌ها', Num::persian((string) $c['payments']).' مورد'),
        ];

        // Only the ones that actually happened. A migration report full of zeroes reads as a list of
        // things that went wrong.
        if ($c['services_unmapped'] > 0) {
            $lines[] = '';
            $lines[] = '⚠️ '.Num::persian((string) $c['services_unmapped']).' سرویس منتقل نشد، چون سرور آن‌ها به هیچ پنلی وصل نشده بود. '
                .'پنل را اضافه کنید، دوباره فایل را بفرستید و این بار آن سرور را هم به یک پنل وصل کنید.';
        }
        if (($c['services_skipped'] ?? 0) > 0) {
            $lines[] = '';
            $lines[] = '⏭ '.Num::persian((string) $c['services_skipped']).' سرویس روی سرورهایی بود که خودتان «رد» کردید و منتقل نشد.';
        }
        if (($c['services_removed'] ?? 0) > 0) {
            $lines[] = '';
            $lines[] = '🗑 '.Num::persian((string) $c['services_removed']).' سرویس در انتقال قبلی آمده بود و بعد در همین ربات حذف شده؛ دوباره ساخته نشد.';
        }
        if (($c['wallet_adjusted'] ?? 0) > 0) {
            $lines[] = '';
            $lines[] = '👛 موجودی '.Num::persian((string) $c['wallet_adjusted']).' مشتری که از قبل در این ربات بودند (یا در فایل جدید تغییر کرده بود) '
                .'به‌روز شد و در تاریخچهٔ کیف پولشان ثبت شد.';
        }
        if (($c['wallet_unverified'] ?? 0) > 0) {
            $lines[] = '';
            $lines[] = '🔍 '.Num::persian((string) $c['wallet_unverified']).' مشتری را نسخهٔ قبلی انتقال آورده بود و موجودی‌شان اینجا با فایل '
                .'فرق دارد. ممکن است از قبل در ربات بوده‌اند و موجودی قبلی‌شان منتقل نشده؛ یک بار دستی بررسی کنید.';
        }
        if (($c['rows_failed'] ?? 0) > 0) {
            $lines[] = '';
            $lines[] = '⚠️ '.Num::persian((string) $c['rows_failed']).' ردیف ذخیره نشد و بقیه منتقل شدند'
                .($firstError !== null ? ' — اولین خطا: <code>'.e($firstError).'</code>' : '').'.';
        }
        if (($c['services_unplanned'] ?? 0) > 0) {
            $lines[] = '';
            $lines[] = '📦 '.Num::persian((string) $c['services_unplanned']).' سرویس بدون پلن منتقل شد. '
                .'این‌ها کار می‌کنند و دیده می‌شوند، ولی مشتری اولین بار که «🔄 تمدید» را بزند خودش باید پلن را انتخاب کند. '
                .'برای اینکه لازم نباشد، همان فایل را دوباره بفرستید و این بار «📦 نگاشت پلن‌ها» را هم پر کنید.';
        }
        if (($c['services_undelivered'] ?? 0) > 0) {
            // Not «unpaid» any more: this counts every invoice that never became a usable account,
            // and on a Foxima shop most of them are accounts the panel no longer has rather than
            // invoices nobody paid. Telling the seller «۱۰۸ فاکتور پرداخت‌نشده» about a shop with a handful
            // of those is a number they cannot reconcile with anything.
            $lines[] = '';
            $lines[] = 'ℹ️ '.Num::persian((string) $c['services_undelivered']).' مورد، سرویس فعالی روی پنل نداشت '
                .'(پرداخت‌نشده، ناموفق، اکانتی که از پنل حذف شده بود، یا تستی که تمام شده) و منتقل نشد. '
                .'تست‌های گرفته‌شده روی مشتری ثبت شده‌اند و دوباره تست رایگان نمی‌گیرند.';
        }
        if ($c['users_skipped'] > 0) {
            $lines[] = '';
            $lines[] = 'ℹ️ '.Num::persian((string) $c['users_skipped']).' ردیف کاربر بدون شناسهٔ تلگرام بود و رد شد.';
        }
        if ($c['agents'] > 0) {
            $lines[] = '';
            $lines[] = '🤝 '.Num::persian((string) $c['agents']).' نفر در '.SourceDetector::label($this->sourceKey).' «نماینده» بودند. '
                .'اعتبار و سقف بدهی نمایندگی منتقل نمی‌شود؛ از «🤝 نمایندگی‌ها» آن‌ها را تعریف کنید.';
        }

        $lines[] = '';
        $lines[] = '✅ مشتریان از همین حالا سرویس‌ها و موجودی‌شان را در ربات می‌بینند.';

        return Ui::screen('📥 انتقال از '.SourceDetector::label($this->sourceKey).' انجام شد', ...$lines);
    }

    private function tell(Tenant $tenant, string $text): void
    {
        TelegramSender::toTenantChat($tenant, $this->adminChatId, fn ($bot) => $bot->sendMessage(
            text: $text,
            chat_id: $this->adminChatId,
            parse_mode: 'HTML',
        ));
    }
}
