<?php

namespace App\Console\Commands;

use App\Bot\BotFactory;
use App\Models\Panel;
use App\Panels\PanelAdapterFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use Throwable;

/**
 * Config-snapshot backup of every active panel (x-ui / PasarGuard): captures each panel's
 * inbound/group topology + health over the API and gzips it to storage, delivered to the
 * operator-owned backup target. This is an API-level configuration snapshot — a raw x-ui.db
 * dump would require SSH access the bot deliberately does not hold.
 */
class BackupPanelsCommand extends Command
{
    protected $signature = 'bot:backup-panels {--keep=7 : How many local panel snapshots to retain}';

    protected $description = 'Snapshot every panel\'s configuration over the API and archive it';

    public function handle(PanelAdapterFactory $factory): int
    {
        $panels = Panel::with('tenant')
            ->where('status', '!=', 'disabled')
            ->whereHas('tenant', fn ($q) => $q->where('status', 'active'))
            ->get();

        $snapshot = ['generated_at' => now()->toIso8601String(), 'panels' => []];

        foreach ($panels as $panel) {
            $entry = [
                'id' => $panel->id,
                'tenant' => $panel->tenant?->slug,
                'name' => $panel->name,
                'type' => $panel->type,
                'host' => parse_url((string) $panel->base_url, PHP_URL_HOST), // host only — no creds
                'audience' => $panel->audience,
                'status' => $panel->status,
            ];

            try {
                $adapter = $factory->make($panel);
                $entry['health'] = (array) $adapter->health();
                $entry['inbounds'] = array_map(fn ($l) => (array) $l, $adapter->listLocations());
            } catch (Throwable $e) {
                $entry['error'] = $e->getMessage(); // keep going; one bad panel shouldn't abort the run
            }

            $snapshot['panels'][] = $entry;
        }

        $filename = 'panels-'.now()->format('Ymd-His').'.json.gz';
        Storage::disk('local')->put("backups/{$filename}", gzencode((string) json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), 9));

        $this->prune((int) $this->option('keep'));
        $this->deliver($filename);

        $this->info('Panel snapshot written: '.$filename.' ('.count($snapshot['panels']).' panels)');

        return self::SUCCESS;
    }

    private function prune(int $keep): void
    {
        $files = collect(Storage::disk('local')->files('backups'))
            ->filter(fn ($f) => str_starts_with(basename($f), 'panels-') && str_ends_with($f, '.json.gz'))
            ->sort()
            ->values();

        $files->slice(0, max(0, $files->count() - $keep))
            ->each(fn ($f) => Storage::disk('local')->delete($f));
    }

    private function deliver(string $filename): void
    {
        // SECURITY: operator-owned target only — never a tenant's bot/admin (a panel snapshot
        // spans every tenant). Unconfigured → keep the local archive, skip delivery.
        $token = config('backup.bot_token');
        $chatId = config('backup.chat_id');
        if (! $token || ! $chatId) {
            Log::warning('Panel backup not delivered: BACKUP_BOT_TOKEN/BACKUP_CHAT_ID are not configured.');

            return;
        }

        try {
            $stream = fopen(Storage::disk('local')->path("backups/{$filename}"), 'r');
            BotFactory::make($token)->sendDocument(
                document: InputFile::make($stream, $filename),
                chat_id: (int) $chatId,
                caption: '🗄 Panel config snapshot — '.now()->toDateTimeString(),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
