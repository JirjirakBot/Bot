<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\ShopImportJob;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Plan;
use App\Services\Migration\SourceDetector;
use App\Support\AdminNav;
use App\Support\BackupArchive;
use App\Support\BackupFile;
use App\Support\Num;
use App\Support\SecretScrubber;
use App\Support\Ui;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * «📥 انتقال از ربات قبلی» — bringing another bot's shop into this one.
 *
 * WizWiz and Mirza both, and which one is never asked: the tables in the file already say it, and a
 * seller who picks wrong from a menu gets an import that reads zero rows and calls it a success. See
 * SourceDetector.
 *
 * The seller sends the backup their old bot produced; this reads it, shows them what is inside, asks
 * the one question it cannot answer on its own, and then runs the import in the background.
 *
 * ── The one question ────────────────────────────────────────────────────────────────────────
 *
 * WizWiz keeps panel addresses and passwords in a table that every shared backup has stripped, so a
 * service that says `server_id = 3` names a machine this bot has never heard of. Only the seller
 * knows which of their panels that was. Everything else is derived from the file; this is asked, one
 * server at a time, with the number of services riding on each answer shown next to it — because
 * «۴۱۰۰ سرویس» and «۳ سرویس» are the same question and very different amounts of care.
 *
 * ── The second question, and why it is optional ─────────────────────────────────────────────
 *
 * A renewal in this bot IS a plan, and the other bot names its own product. So the seller is also
 * asked which of their plans each of those products became — «۲۵ گیگ | بدون محدودیت کاربر» → a plan
 * here — because without it every imported service is one this bot can show and cannot renew.
 *
 * Unlike the servers, this one is skippable. A service on an unmapped SERVER cannot be imported at
 * all (there is nowhere to put it); a service on an unmapped product is a real service on a real
 * panel and importing it is right — the customer is simply asked which plan to renew on the first
 * time they tap «تمدید». Mapping it here is what spares them that question.
 *
 * ── Why nothing is written until the last tap ───────────────────────────────────────────────
 *
 * Reading the file writes nothing. The counts, the server list and the mapping all live in the
 * admin's own wizard payload, so an admin who walks away, sends the wrong file, or changes their
 * mind has changed nothing about the shop. The import itself is one confirmed tap, and it is the
 * only step that touches the database.
 */
class MigrationScreen extends BotScreen
{
    /** Where an uploaded dump waits for its job. Outside `public/`, and deleted after the import. */
    private const DIR = 'migrations';

    /** Telegram will not hand a bot a file bigger than this, so a larger one is a wasted round trip. */
    private const MAX_BYTES = 20 * 1024 * 1024;

    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $panels = $context->tenant->panels()->count();
        $wizard = $context->user()->meta['migration_wizard'] ?? null;

        $kb = InlineKeyboardMarkup::make();
        $lines = [
            'پشتیبان دیتابیس ربات قبلی‌تان را بفرستید تا مشتریان، کیف پول، سرویس‌ها و سوابق پرداختشان به این ربات منتقل شود.',
            '',
            '🤖 ربات‌های پشتیبانی‌شده: '.implode(' · ', SourceDetector::labels()),
            '',
            '📄 فایل باید خروجی دیتابیس همان ربات باشد — <code>.sql</code>، فایل <code>.json</code> پشتیبان کامل '
                .'ویزاسکای، یا همان <code>.zip</code> که دکمهٔ پشتیبان ربات قبلی به شما داده (حداکثر ۲۰ مگابایت). '
                .'اگر zip بفرستید، خودمان فایل پشتیبان را از داخلش بیرون می‌کشیم.',
            '',
            'ℹ️ نوع ربات را هم خودمان از داخل فایل تشخیص می‌دهیم؛ لازم نیست چیزی انتخاب کنید.',
            '',
            '⚠️ پیش از انتقال، پنل‌های خودتان را در همین ربات اضافه کنید. باید بگویید هر سرور ربات قبلی '
                .'روی کدام پنل شماست — سرویسی که سرورش مشخص نشود منتقل نمی‌شود.',
            '',
            'ℹ️ این کار روی پنل‌ها چیزی نمی‌سازد و چیزی پاک نمی‌کند؛ فقط همین ربات را با سرویس‌هایی که از قبل دارید آشنا می‌کند.',
        ];

        if ($panels === 0) {
            $lines[] = '';
            $lines[] = '❌ هنوز هیچ پنلی اضافه نکرده‌اید. اول از «🖥 پنل‌ها» پنل خود را اضافه کنید.';
            $kb->addRow(InlineKeyboardButton::make('🖥 پنل‌ها', callback_data: 'admin:panels'));
        } else {
            $kb->addRow(InlineKeyboardButton::make('📤 ارسال فایل پشتیبان', callback_data: 'wzupload', style: Ui::PRIMARY));
        }

        if (is_array($wizard) && ($wizard['path'] ?? '') !== '') {
            $kb->addRow(InlineKeyboardButton::make('↩️ ادامهٔ انتقال قبلی', callback_data: 'wzmap'));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:tools'));

        $context->bot->editMessageText(
            text: Ui::screen('📥 انتقال از ربات قبلی', ...$lines),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function askFile(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'migrationfile'])]);

        $context->bot->editMessageText(
            text: Ui::screen(
                '📤 ارسال فایل پشتیبان',
                'فایل پشتیبان ربات قبلی را همین‌جا بفرستید — <code>.sql</code>، <code>.json</code> یا <code>.zip</code>.',
                '',
                'به‌صورت «فایل» بفرستید، نه متن. تا ۲۰ مگابایت پذیرفته می‌شود.',
            ),
            reply_markup: $this->cancelRow(false),
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * They typed instead of attaching.
     *
     * This step waits for a document, so a typed reply has nowhere to go — and «nowhere to go» in
     * this bot means the message is silently eaten and the admin is left looking at a prompt that
     * appears to have ignored them. The step stays armed, so the file they send next still lands.
     */
    public function rejectText(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $this->reask($context, $admin, 'migrationfile',
            '❌ فایل را به‌صورت «فایل» (Document) بفرستید، نه به‌صورت متن. '
            .'در تلگرام از دکمهٔ 📎 گزینهٔ File را انتخاب کنید. فایل <code>.sql</code>، <code>.json</code> یا <code>.zip</code> قبول است.');
    }

    /**
     * A document arrived. Ours only if this admin asked for one.
     *
     * Registered globally (`onDocument`), so the first thing it does is establish that it is being
     * spoken to: any other document — a customer sending a PDF, an admin sharing a screenshot as a
     * file — belongs to somebody else and must fall through in silence.
     */
    public function receive(BotContext $context): void
    {
        $user = $context->user();

        if (($user->meta['awaiting'] ?? null) !== 'migrationfile') {
            return;
        }
        if (! $this->guards->isAdmin($context->tenant, $context->telegramId())) {
            return;
        }

        $document = $context->bot->message()?->document;
        if ($document === null) {
            return;
        }

        if ((int) ($document->file_size ?? 0) > self::MAX_BYTES) {
            $context->bot->sendMessage(
                text: '❌ این فایل بزرگ‌تر از ۲۰ مگابایت است و تلگرام آن را به ربات نمی‌دهد. یک خروجی فشرده‌تر بگیرید.',
                reply_markup: $this->backTo('admin:migrate', '📥 انتقال از ربات قبلی'),
            );

            return;
        }

        $context->bot->sendMessage(text: '⏳ در حال خواندن فایل…');

        // Only a label on our own copy — what the file IS is read from its bytes (BackupArchive,
        // BackupFile), because the name is the sender's to choose.
        $name = strtolower((string) ($document->file_name ?? ''));
        $suffix = match (true) {
            str_ends_with($name, '.zip') => '.zip',
            str_ends_with($name, '.json') => '.json',
            default => '.sql',
        };

        try {
            $path = $this->download($context, (string) $document->file_id, $suffix);
        } catch (Throwable $e) {
            report($e);
            $context->bot->sendMessage(
                // A failed download quotes its URL, and the URL carries the bot token.
                text: '❌ دریافت فایل از تلگرام ممکن نشد: '.mb_substr(SecretScrubber::scrub($e->getMessage()), 0, 150),
                reply_markup: $this->backTo('admin:migrate', '📥 انتقال از ربات قبلی'),
            );

            return;
        }

        $this->analyse($context, $path);
    }

    /**
     * Read a downloaded dump and offer the mapping — the half of receive() that has no network in it.
     *
     * Separated so it can be exercised against a real file without a Telegram round trip, which is
     * how the «the screen edits a message the bot does not own» bug is now pinned down rather than
     * discovered by a seller staring at «⏳ در حال خواندن فایل…».
     */
    public function analyse(BotContext $context, string $path): void
    {
        // A Foxima backup arrives as the zip its own «پشتیبان» button produced — the dump beside a
        // copy of the bot's source tree. Unwrapped before anything reads it, so the detector, the
        // wizard payload and the queued job all deal in a plain `.sql` and none of them has to know
        // an archive was ever involved. A file that is not one passes straight through.
        try {
            $path = BackupArchive::sqlWithin($path);
        } catch (Throwable $e) {
            @unlink($path);
            $context->bot->sendMessage(
                text: '❌ '.mb_substr($e->getMessage(), 0, 200),
                reply_markup: $this->backTo('admin:migrate', '📥 انتقال از ربات قبلی'),
            );

            return;
        }

        try {
            // A mysqldump or WizSky's JSON document — told apart by the bytes, not the name.
            $detected = SourceDetector::detect(BackupFile::open($path));
            $found = $detected === null ? null : $detected['source']->summary();
        } catch (Throwable $e) {
            report($e);
            @unlink($path);
            $context->bot->sendMessage(
                text: '❌ خواندن فایل ممکن نشد: '.mb_substr($e->getMessage(), 0, 150),
                reply_markup: $this->backTo('admin:migrate', '📥 انتقال از ربات قبلی'),
            );

            return;
        }

        if ($detected === null || $found === null) {
            @unlink($path);
            $context->bot->sendMessage(
                text: '❌ این فایل به هیچ‌کدام از ربات‌های پشتیبانی‌شده شبیه نیست ('
                    .implode(' · ', SourceDetector::labels()).').',
                reply_markup: $this->backTo('admin:migrate', '📥 انتقال از ربات قبلی'),
            );

            return;
        }

        // Nothing is written to the shop here — the whole reading lives in the admin's own wizard
        // payload until they confirm.
        $user = $context->user();
        $meta = $user->fresh()?->meta ?? $user->meta ?? [];
        unset($meta['awaiting']);

        // A second upload replaces the first session — and its file, which holds every customer's
        // phone number, goes with it rather than sitting on disk with nothing pointing at it.
        $previous = (string) ($meta['migration_wizard']['path'] ?? '');
        if ($previous !== '' && $previous !== $path) {
            @unlink($previous);
        }
        $meta['migration_wizard'] = [
            'path' => $path,
            'source' => $detected['key'],
            'counts' => $found['counts'],
            'servers' => $found['servers'],
            'plans' => $found['plans'] ?? [],
            'map' => $this->suggestMap($context, $found['servers']),
            'planmap' => $this->suggestPlanMap($context, $found['plans'] ?? []),
        ];
        $user->update(['meta' => $meta]);

        $this->mapping($context);
    }

    /**
     * The mapping table: every server of theirs that services actually sit on, and where it lives here.
     *
     * Biggest first, because the server carrying four thousand accounts is the one that must not be
     * got wrong and should be the first thing on the screen. Each row is labelled with whatever the
     * source could tell us — Mirza knows its panels by name, WizWiz can only offer «سرور ۳», because
     * its `servers` table is stripped from every shared backup.
     */
    public function mapping(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $wizard = $this->session($context);
        if ($wizard === null) {
            return;
        }

        $servers = $wizard['servers'] ?? [];
        $map = $wizard['map'] ?? [];
        $counts = $wizard['counts'] ?? [];
        $panels = Panel::where('tenant_id', $context->tenant->id)->pluck('name', 'id');

        $kb = InlineKeyboardMarkup::make();
        $i = 0;

        foreach ($servers as $serverId => $server) {
            $target = $map[(string) $serverId] ?? null;
            $label = match (true) {
                ($target['skip'] ?? false) => '⏭ رد می‌شود',
                isset($target['panel_id']) => '✅ '.Ui::label((string) ($panels[$target['panel_id']] ?? '—'), 16),
                default => '❓ انتخاب نشده',
            };

            // Addressed by POSITION, not by the server's own key: Mirza's key is a panel NAME in
            // Persian with emoji in it, and callback data has 64 bytes for everything. The list is
            // re-read from the same payload on the other side, so the index is only ever resolved
            // against the order that drew it.
            $kb->addRow(InlineKeyboardButton::make(
                Ui::label((string) ($server['label'] ?? $serverId), 22).' · '
                    .Num::persian((string) ($server['services'] ?? 0)).' سرویس → '.$label,
                callback_data: "wzsrv:{$i}",
            ));
            $i++;
        }

        $mapped = count(array_filter($map, fn ($t) => isset($t['panel_id'])));

        // The plan map, when the file had products to offer. Its own row rather than a step in a
        // chain: the servers are the answer the import cannot proceed without, and burying «شروع
        // انتقال» behind an optional screen would read as though it could not.
        $sourcePlans = $wizard['plans'] ?? [];
        if ($sourcePlans !== []) {
            $planned = count(array_filter($wizard['planmap'] ?? [], fn ($t) => isset($t['plan_id'])));
            $kb->addRow(InlineKeyboardButton::make(
                '📦 نگاشت پلن‌ها ('.Num::persian((string) $planned).' از '.Num::persian((string) count($sourcePlans)).')',
                callback_data: 'wzplans',
            ));
        }

        if ($mapped > 0) {
            $kb->addRow(InlineKeyboardButton::make('✅ شروع انتقال', callback_data: 'wzstart', style: Ui::CONFIRM));
        }
        $kb->addRow(InlineKeyboardButton::make('↩️ لغو انتقال (فایل پاک می‌شود)', callback_data: 'wzcancel'));

        $willMove = 0;
        foreach ($servers as $serverId => $server) {
            if (isset($map[(string) $serverId]['panel_id'])) {
                $willMove += (int) ($server['services'] ?? 0);
            }
        }

        $lines = [
            Ui::field('🤖', 'ربات مبدأ', SourceDetector::label((string) ($wizard['source'] ?? ''))),
            Ui::field('👤', 'مشتریان', Num::persian((string) ($counts['customers'] ?? 0))),
        ];
        // Mirza keeps a balance and no ledger, so a «۰ تراکنش» line would report an absence as a
        // failure. Shown only by the bots that have one.
        if ((int) ($counts['wallet'] ?? 0) > 0) {
            $lines[] = Ui::field('👛', 'تراکنش کیف پول', Num::persian((string) $counts['wallet']));
        }
        $lines[] = Ui::field('📦', 'سرویس‌ها', Num::persian((string) ($counts['services'] ?? 0)));
        $lines[] = Ui::field('💳', 'پرداخت‌ها', Num::persian((string) ($counts['payments'] ?? 0)));
        $lines[] = '';
        $lines[] = 'هر سرور ربات قبلی را به یکی از پنل‌های خودتان وصل کنید:';
        $lines[] = '';
        $lines[] = '📦 با این نگاشت، '.Num::persian((string) $willMove).' سرویس از '
            .Num::persian((string) ($counts['services'] ?? 0)).' سرویس منتقل می‌شود.';
        $auto = count(array_filter($map, fn ($t) => ! empty($t['auto'])));
        if ($auto > 0) {
            $lines[] = '';
            $lines[] = '✨ '.Num::persian((string) $auto).' سرور از روی آدرس پنل، خودکار به پنل هم‌آدرسش در این ربات وصل شد. '
                .'پیش از شروع یک بار بررسی کنید.';
        }
        $lines[] = '';
        $lines[] = 'ℹ️ مشتریان، کیف پول و پرداخت‌ها بدون نیاز به نگاشت منتقل می‌شوند؛ نگاشت فقط برای سرویس‌هاست.';
        if ($sourcePlans !== []) {
            $lines[] = '';
            $lines[] = '📦 نگاشت پلن‌ها اختیاری است ولی توصیه می‌شود: سرویسی که پلنش نگاشت شود از همان اول '
                .'قابل تمدید است؛ وگرنه مشتری اولین بار خودش باید پلن تمدید را انتخاب کند.';
        }

        $this->render($context, Ui::screen('📥 محتوای فایل', ...$lines), $kb);
    }

    /** Which of the seller's panels is this server of theirs? */
    public function pickPanel(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $wizard = $this->session($context);
        if ($wizard === null) {
            return;
        }

        $server = $this->serverAt($wizard, $index);
        if ($server === null) {
            $context->bot->answerCallbackQuery(text: 'این سرور در فایل پیدا نشد.', show_alert: true);
            $this->mapping($context);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach (Panel::where('tenant_id', $context->tenant->id)->orderBy('name')->get() as $panel) {
            $kb->addRow(InlineKeyboardButton::make(
                '🖥 '.Ui::label((string) $panel->name, 30),
                callback_data: "wzset:{$index}:{$panel->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('⏭ این سرور را رد کن', callback_data: "wzskip:{$index}"));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'wzmap'));

        $this->render($context, Ui::screen(
            '🖥 '.Ui::label((string) $server['label'], 40),
            Ui::field('🤖', 'در ربات', SourceDetector::label((string) ($wizard['source'] ?? ''))),
            Ui::field('📦', 'سرویس روی این سرور', Num::persian((string) $server['services'])),
            '',
            'این سرویس‌ها روی کدام پنل شما هستند؟',
            '',
            '⚠️ پنل اشتباه یعنی سرویس‌هایی که در ربات دیده می‌شوند و هیچ‌وقت تمدید نمی‌شوند — '
                .'چون آن اکانت‌ها روی آن پنل وجود ندارند.',
        ), $kb);
    }

    public function setPanel(BotContext $context, int $index, int $panelId): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        // The id comes from callback data, so it is re-checked against this shop's own panels: a
        // crafted one would otherwise attach four thousand services to a neighbour's machine.
        if (! Panel::where('tenant_id', $context->tenant->id)->whereKey($panelId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد.', show_alert: true);

            return;
        }

        $this->remember($context, $index, ['panel_id' => $panelId, 'location_id' => null]);
        $context->bot->answerCallbackQuery(text: 'ثبت شد ✅');
        $this->mapping($context);
    }

    public function skipServer(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $this->remember($context, $index, ['skip' => true]);
        $context->bot->answerCallbackQuery(text: 'این سرور رد می‌شود');
        $this->mapping($context);
    }

    // ── the plan map ────────────────────────────────────────────────────────────────────────

    /**
     * Every product of theirs that services actually sit on, and which plan of the seller's it is.
     *
     * Biggest first, same as the servers, and labelled with everything the file could tell us about
     * it — «۲۵ گیگ | بدون محدودیت کاربر · ۲۵ گیگ · ۳۰ روز» — because two of a shop's products are
     * often named the same and the size is what tells them apart.
     */
    public function planMapping(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $wizard = $this->session($context);
        if ($wizard === null) {
            return;
        }

        $plans = $wizard['plans'] ?? [];
        if ($plans === []) {
            $context->bot->answerCallbackQuery(text: 'این فایل پلن‌های ربات قبلی را ندارد.', show_alert: true);

            return;
        }

        $map = $wizard['planmap'] ?? [];
        $mine = Plan::where('tenant_id', $context->tenant->id)->pluck('name', 'id');

        $kb = InlineKeyboardMarkup::make();
        $i = 0;
        foreach ($plans as $key => $plan) {
            $target = $map[(string) $key] ?? null;
            $label = match (true) {
                ($target['skip'] ?? false) => '⏭ بدون پلن',
                isset($target['plan_id']) => '✅ '.Ui::label((string) ($mine[$target['plan_id']] ?? '—'), 14),
                default => '❓ انتخاب نشده',
            };

            // By POSITION, like the servers: a WizWiz key is a numeric id but a Mirza key is the
            // product's Persian name, and callback data has 64 bytes for all of it.
            $kb->addRow(InlineKeyboardButton::make(
                Ui::label((string) ($plan['label'] ?? $key), 22).' · '
                    .Num::persian((string) ($plan['services'] ?? 0)).' سرویس → '.$label,
                callback_data: "wzpln:{$i}",
            ));
            $i++;
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'wzmap'));

        $unplanned = 0;
        foreach ($plans as $key => $plan) {
            if (! isset($map[(string) $key]['plan_id'])) {
                $unplanned += (int) ($plan['services'] ?? 0);
            }
        }

        $lines = [
            'هر پلن ربات قبلی را به یکی از پلن‌های خودتان وصل کنید.',
            '',
            'تمدید در این ربات روی «پلن» انجام می‌شود: مدت، حجم و قیمت تمدید از پلن خوانده می‌شود.',
        ];
        $auto = count(array_filter($map, fn ($t) => ! empty($t['auto'])));
        if ($auto > 0) {
            $lines[] = '';
            $lines[] = '✨ '.Num::persian((string) $auto).' پلن هم‌نام یکی از پلن‌های شما بود و خودکار وصل شد؛ بررسی کنید.';
        }
        if ($unplanned > 0) {
            $lines[] = '';
            $lines[] = '⚠️ الان '.Num::persian((string) $unplanned).' سرویس بدون پلن منتقل می‌شود. '
                .'این سرویس‌ها منتقل و دیده می‌شوند، ولی مشتری اولین بار که «🔄 تمدید» را بزند '
                .'خودش باید پلن را انتخاب کند.';
        }

        $this->render($context, Ui::screen('📦 نگاشت پلن‌ها', ...$lines), $kb);
    }

    /** Which of the seller's plans is this product of theirs? */
    public function pickPlan(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $wizard = $this->session($context);
        if ($wizard === null) {
            return;
        }

        $plan = $this->planAt($wizard, $index);
        if ($plan === null) {
            $context->bot->answerCallbackQuery(text: 'این پلن در فایل پیدا نشد.', show_alert: true);
            $this->planMapping($context);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach (Plan::where('tenant_id', $context->tenant->id)->orderBy('name')->get() as $mine) {
            $kb->addRow(InlineKeyboardButton::make(
                '📦 '.Ui::label((string) $mine->name, 30),
                callback_data: "wzplnset:{$index}:{$mine->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('⏭ بدون پلن منتقل شود', callback_data: "wzplnskip:{$index}"));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'wzplans'));

        $facts = [
            Ui::field('🤖', 'در ربات', SourceDetector::label((string) ($wizard['source'] ?? ''))),
            Ui::field('📦', 'سرویس روی این پلن', Num::persian((string) $plan['services'])),
        ];
        if ($plan['volume_gb'] !== null) {
            $facts[] = Ui::field('📊', 'حجم', Num::persian((string) $plan['volume_gb']).' گیگ');
        }
        if ($plan['days'] !== null) {
            $facts[] = Ui::field('📅', 'مدت', Num::persian((string) $plan['days']).' روز');
        }
        if ($plan['price'] !== null) {
            $facts[] = Ui::field('💰', 'قیمت در ربات قبلی', Num::persian(number_format($plan['price'])).' تومان');
        }

        $this->render($context, Ui::screen(
            '📦 '.Ui::label((string) $plan['label'], 40),
            ...[...$facts, '', 'این سرویس‌ها با کدام پلن شما تمدید شوند؟', '',
                'ℹ️ حجم و مدت سرویس‌های منتقل‌شده دست‌نخورده می‌ماند؛ پلن فقط تعیین می‌کند تمدید بعدی چه چیزی بفروشد.'],
        ), $kb);
    }

    public function setPlan(BotContext $context, int $index, int $planId): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        // Re-checked against this shop's own plans, for the same reason the panel id is: callback
        // data is not evidence, and a crafted id would price a thousand renewals off a stranger's plan.
        if (! Plan::where('tenant_id', $context->tenant->id)->whereKey($planId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد.', show_alert: true);

            return;
        }

        $this->rememberPlan($context, $index, ['plan_id' => $planId]);
        $context->bot->answerCallbackQuery(text: 'ثبت شد ✅');
        $this->planMapping($context);
    }

    public function skipPlan(BotContext $context, int $index): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $this->rememberPlan($context, $index, ['skip' => true]);
        $context->bot->answerCallbackQuery(text: 'بدون پلن منتقل می‌شود');
        $this->planMapping($context);
    }

    /** The only tap that writes anything. */
    public function start(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $wizard = $this->session($context);
        if ($wizard === null) {
            return;
        }
        $user = $context->user();

        $map = array_filter($wizard['map'] ?? [], fn ($t) => isset($t['panel_id']));
        if ($map === []) {
            $context->bot->answerCallbackQuery(text: 'دست‌کم یک سرور را به یک پنل وصل کنید.', show_alert: true);

            return;
        }

        // The skipped servers go too, so the report can tell «you left these behind» apart from
        // «nobody said where these go».
        $job = new ShopImportJob(
            (int) $context->tenant->id,
            (string) $wizard['path'],
            (string) ($wizard['source'] ?? ''),
            array_filter($wizard['map'] ?? [], fn ($t) => isset($t['panel_id']) || ! empty($t['skip'])),
            $context->telegramId(),
            array_filter($wizard['planmap'] ?? [], fn ($t) => isset($t['plan_id'])),
        );

        // One migration per shop at a time (the job is unique), and a dispatch refused by that lock is
        // dropped in silence — the admin was told «در صف قرار گرفت», the session was cleared, and
        // nothing ever ran. Asked first, so they hear it and keep their session to try again.
        $lock = Cache::lock(UniqueLock::getKey($job), 5);
        if (! $lock->get()) {
            $context->bot->answerCallbackQuery(
                text: 'یک انتقال دیگر برای این ربات در حال انجام است. وقتی گزارشش آمد دوباره «شروع انتقال» را بزنید.',
                show_alert: true,
            );

            return;
        }
        $lock->release();

        // Queued, the file must outlive bot:purge's age sweep until the job runs; it goes by mtime.
        @touch((string) $wizard['path']);
        dispatch($job);

        // The payload goes now, not when the job finishes: it holds the path, and a second tap on a
        // stale «شروع انتقال» would queue the same file twice.
        $meta = $user->meta ?? [];
        unset($meta['migration_wizard']);
        $user->update(['meta' => $meta]);

        $context->bot->answerCallbackQuery(text: 'در صف انجام قرار گرفت ✅');
        $context->bot->editMessageText(
            text: Ui::screen(
                '⏳ انتقال شروع شد',
                'بسته به حجم فایل چند دقیقه طول می‌کشد. وقتی تمام شد، گزارش کامل همین‌جا برایتان می‌آید.',
                '',
                'می‌توانید ربات را ببندید؛ کار در پس‌زمینه ادامه دارد.',
            ),
            reply_markup: $this->backTo('admin:tools', '🔙 بازگشت'),
        );
    }

    public function cancel(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $user = $context->user();
        $meta = $user->meta ?? [];

        // The file holds every customer's phone number and the shop's whole sales history, so
        // «cancel» deletes it rather than leaving it on disk for whenever somebody remembers.
        @unlink((string) ($meta['migration_wizard']['path'] ?? ''));
        unset($meta['migration_wizard'], $meta['awaiting']);
        $user->update(['meta' => $meta]);

        $context->bot->answerCallbackQuery(text: 'لغو شد و فایل پاک شد 🗑');
        $this->index($context);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    /**
     * The servers that can be mapped without asking: those whose host is the host of exactly one of
     * the seller's panels here.
     *
     * Only a source that knows its servers' addresses offers `hosts` (WizSky keeps its panels in the
     * backup); for the others this is empty and every server is asked, as before. Exactly one match
     * or none — two panels on one host is a question only the seller can answer, and a pre-filled
     * wrong answer is worse than an empty one. Each suggestion is shown as mapped and can be changed
     * like any other; nothing is written until «شروع انتقال».
     *
     * @param  array<string,array{hosts?:list<string>}>  $servers
     * @return array<string,array{panel_id:int,location_id:null,auto:true}>
     */
    private function suggestMap(BotContext $context, array $servers): array
    {
        $panelHosts = [];
        foreach (Panel::where('tenant_id', $context->tenant->id)->get(['id', 'base_url', 'sub_url_base']) as $panel) {
            foreach ([$panel->base_url, $panel->sub_url_base] as $url) {
                $host = parse_url((string) $url, PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $panelHosts[strtolower($host)][(int) $panel->id] = true;
                }
            }
        }

        $map = [];
        foreach ($servers as $key => $server) {
            $matches = [];
            foreach ($server['hosts'] ?? [] as $host) {
                $matches += $panelHosts[strtolower((string) $host)] ?? [];
            }

            if (count($matches) === 1) {
                $map[(string) $key] = ['panel_id' => (int) array_key_first($matches), 'location_id' => null, 'auto' => true];
            }
        }

        return $map;
    }

    /**
     * The products that can be mapped without asking: those named exactly like ONE of the seller's
     * plans here — which is what a seller who rebuilt their catalogue before moving has.
     *
     * Exact after trimming and folding spaces and case, and exactly one: «۱۰ گیگ» against two plans
     * called «۱۰ گیگ» on different servers is the seller's question, not a guess to pre-fill. Shown
     * as mapped, changeable like any other.
     *
     * @param  array<string,array{label?:string}>  $plans
     * @return array<string,array{plan_id:int,auto:true}>
     */
    private function suggestPlanMap(BotContext $context, array $plans): array
    {
        $fold = fn (string $name) => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)));

        $mine = [];
        foreach (Plan::where('tenant_id', $context->tenant->id)->get(['id', 'name']) as $plan) {
            $mine[$fold((string) $plan->name)][] = (int) $plan->id;
        }

        // The other side is asked the same question. A shop often sells one name at several sizes —
        // «۱۰ گیگ | بدون محدودیت کاربر» five times, on five panels — and pointing every one of them at
        // the single plan of that name here would renew some customers onto the wrong size. Same name
        // and same size is one product sold twice, and maps; same name and a different size is asked.
        $shapes = [];
        foreach ($plans as $plan) {
            $shapes[$fold((string) ($plan['label'] ?? ''))][json_encode([$plan['volume_gb'] ?? null, $plan['days'] ?? null])] = true;
        }

        $map = [];
        foreach ($plans as $key => $plan) {
            $label = $fold((string) ($plan['label'] ?? ''));
            $ids = count($shapes[$label] ?? []) === 1 ? ($mine[$label] ?? []) : [];
            if (count($ids) === 1) {
                $map[(string) $key] = ['plan_id' => $ids[0], 'auto' => true];
            }
        }

        return $map;
    }

    /**
     * Draw a screen that is reached BOTH by tapping a button and by sending a file.
     *
     * `editMessageText` with no explicit target falls back to the CURRENT update's message id
     * (Nutgram's setChatMessageOrInlineMessageId). After a button tap that is the bot's own message
     * and editing it is right. After an upload it is the ADMIN's message — and Telegram refuses to
     * let a bot edit a message it did not send, so the call throws and the whole handler dies
     * silently, mid-migration, with the admin looking at «⏳ در حال خواندن فایل…» forever.
     *
     * That is exactly what happened the first time this shipped. The presence of a callback query is
     * the only honest test of «is there a message of ours here», so it is asked rather than assumed.
     */
    private function render(BotContext $context, string $text, InlineKeyboardMarkup $keyboard): void
    {
        if ($context->bot->callbackQuery() !== null) {
            $context->bot->editMessageText(text: $text, reply_markup: $keyboard, parse_mode: 'HTML');
            $context->bot->answerCallbackQuery();

            return;
        }

        $context->bot->sendMessage(text: $text, reply_markup: $keyboard, parse_mode: 'HTML');
    }

    private function remember(BotContext $context, int $index, array $target): void
    {
        $user = $context->user();
        $meta = $user->meta ?? [];
        $keys = array_keys($meta['migration_wizard']['servers'] ?? []);

        if (! isset($keys[$index])) {
            return;
        }

        $meta['migration_wizard']['map'][$keys[$index]] = $target;
        $user->update(['meta' => $meta]);
    }

    private function rememberPlan(BotContext $context, int $index, array $target): void
    {
        $user = $context->user();
        $meta = $user->meta ?? [];
        $keys = array_keys($meta['migration_wizard']['plans'] ?? []);

        if (! isset($keys[$index])) {
            return;
        }

        $meta['migration_wizard']['planmap'][$keys[$index]] = $target;
        $user->update(['meta' => $meta]);
    }

    /**
     * The Nth product on the plan-mapping screen.
     *
     * @return array{key:string,label:string,services:int,volume_gb:?float,days:?int,price:?int}|null
     */
    private function planAt(array $wizard, int $index): ?array
    {
        $plans = $wizard['plans'] ?? [];
        $keys = array_keys($plans);

        if (! isset($keys[$index])) {
            return null;
        }

        $key = (string) $keys[$index];
        $plan = $plans[$key];

        return [
            'key' => $key,
            'label' => (string) ($plan['label'] ?? $key),
            'services' => (int) ($plan['services'] ?? 0),
            'volume_gb' => isset($plan['volume_gb']) ? (float) $plan['volume_gb'] : null,
            'days' => isset($plan['days']) ? (int) $plan['days'] : null,
            'price' => isset($plan['price']) ? (int) $plan['price'] : null,
        ];
    }

    /**
     * The Nth server on the mapping screen.
     *
     * Rows are addressed by position because a server's own key can be a Persian panel name with
     * emoji in it (Mirza) — far past what 64 bytes of callback data can carry.
     *
     * @return array{key:string,label:string,services:int}|null
     */
    private function serverAt(array $wizard, int $index): ?array
    {
        $servers = $wizard['servers'] ?? [];
        $keys = array_keys($servers);

        if (! isset($keys[$index])) {
            return null;
        }

        $key = (string) $keys[$index];

        return [
            'key' => $key,
            'label' => (string) ($servers[$key]['label'] ?? $key),
            'services' => (int) ($servers[$key]['services'] ?? 0),
        ];
    }

    /** Pull the document off Telegram into a private path the queue worker can read. */
    private function download(BotContext $context, string $fileId, string $suffix = '.sql'): string
    {
        $dir = storage_path('app/'.self::DIR);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        // Named for the tenant and a random suffix: two shops migrating at once must not land on one
        // path, and the name must not be attacker-chosen (Telegram supplies the original filename).
        // The extension is the only thing taken from what they sent, and only from a fixed set — it
        // is never read as a path, and the archive is identified by its bytes, not by this.
        $path = $dir.'/t'.$context->tenant->id.'-'.bin2hex(random_bytes(8)).$suffix;

        $file = $context->bot->getFile($fileId);
        if ($file === null || $file->save($path) !== true) {
            throw new \RuntimeException('دریافت فایل از تلگرام ناموفق بود.');
        }

        return $path;
    }

    /**
     * The live migration session, or null once the admin has been told precisely what is missing.
     *
     * Two failures used to share one message. «نشست منقضی شده» is right when there is no session at
     * all, and misleading when there IS one and its file has gone — which is the common case, because
     * the job deletes the dump when it finishes and a re-opened mapping screen then bounces the admin
     * back to the start with no explanation. Tapping a panel and landing on the intro screen is
     * indistinguishable from a broken button, and that is exactly how it was reported.
     */
    private function session(BotContext $context): ?array
    {
        $wizard = $context->user()->meta['migration_wizard'] ?? null;

        if (! is_array($wizard) || ($wizard['path'] ?? '') === '') {
            $context->bot->answerCallbackQuery(
                text: 'نشستی برای انتقال باز نیست. فایل پشتیبان را دوباره بفرستید.',
                show_alert: true,
            );
            $this->index($context);

            return null;
        }

        if (! is_readable((string) $wizard['path'])) {
            $context->bot->answerCallbackQuery(
                text: 'فایل پشتیبان دیگر روی سرور نیست — یا انتقال قبلی تمام شده، یا لغو شده است. دوباره فایل را بفرستید.',
                show_alert: true,
            );
            $this->index($context);

            return null;
        }

        return $wizard;
    }
}
