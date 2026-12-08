<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Console\Commands\BackupDatabaseCommand;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

/**
 * The database backup is a document of up to 45 MB, sent through the same HTTP client whose 30-second
 * timeout is sized for messages. Over a slow or proxied link it could never finish, and the failure
 * was swallowed by report() — the off-server copy silently stopped arriving. It gets the same
 * per-file upload budget as the shop export.
 */
class BackupUploadTimeoutTest extends TestCase
{
    private string $file = 'backup-test-upload.sql.gz';

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        Storage::disk('local')->delete("backups/{$this->file}");
        parent::tearDown();
    }

    public function test_the_backup_is_uploaded_with_a_timeout_sized_to_its_file(): void
    {
        config(['backup.bot_token' => '999:PLATFORM', 'backup.chat_id' => '4242', 'services.telegram.timeout' => 30]);
        $bytes = 3 * 1024 * 1024 + 5;
        Storage::disk('local')->put("backups/{$this->file}", str_repeat('x', $bytes));
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);

        (new ReflectionMethod(BackupDatabaseCommand::class, 'deliver'))->invoke(app(BackupDatabaseCommand::class), $this->file);

        $uploads = array_values(array_filter($fake->getRequestHistory(),
            fn ($r) => isset($r['request']) && str_ends_with($r['request']->getUri()->getPath(), 'sendDocument')));
        $this->assertCount(1, $uploads);
        $this->assertSame(60 + 25, (int) ($uploads[0]['options']['timeout'] ?? 0), '3 MB at 128 KB/s plus a minute, not the 30-second default');
    }
}
