<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Jobs\ApplyVisionFlowJob;
use App\Jobs\SyncPanelServicesJob;
use App\Jobs\TestPanelNodeJob;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Location;
use App\Panels\Ibsng\IbsngAdapter;
use App\Panels\Ovira\OviraAdapter;
use App\Services\PanelNodeSyncService;
use App\Services\PanelServiceSync;
use App\Services\PanelTeardown;
use App\Support\InboundMode;
use App\Support\Jalali;
use App\Support\Num;
use App\Support\Ui;
use App\Support\VisionFlow;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The nodes on a panel — one Location row per inbound the panel exposes, plus the hand-made ones.
 *
 * Two vocabularies for one thing had grown up in the trait this came from: «location» for the rows a
 * panel sync discovers, «node» for the ones an admin types in by hand. They are the same model with the
 * same lifecycle, so this is one screen, and the split from PanelScreen falls on the model boundary
 * rather than on either name.
 *
 * `sale_enabled` here is the per-server tap that decides whether a plan can be sold on this node at
 * all, and delete() refuses outright while any service on it is still active — no «disable first»
 * override, unlike a panel, because a node is one server among several and there is always somewhere
 * to migrate to.
 */
class NodeScreen extends BotScreen
{
    public function index(BotContext $context, int $panelId, int $page = 1): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $query = Location::where('tenant_id', $context->tenant->id)->where('panel_id', $panelId);
        $total = (clone $query)->count();
        $sellable = (clone $query)->where('sale_enabled', true)->count();
        $missing = (clone $query)->where('sync_status', 'missing')->count();
        $manual = (clone $query)->where('is_manual', true)->count();
        // Sellable, but no plan sells on it. Counted over the whole panel rather than the visible
        // page, because the gap it warns about does not stop at row twenty.
        $orphans = (clone $query)->where('sale_enabled', true)->whereDoesntHave('plans')->count();
        $perPage = 20;
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $lastPage));
        $locations = $query->withCount('plans')->orderBy('sort_order')->orderBy('id')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('➕ افزودن لوکیشن دستی', callback_data: "nodenew:{$panelId}", style: Ui::CONFIRM),
                InlineKeyboardButton::make('🔄 همگام‌سازی', callback_data: "paneldisc:{$panelId}"),
            );
        if ($locations->isNotEmpty()) {
            $kb->addRow(
                InlineKeyboardButton::make('🟢 فروش همهٔ سالم‌ها', callback_data: "nodesale:{$panelId}:1"),
                InlineKeyboardButton::make('🔴 توقف فروش همه', callback_data: "nodesale:{$panelId}:0"),
            );
        }
        if (PanelServiceSync::available($panel)) {
            $kb->addRow(InlineKeyboardButton::make('🔗 همگام‌سازی سرویس‌های فعلی با پنل', callback_data: "svcsync:{$panelId}"));
        }
        $showVision = VisionFlow::supported($panel);
        foreach ($locations as $loc) {
            $mark = match (true) {
                $loc->sync_status === 'missing' => '⚫️',
                ! $loc->sale_enabled => '🔴',
                default => '🟢',
            };
            $proto = $loc->protocol ? ' · '.strtoupper($loc->protocol) : '';
            // 🟢 with no plan ticked on it sells nothing: switching sale on here does NOT tick the
            // location on plans that already exist, so a seller who turned five locations 🟢 and kept
            // wondering why the plan produced three configs had no way to see the gap from here.
            $orphan = $loc->sale_enabled && $loc->plans_count === 0;
            // Which inbounds can carry Vision at all — the panel's rule, not something to guess from
            // the name. See VisionFlow.
            $vision = $showVision && VisionFlow::eligible($loc) ? ' 🔐' : '';
            $kb->addRow(InlineKeyboardButton::make(
                "{$mark} ".trim(($loc->flag ?? '').' '.$loc->name).$proto.$vision.' · '.$loc->plans_count.' پلن'
                    .($orphan ? ' ⚠️ بدون پلن' : ''),
                callback_data: "aloc:{$loc->id}",
            ));
        }
        if ($lastPage > 1) {
            $nav = [];
            // `panellocp:` — `panelloc:{id}` would read «7:2» as panel 7 and draw page 1 again.
            if ($page > 1) {
                $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: sprintf('panellocp:%d:%d', $panelId, $page - 1));
            }
            $nav[] = InlineKeyboardButton::make("{$page}/{$lastPage}", callback_data: "panellocp:{$panelId}:{$page}");
            if ($page < $lastPage) {
                $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: sprintf('panellocp:%d:%d', $panelId, $page + 1));
            }
            $kb->addRow(...$nav);
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "apanel:{$panelId}"));
        // Two screens in this bot list «لوکیشن‌ها» and they are not the same question. Nothing said
        // so, and a seller who ticked three locations on a PLAN and got one config had no way to
        // learn the difference from either screen — so each now names the other.
        $modeLine = $panel->supportsAllNodes()
            ? '📡 لوکیشن سرویس: '.InboundMode::summary($panel)
                ." — «چند کانفیگ» را همین حالت تعیین می‌کند؛ از «تنظیمات پیشرفته» عوض می‌شود.\n"
            : '';

        $context->bot->editMessageText(
            text: "🧩 لوکیشن‌های پنل «{$panel->name}»\n━━━━━━━━━━━━━━\n"
                .'منبع واقعی: '.PanelNodeSyncService::resourceLabel($panel)."\n"
                ."کل: {$total} · فروش فعال: {$sellable} · مفقود: {$missing} · دستی: {$manual}\n"
                // «آخرین همگام‌سازی» belongs on the screen that lists what was synced. Without it
                // a stale list and a current one look identical, and «⚫️ در پنل پیدا نشد» reads as
                // a fact about the panel rather than a fact about the last time we asked.
                .PanelNodeSyncService::freshnessLine($panel)."\n"
                ."🟢 قابل فروش · 🔴 فروش متوقف · ⚫️ در پنل پیدا نشد\n"
                .($showVision ? "🔐 Vision می‌گیرد — تنظیمش داخل همان لوکیشن است\n" : '')
                ."\nℹ️ این صفحه «انبارِ» این پنل است: چه لوکیشن‌هایی وجود دارند و کدام‌ها اجازهٔ فروش دارند.\n"
                ."انتخابِ اینکه هر پلن روی کدام‌ها فروخته شود، در «پلن‌ها ← آن پلن ← 🧩 لوکیشن‌ها» است.\n"
                // Switching sale on here ticks NO existing plan, and the seller's next move is to
                // walk away believing the location is now being sold. So the screen says it.
                .($orphans > 0
                    ? '⚠️ '.Num::persian((string) $orphans)." لوکیشن 🟢 این پنل روی هیچ پلنی تیک نخورده، پس چیزی روی آن‌ها فروخته نمی‌شود.\n"
                        ."روشن‌کردن فروش، پلن‌های موجود را تیک نمی‌زند — از «📦 اتصال به پلن‌ها» در همان لوکیشن، یا «پلن‌ها ← آن پلن ← 🧩 لوکیشن‌ها» تیکشان بزنید.\n"
                    : '')
                .$modeLine
                ."\nهمگام‌سازی، نام سفارشی ادمین را حفظ می‌کند و لوکیشن مفقود را برای حفاظت از سفارش‌های قبلی حذف نمی‌کند.",
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «🔗 همگام‌سازی سرویس‌های فعلی با پنل» — queue a preview. Nothing changes until the admin
     * presses «اعمال» on the answer.
     */
    public function syncServices(BotContext $context, int $panelId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel || ! PanelServiceSync::available($panel)) {
            $context->bot->answerCallbackQuery(text: 'این پنل همگام‌سازی سرویس ندارد (فقط 3x-ui).', show_alert: true);

            return;
        }

        SyncPanelServicesJob::dispatch($panel->id, SyncPanelServicesJob::PREVIEW, $context->telegramId());
        $context->bot->answerCallbackQuery(text: 'در حال مقایسهٔ سرویس‌ها با پنل… پیش‌نمایش تا چند لحظهٔ دیگر می‌رسد.', show_alert: true);
    }

    /** «✅ اعمال» / the confirmed removal — run the pass and report back. */
    public function syncApply(BotContext $context, int $panelId, string $action): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel || ! PanelServiceSync::available($panel)) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        if (! in_array($action, [SyncPanelServicesJob::ADD, SyncPanelServicesJob::FULL], true)) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر', show_alert: true);

            return;
        }

        SyncPanelServicesJob::dispatch($panel->id, $action, $context->telegramId());
        AuditLog::record($context->tenant->id, 'panel.services_synced', $context->telegramId(), $panel, ['action' => $action]);
        $context->bot->editMessageText(
            text: "⏳ همگام‌سازی سرویس‌های «{$panel->name}» در صف اجراست.\n"
                .'پنل از نو خوانده می‌شود و نتیجه همین‌جا فرستاده می‌شود.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🧩 لوکیشن‌های این پنل', callback_data: "panelloc:{$panel->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /** Removal takes away access a customer is using, so it is asked about on its own screen. */
    public function syncRemoveConfirm(BotContext $context, int $panelId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel || ! PanelServiceSync::locationsSupported($panel)) {
            $context->bot->answerCallbackQuery(text: 'این پنل پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: "⚠️ حذف لوکیشن‌های اضافه از سرویس‌های «{$panel->name}»\n━━━━━━━━━━━━━━\n"
                ."هر سرویس از لوکیشن‌هایی که پلنِ فعلی‌اش دیگر تیکشان نزده برداشته می‌شود. مشتری‌هایی که الان روی آن لوکیشن وصل‌اند قطع می‌شوند و باید لینک اشتراکشان را به‌روز کنند.\n\n"
                ."• لوکیشنی که فقط فروشش را خاموش کرده‌اید ولی هنوز تیک دارد، برداشته نمی‌شود.\n"
                ."• هیچ سرویسی بی‌لوکیشن نمی‌ماند.\n"
                .'• لوکیشن‌های جاافتاده و گروه کاربری هم در همین اجرا اعمال می‌شوند.',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، اضافه و حذف کن', callback_data: "svcsyncgo:{$panel->id}:full", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('➕ فقط افزودن', callback_data: "svcsyncgo:{$panel->id}:add"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "panelloc:{$panel->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function detail(BotContext $context, int $locId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $loc = Location::where('tenant_id', $context->tenant->id)->with('panel')->find($locId);
        if (! $loc) {
            $context->bot->answerCallbackQuery(text: 'این لوکیشن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }
        $activeAccounts = $this->activeAccounts($context, $loc->id);
        $planCount = $loc->plans()->count();
        $status = match ($loc->sync_status) {
            'synced' => '🟢 همگام', 'disabled' => '🔴 غیرفعال در پنل',
            'missing' => '⚫️ مفقود در پنل', default => '🟡 دستی',
        };
        $text = '🧩 لوکیشن: '.trim(($loc->flag ?? '').' '.$loc->name)."\n━━━━━━━━━━━━━━\n"
            .'🖥 پنل: '.($loc->panel?->name ?? '-').' · '.($loc->panel?->type ?? '-')."\n"
            .'🔗 منبع: '.PanelNodeSyncService::resourceLabel($loc->panel)."\n"
            ."🔖 شناسه منبع: {$loc->external_ref}\n"
            .'📡 پروتکل: '.($loc->protocol ? strtoupper($loc->protocol) : 'خودکار/ترکیبی').($loc->port ? " · پورت {$loc->port}" : '')."\n"
            .'🔄 وضعیت همگام‌سازی: '.$status."\n"
            .'🛒 فروش: '.($loc->sale_enabled ? '🟢 فعال' : '🔴 غیرفعال')."\n"
            // «فروش: 🟢» plus «پلن‌های متصل: ۰» is a location that sells nothing, and the two lines
            // sat next to each other for a year without ever saying so.
            .'📦 پلن‌های متصل: '.$planCount.($loc->sale_enabled && $planCount === 0
                ? " ⚠️ بدون پلن — فروش این لوکیشن روشن است ولی هیچ پلنی روی آن تیک نخورده، پس چیزی روی آن فروخته نمی‌شود.\n"
                : "\n")
            ."👤 سرویس فعال: {$activeAccounts}\n"
            .'📊 ظرفیت: '.($loc->capacity ? number_format((int) $loc->capacity).' سرویس فعال' : 'نامحدود')."\n"
            ."↕️ اولویت نمایش/تخصیص: {$loc->sort_order}\n"
            .'🕒 آخرین مشاهده: '.($loc->last_seen_at ? Jalali::dateTime($loc->last_seen_at) : 'ثبت دستی');
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($loc->sale_enabled ? '🔴 توقف فروش' : '🟢 شروع فروش', callback_data: "loctoggle:{$loc->id}"),
                InlineKeyboardButton::make('✏️ نام', callback_data: "locname:{$loc->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('🏳 پرچم/ایموجی', callback_data: "nodefield:flag:{$loc->id}"),
                InlineKeyboardButton::make('📡 پروتکل', callback_data: "nodeeditproto:{$loc->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('📊 ظرفیت', callback_data: "nodefield:capacity:{$loc->id}"),
                InlineKeyboardButton::make('↕️ اولویت', callback_data: "nodefield:sort:{$loc->id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('📦 اتصال به پلن‌ها', callback_data: "nodeplans:{$loc->id}"),
                InlineKeyboardButton::make('🩺 تست لوکیشن', callback_data: "nodetest:{$loc->id}"),
            );
        if (VisionFlow::supported($loc->panel)) {
            $kb->addRow(InlineKeyboardButton::make(
                '🔐 Vision: '.(VisionFlow::eligible($loc) ? VisionFlow::label(VisionFlow::of($loc)) : 'نمی‌گیرد'),
                callback_data: "locvision:{$loc->id}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🗑 حذف لوکیشن', callback_data: "nodedelask:{$loc->id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "panelloc:{$loc->panel_id}"));
        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function toggleSale(BotContext $context, int $locId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if ($loc = Location::where('tenant_id', $context->tenant->id)->find($locId)) {
            if (! $loc->sale_enabled && ($loc->sync_status === 'missing' || $loc->remote_enabled === false)) {
                $context->bot->answerCallbackQuery(text: 'این لوکیشن در پنل مفقود یا غیرفعال است؛ ابتدا آن را در پنل اصلاح و همگام‌سازی کنید.', show_alert: true);

                return;
            }
            $loc->update(['sale_enabled' => ! $loc->sale_enabled]);
            // Under «📡 همهٔ لوکیشن‌های پنل» a location switched on is a location every service on
            // this panel should now have; under the plan mode it only matters where it is ticked.
            if ($loc->sale_enabled) {
                PanelServiceSync::schedule($loc->panel, $context->telegramId());
            }
            // Turning sale ON attaches this location to nothing: plan ticks are set when the plan is
            // made and never widen on their own. Told as an alert, because the seller's whole reason
            // for the tap was to start selling here and the tap alone does not do that.
            $orphan = $loc->sale_enabled && $loc->plans()->count() === 0;
            $context->bot->answerCallbackQuery(
                text: match (true) {
                    ! $loc->sale_enabled => 'فروش متوقف شد',
                    $orphan => 'فروش فعال شد ✅ — ولی هیچ پلنی روی این لوکیشن تیک نخورده، پس چیزی روی آن فروخته نمی‌شود.'
                        ."\nاز «📦 اتصال به پلن‌ها» پلن‌هایش را تیک بزنید.",
                    default => 'فروش فعال شد ✅',
                },
                show_alert: $orphan,
            );
            $this->detail($context, $locId);
        } else {
            $context->bot->answerCallbackQuery(text: 'این لوکیشن پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);
        }
    }

    /**
     * «🔐 Vision» — whether new clients on this inbound get xtls-rprx-vision. 3x-ui has no switch for
     * that on the inbound (the flow lives on the client), so the seller says it here. What the
     * inbound can carry is the panel's rule, shown with the reason when the answer is no.
     */
    public function vision(BotContext $context, int $locId, ?string $notice = null): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $loc = Location::where('tenant_id', $context->tenant->id)->with('panel')->find($locId);
        if (! $loc || ! VisionFlow::supported($loc->panel)) {
            $context->bot->answerCallbackQuery(text: 'این لوکیشن پیدا نشد یا پنلش 3x-ui نیست.', show_alert: true);

            return;
        }

        $setting = VisionFlow::of($loc);
        $eligible = VisionFlow::eligible($loc);
        $text = '🔐 Vision برای «'.trim(($loc->flag ?? '').' '.$loc->name)."»\n━━━━━━━━━━━━━━\n"
            .'📡 این اینباند: '.VisionFlow::describe($loc)."\n"
            .($eligible ? "✅ Vision می‌گیرد.\n" : '❌ Vision نمی‌گیرد: '.VisionFlow::blocker($loc)."\n")
            .'⚙️ حالت ربات: '.VisionFlow::label($setting)."\n\n";
        if ($eligible) {
            $text .= "• 🔄 خودکار: Vision فقط وقتی ست می‌شود که همهٔ اینباندهای VLESS سرویس آن را بپذیرند؛ سرویسی که روی اینباند WS/XHTTP هم باشد Vision نمی‌گیرد.\n"
                .'• ✅ روشن: هر کلاینت تازه‌ای که روی این اینباند ساخته شود Vision می‌گیرد، حتی وقتی کنار اینباندهای WS/XHTTP باشد؛ پنل (3x-ui نسخهٔ '.VisionFlow::STRIPS_SINCE." به بعد) خودش Vision را از آن اینباندها برمی‌دارد.\n"
                ."• ✅ روشن + udp443: مثل «روشن»، ولی flow = xtls-rprx-vision-udp443 ست می‌شود؛ همان Vision که ترافیک UDP روی پورت ۴۴۳ (مثل QUIC/HTTP3) را هم از تونل رد می‌کند. کلاینت قدیمی‌ای که این flow را نشناسد روی آن وصل نمی‌شود؛ اگر مطمئن نیستید «روشن» را بزنید.\n"
                ."• ⛔️ خاموش: هیچ کلاینت تازه‌ای که روی این اینباند باشد Vision نمی‌گیرد.\n\n"
                .'حالت فقط روی کلاینت‌های تازه اثر دارد؛ کلاینت‌های فعلی فقط با دکمهٔ پایین عوض می‌شوند.';
        } else {
            $text .= 'Vision فقط روی VLESS با TCP + TLS/REALITY، یا روی اینباندی که VLESS encryption دارد کار می‌کند. '
                .'اگر اینباند را در پنل عوض کرده‌اید، از صفحهٔ لوکیشن‌ها «🔄 همگام‌سازی» بزنید.';
        }
        if ($notice !== null) {
            $text = $notice."\n\n".$text;
        }

        $mark = fn (?string $mode, string $label) => ($setting === $mode ? '• ' : '').$label;
        $kb = InlineKeyboardMarkup::make();
        if ($eligible) {
            $kb->addRow(
                InlineKeyboardButton::make($mark(null, '🔄 خودکار'), callback_data: "locvisset:{$loc->id}:auto"),
                InlineKeyboardButton::make($mark(VisionFlow::ON, '✅ روشن'), callback_data: "locvisset:{$loc->id}:on"),
                InlineKeyboardButton::make($mark(VisionFlow::OFF, '⛔️ خاموش'), callback_data: "locvisset:{$loc->id}:off"),
            );
            $kb->addRow(InlineKeyboardButton::make($mark(VisionFlow::UDP443, '✅ روشن + udp443'), callback_data: "locvisset:{$loc->id}:udp443"));
            if (VisionFlow::requests($setting)) {
                $kb->addRow(InlineKeyboardButton::make('🔁 Vision برای کلاینت‌های فعلی هم…', callback_data: "locvisold:{$loc->id}:1"));
            }
        } elseif ($setting !== null) {
            $kb->addRow(InlineKeyboardButton::make('🔄 برگرداندن به خودکار', callback_data: "locvisset:{$loc->id}:auto"));
        }
        if ($setting === VisionFlow::OFF) {
            $kb->addRow(InlineKeyboardButton::make('🧹 برداشتن Vision از کلاینت‌های فعلی…', callback_data: "locvisold:{$loc->id}:0"));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aloc:{$loc->id}"));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setVision(BotContext $context, int $locId, string $mode): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $loc = Location::where('tenant_id', $context->tenant->id)->with('panel')->find($locId);
        if (! $loc || ! VisionFlow::supported($loc->panel) || ! in_array($mode, ['auto', VisionFlow::ON, VisionFlow::UDP443, VisionFlow::OFF], true)) {
            $context->bot->answerCallbackQuery(text: 'نامعتبر', show_alert: true);

            return;
        }
        $setting = $mode === 'auto' ? null : $mode;
        // «روشن» on an inbound that cannot carry Vision would promise something the panel strips.
        if ($setting !== null && ! VisionFlow::eligible($loc)) {
            $context->bot->answerCallbackQuery(text: 'این اینباند Vision نمی‌گیرد: '.VisionFlow::blocker($loc), show_alert: true);

            return;
        }

        $before = VisionFlow::of($loc);
        $loc->update(['vision' => $setting]);
        // One 3x-ui often backs two of the bot's servers (a volume and an unlimited product). The
        // inbound is the same inbound behind both, so its Vision is one fact: set on one row only,
        // new sales through the other server would keep the old behaviour while «🔁 کلاینت‌های فعلی»
        // (which covers both) had already changed theirs.
        $siblings = VisionFlow::siblings($loc);
        foreach ($siblings as $twin) {
            $twin->update(['vision' => $setting]);
        }
        AuditLog::record($context->tenant->id, 'panel_node.vision', $context->telegramId(), $loc, [
            'from' => $before, 'to' => $setting, 'also' => $siblings->pluck('id')->all(),
        ]);

        $this->vision($context, $loc->id, '✅ حالت Vision: '.VisionFlow::label($setting).' — از کلاینت بعدی اعمال می‌شود.'
            .($siblings->isNotEmpty()
                ? "\nℹ️ همین اینباند روی سرورِ «".$siblings->map(fn (Location $l) => $l->panel?->name)->filter()->unique()->implode('»، «').'» هم هست (همان 3x-ui)؛ آنجا هم تنظیم شد.'
                : ''));
    }

    /** The tap that changes clients customers are already using — asked on its own screen. */
    public function confirmVisionOld(BotContext $context, int $locId, bool $on): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $loc = Location::where('tenant_id', $context->tenant->id)->with('panel')->find($locId);
        if (! $loc || ! VisionFlow::supported($loc->panel) || ($on && ! VisionFlow::eligible($loc))) {
            $context->bot->answerCallbackQuery(text: 'این اینباند Vision نمی‌گیرد یا پیدا نشد.', show_alert: true);

            return;
        }
        // The pass follows the setting: «اعمال» only while it is ✅ روشن, «برداشتن» only while it is
        // ⛔️ خاموش. A confirm left in the chat from before the seller switched it is refused here.
        if ($on ? ! VisionFlow::requests(VisionFlow::of($loc)) : VisionFlow::of($loc) !== VisionFlow::OFF) {
            $context->bot->answerCallbackQuery(text: 'حالت Vision این اینباند عوض شده؛ صفحهٔ Vision را دوباره باز کنید.', show_alert: true);

            return;
        }

        $name = trim(($loc->flag ?? '').' '.$loc->name);
        $context->bot->editMessageText(
            text: ($on ? "⚠️ Vision برای کلاینت‌های فعلیِ «{$name}»" : "⚠️ برداشتن Vision از کلاینت‌های فعلیِ «{$name}»")."\n━━━━━━━━━━━━━━\n"
                .($on
                    ? "همهٔ کلاینت‌هایی که الان روی این اینباند هستند flow = xtls-rprx-vision می‌گیرند؛ روی هر اینباند دیگرشان هم که Vision بپذیرد. اینباندهای WS/XHTTP آن‌ها دست نمی‌خورد.\n\n"
                    : "flow همهٔ کلاینت‌هایی که الان روی این اینباند هستند خالی می‌شود؛ روی همهٔ اینباندهایشان.\n\n")
                ."• مشتری‌ای که لینک اشتراک دارد، با «به‌روزرسانی اشتراک» در برنامه‌اش درست می‌شود.\n"
                ."• مشتری‌ای که کانفیگ تکی (vless://) را دستی وارد کرده، تا کانفیگ تازه را وارد نکند روی این اینباند وصل نمی‌شود.\n"
                ."• کانفیگ‌های ذخیره‌شدهٔ این سرویس‌ها در ربات هم تازه می‌شود.\n"
                .'• شناسه، لینک اشتراک، حجم و تاریخ کلاینت‌ها عوض نمی‌شود. به 3x-ui نسخهٔ '.VisionFlow::BULK_SINCE.' یا بالاتر نیاز دارد.',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، اعمال کن', callback_data: "locvisoldok:{$loc->id}:".($on ? 1 : 0), style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "locvision:{$loc->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function applyVisionOld(BotContext $context, int $locId, bool $on): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $loc = Location::where('tenant_id', $context->tenant->id)->with('panel')->find($locId);
        if (! $loc || ! VisionFlow::supported($loc->panel) || ($on && ! VisionFlow::eligible($loc))) {
            $context->bot->answerCallbackQuery(text: 'این اینباند Vision نمی‌گیرد یا پیدا نشد.', show_alert: true);

            return;
        }
        // The pass follows the setting: «اعمال» only while it is ✅ روشن, «برداشتن» only while it is
        // ⛔️ خاموش. A confirm left in the chat from before the seller switched it is refused here.
        if ($on ? ! VisionFlow::requests(VisionFlow::of($loc)) : VisionFlow::of($loc) !== VisionFlow::OFF) {
            $context->bot->answerCallbackQuery(text: 'حالت Vision این اینباند عوض شده؛ صفحهٔ Vision را دوباره باز کنید.', show_alert: true);

            return;
        }

        ApplyVisionFlowJob::dispatch($loc->id, $on, $context->telegramId());
        AuditLog::record($context->tenant->id, 'panel_node.vision_existing', $context->telegramId(), $loc, ['on' => $on]);
        $context->bot->editMessageText(
            text: '⏳ '.($on ? 'اعمال Vision روی' : 'برداشتن Vision از')." کلاینت‌های فعلیِ «{$loc->name}» در صف اجراست.\n"
                .'نتیجه همین‌جا فرستاده می‌شود.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔐 Vision همین اینباند', callback_data: "locvision:{$loc->id}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function askName(BotContext $context, int $locId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! Location::where('tenant_id', $context->tenant->id)->whereKey($locId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد.', show_alert: true);

            return;
        }
        $u = $context->user();
        $this->wizard->arm($u, "locname:{$locId}");
        $context->bot->editMessageText(text: 'نام نمایشی جدید لوکیشن را بفرستید:', reply_markup: $this->stepKeyboard($u));
        $context->bot->answerCallbackQuery();
    }

    public function saveName(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $loc = Location::where('tenant_id', $context->tenant->id)->find((int) $payload);
        if (! $loc) {
            $context->bot->sendMessage(
                text: 'این لوکیشن پیدا نشد؛ ممکن است حذف شده باشد.',
                reply_markup: $this->backTo('admin:panels'),
            );

            return;
        }
        $name = trim($value);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 60) {
            $this->wizard->arm($admin, "locname:{$loc->id}");
            $context->bot->sendMessage(text: 'نام باید بین ۲ تا ۶۰ نویسه باشد. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $loc->update(['name' => $name]);
        $context->bot->sendMessage(
            text: '✅ نام نمایشی لوکیشن به‌روزرسانی شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aloc:{$loc->id}"),
            ),
        );
    }

    public function create(BotContext $context, int $panelId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $panel = $context->tenant->panels()->find($panelId);
        if (! $panel) {
            $context->bot->answerCallbackQuery(text: 'پنل یافت نشد.', show_alert: true);

            return;
        }
        $admin = $context->user();
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => "noderef:{$panelId}",
            'panel_node_wizard' => ['panel_id' => $panelId],
        ])]);
        $hint = match ($panel->type) {
            '3x-ui', 'alireza' => 'شناسه عددی Inbound', 'marzban' => 'Inbound Tag دقیق',
            'pasarguard' => 'شناسه عددی Group',
            // Marzneshin sells SERVICES (bundles of inbounds), so the ref is a numeric service id.
            'marzneshin' => 'شناسه عددی Service',
            // S-UI sells sing-box inbounds, addressed by their numeric id.
            's-ui' => 'شناسه عددی Inbound',
            // WGDashboard addresses a configuration by its interface name.
            'wgdashboard' => 'نام دقیق Configuration (مثل wg0)',
            // «auto» = every node (the panel steers); a node's UUID pins one.
            'wgpanel' => '«auto» برای همهٔ نودها، یا شناسهٔ UUID یک نود',
            'nexora' => 'شناسه عددی Template',
            'remnawave' => 'UUID یک Internal Squad',
            // A User Manager profile the seller prepared; «usermanager» = a profile made per account.
            'mikrotik' => 'نام دقیق Profile در User Manager (یا usermanager برای ساخت پروفایل اختصاصی هر سرویس)',
            // IBSng has no group list the bot can read: the seller names the group their plan lives in.
            'ibsng' => 'نام دقیق گروه (Group) در IBSng',
            // «auto» lets WG-Mate place the user; an id pins one of its servers.
            'wgmate' => '«auto» برای انتخاب خودکار توسط پنل، یا شناسهٔ (serverId) یک سرور WG-Mate',
            // A group (a bundle of inbounds) or a single inbound, by the panel's own ids.
            'ovira' => 'شناسهٔ گروه یا اینباند Ovira: «g:3» برای گروه شمارهٔ 3 (عدد تنها هم گروه حساب می‌شود)، «i:12» برای اینباند شمارهٔ 12',
            default => 'شناسه منبع',
        };
        $context->bot->editMessageText(text: "🧩 افزودن لوکیشن دستی (۱ از ۳)\n{$hint} را بفرستید:", reply_markup: $this->cancelRow(false));
        $context->bot->answerCallbackQuery();
    }

    public function saveRef(BotContext $context, BotUser $admin, string $panelId, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $panel = $context->tenant->panels()->find((int) $panelId);
        $value = trim($value);
        $numericRequired = in_array($panel?->type, ['3x-ui', 'alireza', 'pasarguard', 'marzneshin', 's-ui'], true);
        // An IBSng group ends up in a form field and a URL: one the adapter would refuse is refused here, not after
        // a customer has paid for a service on it.
        $badGroup = $panel?->type === 'ibsng' && ! IbsngAdapter::validGroup($value);
        // An Ovira location is «g:<group id>» or «i:<inbound id>»; anything else (auto, a name) would be sent as
        // no placement at all, so it is refused here and the typed form is stored in its one canonical spelling.
        if ($panel?->type === 'ovira') {
            $parsed = OviraAdapter::parseRef(Num::normalize($value));
            $badGroup = $parsed === null;
            $value = $parsed !== null ? $parsed[0].':'.$parsed[1] : $value;
        }
        if (! $panel || $value === '' || mb_strlen($value) > 190 || $badGroup || ($numericRequired && ! ctype_digit(Num::normalize($value)))) {
            $this->wizard->arm($admin, "noderef:{$panelId}");
            $context->bot->sendMessage(text: 'شناسه منبع نامعتبر است. مقدار صحیح را دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $value = $numericRequired ? Num::normalize($value) : $value;
        if (Location::where('tenant_id', $context->tenant->id)->where('panel_id', $panel->id)->where('external_ref', $value)->exists()) {
            $this->wizard->arm($admin, "noderef:{$panelId}");
            $context->bot->sendMessage(text: 'این شناسه قبلاً ثبت شده است. شناسه دیگری بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $wizard = array_merge($admin->meta['panel_node_wizard'] ?? [], ['external_ref' => $value]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => "nodename:{$panelId}", 'panel_node_wizard' => $wizard])]);
        $context->bot->sendMessage(text: "🧩 افزودن لوکیشن دستی (۲ از ۳)\nنام نمایشی لوکیشن را بفرستید؛ مثلاً «🇩🇪 آلمان ۱»:", reply_markup: $this->cancelRow(false));
    }

    public function saveNewName(BotContext $context, BotUser $admin, string $panelId, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $value = trim($value);
        if (mb_strlen($value) < 2 || mb_strlen($value) > 60) {
            $this->wizard->arm($admin, "nodename:{$panelId}");
            $context->bot->sendMessage(text: 'نام باید بین ۲ تا ۶۰ نویسه باشد. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $wizard = array_merge($admin->meta['panel_node_wizard'] ?? [], ['name' => Ui::label($value)]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => null, 'panel_node_wizard' => $wizard])]);
        $context->bot->sendMessage(text: "🧩 افزودن لوکیشن دستی (۳ از ۳)\nپروتکل غالب لوکیشن را انتخاب کنید:", reply_markup: $this->protocolKeyboard('nodeproto'));
    }

    public function saveProtocol(BotContext $context, string $protocol): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! in_array($protocol, $this->protocols(), true)) {
            $context->bot->answerCallbackQuery(text: 'پروتکل نامعتبر است.', show_alert: true);

            return;
        }
        $admin = $context->user();
        $wizard = $admin->meta['panel_node_wizard'] ?? [];
        $panel = $context->tenant->panels()->find((int) ($wizard['panel_id'] ?? 0));
        if (! $panel || empty($wizard['external_ref']) || empty($wizard['name'])) {
            $context->bot->answerCallbackQuery(text: 'فرایند منقضی شده؛ دوباره شروع کنید.', show_alert: true);

            return;
        }
        $node = Location::create([
            'tenant_id' => $context->tenant->id, 'panel_id' => $panel->id,
            'external_ref' => $wizard['external_ref'], 'name' => mb_substr($wizard['name'], 0, 60),
            'remote_kind' => PanelNodeSyncService::resourceKind($panel),
            'protocol' => $protocol === 'auto' ? null : $protocol,
            'sync_status' => 'manual', 'is_manual' => true, 'sale_enabled' => false,
            'sort_order' => ((int) Location::where('tenant_id', $context->tenant->id)
                ->where('panel_id', $panel->id)->max('sort_order')) + 10,
        ]);
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['panel_node_wizard' => null])]);
        AuditLog::record($context->tenant->id, 'panel_node.created', (int) $context->bot->userId(), $node, ['panel_id' => $panel->id]);
        $context->bot->answerCallbackQuery(text: 'لوکیشن ثبت شد ✅');
        $this->detail($context, $node->id);
    }

    public function askField(BotContext $context, string $field, int $locId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! in_array($field, ['flag', 'capacity', 'sort'], true)
            || ! Location::where('tenant_id', $context->tenant->id)->whereKey($locId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یا فیلد نامعتبر است.', show_alert: true);

            return;
        }
        $labels = [
            'flag' => 'پرچم یا ایموجی لوکیشن را بفرستید؛ «-» برای حذف:',
            'capacity' => 'حداکثر تعداد سرویس فعال این لوکیشن را بفرستید؛ 0 یعنی نامحدود:',
            'sort' => 'عدد اولویت را بفرستید؛ عدد کمتر زودتر نمایش داده و تخصیص داده می‌شود:',
        ];
        $admin = $context->user();
        $this->wizard->arm($admin, "nodefield:{$field}:{$locId}");
        $context->bot->editMessageText(text: $labels[$field], reply_markup: $this->stepKeyboard($admin));
        $context->bot->answerCallbackQuery();
    }

    public function saveField(BotContext $context, BotUser $admin, string $payload, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        [$field, $id] = array_pad(explode(':', $payload, 2), 2, null);
        $node = Location::where('tenant_id', $context->tenant->id)->find((int) $id);
        if (! $node || ! in_array($field, ['flag', 'capacity', 'sort'], true)) {
            $context->bot->sendMessage(text: 'لوکیشن یا فیلد یافت نشد.', reply_markup: $this->backTo('admin:panels'));

            return;
        }
        if ($field === 'flag') {
            $node->update(['flag' => trim($value) === '-' ? null : mb_substr(trim($value), 0, 16)]);
        } else {
            $normalized = str_replace([',', '٬', ' '], '', Num::normalize(trim($value)));
            if (! ctype_digit($normalized)) {
                $this->wizard->arm($admin, "nodefield:{$field}:{$id}");
                $context->bot->sendMessage(text: 'فقط عدد معتبر بفرستید:', reply_markup: $this->stepKeyboard($admin));

                return;
            }
            $number = (int) $normalized;
            if (($field === 'capacity' && $number > 1000000) || ($field === 'sort' && $number > 65535)) {
                $this->wizard->arm($admin, "nodefield:{$field}:{$id}");
                $context->bot->sendMessage(text: 'عدد خارج از محدوده است. مقدار کوچک‌تری بفرستید:', reply_markup: $this->stepKeyboard($admin));

                return;
            }
            $node->update([$field === 'capacity' ? 'capacity' : 'sort_order' => $field === 'capacity' && $number === 0 ? null : $number]);
        }
        AuditLog::record($context->tenant->id, 'panel_node.updated', (int) $admin->telegram_id, $node, ['field' => $field]);
        $context->bot->sendMessage(text: '✅ تنظیم لوکیشن ذخیره شد.', reply_markup: $this->backTo("aloc:{$node->id}"));
    }

    public function protocolPicker(BotContext $context, int $locId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! Location::where('tenant_id', $context->tenant->id)->whereKey($locId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد.', show_alert: true);

            return;
        }
        $context->bot->editMessageText(text: '📡 پروتکل غالب لوکیشن را انتخاب کنید:', reply_markup: $this->protocolKeyboard("nodesetproto:{$locId}"));
        $context->bot->answerCallbackQuery();
    }

    public function setProtocol(BotContext $context, int $locId, string $protocol): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        if (! $node || ! in_array($protocol, $this->protocols(), true)) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یا پروتکل نامعتبر است.', show_alert: true);

            return;
        }
        $node->update(['protocol' => $protocol === 'auto' ? null : $protocol]);
        $context->bot->answerCallbackQuery(text: 'پروتکل ذخیره شد ✅');
        $this->detail($context, $locId);
    }

    public function plans(BotContext $context, int $locId, int $page = 1): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        if (! $node) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد.', show_alert: true);

            return;
        }
        $perPage = 20;
        $total = $context->tenant->plans()->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $lastPage));
        $plans = $context->tenant->plans()->orderBy('sort_order')->orderBy('id')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $attached = $node->plans()->pluck('plans.id')->map(fn ($id) => (int) $id)->all();
        $kb = InlineKeyboardMarkup::make();
        foreach ($plans as $plan) {
            $kb->addRow(InlineKeyboardButton::make(
                (in_array($plan->id, $attached, true) ? '✅ ' : '⬜️ ').$plan->name,
                callback_data: "nodeplantogp:{$node->id}:{$plan->id}:{$page}",
            ));
        }
        if ($lastPage > 1) {
            $nav = [];
            // `nodeplansp:` — the paged route. `nodeplans:{id}` would take «5:2» as the id, cast it to
            // 5 and draw page 1 again: «بعدی» did nothing.
            if ($page > 1) {
                $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: sprintf('nodeplansp:%d:%d', $node->id, $page - 1));
            }
            $nav[] = InlineKeyboardButton::make("{$page}/{$lastPage}", callback_data: "nodeplansp:{$node->id}:{$page}");
            if ($page < $lastPage) {
                $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: sprintf('nodeplansp:%d:%d', $node->id, $page + 1));
            }
            $kb->addRow(...$nav);
        }
        // The plans that already sell on THIS server, in one tap. «✅ همهٔ پلن‌ها» is every plan of
        // the shop, which is the wrong button on a shop that sells two products from one panel: a new
        // tunnel inbound ticked on «all» lands on the unlimited plans too. So the seller ticked the
        // twelve tunnel plans one by one, every time an inbound was added (a live shop, 11-18).
        $ofServer = $this->serverPlanIds($context, $node);
        $serverMissing = array_values(array_diff($ofServer, $attached));
        if ($serverMissing !== [] && count($serverMissing) < $total - count($attached)) {
            $kb->addRow(InlineKeyboardButton::make(
                '✅ پلن‌های همین سرور ('.Num::persian((string) count($serverMissing)).')',
                callback_data: "nodeplansrv:{$node->id}:{$page}",
                style: Ui::CONFIRM,
            ));
        }
        // Every plan in one tap, either way — twenty plans were twenty taps, across pages.
        $bulk = [];
        if (count($attached) < $total) {
            $bulk[] = InlineKeyboardButton::make('✅ همهٔ پلن‌ها', callback_data: "nodeplanall:{$node->id}:{$page}");
        }
        if ($attached !== []) {
            $bulk[] = InlineKeyboardButton::make('⬜️ هیچ‌کدام', callback_data: "nodeplannoneask:{$node->id}:{$page}");
        }
        if ($bulk !== []) {
            $kb->addRow(...$bulk);
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "aloc:{$node->id}"));
        $context->bot->editMessageText(
            text: "📦 پلن‌های لوکیشن «{$node->name}»\n━━━━━━━━━━━━━━\nپلن‌هایی که باید روی این لوکیشن قابل فروش باشند را روشن کنید:"
                .($serverMissing !== []
                    ? "\n\n📍 ".Num::persian((string) count($ofServer)).' پلن روی لوکیشن‌های دیگرِ همین سرور فروخته می‌شوند و '
                        .Num::persian((string) count($serverMissing)).' تای آن‌ها این لوکیشن را ندارند.'
                    : '')
                .($node->panel && in_array(InboundMode::of($node->panel), [InboundMode::FIXED, InboundMode::TEMPLATE], true)
                    // Under the seller's own placement a tick here is «sold from this panel», nothing more.
                    ? "\n\nℹ️ لوکیشن سرویس‌های این پنل «".InboundMode::summary($node->panel).'» است؛ '
                        .'تیک اینجا فقط یعنی پلن از این پنل فروخته شود، نه اینکه روی همین لوکیشن ساخته شود.'
                    : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * «✅ همهٔ پلن‌ها» and «✅ پلن‌های همین سرور» ask first, like «⬜️ هیچ‌کدام»: under «📦 همهٔ تیک‌های
     * پلن» every customer of those plans gets this location as one more config — new sales, and
     * existing services after the one service sync the tap queues.
     *
     * @param  bool  $serverOnly  «✅ پلن‌های همین سرور»: only the plans that already sell on another
     *                            location of this location's server
     */
    public function confirmAttachAll(BotContext $context, int $locId, int $page = 1, bool $serverOnly = false): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        if (! $node) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد.', show_alert: true);

            return;
        }
        $missing = $this->plansMissing($context, $node, $serverOnly);
        if ($missing === []) {
            // An old button: somebody ticked them meanwhile. Nothing to confirm.
            $context->bot->answerCallbackQuery(text: 'همهٔ این پلن‌ها همین حالا به این لوکیشن وصل‌اند.', show_alert: true);
            $this->plans($context, $locId, $page);

            return;
        }
        $plan = InboundMode::of($node->panel) === InboundMode::PLAN;
        $names = $context->tenant->plans()->whereIn('id', $missing)->orderBy('sort_order')->orderBy('id')->limit(15)->pluck('name')->all();
        $context->bot->editMessageText(
            text: Ui::screen(
                $serverOnly ? '✅ اتصال پلن‌های همین سرور' : '✅ اتصال همهٔ پلن‌ها',
                Num::persian((string) count($missing))." پلن به لوکیشن «{$node->name}» وصل شوند؟",
                ...($serverOnly ? ['', 'فقط پلن‌هایی که همین حالا روی لوکیشن‌های دیگرِ این سرور فروخته می‌شوند:', '• '.implode('، ', $names).(count($missing) > count($names) ? ' و …' : '')] : []),
                ...($plan ? ['', '⚠️ این پنل روی «📦 همهٔ تیک‌های پلن» است: هر مشتریِ این پلن‌ها یک کانفیگ بیشتر (روی همین لوکیشن) می‌گیرد — خریدهای تازه، و سرویس‌های فعلی هم بعد از همگام‌سازی.'] : [])
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make(
                    $serverOnly ? '✅ بله، وصل شوند' : '✅ بله، همه وصل شوند',
                    callback_data: ($serverOnly ? 'nodeplansrvok' : 'nodeplanallok').":{$node->id}:{$page}",
                    style: Ui::CONFIRM,
                ))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "nodeplansp:{$node->id}:{$page}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * The plans that sell on another location of this location's server — the ones a new inbound on
     * that server belongs to.
     *
     * @return list<int>
     */
    private function serverPlanIds(BotContext $context, Location $node): array
    {
        if (! $node->panel_id) {
            return [];
        }

        return $context->tenant->plans()
            ->whereHas('locations', fn ($q) => $q->where('locations.panel_id', $node->panel_id)->where('locations.id', '!=', $node->id))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> the plans a bulk attach would tick: every plan without it, or only this server's */
    private function plansMissing(BotContext $context, Location $node, bool $serverOnly): array
    {
        $attached = $node->plans()->pluck('plans.id')->map(fn ($id) => (int) $id)->all();
        $pool = $serverOnly
            ? $this->serverPlanIds($context, $node)
            : $context->tenant->plans()->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_diff($pool, $attached));
    }

    public function attachAllPlans(BotContext $context, int $locId, int $page = 1, bool $serverOnly = false): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        if (! $node) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد.', show_alert: true);

            return;
        }

        $missing = collect($this->plansMissing($context, $node, $serverOnly));
        if ($missing->isNotEmpty()) {
            $node->plans()->syncWithoutDetaching($missing->mapWithKeys(fn ($id) => [(int) $id => ['price_delta' => 0]])->all());
            AuditLog::record($context->tenant->id, 'location.plans_attached', $context->telegramId(), $node, [
                'plans' => $missing->count(), 'scope' => $serverOnly ? 'server' : 'all',
            ]);
        }

        $context->bot->answerCallbackQuery(text: Num::persian((string) $missing->count()).' پلن به لوکیشن متصل شد ✅'
            .($missing->isNotEmpty() && PanelServiceSync::schedule($node->panel, $context->telegramId())
                ? "\nتا ۲ دقیقهٔ دیگر به سرویس‌های فعلی این پلن‌ها هم اضافه می‌شود." : ''));
        $this->plans($context, $locId, $page);
    }

    /**
     * «⬜️ هیچ‌کدام» asks first: a plan whose only location this is stops being sellable, and that is
     * worth one more tap to see.
     */
    public function confirmDetachAll(BotContext $context, int $locId, int $page = 1): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        if (! $node) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد.', show_alert: true);

            return;
        }

        $attached = $node->plans()->pluck('plans.id');
        // Plans with no OTHER location anywhere — after this they cannot be sold at all.
        $stranded = $context->tenant->plans()->whereIn('id', $attached)
            ->whereDoesntHave('locations', fn ($q) => $q->where('locations.id', '!=', $node->id))
            ->count();

        $context->bot->editMessageText(
            text: Ui::screen(
                '⬜️ جدا کردن همهٔ پلن‌ها',
                Num::persian((string) $attached->count())." پلن از لوکیشن «{$node->name}» جدا شوند؟",
                $node->panel && PanelServiceSync::locationsSupported($node->panel) && PanelServiceSync::autoDetachEnabled($node->panel)
                    ? '⚠️ «برداشتن تیک پلن → سرویس‌های فعلی» روی این پنل روشن است: ۲ دقیقه بعد این لوکیشن از سرویس‌های فروخته‌شدهٔ این پلن‌ها هم برداشته می‌شود.'
                    : 'سرویس‌های فروخته‌شده دست نمی‌خورند؛ فقط فروش تازهٔ این پلن‌ها روی این لوکیشن قطع می‌شود.',
                ...($stranded > 0 ? ['', '⚠️ '.Num::persian((string) $stranded).' پلن جز همین لوکیشن جایی ندارند و بعد از این دیگر فروخته نمی‌شوند.'] : []),
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، همه جدا شوند', callback_data: "nodeplannone:{$node->id}:{$page}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "nodeplansp:{$node->id}:{$page}")),
        );
        $context->bot->answerCallbackQuery();
    }

    public function detachAllPlans(BotContext $context, int $locId, int $page = 1): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        if (! $node) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد.', show_alert: true);

            return;
        }

        $count = $node->plans()->count();
        $node->plans()->detach();
        $context->bot->answerCallbackQuery(text: Num::persian((string) $count).' پلن از لوکیشن جدا شد.'
            .($count > 0 && PanelServiceSync::scheduleRemoval($node->panel, $context->telegramId())
                ? "\nتا ۲ دقیقهٔ دیگر از سرویس‌های فعلی این پلن‌ها هم برداشته می‌شود." : ''));
        $this->plans($context, $locId, $page);
    }

    public function togglePlan(BotContext $context, int $locId, int $planId, int $page = 1): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        $plan = $context->tenant->plans()->find($planId);
        if (! $node || ! $plan) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یا پلن یافت نشد.', show_alert: true);

            return;
        }
        if ($node->plans()->where('plans.id', $planId)->exists()) {
            $node->plans()->detach($planId);
            $message = 'پلن از لوکیشن جدا شد.'
                .(PanelServiceSync::scheduleRemoval($node->panel, $context->telegramId()) ? "\nتا ۲ دقیقهٔ دیگر از سرویس‌های فعلی این پلن هم برداشته می‌شود." : '');
        } else {
            $node->plans()->syncWithoutDetaching([$planId => ['price_delta' => 0]]);
            $message = 'پلن به لوکیشن متصل شد ✅'
                .(PanelServiceSync::schedule($node->panel, $context->telegramId()) ? "\nتا ۲ دقیقهٔ دیگر به سرویس‌های فعلی این پلن هم اضافه می‌شود." : '');
        }
        $context->bot->answerCallbackQuery(text: $message);
        $this->plans($context, $locId, $page);
    }

    public function bulkSale(BotContext $context, int $panelId, bool $state): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        if (! $context->tenant->panels()->whereKey($panelId)->exists()) {
            $context->bot->answerCallbackQuery(text: 'پنل یافت نشد.', show_alert: true);

            return;
        }
        $all = Location::where('tenant_id', $context->tenant->id)->where('panel_id', $panelId);
        $query = (clone $all);
        if ($state) {
            $query->where(fn ($q) => $q->where('is_manual', true)->orWhere(fn ($remote) => $remote->where('remote_enabled', true)->where('sync_status', '!=', 'missing')));
        }
        // «همهٔ سالم‌ها» skips what the panel says is broken — and used to report the skip as
        // «وضعیت فروش ۰ لوکیشن تغییر کرد ✅», a tick next to nothing having happened.
        $skipped = $state ? (clone $all)->count() - (clone $query)->count() : 0;
        $count = $query->update(['sale_enabled' => $state]);
        if ($state && $count > 0) {
            PanelServiceSync::schedule($context->tenant->panels()->find($panelId), $context->telegramId());
        }
        // Same gap as the single toggle, one tap wider: none of these locations joined a plan.
        $orphans = $state
            ? (clone $all)->where('sale_enabled', true)->whereDoesntHave('plans')->count()
            : 0;
        $context->bot->answerCallbackQuery(
            text: ($state ? "فروش {$count} لوکیشن روشن شد ✅" : "فروش {$count} لوکیشن متوقف شد")
                .($skipped > 0
                    ? "\n⚫️ {$skipped} لوکیشن رد شد چون در پنل مفقود یا غیرفعال است؛ اول در پنل درستش کنید و همگام‌سازی بزنید."
                    : '')
                .($orphans > 0
                    ? "\n⚠️ {$orphans} لوکیشن روی هیچ پلنی تیک نخورده؛ روشن‌کردن فروش، پلن‌های موجود را تیک نمی‌زند."
                    : ''),
            show_alert: $orphans > 0 || $skipped > 0,
        );
        $this->index($context, $panelId);
    }

    public function test(BotContext $context, int $locId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->with('panel')->find($locId);
        if (! $node?->panel) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یا پنل یافت نشد.', show_alert: true);

            return;
        }
        // Two panel calls (health, then the node listing) are too much to hold a webhook open for.
        TestPanelNodeJob::dispatch($node->id, (int) $context->bot->userId());
        $context->bot->answerCallbackQuery(
            text: "⏳ در حال بررسی لوکیشن «{$node->name}»…\n\nنتیجه را در پیام بعدی برایتان می‌فرستیم.",
            show_alert: true,
        );
    }

    public function confirmDelete(BotContext $context, int $locId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        if (! $node) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد.', show_alert: true);

            return;
        }
        $active = $this->activeAccounts($context, $locId);
        if ($active > 0) {
            $context->bot->answerCallbackQuery(text: "این لوکیشن {$active} سرویس فعال دارد؛ ابتدا فروش را متوقف و سرویس‌ها را منتقل کنید.", show_alert: true);

            return;
        }
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ حذف لوکیشن', callback_data: "nodedel:{$locId}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "aloc:{$locId}"));
        $note = $node->is_manual ? '' : "\nاین لوکیشن در همگام‌سازی بعدی، اگر هنوز در پنل باشد دوباره ساخته می‌شود.";
        $context->bot->editMessageText(text: "⚠️ لوکیشن «{$node->name}» و اتصال آن به پلن‌ها حذف شود؟{$note}", reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, int $locId): void
    {
        if (! $this->requireAdmin($context, 'panels')) {
            return;
        }
        $node = Location::where('tenant_id', $context->tenant->id)->find($locId);
        if (! $node || $this->activeAccounts($context, $locId) > 0) {
            $context->bot->answerCallbackQuery(text: 'لوکیشن یافت نشد یا هنوز سرویس فعال دارد.', show_alert: true);

            return;
        }
        $panelId = $node->panel_id;
        AuditLog::record($context->tenant->id, 'panel_node.deleted', (int) $context->bot->userId(), $node, ['name' => $node->name]);
        $node->plans()->detach();
        $node->delete();
        $context->bot->answerCallbackQuery(text: 'لوکیشن حذف شد.');
        $this->index($context, $panelId);
    }

    private function activeAccounts(BotContext $context, int $locId): int
    {
        // Straight off accounts.location_id (indexed) rather than a correlated
        // orders.meta->location_id subquery, which scanned the tenant's whole orders table.
        //
        // Across tenants and NOT filtered to this shop's tenant_id: a reseller sub-bot sells on its
        // parent's locations, and its customers' accounts carry the sub-bot's tenant_id — counting
        // only this tenant's rows let a location carrying a reseller's live services be deleted. The
        // location itself is already confined to this shop by the callers' lookup. Live means any
        // service still in use, including an admin-disabled one (PanelTeardown::LIVE).
        return Account::acrossTenants()
            ->whereIn('status', PanelTeardown::LIVE)
            ->where('location_id', $locId)
            ->count();
    }

    /**
     * The protocols a seller may pin on a location. `wireguard` is here for the panel that cannot
     * always say it itself: a PasarGuard operator account refused `cores.read` lists its groups with
     * no protocol, and the WireGuard delivery (the `.conf` files) keys off this very column.
     *
     * @return list<string>
     */
    private function protocols(): array
    {
        return ['auto', 'vless', 'vmess', 'trojan', 'shadowsocks', 'wireguard', 'mixed'];
    }

    private function protocolKeyboard(string $prefix): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔄 خودکار/ترکیبی', callback_data: $prefix.':auto'))
            ->addRow(InlineKeyboardButton::make('VLESS', callback_data: $prefix.':vless'), InlineKeyboardButton::make('VMess', callback_data: $prefix.':vmess'))
            ->addRow(InlineKeyboardButton::make('Trojan', callback_data: $prefix.':trojan'), InlineKeyboardButton::make('Shadowsocks', callback_data: $prefix.':shadowsocks'))
            ->addRow(InlineKeyboardButton::make('WireGuard', callback_data: $prefix.':wireguard'), InlineKeyboardButton::make('چندپروتکلی', callback_data: $prefix.':mixed'))
            ->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'cancel'));
    }
}
