<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\SupportScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Services\DatabaseDumper;
use App\Services\SqlImporter;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * Peak-memory behaviour. These assert that work stays bounded as the DATA grows — the failure mode
 * is an OOM at exactly the scale where the feature matters (a nightly backup, a restore, a busy
 * support thread), not a wrong answer.
 */
class MemoryFootprintTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '123:TEST', 'branding' => ['admin_ids' => [9]],
        ]);
    }

    /**
     * Regression: importGz() held the restore four times over — the compressed file, the decoded
     * SQL, a preg_replace copy, and an array of every statement. It must stream instead, so peak
     * memory is one statement regardless of dump size.
     */
    public function test_restoring_a_dump_does_not_scale_memory_with_its_size(): void
    {
        $dir = Storage::disk('local')->path('backups');
        @mkdir($dir, 0775, true);
        $path = $dir.'/mem-test.sql.gz';

        // ~4 MB of statements: enough that a four-copy implementation is clearly visible.
        $gz = gzopen($path, 'wb1');
        // `body`, not `blob`: BLOB is a reserved word on MySQL, where this restore also has to run.
        gzwrite($gz, "CREATE TABLE mem_probe (id INTEGER PRIMARY KEY, body TEXT);\n");
        $filler = str_repeat('x', 2000);
        for ($i = 1; $i <= 2000; $i++) {
            gzwrite($gz, "INSERT INTO mem_probe (id, body) VALUES ({$i}, '{$filler}');\n");
        }
        gzclose($gz);

        $uncompressed = 2000 * 2050;
        gc_collect_cycles();
        // memory_get_usage(TRUE) reports memory claimed from the OS, which PHP takes in 2 MiB
        // chunks — larger than the 2,050,000-byte budget below, so a single chunk boundary
        // crossed by whatever ran earlier in the suite failed this test at random. The emalloc
        // figure measures what the importer actually holds, which is the property under test.
        $before = memory_get_usage();

        $ran = (new SqlImporter)->importGz($path);

        $growth = memory_get_usage() - $before;
        @unlink($path);

        $this->assertSame(2001, $ran, 'every statement executed');
        $this->assertSame(2000, DB::table('mem_probe')->count());
        // A streaming import must not need anything like the size of the dump.
        $this->assertLessThan(
            (int) ($uncompressed / 2),
            $growth,
            'memory grew by '.number_format($growth).' bytes for a '.number_format($uncompressed).'-byte dump',
        );
    }

    /** A non-gzip file must be rejected before the importer touches the database. */
    public function test_a_non_gzip_backup_is_rejected(): void
    {
        $dir = Storage::disk('local')->path('backups');
        @mkdir($dir, 0775, true);
        $path = $dir.'/not-gzip.sql.gz';
        file_put_contents($path, 'DROP TABLE users;');

        $this->expectException(\RuntimeException::class);
        try {
            (new SqlImporter)->importGz($path);
        } finally {
            @unlink($path);
        }
    }

    /** The streaming splitter must not break statements on semicolons inside string literals. */
    public function test_the_stream_splitter_respects_quoted_semicolons(): void
    {
        $dir = Storage::disk('local')->path('backups');
        @mkdir($dir, 0775, true);
        $path = $dir.'/quotes.sql.gz';

        $gz = gzopen($path, 'wb1');
        gzwrite($gz, "CREATE TABLE q_probe (id INTEGER PRIMARY KEY, t TEXT);\n");
        gzwrite($gz, "INSERT INTO q_probe (id, t) VALUES (1, 'a;b;c');\n");
        gzwrite($gz, "INSERT INTO q_probe (id, t) VALUES (2, 'line1\nline2');\n");
        gzclose($gz);

        (new SqlImporter)->importGz($path);
        @unlink($path);

        $this->assertSame('a;b;c', DB::table('q_probe')->where('id', 1)->value('t'));
        $this->assertStringContainsString("line1\nline2", (string) DB::table('q_probe')->where('id', 2)->value('t'));
    }

    /**
     * Regression: a thread rendered EVERY message. Ticket::post() allows 2000 chars each, so three
     * messages could exceed Telegram's 4096 limit — the send threw and the ticket became
     * unopenable for both sides.
     */
    public function test_a_long_ticket_thread_stays_within_telegrams_message_limit(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 555, 'first_name' => 'Ali']);
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 'long',
            'status' => 'open', 'last_message_at' => now(),
        ]);
        for ($i = 1; $i <= 40; $i++) {
            $ticket->post($i % 2 ? 'user' : 'admin', "پیام شماره {$i} ".str_repeat('ط', 1500));
        }

        $text = (new ReflectionMethod(SupportScreen::class, 'threadText'))->invoke(app(SupportScreen::class), $ticket->fresh());

        $this->assertLessThan(4096, mb_strlen($text), 'a thread must always be deliverable');
        $this->assertStringContainsString('پیام شماره 40', $text, 'the newest message is what matters');
        $this->assertStringNotContainsString('پیام شماره 1 ', $text, 'the ancient tail is dropped');
    }

    /** A short thread is shown whole, with no "older messages" note. */
    public function test_a_short_ticket_thread_is_shown_in_full(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 556]);
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 'short',
            'status' => 'open', 'last_message_at' => now(),
        ]);
        $ticket->post('user', 'سلام');
        $ticket->post('admin', 'بله؟');

        $text = (new ReflectionMethod(SupportScreen::class, 'threadText'))->invoke(app(SupportScreen::class), $ticket->fresh());

        $this->assertStringContainsString('سلام', $text);
        $this->assertStringContainsString('بله؟', $text);
        $this->assertStringNotContainsString('قدیمی‌تر', $text, 'nothing was hidden');
    }

    /**
     * The bot cache is static, so under Octane and long-lived workers it outlives the request. It
     * must not grow one Guzzle-backed Nutgram per tenant forever.
     */
    public function test_the_tenant_bot_cache_is_bounded(): void
    {
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => Nutgram::fake());

        try {
            for ($i = 0; $i < 40; $i++) {
                $tenant = Tenant::create([
                    'slug' => "t{$i}", 'name' => "T{$i}", 'type' => 'seller', 'status' => 'active',
                    'currency' => 'IRT', 'bot_token' => "tok{$i}",
                ]);
                $this->assertNotNull(TelegramSender::bot($tenant));
            }
        } finally {
            BotFactory::fakeUsing(null);
        }

        $cached = (new ReflectionProperty(TelegramSender::class, 'bots'));
        $size = count($cached->getValue());
        $cap = (new \ReflectionClass(TelegramSender::class))->getConstant('BOT_CACHE_SIZE');

        $this->assertLessThanOrEqual($cap, $size, "cache held {$size} bots for 40 tenants");
        TelegramSender::flushBots();
    }

    /**
     * The dumper must stream. Asserted behaviourally rather than by grepping the source, so the
     * test cannot be fooled (or broken) by a comment that merely mentions the old approach.
     */
    public function test_dumping_many_rows_does_not_scale_memory_with_the_table(): void
    {
        // `body`, not `blob`: BLOB is a reserved word on MySQL.
        DB::statement('CREATE TABLE dump_probe (id INTEGER PRIMARY KEY, body TEXT)');
        $filler = str_repeat('y', 2000);
        foreach (array_chunk(range(1, 3000), 500) as $chunk) {
            DB::table('dump_probe')->insert(
                array_map(fn ($i) => ['id' => $i, 'body' => $filler], $chunk),
            );
        }
        $tableBytes = 3000 * 2000;

        $path = Storage::disk('local')->path('backups/dump-probe.sql.gz');
        @mkdir(dirname($path), 0775, true);

        gc_collect_cycles();
        $before = memory_get_usage(true);
        (new DatabaseDumper)->dumpTo($path);
        $growth = memory_get_usage(true) - $before;

        $this->assertFileExists($path);
        $this->assertGreaterThan(0, filesize($path));
        @unlink($path);

        $this->assertLessThan(
            (int) ($tableBytes / 2),
            $growth,
            'memory grew '.number_format($growth).' bytes dumping a '.number_format($tableBytes).'-byte table',
        );
    }
}
