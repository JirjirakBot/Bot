<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Plan;
use App\Support\AdminNav;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PlanLabel;
use App\Support\Ui;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Creating many accounts on one plan in one go.
 *
 * For a seller who sells outside the bot — a reseller in a marketplace, a corporate order — and needs
 * fifty configs to hand out. The plan and node are chosen first so every account in the batch is
 * identical, and the count is the last question because it is the one that decides how long the panel
 * will be busy.
 *
 * ── The plan list is chosen from, so it has to be readable ──────────────────────────────────
 *
 * It used to be `$plan->name`, thirty rows deep, and nothing else. Sellers do not name plans to be
 * told apart on a keyboard: they name them «تک کاربره» and «۲۵ گیگ | بدون محدودیت کاربر», once per
 * server, so the screen showed «تک کاربره» twice with no way to know which was which — «it is better
 * to re-design this page and add server name to better select and find».
 *
 * So the SERVER is the first question when a shop has more than one, because that is the axis the
 * duplicate names differ on; each row then carries the plan's size and duration, which is what makes
 * two rows with the same name different rows. A shop with one panel is never asked — there is nothing
 * to choose — and «همهٔ سرورها» is always available for a seller who thinks in plans instead.
 *
 * ── What could not be reached at all ────────────────────────────────────────────────────────
 *
 * BULK_MAX was referenced twice and defined nowhere, so picking a location raised «Undefined
 * constant» and the count was never asked. Bulk creation has been dead past step two; the prompt that
 * quotes the ceiling is the one that could not be drawn.
 */
class BulkCreateScreen extends BotScreen
{
    /**
     * The most accounts one batch may create.
     *
     * A ceiling, not a limit anybody wants to hit: each one is a job, a panel call and a config
     * message, so a mistyped «500» would hold the panel for minutes and post 500 messages into the
     * admin's chat. Quoted in the prompt so the number is not a surprise on submission.
     */
    public const BULK_MAX = 50;

    /** Rows per page on the plan list. */
    private const PER_PAGE = Pager::PER_PAGE;

    /** «all servers» — the panel id that means «do not filter». */
    private const ALL = 0;

    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $rows = $this->sellable($context);

        if ($rows->isEmpty()) {
            $context->bot->editMessageText(
                text: Ui::screen('🏭 ساخت انبوه سرویس',
                    'هیچ پلنی برای ساخت انبوه آماده نیست.',
                    '',
                    'برای ساخت انبوه، پلن باید هم‌زمان:',
                    '• فعال و غیر «دستی» باشد،',
                    '• حداقل یک لوکیشن با «فروش روشن» داشته باشد،',
                    '• و آن لوکیشن روی پنلی باشد که وضعیتش «فعال» است.',
                ),
                reply_markup: InlineKeyboardMarkup::make()
                    ->addRow(
                        InlineKeyboardButton::make('📦 پلن‌ها', callback_data: 'admin:plans'),
                        InlineKeyboardButton::make('🖥 پنل‌ها', callback_data: 'admin:panels'),
                    )
                    ->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn')),
            );
            $context->bot->answerCallbackQuery();

            return;
        }

        $servers = $this->servers($rows);

        // One panel is not a choice. Two are, and it is the one that tells «تک کاربره» from
        // «تک کاربره» — so it is asked first rather than discovered on the location step.
        if ($servers->count() < 2) {
            $this->plans($context, self::ALL, $page);

            return;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach ($servers as $server) {
            // Interpolated rather than concatenated so the callback is one readable literal — which
            // is also what BotUiIntegrityTest reads when it checks every button against a route.
            $id = (int) $server['id'];
            $kb->addRow(InlineKeyboardButton::make(
                '🖥 '.Ui::label($server['name']).' · '.Num::persian((string) $server['plans']).' پلن',
                callback_data: "bulksrv:{$id}:0",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🗂 همهٔ سرورها', callback_data: 'bulksrv:0:0'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $context->bot->editMessageText(
            text: Ui::screen('🏭 ساخت انبوه سرویس',
                'چند سرویس یکجا ساخته می‌شود و کانفیگ‌ها به همین چت ارسال می‌شوند.',
                '',
                Ui::field('🖥', 'سرورها', Num::persian((string) $servers->count())),
                Ui::field('📦', 'پلن‌های آماده', Num::persian((string) $rows->count())),
                '',
                'اول سرور را انتخاب کنید — نام پلن‌ها روی سرورهای مختلف معمولاً یکی است.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The plans on one server (or on all of them), as rows a seller can tell apart.
     *
     * Each row says the size and the duration next to the name, because the name on its own is what
     * made this screen unusable. PlanLabel decides whether the size is worth repeating — a plan
     * actually called «۲۵ گیگ» does not need «25GB» after it — so the row is never the same fact
     * twice. On «همهٔ سرورها» the server is appended, since that is then the missing half.
     */
    public function plans(BotContext $context, int $panelId = self::ALL, int $page = 0): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $rows = $this->sellable($context);
        if ($panelId !== self::ALL) {
            $rows = $rows->filter(fn (array $row) => $row['locations']->contains(fn (Location $l) => (int) $l->panel_id === $panelId));
        }

        if ($rows->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'روی این سرور پلن آماده‌ای نیست.', show_alert: true);
            $this->index($context);

            return;
        }

        $total = $rows->count();
        $page = Pager::clamp($page, $total, self::PER_PAGE);
        $shown = $rows->values()->slice(Pager::offset($page, self::PER_PAGE), self::PER_PAGE);
        $servers = $this->servers($this->sellable($context));

        // A one-panel shop has no «all servers» to be on: it is on that server, and saying otherwise
        // — in the header and again on every row — is noise about a choice it does not have.
        $single = $servers->count() === 1;
        $serverName = match (true) {
            $panelId !== self::ALL => (string) ($servers->firstWhere('id', $panelId)['name'] ?? '—'),
            $single => (string) $servers->first()['name'],
            default => 'همهٔ سرورها',
        };

        $kb = InlineKeyboardMarkup::make();
        foreach ($shown as $row) {
            $kb->addRow(InlineKeyboardButton::make(
                $this->planRow($row, showServer: $panelId === self::ALL && ! $single),
                callback_data: "bulkplanp:{$row['plan']->id}:{$panelId}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $p) => "bulksrv:{$panelId}:{$p}", self::PER_PAGE);

        // Only offered when there is a server list to go back to, so a one-panel shop is not shown a
        // choice it does not have.
        if ($servers->count() >= 2) {
            $kb->addRow(InlineKeyboardButton::make('🖥 تغییر سرور', callback_data: 'admin:bulk'));
        }
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $context->bot->editMessageText(
            text: Ui::screen('🏭 ساخت انبوه سرویس',
                Ui::field('🖥', 'سرور', $serverName),
                Ui::field('📦', 'پلن', Pager::label($total, $page, self::PER_PAGE)),
                '',
                'پلن را انتخاب کنید؛ کانفیگ‌ها به همین چت ارسال می‌شوند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickPlan(BotContext $context, int $planId, int $panelId = self::ALL): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        $plan = $context->tenant->plans()->with('locations.panel')->find($planId);
        if (! $plan) {
            $context->bot->answerCallbackQuery(text: 'این پلن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $locations = $this->locationsOf($plan);
        if ($panelId !== self::ALL) {
            $locations = $locations->filter(fn (Location $l) => (int) $l->panel_id === $panelId);
        }

        if ($locations->isEmpty()) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن فعالی برای این پلن نیست.', show_alert: true);

            return;
        }

        // …and two inbounds on the SAME panel can share a name too (a port used by two protocols),
        // which the panel suffix below cannot separate. See Ui::locationLabels.
        $labels = Ui::locationLabels($locations);

        $kb = InlineKeyboardMarkup::make();
        foreach ($locations as $l) {
            // The panel is named on the row whenever the admin has not already narrowed to one:
            // «آلمان» on two servers is two different nodes, and the batch lands on exactly one.
            $label = $labels[$l->id];
            if ($panelId === self::ALL && $l->panel?->name) {
                $label .= ' — 🖥 '.Ui::label((string) $l->panel->name, 24);
            }
            $kb->addRow(InlineKeyboardButton::make($label, callback_data: "bulkloc:{$plan->id}:{$l->id}"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "bulksrv:{$panelId}:0"));

        $context->bot->editMessageText(
            text: Ui::screen('🏭 ساخت انبوه سرویس',
                Ui::field('📦', 'پلن', Ui::label((string) $plan->name)),
                Ui::field('📊', 'حجم', PlanLabel::volume($plan->data_limit_gb)),
                Ui::field('📅', 'مدت', $plan->durationLabel()),
                '',
                'لوکیشن را انتخاب کنید — همهٔ سرویس‌های این دسته روی همان لوکیشن ساخته می‌شوند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function pickLocation(BotContext $context, int $planId, int $locId): void
    {
        if (! $this->requireAdmin($context, 'catalog')) {
            return;
        }

        // Re-checked through the PLAN's own relation rather than trusted from the callback: a
        // keyboard is a string on somebody's phone, and a plan paired with a location that does not
        // serve it provisions somewhere the price never covered. BuyScreen learned this the hard way.
        $pair = $this->pair($context, $planId, $locId);
        if ($pair === null) {
            $context->bot->answerCallbackQuery(text: 'این ترکیب پلن و لوکیشن دیگر معتبر نیست.', show_alert: true);
            $this->index($context);

            return;
        }

        [$plan, $location] = $pair;
        $u = $context->user();
        $this->wizard->arm($u, "bulkcount:{$planId}:{$locId}");

        $context->bot->editMessageText(
            text: Ui::screen('🏭 ساخت انبوه سرویس',
                Ui::field('📦', 'پلن', Ui::label((string) $plan->name)),
                Ui::field('📍', 'لوکیشن', trim(($location->flag ?? '').' '.$location->name)),
                Ui::field('🖥', 'سرور', Ui::label((string) ($location->panel?->name ?? '—'))),
                '',
                'چند سرویس ساخته شود؟ فقط عدد بفرستید (حداکثر '.Num::persian((string) self::BULK_MAX).').',
            ),
            reply_markup: $this->stepKeyboard($u),
        );
        $context->bot->answerCallbackQuery();
    }

    /** TextRouter `bulkcount:{plan}:{location}` (KEYED) — the typed count; anything but digits reads as «not a number». */
    public function saveCount(BotContext $context, BotUser $admin, string $payload, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, 'catalog')) {
            return;
        }
        $count = (int) preg_replace('/\D+/', '', Num::normalize($text));

        [$planId, $locId] = array_pad(explode(':', $payload, 2), 2, null);
        $pair = $this->pair($context, (int) $planId, (int) $locId);

        if ($pair === null) {
            $context->bot->sendMessage(text: 'پلن یا لوکیشن نامعتبر است.', reply_markup: $this->backTo('admin:bulk'));

            return;
        }

        [$plan, $location] = $pair;

        // A count that is not a number is not «one service»: the caller strips non-digits, so an
        // admin who typed a word arrives here with 0 and used to get a single silent account.
        if ($count < 1) {
            $this->wizard->arm($admin, "bulkcount:{$planId}:{$locId}");
            $context->bot->sendMessage(
                text: '❌ عدد نبود. تعداد سرویس‌ها را فقط با رقم بفرستید (۱ تا '.Num::persian((string) self::BULK_MAX).'):',
                reply_markup: $this->stepKeyboard($admin),
            );

            return;
        }

        $count = min(self::BULK_MAX, $count);

        for ($i = 0; $i < $count; $i++) {
            $order = Order::create([
                'tenant_id' => $context->tenant->id,
                'bot_user_id' => $admin->id,   // configs are delivered to the admin
                'plan_id' => $plan->id,
                'type' => 'new',
                'status' => 'paid',       // admin-generated: skip payment/referral/cashback
                'amount' => 0,
                'currency' => $context->tenant->currency ?? 'IRT',
                'meta' => ['location_id' => $location->id, 'bulk' => true],
            ]);
            ProvisionAccountJob::dispatch($order->id);
        }

        $context->bot->sendMessage(
            text: Ui::screen('🏭 در حال ساخت',
                Ui::field('🔢', 'تعداد', Num::persian((string) $count).' سرویس'),
                Ui::field('📦', 'پلن', Ui::label((string) $plan->name)),
                Ui::field('📍', 'لوکیشن', trim(($location->flag ?? '').' '.$location->name)),
                Ui::field('🖥', 'سرور', Ui::label((string) ($location->panel?->name ?? '—'))),
                '',
                'هر کانفیگ به‌صورت جداگانه به همین چت ارسال می‌شود.',
            ),
            reply_markup: $this->backTo('admin:bulk'),
        );
    }

    /**
     * Plans this shop can actually mass-create on, each with the locations that would serve them.
     *
     * The eligibility is the same one the buy screen applies — sale_enabled location on an active
     * panel — computed once here rather than re-derived per screen. The old list showed every active
     * plan and refused half of them with an alert on the next tap.
     *
     * @return Collection<int, array{plan: Plan, locations: Collection<int, Location>}>
     */
    private function sellable(BotContext $context): Collection
    {
        return $context->tenant->plans()
            ->where('is_active', true)
            ->where('is_manual', false)
            ->with('locations.panel')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (Plan $plan) => ['plan' => $plan, 'locations' => $this->locationsOf($plan)])
            ->filter(fn (array $row) => $row['locations']->isNotEmpty())
            ->values();
    }

    /**
     * A plan's locations that are open for sale on a live panel.
     *
     * @return Collection<int, Location>
     */
    private function locationsOf(Plan $plan): Collection
    {
        return $plan->locations
            ->filter(fn (Location $l) => (bool) $l->sale_enabled && ($l->panel?->status ?? '') === 'active')
            ->values();
    }

    /**
     * The servers behind a set of plans, each with how many of those plans it can serve.
     *
     * @param  Collection<int, array{plan: Plan, locations: Collection<int, Location>}>  $rows
     * @return Collection<int, array{id: int, name: string, plans: int}>
     */
    private function servers(Collection $rows): Collection
    {
        $servers = [];

        foreach ($rows as $row) {
            foreach ($row['locations']->pluck('panel_id')->unique() as $panelId) {
                $panelId = (int) $panelId;
                $servers[$panelId] ??= [
                    'id' => $panelId,
                    'name' => (string) ($row['locations']->firstWhere('panel_id', $panelId)?->panel?->name ?? 'بدون پنل'),
                    'plans' => 0,
                ];
                $servers[$panelId]['plans']++;
            }
        }

        return collect(array_values($servers))->sortBy('name')->values();
    }

    /**
     * The plan and location of a batch, re-read from the database and re-checked against each other.
     *
     * @return array{0: Plan, 1: Location}|null
     */
    private function pair(BotContext $context, int $planId, int $locId): ?array
    {
        $plan = $context->tenant->plans()->with('locations.panel')->find($planId);
        if (! $plan) {
            return null;
        }

        $location = $this->locationsOf($plan)->firstWhere('id', $locId);

        return $location ? [$plan, $location] : null;
    }

    /**
     * One plan as a keyboard row: what it is called, how big it is, how long it lasts.
     *
     * @param  array{plan: Plan, locations: Collection<int, Location>}  $row
     */
    private function planRow(array $row, bool $showServer): string
    {
        $plan = $row['plan'];
        $name = trim((string) $plan->name);
        $parts = [$name !== '' ? Ui::label($name, 28) : PlanLabel::volume($plan->data_limit_gb)];

        // Only when it adds something: a plan named «۲۵ گیگ» does not need «25GB» beside it.
        if (PlanLabel::volumeIsNews($name, $plan->data_limit_gb)) {
            $parts[] = PlanLabel::volume($plan->data_limit_gb);
        }
        if ($plan->hasExpiry()) {
            $parts[] = $plan->durationLabel();
        }
        if ($showServer) {
            $names = $row['locations']->map(fn (Location $l) => (string) ($l->panel?->name ?? ''))->filter()->unique()->values();
            if ($names->count() === 1) {
                $parts[] = '🖥 '.Ui::label((string) $names->first(), 18);
            } elseif ($names->count() > 1) {
                $parts[] = '🖥 '.Num::persian((string) $names->count()).' سرور';
            }
        }

        return implode(' · ', $parts);
    }
}
