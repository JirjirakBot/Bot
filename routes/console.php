<?php

use App\Support\RateCadence;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Background jobs (run by the `scheduler` container).
| Per-tenant on/off is handled inside each command via the `cron_*` switches.
|
| EVERYTHING HERE IS runInBackground(). Within one tick the scheduler runs due commands in the
| FOREGROUND, one after another, so a single slow command delays every other command due in the
| same minute. That is how a fleet of unreachable panels (one 8-second connect timeout each) or a
| shop-sized reminder sweep used to push the every-minute jobs — scheduled broadcasts, switch
| schedules — minutes late. Each command now gets its own process, so a slow one
| costs only itself.
|
| withoutOverlapping() is what keeps that safe: separate processes CAN overlap across ticks, so
| every command that must not run twice at once carries the lock. The ones that fan work out to the
| queue are idempotent per tenant/panel via the jobs' own WithoutOverlapping middleware.
|
| Every lock carries an EXPIRY matched to the command's cadence, rather than the 1440-minute
| default. The scheduler releases the mutex when a command finishes, but a process killed hard
| (OOM, container restart mid-run) leaves it behind — and a day-long lock on an hourly command
| silently skips it for a day. The expiry is the ceiling on how long one crash can cost.
*/
Schedule::command('bot:expiry-reminders')->hourly()->withoutOverlapping(120)->runInBackground();
// «⏰ یادآوری» on reseller applications left waiting (ResellerProgram::remind_hours).
Schedule::command('bot:reseller-application-reminders')->hourly()->withoutOverlapping(60)->runInBackground();
// «🎖 امتیاز اعتماد»: recompute reseller scores and move levels (opt-in per shop).
Schedule::command('bot:reseller-trust')->dailyAt('04:30')->withoutOverlapping(60)->runInBackground();
// Every ten minutes, and each run covers the whole panel (SyncPanelAccountsJob pages until done):
// usage, «limited» and a service deleted on the panel reach the bot within minutes, not hours. What a
// customer sees on their service card is what the last pass stored — nothing reads the panel when
// they open it — so this interval IS how fresh their figures are. Ten, not fifteen, since a pass of a
// 4 500-user PasarGuard panel stopped re-reading its whole user list twice and re-asking every absent
// user one by one: six cheaper passes an hour cost the seller's panel less than four did before.
// Run EVERY MINUTE with --spread, and each run dispatches only the panels whose minute of the ten-minute
// cycle it is (SyncAccountsCommand::cycleSlot): the starts are spread over the first five minutes
// instead of every panel at once, and each panel is still exactly ten minutes after its last sweep.
Schedule::command('bot:sync-accounts', ['--spread'])->everyMinute()->withoutOverlapping(5)->runInBackground();
// Horizon's dashboard figures (jobs per minute, runtime and throughput per queue) are a SNAPSHOT this
// command takes. Nothing scheduled it, so every counter had accumulated since the first deploy and the
// dashboard read «800 714 jobs per minute» — no way to see a queue slowing down. In the background like
// every entry here: a foreground command holds every entry registered after it until it finishes.
Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground();
// Held services («شروع پس از اولین استفاده») are the one case where the app waits on a specific event
// rather than refreshing figures, and the person waiting is the customer who just connected. Every
// two minutes, and free when nothing is held — the command dispatches nothing if no account is
// waiting, so a shop that does not sell on these terms pays nothing for the schedule.
Schedule::command('bot:detect-started')->everyTwoMinutes()->withoutOverlapping(10)->runInBackground();
// A customer who opened an invoice and did not pay (opt-in per shop: «🛒 خرید ناتمام»).
Schedule::command('bot:abandoned-checkouts')->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
Schedule::command('bot:auto-renew')->hourly()->withoutOverlapping(120)->runInBackground();
Schedule::command('bot:backup')->dailyAt('03:00')->withoutOverlapping(360)->runInBackground();
Schedule::command('bot:backup-panels')->dailyAt('03:30')->withoutOverlapping(360)->runInBackground();
// Just after midnight, over the whole day that has just ended (SalesDigestCommand::handle).
Schedule::command('bot:sales-digest')->dailyAt('00:05')->withoutOverlapping(360)->runInBackground();
Schedule::command('bot:scheduled-broadcasts')->everyMinute()->withoutOverlapping(5)->runInBackground();
// «🎲 قرعه‌کشی» with an end time is drawn by itself when that time comes — see DrawDueRafflesCommand.
Schedule::command('bot:raffles-due')->everyMinute()->withoutOverlapping(5)->runInBackground();
Schedule::command('bot:monitor-panels')->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
// What each PasarGuard panel allows the bot's admin: a spent quota closes sales BEFORE a customer
// pays, and opens them again once raised (PanelAdminLimits).
Schedule::command('bot:panel-admin-limits')->everyFifteenMinutes()->withoutOverlapping(15)->runInBackground();
// The panel's inbound/group list, refreshed nightly. `bot:monitor-panels` above answers «is this
// server up?» every five minutes; this answers «does what we are selling still exist on it?»,
// which had no schedule at all and so was only ever as current as the last time an admin tapped
// «همگام‌سازی» — see SyncPanelNodesCommand. 04:10, in the quiet window between the two backups.
Schedule::command('bot:sync-panel-nodes')->dailyAt('04:10')->withoutOverlapping(360)->runInBackground();
// The free-market dollar price, which every crypto invoice — and every dollar-priced manual product —
// is priced against. About once a minute, at a gap drawn afresh each time (RateCadence: 50–80 s), so
// a shelf in dollars follows the tether as it moves and the exchanges see no fixed beat. The scheduler
// only ASKS every five seconds; RateCadence::claim() is what lets one run in.
//
// The bonbast.com scrape is the fallback and keeps its own pace inside ExchangeRate::refresh() —
// Bonbast::AGENT's «twelve times an hour» is still its ceiling — and TON keeps five minutes (`--paced`).
// One install-wide run; 429 responses add a shared Retry-After cooldown in Bonbast.
Schedule::command('bot:fetch-rate --paced')
    ->everyFiveSeconds()
    ->when(fn (): bool => RateCadence::claim(RateCadence::USD))
    ->withoutOverlapping(10)
    ->runInBackground();
// A customer whose metered service stopped has just topped up and is watching a dead connection, so
// this runs on the cadence their patience is measured in — not the half-hourly one a traffic counter
// is. Free when nothing is suspended: the query is served by accounts_metered_suspended_idx.
Schedule::command('bot:meter')->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
Schedule::command('bot:cleanup-trials')->everyFifteenMinutes()->withoutOverlapping(30)->runInBackground();
// Hourly: a customer whose service just lapsed is handed a small emergency config so they can get online
// long enough to renew. A no-op for shops that left «🆘 کانفیگ اضطراری» off (the default).
Schedule::command('bot:emergency-configs')->hourly()->withoutOverlapping(120)->runInBackground();
// Hourly, because a release is only useful while the customer is still waiting — a daily sweep
// would put the ticket back in the queue after the day it was needed.
Schedule::command('bot:ticket-release')->hourly()->withoutOverlapping(120)->runInBackground();
// Daily: the setting is in days. Off by default per shop, so this is a no-op for most of them.
Schedule::command('bot:ticket-autoclose')->dailyAt('04:20')->withoutOverlapping(120)->runInBackground();
Schedule::command('bot:ticket-autoarchive')->dailyAt('04:35')->withoutOverlapping(120)->runInBackground();
// Once a day is often enough for a reminder that fires 72h into a pause and never repeats. Its own
// minute rather than sharing a start with another daily sweep — this scheduler has filled its
// process table with zombies before, and two daily sweeps starting together is the shape that does it.
Schedule::command('bot:paused-reminder')->dailyAt('11:40')->withoutOverlapping(360)->runInBackground();
Schedule::command('bot:notify-inactive')->dailyAt('10:00')->withoutOverlapping(360)->runInBackground();
// A free test lasts hours, not the three days notify-inactive waits: help the ones nobody has
// connected to yet while they still run (NotifyTrialNotConnectedCommand).
Schedule::command('bot:trial-connect-nudge')->everyTenMinutes()->withoutOverlapping(10)->runInBackground();
// An online payment provider unreachable from this server is hidden from customers (GatewayHealth).
Schedule::command('bot:gateway-health')->everyTenMinutes()->withoutOverlapping(10)->runInBackground();
Schedule::command('bot:ops-alerts')->hourly()->withoutOverlapping(120)->runInBackground();
// One API call per shop for a string that changes when somebody renames their bot — roughly
// never — but which is the name every customer of that shop sees at the top of the mini app.
Schedule::command('bot:refresh-identity')->dailyAt('04:30')->withoutOverlapping(360)->runInBackground();
// Daily, but it only sends in the first days of the month — see SendUsageDigestCommand.
Schedule::command('bot:usage-digest')->dailyAt('10:00')->withoutOverlapping(360)->runInBackground();
// A bot whose parent shop is suspended tells its owners why it went quiet (UpstreamOutage), weekly while it lasts.
Schedule::command('bot:upstream-outage')->hourly()->withoutOverlapping(60)->runInBackground();
Schedule::command('bot:maintenance-notify')->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
Schedule::command('bot:apply-grace')->everyFifteenMinutes()->withoutOverlapping(30)->runInBackground();
// A moved service's full per-cycle cap, given back when its first cycle on the new server ends.
Schedule::command('bot:restore-cycle-caps')->everyFifteenMinutes()->withoutOverlapping(30)->runInBackground();
Schedule::command('bot:purge')->dailyAt('04:00')->withoutOverlapping(360)->runInBackground();
// After the purge: what it could not get off a panel tonight is asked again tomorrow, and anything
// a seller fixed on the panel in the meantime goes now (PanelLeftovers).
Schedule::command('bot:panel-leftovers')->dailyAt('05:00')->withoutOverlapping(120)->runInBackground();
// «📦 خروجی کامل اطلاعات» leftovers from a run that was killed before it cleaned up (older than a day).
Schedule::command('bot:purge-exports')->hourly()->withoutOverlapping(30)->runInBackground();
// «⏱ بکاپ خودکار» — each shop's export on its own interval; cheap when nothing is due. See RunScheduledExportsCommand.
Schedule::command('bot:scheduled-exports')->everyTenMinutes()->withoutOverlapping(30)->runInBackground();
// «🧹 حذف خودکار پیام‌های پرداخت» — delays are whole hours, so ten minutes is fine-grained enough, and
// free for a shop that never turned it on (nothing is recorded for it). See ExpirePaymentMessagesCommand.
Schedule::command('bot:expire-payment-messages')->everyTenMinutes()->withoutOverlapping(20)->runInBackground();

// Failed jobs are a debugging aid with no expiry date, so they accumulate for ever — hundreds of rows
// reaching back weeks, in a table that is read by nobody once the incident is
// closed. A week is long enough to investigate what failed overnight.
Schedule::command('queue:prune-failed', ['--hours' => 168])->dailyAt('04:20')->runInBackground();
// A paid order that never became a service is a customer waiting with their money gone. Nothing
// else retries one whose provisioning dispatch was lost, so this is the only net under it.
// «⏱ تأیید خودکار رسید با تأخیر»: a minute is the granularity of the delay the shop sets; off for every shop until it opts in.
Schedule::command('bot:auto-approve-receipts')->everyMinute()->withoutOverlapping(5)->runInBackground();
Schedule::command('bot:recover-orders')->everyTenMinutes()->withoutOverlapping(20)->runInBackground();
