<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Services\ShopExport\ExportFiles;
use App\Services\ShopExport\ExportGate;
use App\Services\ShopExport\ExportPackager;
use App\Services\ShopExport\ShopExporter;
use App\Support\AdminNotifier;
use App\Support\ExportSchedule;
use App\Support\Jalali;
use App\Support\NotificationChannels;
use App\Support\Num;
use App\Support\TelegramSender;
use App\Support\TelegramUpload;
use App\Support\Ui;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\File;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «📦 خروجی کامل اطلاعات» — build the shop's export and hand it to the owner who asked.
 *
 * On the `bulk` queue with the broadcasts and the migrations: it reads every table the shop has and
 * must never sit in front of a customer waiting for a config. One try — a run that failed has
 * already told the owner, and a silent second attempt would send a file they were told was not
 * coming.
 *
 * ── The password ────────────────────────────────────────────────────────────────────────────
 *
 * When the owner chose «🔐 رمز فایل», the password travels in this job's payload and nowhere else:
 * never in the user's meta, the cache, a log line or a message back to them. ShouldBeEncrypted keeps
 * it unreadable in Redis and in Horizon; every exception is caught inside handle(), so the job does
 * not fail and no failed_jobs row keeps a copy either.
 *
 * Deploy note: this is queue code — `docker compose restart horizon` after changing it.
 */
class ShopExportJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * Minutes of reading and zipping, then the uploads — each sized by uploadTimeout(), so a slow link
     * to Telegram still gets three full 45 MB parts out. Under ExportGate::LOCK_SECONDS (a killed
     * worker's lock expires on its own) and under the redis `retry_after` (or a second worker would
     * start the same export underneath this one). ShopExportTest pins all three.
     */
    public int $timeout = 3300;

    /** Which directory this run builds in — fixed at dispatch, so failed() can find it after a kill. */
    public string $runId;

    /** Set when Telegram refused the destination for good (bot thrown out, channel gone, no right to post). */
    private bool $destinationRefused = false;

    public function __construct(
        public int $tenantId,
        public int $chatId,
        public ?int $statusMessageId,
        public string $lockOwner,
        #[\SensitiveParameter] public ?string $password = null,
        // The topic inside $chatId, when the destination is a forum's «💾 بکاپ اطلاعات» topic.
        public ?int $threadId = null,
        // Further destinations, each sent the parts already uploaded (by file_id, not a second
        // upload): a scheduled backup with no channel goes to every full admin's DM.
        /** @var list<array{chat_id:int, thread_id:?int}> */
        public array $alsoTo = [],
        // Built by bot:scheduled-exports rather than tapped: no ⏳ message to edit, and nobody is
        // looking at the chat when it lands, so a failure is told to the shop's ops stream.
        public bool $automatic = false,
    ) {
        $this->runId = now()->format('Ymd-His').'-'.bin2hex(random_bytes(4));
        $this->onQueue('bulk');
    }

    public function runDir(): string
    {
        return ExportFiles::tenantDir($this->tenantId).'/'.$this->runId;
    }

    /** How long one part may take to upload — see TelegramUpload, shared with the database backup. */
    public static function uploadTimeout(int $bytes): int
    {
        return TelegramUpload::timeout($bytes);
    }

    public function handle(ShopExporter $exporter, ExportPackager $packager): void
    {
        $tenant = Tenant::find($this->tenantId);
        // Suspended since it was queued — or its seller was — and the shop's customer list does not
        // leave in its name. The scheduler asked too, but a backup can wait an hour on the bulk queue.
        if (! $tenant || ! $tenant->isOperational()) {
            ExportGate::release($this->tenantId, $this->lockOwner);

            return;
        }
        // A newer run has this shop (see ExportGate::stillHeld); the lock is theirs, not ours to release.
        if (! ExportGate::stillHeld($this->tenantId, $this->lockOwner)) {
            return;
        }

        // Anything an interrupted earlier run left behind for this shop goes first.
        ExportFiles::purgeStale(time() - ExportFiles::STALE_SECONDS, $tenant->id);

        $dir = $this->runDir();
        $sent = 0;
        $of = 0;

        try {
            $limit = max(4096, (int) config('backup.shop_export.part_bytes', 45 * 1024 * 1024));
            $fileBytes = (int) config('backup.shop_export.file_bytes', 0) ?: (int) floor($limit * 0.9);
            $encrypted = $this->password !== null && $this->password !== '';

            $built = $exporter->build($tenant, $dir, $fileBytes);
            $at = now();
            $base = self::baseName($tenant, $at->format('Ymd-Hi'));

            $parts = $packager->pack(
                $dir,
                $built['files'],
                $base,
                $limit,
                fn (int $part, int $of, array $files) => [
                    'manifest.json' => ShopExporter::manifest($tenant, $built, $at, $part, $of, $files, $encrypted),
                    'README.txt' => ShopExporter::readme($tenant, $part, $of),
                ],
                $encrypted ? $this->password : null,
            );

            $of = count($parts);
            foreach ($parts as $i => $path) {
                $caption = $this->caption($tenant, $built, $i + 1, $of, $encrypted);
                $timeout = self::uploadTimeout((int) filesize($path));
                // The handle is handed to Guzzle, whose stream wrapper owns it and closes it when the
                // request is released — the same contract as every other upload in the bot. Opened
                // inside the closure, so a 429 retry sends the file from its start again.
                $bot = TelegramSender::bot($tenant);
                if (! $bot) {
                    throw new RuntimeException('Export part '.($i + 1).' could not be uploaded: the shop has no bot.');
                }
                [$outcome, $message] = TelegramSender::send((string) $tenant->id, fn () => $bot->sendDocument(
                    document: InputFile::make(fopen($path, 'rb'), basename($path)),
                    chat_id: $this->chatId,
                    message_thread_id: $this->threadId,
                    caption: $caption,
                    clientOpt: ['timeout' => $timeout],
                ));

                // A scheduled backup going to the admins' DMs: one admin who blocked the bot is one
                // reader gone, not the backup's destination gone. The next admin takes the upload —
                // and every part after it — instead of the whole schedule switching itself off with
                // nobody having received a file. Only before anything has gone out: a later part
                // refused part-way is a failed run. (The next run asks the first admin again — the
                // destinations are rebuilt every run, and a block can be lifted.)
                while ($outcome === 'skipped' && $this->automatic && $sent === 0 && $this->alsoTo !== []
                    && ! self::isBackupChannel($tenant, $this->chatId)) {
                    $next = array_shift($this->alsoTo);
                    $this->chatId = (int) $next['chat_id'];
                    $this->threadId = $next['thread_id'] ?? null;
                    [$outcome, $message] = TelegramSender::send((string) $tenant->id, fn () => $bot->sendDocument(
                        document: InputFile::make(fopen($path, 'rb'), basename($path)),
                        chat_id: $this->chatId,
                        message_thread_id: $this->threadId,
                        caption: $caption,
                        clientOpt: ['timeout' => $timeout],
                    ));
                }

                if ($outcome !== 'sent') {
                    // «skipped» is Telegram refusing this chat for good — the bot thrown out, the
                    // channel deleted, the right to post taken — not a bad minute.
                    // Paused only for the backup CHANNEL refusing: that is the destination gone. Every
                    // admin's DM refusing is a run that failed, said so, and tried again next interval.
                    $this->destinationRefused = $outcome === 'skipped' && self::isBackupChannel($tenant, $this->chatId);
                    throw new RuntimeException('Export part '.($i + 1)." could not be uploaded to Telegram ({$outcome}).");
                }
                $sent++;

                // The other destinations get the file Telegram already holds. A second upload of a
                // 45 MB part per admin would be minutes of transfer for bytes Telegram has.
                $fileId = $message?->document?->file_id;
                foreach ($this->alsoTo as $to) {
                    if (! $fileId) {
                        break;
                    }
                    TelegramSender::send((string) $tenant->id, fn () => $bot->sendDocument(
                        document: $fileId,
                        chat_id: (int) $to['chat_id'],
                        message_thread_id: $to['thread_id'] ?? null,
                        caption: $caption,
                    ));
                }
            }

            // A scheduled backup has no person behind it: `chatId` is the backup channel, not an actor.
            // Logged as the actor it was, a channel's -100… id overflowed the unsigned `actor_id` and
            // every automatic backup's audit row was lost (dozens by the time it was noticed).
            AuditLog::record($tenant->id, 'shop.export', $this->automatic ? null : $this->chatId, $tenant, [
                'chat_id' => $this->chatId,
                'parts' => $of,
                'encrypted' => $encrypted,
                'automatic' => $this->automatic,
                'records' => array_map(fn (array $s) => $s['records'], $built['sections']),
            ]);

            // A scheduled backup's caption says everything; a «✅ آماده شد» after every file would be
            // one more message per run in a channel that exists to hold files.
            if (! $this->automatic) {
                $this->status($tenant, $this->doneText($built, $of, $encrypted));
            }
        } catch (Throwable $e) {
            report($e);

            if ($this->automatic) {
                $this->destinationRefused
                    ? self::pauseSchedule($tenant, $this->chatId)
                    : self::tellAutomaticFailure($tenant, $sent, $of);
            } else {
                // A failed run does not count against the owner's hour — THEIR hour. A scheduled run
                // never started one (ExportGate::begin(cooldown: false)), so it has none to forgive,
                // and forgiving here would lift the brake on a tap made minutes earlier.
                ExportGate::forgiveCooldown($tenant->id);
                $this->status($tenant, self::failureText($sent, $of));
            }
        } finally {
            // Sent or not, the files are a copy of every customer's details: they do not stay.
            File::deleteDirectory($dir);
            ExportGate::release($tenant->id, $this->lockOwner);
        }
    }

    /**
     * Only reached when the worker itself gave up — a timeout, or a worker killed by a deploy and the
     * job failed on its next reservation. handle() catches everything else, so its `finally` never ran
     * here: the files are deleted, the gate lifted and the owner told from this side instead. Left
     * alone, the run's copy of every customer sat on disk until the next day's sweep and the owner
     * watched «⏳ در حال آماده‌سازی…» for ever.
     */
    public function failed(?Throwable $e): void
    {
        File::deleteDirectory($this->runDir());
        ExportGate::release($this->tenantId, $this->lockOwner);
        if (! $this->automatic) {
            ExportGate::forgiveCooldown($this->tenantId);   // the owner's hour, see handle()
        }

        try {
            if ($tenant = Tenant::find($this->tenantId)) {
                $this->automatic
                    ? self::tellAutomaticFailure($tenant, 0, 0)
                    : $this->status($tenant, self::failureText(0, 0));
            }
        } catch (Throwable $notice) {
            report($notice);
        }
    }

    /** What went wrong, in the owner's words — and, when some parts did arrive, which ones. */
    private static function failureText(int $sent, int $of): string
    {
        return Ui::screen(
            '❌ ساخت خروجی ناموفق بود',
            $sent > 0 && $of > 1
                ? 'بخش '.($sent === 1 ? '۱' : '۱ تا '.Num::persian((string) $sent)).' از '.Num::persian((string) $of).' رسید و بقیه ارسال نشد. خروجی ناقص است؛ آن را کامل در نظر نگیرید.'
                : 'مشکلی پیش آمد و فایل کامل ارسال نشد.',
            '',
            'چند دقیقه بعد دوباره «📦 ساخت خروجی» را بزنید. اگر باز هم تکرار شد، به پشتیبانی خبر دهید.',
        );
    }

    /**
     * A scheduled run that did not complete, told on the ops stream: nobody tapped anything, so
     * nobody is waiting on a ⏳ message — and a backup that silently stops is the failure that
     * matters, found only on the day the backup is needed.
     */
    private static function tellAutomaticFailure(Tenant $tenant, int $sent, int $of): void
    {
        AdminNotifier::send($tenant, Ui::screen(
            '⚠️ بکاپ خودکار ساخته نشد',
            $sent > 0 && $of > 1
                ? 'بخش '.Num::persian((string) $sent).' از '.Num::persian((string) $of).' رسید و بقیه ارسال نشد؛ این بکاپ ناقص است.'
                : 'این نوبت بکاپ فرستاده نشد.',
            'نوبت بعدی طبق زمان‌بندی دوباره ساخته می‌شود. اگر تکرار شد، از «📦 خروجی کامل اطلاعات» دستی بسازید.',
        ), stream: 'ops');
    }

    /**
     * The channel refused the bot for good — thrown out, deleted, the right to post taken. Every later
     * run would build the whole export again only to be refused again, every interval, for ever; so
     * the schedule switches itself off and the owner and full admins are told, in private, what
     * switches it back on: reconnect the channel, then the backups.
     */
    /** Is this chat the shop's «💾 بکاپ اطلاعات» channel (rather than one admin's DM)? */
    private static function isBackupChannel(Tenant $tenant, int $chatId): bool
    {
        $channel = NotificationChannels::for($tenant, 'backups');

        return $channel !== null && (int) $channel['chat_id'] === $chatId;
    }

    private static function pauseSchedule(Tenant $tenant, int $chatId): void
    {
        ExportSchedule::switchOff($tenant);
        AuditLog::record($tenant->id, 'shop.export.schedule_paused', null, $tenant, ['chat_id' => $chatId]);

        $channel = NotificationChannels::for($tenant, 'backups');
        $where = $channel && (int) $channel['chat_id'] === $chatId
            ? 'کانال «'.Ui::label($channel['title'] ?: 'بکاپ', 40).'»'
            : 'مقصد بکاپ';
        $text = Ui::screen(
            '⏸ بکاپ خودکار خاموش شد',
            "ربات دیگر نمی‌تواند در {$where} پیام بفرستد — از کانال حذف شده، کانال پاک شده یا اجازهٔ ارسال ندارد.",
            '',
            'ربات را دوباره در کانال ادمین کنید (یا در «📡 مقصد اعلان‌ها» مقصد «💾 بکاپ اطلاعات» را عوض کنید)، سپس بکاپ خودکار را از «📦 خروجی کامل اطلاعات» روشن کنید.',
        );
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('📡 مقصد اعلان‌ها', callback_data: 'admin:notifychannels'))
            ->addRow(InlineKeyboardButton::make('📦 خروجی کامل اطلاعات', callback_data: 'admin:dataexport'));

        foreach (ExportSchedule::fullAdminChats($tenant) as $id) {
            AdminNotifier::sendTo($tenant, $id, $text, $kb);
        }
    }

    /** `@shopbot-export-20260101-1200` — the bot's public name, never an internal id. */
    public static function baseName(Tenant $tenant, string $stamp): string
    {
        $name = preg_replace('/[^A-Za-z0-9_]+/', '', (string) $tenant->bot_username) ?: 'shop';

        return "{$name}-export-{$stamp}";
    }

    private function caption(Tenant $tenant, array $built, int $part, int $of, bool $encrypted): string
    {
        $lines = ['📦 خروجی کامل اطلاعات «'.Ui::label($tenant->brandName(), 40).'»'];
        if ($this->automatic) {
            $lines[] = '⏱ بکاپ خودکار · '.Jalali::dateTime(now());
        }
        if ($of > 1) {
            $lines[] = '🧩 بخش '.Num::persian((string) $part).' از '.Num::persian((string) $of);
        }
        if ($encrypted) {
            $lines[] = '🔐 رمزدار (AES-256) — با 7-Zip یا WinRAR باز کنید.';
        }
        if ($part === 1) {
            $lines[] = '👤 مشتریان: '.Num::persian((string) ($built['sections']['customers']['records'] ?? 0))
                .' · 🧾 سفارش‌ها: '.Num::persian((string) ($built['sections']['orders']['records'] ?? 0));
        }

        return implode("\n", $lines);
    }

    private function doneText(array $built, int $of, bool $encrypted): string
    {
        $count = fn (string $section) => Num::persian((string) ($built['sections'][$section]['records'] ?? 0));

        return Ui::screen(
            '✅ خروجی آماده شد',
            $of > 1
                ? '📦 '.Num::persian((string) $of).' فایل ZIP در همین چت فرستاده شد. همهٔ بخش‌ها را نگه دارید.'
                : '📦 فایل ZIP در همین چت فرستاده شد.',
            '',
            Ui::field('👤', 'مشتریان', $count('customers')),
            Ui::field('🛰', 'سرویس‌ها', $count('services')),
            Ui::field('🧾', 'سفارش‌ها', $count('orders')),
            Ui::field('💳', 'پرداخت‌ها', $count('payments')),
            Ui::field('👛', 'تراکنش‌های کیف پول', $count('wallet_transactions')),
            '',
            $encrypted
                ? '🔐 فایل رمز دارد. ربات رمز را نگه نداشته؛ اگر فراموشش کنید فایل باز نمی‌شود.'
                : '⚠️ این فایل اطلاعات مشتریان را دارد؛ آن را جای امن نگه دارید.',
            '🗑 نسخه‌ای روی سرور نگه داشته نشد.',
        );
    }

    /** Edit the «⏳ در حال آماده‌سازی…» message into the outcome, or send one if it is gone. */
    private function status(Tenant $tenant, string $text): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:dataexport'));

        $edited = $this->statusMessageId !== null
            ? TelegramSender::toTenantChat($tenant, $this->chatId, fn (Nutgram $bot) => $bot->editMessageText(
                text: $text,
                chat_id: $this->chatId,
                message_id: $this->statusMessageId,
                reply_markup: $keyboard,
            ))
            : 'failed';

        if ($edited !== 'sent') {
            TelegramSender::toTenantChat($tenant, $this->chatId, fn (Nutgram $bot) => $bot->sendMessage(
                text: $text,
                chat_id: $this->chatId,
                reply_markup: $keyboard,
            ));
        }
    }
}
