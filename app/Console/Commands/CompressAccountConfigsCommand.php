<?php

namespace App\Console\Commands;

use App\Casts\CompressedConfigs;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Move existing `accounts.configs` into the compressed column, in throttled chunks.
 *
 * Deliberately NOT inside the migration. Rewriting every row of a live table is not a schema
 * change: it holds the deploy open for as long as it takes, and on the shop with the most services
 * — the one that most needs this — it takes longest. Here it can be run after the release is up,
 * paused, resumed, and watched.
 *
 * Safe to re-run. It only ever looks at rows that still have a plain value and no compressed one,
 * so a second pass over a finished table does nothing, and an interrupted pass resumes where it
 * stopped without re-reading what it already moved.
 *
 * ── The one destructive step, and what guards it ────────────────────────────────────────────
 *
 * Nulling `configs` is a data rewrite, and it is the only reason this command saves anything: with
 * both columns populated the row is larger than before. So each row is verified BEFORE the plain
 * copy is cleared — the compressed bytes are decoded and compared to the original list, and a row
 * that does not round-trip exactly is left completely alone and counted. The compare is on the
 * decoded VALUE rather than on re-encoded JSON, because key order and escaping are not what we are
 * promising to preserve; the links are.
 */
class CompressAccountConfigsCommand extends Command
{
    protected $signature = 'bot:compress-configs
        {--chunk=200 : Rows per batch}
        {--sleep=0 : Seconds to pause between batches, to stay out of the way of live traffic}
        {--limit=0 : Stop after this many rows (0 = no limit)}
        {--dry-run : Measure the saving and change nothing}
        {--restore : Reverse: decompress back into the plain column}';

    protected $description = 'Compress accounts.configs into configs_gz (or restore it), in resumable chunks';

    public function handle(): int
    {
        return $this->option('restore') ? $this->restore() : $this->compress();
    }

    private function compress(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $sleep = max(0, (int) $this->option('sleep'));
        $limit = max(0, (int) $this->option('limit'));
        $dry = (bool) $this->option('dry-run');

        $done = 0;
        $skipped = 0;
        $before = 0;
        $after = 0;

        while (true) {
            // The cursor is «still uncompressed», not an id offset, so an interrupted run resumes
            // by definition and a row written since the last batch is picked up on the next one.
            $rows = DB::table('accounts')
                ->select('id', 'configs')
                ->whereNull('configs_gz')
                ->whereNotNull('configs')
                ->orderBy('id')
                ->limit($chunk)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $list = CompressedConfigs::plain($row->configs);

                if ($list === []) {
                    // Nothing worth keeping: clear it so the scan does not return this row for ever.
                    $skipped++;
                    if (! $dry) {
                        DB::table('accounts')->where('id', $row->id)->update(['configs' => null]);
                    }

                    continue;
                }

                $json = json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $packed = gzencode((string) $json, 6);

                $before += strlen((string) $row->configs);
                $after += strlen((string) $packed);

                if ($dry) {
                    $done++;

                    continue;
                }

                // Verify the round trip before the plain copy is allowed to go.
                $check = json_decode((string) @gzdecode($packed), true);

                if (! is_array($check) || array_values($check) !== $list) {
                    $this->warn("account #{$row->id}: did not round-trip, left untouched");
                    $skipped++;

                    continue;
                }

                DB::table('accounts')->where('id', $row->id)->update([
                    'configs_gz' => $packed,
                    'configs' => null,
                ]);
                $done++;
            }

            $this->line("… {$done} moved");

            if ($limit > 0 && $done >= $limit) {
                break;
            }
            if ($dry) {
                break;   // one batch is enough to measure the ratio
            }
            if ($sleep > 0) {
                sleep($sleep);
            }
        }

        $saved = $before > 0 ? round(100 - ($after / $before * 100)) : 0;
        $this->info(sprintf(
            '%s%d rows, %s → %s (%d%% smaller)%s',
            $dry ? '[dry run] ' : '',
            $done,
            $this->human($before),
            $this->human($after),
            $saved,
            $skipped > 0 ? ", {$skipped} skipped" : '',
        ));

        return self::SUCCESS;
    }

    /**
     * Put the links back in the plain column, for a rollback to a release that predates the cast.
     *
     * The compressed column is left in place: dropping it is the migration's job, and doing both
     * here would leave no way to check the restore worked before the data is gone.
     */
    private function restore(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $done = 0;

        while (true) {
            $rows = DB::table('accounts')
                ->select('id', 'configs_gz')
                ->whereNotNull('configs_gz')
                ->whereNull('configs')
                ->orderBy('id')
                ->limit($chunk)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $json = @gzdecode((string) $row->configs_gz);
                $list = is_string($json) ? json_decode($json, true) : null;

                if (! is_array($list)) {
                    $this->warn("account #{$row->id}: compressed value is unreadable, skipped");

                    continue;
                }

                DB::table('accounts')->where('id', $row->id)->update([
                    'configs' => json_encode(array_values($list), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]);
                $done++;
            }

            $this->line("… {$done} restored");
        }

        $this->info("{$done} rows restored to the plain column.");

        return self::SUCCESS;
    }

    private function human(int $bytes): string
    {
        return $bytes >= 1048576
            ? round($bytes / 1048576, 1).'MB'
            : round($bytes / 1024, 1).'KB';
    }
}
