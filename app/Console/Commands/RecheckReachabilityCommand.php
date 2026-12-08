<?php

namespace App\Console\Commands;

use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BroadcastReach;
use App\Support\TelegramSender;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatAction;
use Throwable;

/**
 * Ask Telegram again, through the shop's OWN bot, whether its «blocked» customers really blocked it.
 *
 * One-off repair for TelegramSender's old per-process bot cache. Its eviction used array_shift(),
 * which renumbers integer keys, so once a queue worker had held sixteen shops a low shop id pointed
 * at some other shop's bot. One shop's queued sends went out through a stranger's token, Telegram
 * answered «chat not found», and toTenantChat() stamped `blocked_bot_at` on customers who had never
 * blocked anything, with no reason stored. Segment::reachable() has left every one of
 * them out of every broadcast since.
 *
 * The probe is sendChatAction(typing): no message, nothing in the chat history. A customer who
 * really blocked the bot gets the same 403 «bot was blocked by the user» a message would; anyone
 * else answers `true` and sees «typing…» under the bot's name for a few seconds. Only a `true`
 * clears the stamp (BroadcastReach::reachable, the same call a customer's own message makes). A
 * refusal, a deactivated account, a transient error or a probe the rate gate could not fit in leaves
 * it where it is — and a stamp cleared wrongly heals itself: the next send is refused and re-stamps.
 *
 * Without --apply nothing is sent: the counts and the plan only. Every probe goes through
 * TelegramSender::send() on the shop's own bucket, so a broadcast running alongside shares the same
 * ~28/s budget instead of being outrun. Only a trading shop is checked, never another shop's rows.
 *
 * Run AFTER the TelegramSender fix is deployed and horizon restarted — before that, a worker still
 * holding the wrong bot re-stamps the customers this clears.
 */
class RecheckReachabilityCommand extends Command
{
    protected $signature = 'bot:recheck-reachability
        {tenant : the shop id whose «blocked» customers are re-checked}
        {--apply : actually probe through the shop\'s bot and clear the stamps that turn out wrong}
        {--since= : only customers stamped at or after this date/time (shop timezone), e.g. 2026-10-01}
        {--limit= : probe at most this many customers (a trial run before the full one)}';

    protected $description = 'Re-check which of a shop\'s «blocked» customers really blocked its bot, and clear the rest';

    /** Outcome buckets, in the order the summary prints them. */
    private const OUTCOMES = [
        'cleared' => 'reachable — stamp cleared',
        'blocked' => 'blocked the bot (kept)',
        'deactivated' => 'account deleted (kept)',
        'not_found' => 'chat not found (kept)',
        'never_started' => 'never started the bot (kept)',
        'gone' => 'other permanent refusal (kept)',
        'failed' => 'error / no rate slot — not decided (kept)',
    ];

    public function handle(): int
    {
        $tenant = Tenant::find((int) $this->argument('tenant'));
        if (! $tenant) {
            $this->error('No shop #'.$this->argument('tenant').'.');

            return self::FAILURE;
        }

        // A suspended shop, or a reseller bot under one, is not messaged by anything — this included.
        if (! $tenant->isOperational() || ! $tenant->bot_token) {
            $this->error("Shop #{$tenant->id} is not active (status: {$tenant->status}) or has no bot — nothing to check.");

            return self::FAILURE;
        }

        $since = null;
        if (filled($this->option('since'))) {
            try {
                $since = CarbonImmutable::parse((string) $this->option('since'), config('app.timezone'));
            } catch (Throwable) {
                $this->error('--since is not a date: '.$this->option('since'));

                return self::FAILURE;
            }
        }

        $limit = filled($this->option('limit')) ? max(1, (int) $this->option('limit')) : null;

        $stamped = fn (): Builder => BotUser::query()
            ->where('tenant_id', $tenant->id)
            ->forActiveTenant()
            ->whereNotNull('blocked_bot_at')
            ->when($since, fn (Builder $query) => $query->where('blocked_bot_at', '>=', $since));

        $candidates = $stamped()->count();
        $toProbe = $limit !== null ? min($limit, $candidates) : $candidates;

        $this->plan($tenant, $since, $candidates, $toProbe, $stamped());

        if (! $this->option('apply')) {
            $this->newLine();
            $this->comment('Dry run: nothing was sent and nothing changed. Add --apply to probe.');

            return self::SUCCESS;
        }

        if ($toProbe === 0) {
            $this->info('Nothing to probe.');

            return self::SUCCESS;
        }

        $bot = TelegramSender::bot($tenant);
        if (! $bot) {
            $this->error("Shop #{$tenant->id}'s bot could not be built — nothing was sent.");

            return self::FAILURE;
        }

        $tally = array_fill_keys(array_keys(self::OUTCOMES), 0);
        $bucket = (string) $tenant->id;
        $probed = 0;
        $bar = $this->output->createProgressBar($toProbe);

        foreach ($stamped()->lazyById(200) as $user) {
            if ($probed >= $toProbe) {
                break;
            }
            $probed++;

            /** @var BotUser $user */
            if (! $user->telegram_id) {
                $tally['failed']++;
                $bar->advance();

                continue;
            }

            $refusal = null;
            [$outcome, , $why] = TelegramSender::send($bucket, function () use ($bot, $user, &$refusal) {
                try {
                    return $bot->sendChatAction(ChatAction::TYPING, (int) $user->telegram_id);
                } catch (TelegramException $e) {
                    // Kept for the summary; TelegramSender still decides what the error means.
                    $refusal = $e->getMessage();

                    throw $e;
                }
            });

            // A refused TOKEN says nothing about any customer, and every further probe would get the
            // same answer. Stop with every stamp untouched.
            if ($outcome === 'skipped' && $why === TelegramSender::GONE_BOT) {
                $bar->clear();
                $this->error("Telegram refused shop #{$tenant->id}'s bot token (401) — stopped after {$probed} probe(s); no stamp from this one was changed.");
                $this->summary($tally);

                return self::FAILURE;
            }

            if ($outcome === 'sent') {
                BroadcastReach::reachable($user);
            }

            $tally[$this->bucketFor($outcome, $refusal)]++;
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);
        $this->summary($tally);

        return self::SUCCESS;
    }

    /** What the run will touch, before anything is sent. */
    private function plan(Tenant $tenant, ?CarbonImmutable $since, int $candidates, int $toProbe, Builder $stamped): void
    {
        $customers = BotUser::query()->where('tenant_id', $tenant->id)->count();
        $allStamped = BotUser::query()->where('tenant_id', $tenant->id)->whereNotNull('blocked_bot_at')->count();

        $this->info("Shop #{$tenant->id} @{$tenant->bot_username}");
        $this->line("  customers: {$customers}, stamped «blocked»: {$allStamped}");
        $this->line('  in scope'.($since ? ' (stamped since '.$since->format('Y-m-d H:i').')' : '').": {$candidates}");

        $byDay = (clone $stamped)
            ->selectRaw('DATE(blocked_bot_at) as stamped_on, COUNT(*) as n')
            ->groupBy('stamped_on')
            ->orderBy('stamped_on')
            ->pluck('n', 'stamped_on');

        if ($byDay->isNotEmpty()) {
            $this->table(['stamped on', 'customers'], $byDay->map(fn ($n, $day) => [$day, $n])->values()->all());
        }

        $seconds = (int) ceil($toProbe / TelegramSender::rate());
        $this->line("  would probe: {$toProbe} customer(s) with sendChatAction(typing) through @{$tenant->bot_username}, "
            .'at most '.TelegramSender::rate()."/s (~{$seconds}s)");
    }

    /** Which summary row a probe belongs in. */
    private function bucketFor(string $outcome, ?string $refusal): string
    {
        if ($outcome === 'sent') {
            return 'cleared';
        }

        $m = strtolower((string) $refusal);

        return match (true) {
            str_contains($m, 'bot was blocked'), str_contains($m, 'user_is_blocked') => 'blocked',
            str_contains($m, 'user is deactivated') => 'deactivated',
            str_contains($m, 'chat not found'), str_contains($m, 'peer_id_invalid') => 'not_found',
            // TelegramSender files this one as transient; for this customer it is not.
            str_contains($m, "can't initiate conversation") => 'never_started',
            $outcome === 'skipped' => 'gone',
            default => 'failed',
        };
    }

    /** @param  array<string, int>  $tally */
    private function summary(array $tally): void
    {
        $this->table(['outcome', 'customers'], collect(self::OUTCOMES)
            ->map(fn (string $label, string $key) => [$label, $tally[$key]])
            ->values()
            ->all());
    }
}
