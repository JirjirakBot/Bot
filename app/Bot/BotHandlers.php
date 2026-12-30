<?php

namespace App\Bot;

use App\Bot\Kernel\BackTrail;
use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\CancelRouter;
use App\Bot\Kernel\Guards;
use App\Bot\Kernel\ReplyMirror;
use App\Bot\Kernel\ReplyNav;
use App\Bot\Kernel\StepRenderer;
use App\Bot\Kernel\SyntheticTap;
use App\Bot\Kernel\TextRouter;
use App\Bot\Kernel\TypedShortcut;
use App\Bot\Kernel\Verdict;
use App\Bot\Kernel\WizardState;
use App\Bot\Screens\AbandonedCartScreen;
use App\Bot\Screens\AccountScreen;
use App\Bot\Screens\AdminHubScreen;
use App\Bot\Screens\AdminSearchScreen;
use App\Bot\Screens\AdminServiceScreen;
use App\Bot\Screens\AdminTeamScreen;
use App\Bot\Screens\AudienceScreen;
use App\Bot\Screens\AudiencesScreen;
use App\Bot\Screens\AuditScreen;
use App\Bot\Screens\AutoReceiptScreen;
use App\Bot\Screens\BotTextScreen;
use App\Bot\Screens\BroadcastScreen;
use App\Bot\Screens\BulkCreateScreen;
use App\Bot\Screens\BulkGiftScreen;
use App\Bot\Screens\BulkPriceScreen;
use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\CannedReplyScreen;
use App\Bot\Screens\CashbackScreen;
use App\Bot\Screens\CatalogColorScreen;
use App\Bot\Screens\CategoryDescriptionScreen;
use App\Bot\Screens\CategoryScreen;
use App\Bot\Screens\ChannelLeaveScreen;
use App\Bot\Screens\ChannelPostScreen;
use App\Bot\Screens\ChannelReplyScreen;
use App\Bot\Screens\ChannelScreen;
use App\Bot\Screens\ConfigFileTemplateScreen;
use App\Bot\Screens\ConnectGuideScreen;
use App\Bot\Screens\CryptoRailScreen;
use App\Bot\Screens\CustomButtonScreen;
use App\Bot\Screens\CustomGatewayScreen;
use App\Bot\Screens\CustomLimitsScreen;
use App\Bot\Screens\CustomServersScreen;
use App\Bot\Screens\CustomServiceScreen;
use App\Bot\Screens\DiscountEntryScreen;
use App\Bot\Screens\DiscountScreen;
use App\Bot\Screens\EmergencyScreen;
use App\Bot\Screens\EmojiScreen;
use App\Bot\Screens\ExemptionScreen;
use App\Bot\Screens\FeatureHubScreen;
use App\Bot\Screens\GateScreen;
use App\Bot\Screens\GatewayScreen;
use App\Bot\Screens\GbPriceScreen;
use App\Bot\Screens\GiftCodeScreen;
use App\Bot\Screens\HelpAdminScreen;
use App\Bot\Screens\HomeScreen;
use App\Bot\Screens\HybridPayScreen;
use App\Bot\Screens\ImportServiceScreen;
use App\Bot\Screens\InfoBlockScreen;
use App\Bot\Screens\InviteScreen;
use App\Bot\Screens\InvoiceScreen;
use App\Bot\Screens\IranGatewayScreen;
use App\Bot\Screens\JoinGiftScreen;
use App\Bot\Screens\LotteryAdminScreen;
use App\Bot\Screens\LotteryScreen;
use App\Bot\Screens\MainMenuScreen;
use App\Bot\Screens\MaintenanceScreen;
use App\Bot\Screens\ManualSaleScreen;
use App\Bot\Screens\MassCreditScreen;
use App\Bot\Screens\MassZeroScreen;
use App\Bot\Screens\MenuLabelScreen;
use App\Bot\Screens\MigrationScreen;
use App\Bot\Screens\MiniAppBackgroundScreen;
use App\Bot\Screens\MyServicesScreen;
use App\Bot\Screens\NodeScreen;
use App\Bot\Screens\NotificationScreen;
use App\Bot\Screens\NotifyChannelScreen;
use App\Bot\Screens\OfflineCryptoScreen;
use App\Bot\Screens\OnlinePaymentScreen;
use App\Bot\Screens\PanelLeftoverScreen;
use App\Bot\Screens\PanelPlacementScreen;
use App\Bot\Screens\PanelPolicyScreen;
use App\Bot\Screens\PanelScreen;
use App\Bot\Screens\PanelTransferScreen;
use App\Bot\Screens\PayCardScreen;
use App\Bot\Screens\PaymentMessageScreen;
use App\Bot\Screens\PaymentReviewScreen;
use App\Bot\Screens\PhoneGateScreen;
use App\Bot\Screens\PlanBatchScreen;
use App\Bot\Screens\PlanCategoryScreen;
use App\Bot\Screens\PlanDeliveryTextScreen;
use App\Bot\Screens\PlanFormScreen;
use App\Bot\Screens\PlanResetScreen;
use App\Bot\Screens\PlanScreen;
use App\Bot\Screens\PollScreen;
use App\Bot\Screens\PriceTierScreen;
use App\Bot\Screens\PurchaseReportScreen;
use App\Bot\Screens\RaffleAdminScreen;
use App\Bot\Screens\RaffleScreen;
use App\Bot\Screens\RailLimitsScreen;
use App\Bot\Screens\RailOrderScreen;
use App\Bot\Screens\RailSurchargeScreen;
use App\Bot\Screens\ReferralAdminScreen;
use App\Bot\Screens\ReferralAlertsScreen;
use App\Bot\Screens\ReferralGiftScreen;
use App\Bot\Screens\ReferralRewardScreen;
use App\Bot\Screens\RefundRequestScreen;
use App\Bot\Screens\RefundScreen;
use App\Bot\Screens\ReplacementScreen;
use App\Bot\Screens\ResellerAdminScreen;
use App\Bot\Screens\ResellerApplicationScreen;
use App\Bot\Screens\ResellerApplicationSettingsScreen;
use App\Bot\Screens\ResellerApplyScreen;
use App\Bot\Screens\ResellerAutoApprovalScreen;
use App\Bot\Screens\ResellerBuyScreen;
use App\Bot\Screens\ResellerCatalogScreen;
use App\Bot\Screens\ResellerCustomersScreen;
use App\Bot\Screens\ResellerFormScreen;
use App\Bot\Screens\ResellerLevelScreen;
use App\Bot\Screens\ResellerMenuScreen;
use App\Bot\Screens\ResellerPricingScreen;
use App\Bot\Screens\ResellerSelfScreen;
use App\Bot\Screens\ResellerSettingsScreen;
use App\Bot\Screens\ResellerTrustScreen;
use App\Bot\Screens\RulesScreen;
use App\Bot\Screens\ServiceFormScreen;
use App\Bot\Screens\ServiceGiftAdminScreen;
use App\Bot\Screens\ServiceMigrationScreen;
use App\Bot\Screens\ServiceScreen;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Bot\Screens\SettingsScreen;
use App\Bot\Screens\SetupScreen;
use App\Bot\Screens\ShopConfigScreen;
use App\Bot\Screens\ShopExportScreen;
use App\Bot\Screens\ShopValuesScreen;
use App\Bot\Screens\StarsScreen;
use App\Bot\Screens\StarSubscriptionScreen;
use App\Bot\Screens\StatsScreen;
use App\Bot\Screens\StoreConsoleScreen;
use App\Bot\Screens\SupportConfigScreen;
use App\Bot\Screens\SupportScreen;
use App\Bot\Screens\TicketAdminScreen;
use App\Bot\Screens\TicketArchiveScreen;
use App\Bot\Screens\TopUpPresetScreen;
use App\Bot\Screens\TopUpTierScreen;
use App\Bot\Screens\TransferLimitScreen;
use App\Bot\Screens\TrialScreen;
use App\Bot\Screens\TrialScreenCustomer;
use App\Bot\Screens\TrustedPaymentScreen;
use App\Bot\Screens\TutorialButtonScreen;
use App\Bot\Screens\UserAdminScreen;
use App\Bot\Screens\UserCountScreen;
use App\Bot\Screens\UserGroupScreen;
use App\Bot\Screens\UsernameStyleScreen;
use App\Bot\Screens\WalletScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\Feedback;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Panels\PanelType;
use App\Services\OrderService;
use App\Support\AdminNotifier;
use App\Support\BotText;
use App\Support\BroadcastButton;
use App\Support\BroadcastReach;
use App\Support\BuyGate;
use App\Support\CardInvoiceMessage;
use App\Support\CustomerNotice;
use App\Support\Jalali;
use App\Support\MainMenuLayout;
use App\Support\MenuShortcuts;
use App\Support\MiniApp;
use App\Support\MiniAppInvoice;
use App\Support\NoticeAction;
use App\Support\NotificationChannels;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\OnboardingGate;
use App\Support\PanelBacked;
use App\Support\PaymentMessages;
use App\Support\Phone;
use App\Support\PhoneGate;
use App\Support\ReferralAlerts;
use App\Support\ReferralRewards;
use App\Support\ReplyMenu;
use App\Support\ResellerCredit;
use App\Support\TopUpHandoff;
use App\Support\Ui;
use App\Support\UserCount;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;
use SergiX44\Nutgram\Telegram\Types\Message\EphemeralMessageParameters;
use Throwable;

/**
 * Customer flow for a tenant's bot:
 *   /start → main menu → 🛒 buy → category → plan → location → payment → deliver.
 * Every handler is tenant-scoped via the captured $tenant.
 */
class BotHandlers
{
    /** Updates one non-admin user may send inside FLOOD_WINDOW before the rest are dropped. */
    private const FLOOD_LIMIT = 20;

    private const FLOOD_WINDOW = 10;

    /**
     * Transient keys that do NOT follow the `*_wizard` convention, and so cannot be derived.
     *
     * Every `*_wizard` payload is cleared by suffix (see withoutTransientMeta), because this list
     * used to enumerate all twenty-six of them by hand: a new wizard whose key nobody remembered to
     * add here was never cleared by cancel, so it sat in `meta` forever and could misroute a later
     * cancel through cancelDestinationFromMeta. Only the irregular names need naming now.
     *
     * @deprecated Moved to WizardState::TRANSIENT_KEYS; kept so existing references resolve.
     */
    private const TRANSIENT_META_KEYS = WizardState::TRANSIENT_KEYS;

    /**
     * Panel types an admin may add, and the ones that authenticate with a username + password.
     *
     * Only 3x-ui uses an API token, so it is the odd one out in the add-panel wizard (4 steps
     * instead of 5) and in the panel edit screen. Both lists are here so a new panel type is one
     * edit rather than a hunt through every `in_array($type, [...])` in this file.
     *
     * @deprecated Use App\Panels\PanelType — one list, derived by every picker.
     */
    private const PANEL_TYPES = PanelType::LABELS;

    /** @deprecated Use App\Panels\PanelType::needsLogin(). */
    private const PANEL_TYPES_WITH_LOGIN = PanelType::WITH_LOGIN;

    /**
     * How long an armed step stays live before the next message is treated as a fresh start.
     *
     * @deprecated Moved to WizardState::TTL_MINUTES.
     */
    private const STEP_TTL_MINUTES = WizardState::TTL_MINUTES;

    /**
     * Bots this has already been registered on, so a second call is a no-op rather than a fatal.
     *
     * Nutgram FINALISES its handler collection the first time an update runs through `run()`, and
     * refuses further registration afterwards. Production builds a fresh bot per webhook so it never
     * notices — but anything that reuses an instance (a long-lived worker, a test that keeps one
     * fake to assert on) would hit StatusFinalizedException on its second update, which is a 500 on
     * a path whose whole job is to always answer 200.
     *
     * A WeakMap rather than a list of ids: the entry disappears with the bot, so a worker handling
     * thousands of updates does not accumulate anything.
     *
     * @var \WeakMap<Nutgram, true>|null
     */
    private static ?\WeakMap $registered = null;

    /**
     * Test seam: called with the finished bot at the end of register(). Null in production.
     *
     * Production handles every update inside `TenantContext::for($tenant, …)` (WebhookController), and
     * that context is what the BelongsToTenant scope reads. The suite drives this same register()
     * directly and hands the update to Nutgram itself — two hundred files, each with its own dispatch
     * helper — so without a hook here none of them ran inside a tenant, the scope filtered nothing,
     * and a reseller sub-bot reading its PARENT's scoped rows without acrossTenants() passed every
     * test while returning nothing in production. TestCase installs the hook that closes that gap;
     * see Tests\Support\TenantBoundBot.
     *
     * @var (\Closure(Nutgram, Tenant): void)|null
     */
    private static ?\Closure $afterRegister = null;

    /** Hook the end of register() (tests only); pass null to remove it. */
    public static function afterRegisterUsing(?\Closure $hook): void
    {
        self::$afterRegister = $hook;
    }

    public static function register(Nutgram $bot, Tenant $tenant): void
    {
        self::$registered ??= new \WeakMap;
        if (isset(self::$registered[$bot])) {
            return;
        }
        self::$registered[$bot] = true;

        // The outgoing normalizers (premium emoji, and keeping a forum topic id inside its own chat).
        // BotFactory hangs them on every bot it builds; re-applying here — the slot is assigned, so
        // this is idempotent — means a bot assembled any other way, including the one the test suite
        // drives directly, sends under exactly the same rules as production.
        //
        // Guarded, because Nutgram refuses new handlers once a bot's collection is FINALIZED and this
        // runs before the handlers themselves: an exception here would abort registration and leave a
        // bot that answers nothing at all. The hook BotFactory hung at construction is still in place
        // on every bot this application builds, so the guard costs nothing it needs.
        try {
            BotFactory::normalizeOutgoing($bot, $tenant);
        } catch (Throwable) {
        }

        // Ban gate + flood control: blocked users get nothing; floods are silently dropped.
        $bot->middleware(function (Nutgram $bot, $next) use ($tenant) {
            $tid = $bot->userId();
            $botUser = $tid ? BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $tid)->first() : null;

            // A channel post carries no `from`, so every per-user gate here — ban, admin, flood —
            // has nothing to test, and the «bot is off» notice below would be published in front of
            // the shop's subscribers. Answering a ticket from the notify channel is an admin action
            // authorised by the pending reply itself (see handleChannelPost), so let it straight
            // through instead of measuring it against a user who does not exist.
            if ($tid === null && $bot->update()?->channel_post !== null) {
                $next($bot);

                return;
            }

            // The new state of a poll this bot published (PollScreen::updated). Not anybody's action —
            // a tally Telegram pushes after a vote — so no per-user gate applies, and it is recorded
            // even while the bot is switched off: votes keep arriving from the channel regardless.
            if ($tid === null && $bot->update()?->poll !== null) {
                $next($bot);

                return;
            }

            if ($botUser?->is_banned) {
                // Said only where the person is talking to the bot. A `chat_member` update — a banned
                // user leaving a required channel — has the CHANNEL as its chat, and the sentence was
                // posted there for every subscriber to read.
                if (self::isPrivateChat($bot) && ($bot->message() !== null || $bot->callbackQuery() !== null)) {
                    try {
                        $banned = BotText::get($tenant, 'banned');
                        $bot->sendMessage(text: $banned);
                    } catch (Throwable) {
                    }
                }

                return;
            }

            $isAdmin = $tid && self::isAdmin($tenant, (int) $tid);
            $callbackData = (string) ($bot->callbackQuery()?->data ?? '');

            // Keep the administration path alive while the master switch is off so an admin
            // can always recover the bot from Telegram. Ordinary users are stopped centrally.
            if (! self::canProcessBotUpdate($tenant, $tid ? (int) $tid : null)) {
                if ($callbackData !== '') {
                    $bot->answerCallbackQuery(text: 'ربات موقتاً خاموش است.', show_alert: true);
                } elseif ($bot->message() !== null) {
                    // Only reply to an actual message. A my_chat_member update carries no message,
                    // and sendMessage() would resolve the chat to the CHANNEL — posting
                    // «ربات موقتاً خاموش است» in front of the seller's subscribers.
                    $bot->sendMessage(text: '⛔ ربات موقتاً خاموش است. لطفاً بعداً دوباره تلاش کنید.');
                }

                return;
            }

            // Do not trust buttons left in old messages: disabled sales and hidden top-level
            // menu entries must be enforced before their callback handler is reached.
            if (! $isAdmin && $callbackData !== '' && ! $tenant->switch('sales', true) && self::isSalesCallback($callbackData)) {
                $bot->answerCallbackQuery(text: 'فروش موقتاً بسته است.', show_alert: true);

                return;
            }

            $menuButton = self::menuButtonForCallback($callbackData);
            if (! $isAdmin && $menuButton !== null && ! MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), $menuButton)) {
                $bot->answerCallbackQuery(text: 'این بخش در حال حاضر غیرفعال است.', show_alert: true);

                return;
            }

            // A tap on a message recorded for «🧹 حذف خودکار پیام‌های پرداخت» replaces the invoice on it
            // with the next screen, so it stops being a payment message. See PaymentMessages::replaced().
            if ($callbackData !== '') {
                PaymentMessages::replaced($tenant, $bot->chatId(), $bot->callbackQuery()?->message?->message_id);
                // …and approval must no longer redraw it as «paid». See Support\CardInvoiceMessage.
                CardInvoiceMessage::released($botUser, $bot->callbackQuery()?->message?->message_id);
            }

            $awaiting = (string) ($botUser?->meta['awaiting'] ?? '');

            // Mass-forward capture: an admin who chose "forward broadcast" → grab the very next
            // message of ANY type (text/photo/video/forward) before other handlers see it.
            if ($botUser && str_starts_with($awaiting, 'fwdcapture:') && self::isAdmin($tenant, (int) $tid)) {
                $msg = $bot->message();
                $txt = (string) ($msg?->text ?? '');
                if ($msg && ! ($txt !== '' && str_starts_with($txt, '/'))) {
                    app(BroadcastScreen::class)->captureForward(self::context($bot, $tenant), $botUser, substr($awaiting, strlen('fwdcapture:')), $msg);

                    return;
                }
            }

            // «افزودن کانال» for channel posts: the admin forwards a message FROM the channel. Grabbed
            // here rather than left to the text router because the message they pick is usually a
            // photo or a video, and `onPhoto` belongs to the card-receipt queue — a forwarded channel
            // post would otherwise be filed as somebody's payment proof.
            // `cpcapture:{id}` is the same step asked from a raffle's «📢 انتشار در کانال».
            if ($botUser && ($awaiting === 'cpcapture' || str_starts_with($awaiting, 'cpcapture:')) && self::isAdmin($tenant, (int) $tid)) {
                $msg = $bot->message();
                $txt = (string) ($msg?->text ?? '');
                if ($msg && $msg->forward_origin !== null && ! ($txt !== '' && str_starts_with($txt, '/'))) {
                    app(ChannelPostScreen::class)->captureForward(self::context($bot, $tenant), $botUser, (string) substr($awaiting, strlen('cpcapture:')), $msg);

                    return;
                }
            }

            // «➕ افزودن نماینده» accepts a message forwarded FROM the person. Grabbed before the text
            // router, which would otherwise read a forwarded text as a typed id and refuse it.
            if ($botUser && $awaiting === 'rshaddid' && self::isAdmin($tenant, (int) $tid)) {
                $msg = $bot->message();
                if ($msg && $msg->forward_origin !== null) {
                    app(ResellerSettingsScreen::class)->captureForward(self::context($bot, $tenant), $botUser, $msg);

                    return;
                }
            }

            // «➕ کانال/گروه خصوصی»: the admin forwards a post from the private channel they mean. The
            // same reason as the capture above — a forwarded photo must not become a payment receipt.
            if ($botUser && $awaiting === 'addprivch' && self::isAdmin($tenant, (int) $tid)) {
                $msg = $bot->message();
                if ($msg && $msg->forward_origin !== null) {
                    app(ChannelScreen::class)->capturePrivateForward(self::context($bot, $tenant), $botUser, $msg);

                    return;
                }
            }

            // An admin choosing a channel or a topic does it by posting INSIDE the place they are
            // choosing, so the message never reaches a private-chat handler at all. Grabbed here,
            // beside the mass-forward capture, for exactly the same reason: it is a message whose
            // meaning is «this is the place I mean», not an answer to anything asked in a DM.
            $groupMessage = $bot->message();
            if ($botUser && $groupMessage?->chat?->id !== null && (int) $groupMessage->chat->id !== (int) $tid) {
                $thread = $groupMessage->message_thread_id !== null ? (int) $groupMessage->message_thread_id : null;
                $topicName = $groupMessage->reply_to_message?->forum_topic_created?->name;

                if (! empty($botUser->meta['nc_topic'])) {
                    app(NotifyChannelScreen::class)->captureTopic(
                        self::context($bot, $tenant),
                        $botUser,
                        (int) $groupMessage->chat->id,
                        $thread,
                        $topicName,
                    );

                    return;
                }

                // «➕ افزودن کانال» on the post screen, connected the same way: the admin posts in the
                // channel they mean. Checked before the notification streams because it is the arm
                // the admin most recently set — cp_arm and nc_arm cannot both be live for one admin
                // without them having armed two screens.
                if (! empty($botUser->meta['cp_arm'])
                    && app(ChannelPostScreen::class)->captureFromMessage(
                        self::context($bot, $tenant),
                        $botUser,
                        (int) $groupMessage->chat->id,
                        (string) ($groupMessage->chat->title ?? ''),
                    )) {
                    return;
                }

                // …and the same message binds the CHAT itself when a stream is waiting for one.
                // See captureFromMessage: promotion capture cannot fire for a bot that is already an
                // administrator, which is most of them by the time anybody goes looking for this
                // screen.
                if (! empty($botUser->meta['nc_arm'])
                    && app(NotifyChannelScreen::class)->captureFromMessage(
                        self::context($bot, $tenant),
                        $botUser,
                        (int) $groupMessage->chat->id,
                        $thread,
                        (string) ($groupMessage->chat->title ?? ''),
                        (bool) ($groupMessage->chat->is_forum ?? false),
                        $topicName,
                    )) {
                    return;
                }
            }

            // Composed broadcast that carries a FILE — a photo, a video, a GIF or a round video
            // message: text falls through to the normal text router, but a file (with its optional
            // caption) must be grabbed here before the fallback mistakes it for a card receipt.
            if ($botUser && str_starts_with($awaiting, 'broadcast:') && self::isAdmin($tenant, (int) $tid)) {
                $m = $bot->message();
                // An animation arrives with `document` set as well, so it is asked for before anything
                // reads the document — and a GIF is a GIF, not a file.
                [$fileId, $mediaType] = match (true) {
                    ! empty($m?->photo) => [end($m->photo)->file_id, 'photo'],
                    $m?->animation !== null => [$m->animation->file_id, 'animation'],
                    $m?->video !== null => [$m->video->file_id, 'video'],
                    $m?->video_note !== null => [$m->video_note->file_id, 'video_note'],
                    default => [null, null],
                };
                if ($fileId !== null) {
                    $seg = substr($awaiting, strlen('broadcast:'));
                    $botUser->update(['meta' => array_merge($botUser->meta ?? [], ['awaiting' => null])]);
                    app(BroadcastScreen::class)->compose(self::context($bot, $tenant), $botUser, $seg, (string) ($m?->caption ?? ''), (string) $fileId, $mediaType);

                    return;
                }
                // Anything else that is not text: said here with the step still armed, rather than
                // falling through to an «empty message» — or to the receipt queue.
                if ($m && ($m->document || $m->sticker || $m->audio || $m->voice)) {
                    $mime = (string) ($m->document?->mime_type ?? '');
                    $bot->sendMessage(text: match (true) {
                        str_starts_with($mime, 'video/') => '🎬 این ویدیو به‌صورت «فایل» رسید. دوباره بفرستید و این بار آن را به‌شکل ویدیو بفرستید (نه «فایل») — یا «❌ لغو» را بزنید.',
                        str_starts_with($mime, 'image/') => '🖼 این عکس به‌صورت «فایل» رسید. دوباره بفرستید و این بار گزینهٔ «فشرده‌سازی تصویر» (Compress the image) را روشن بگذارید — یا «❌ لغو» را بزنید.',
                        default => '✍️ پیام همگانی می‌تواند متن، عکس، ویدیو، گیف یا ویدیو مسیج باشد (فایل، استیکر و صدا نه). یکی از این‌ها را بفرستید یا «❌ لغو» را بزنید. برای فرستادن همان پیام به‌همان شکل، «↪️ فوروارد همگانی» را به‌کار ببرید.',
                    });

                    return;
                }
            }

            // The same for a channel post's photo: text goes to the ordinary router, a photo has to be
            // caught here or the card-receipt handler takes it for a payment proof.
            if ($botUser && $awaiting === 'chanpost' && self::isAdmin($tenant, (int) $tid)) {
                $photos = $bot->message()?->photo ?? [];
                if (! empty($photos)) {
                    $file = end($photos);
                    app(ChannelPostScreen::class)->compose(self::context($bot, $tenant), $botUser, (string) ($bot->message()?->caption ?? ''), $file->file_id);

                    return;
                }
            }

            // A picture for a post that is already written — «🖼 افزودن عکس». Same reason again: the
            // bot's onPhoto handler belongs to the card-receipt queue.
            if ($botUser && $awaiting === 'cpphoto' && self::isAdmin($tenant, (int) $tid)) {
                $photos = $bot->message()?->photo ?? [];
                if (! empty($photos)) {
                    $file = end($photos);
                    app(ChannelPostScreen::class)->savePhoto(self::context($bot, $tenant), $botUser, (string) $file->file_id);

                    return;
                }
            }

            // A video, file or sticker at either step: a post can carry text or one photo, nothing
            // else. Said here, with the step still armed — otherwise it fell through to «/start».
            if ($botUser && in_array($awaiting, ['chanpost', 'cpphoto'], true) && self::isAdmin($tenant, (int) $tid)) {
                $m = $bot->message();
                // A picture sent «as a file» — Telegram Desktop does that whenever «Compress images» is
                // unticked — is a photo to the admin and a document to the API. «فایل نه» alone left
                // them sending the same file again.
                if ($m?->document && str_starts_with((string) $m->document->mime_type, 'image/')) {
                    $bot->sendMessage(text: '🖼 این عکس به‌صورت «فایل» رسید. دوباره بفرستید و این بار گزینهٔ «فشرده‌سازی تصویر» (Compress the image) را روشن بگذارید تا به‌شکل عکس برسد — یا «❌ لغو» را بزنید.');

                    return;
                }
                if ($m && ($m->video || $m->document || $m->animation || $m->sticker || $m->audio || $m->voice || $m->video_note)) {
                    $bot->sendMessage(text: $awaiting === 'cpphoto'
                        ? '🖼 این مرحله فقط «عکس» می‌پذیرد (ویدیو، فایل و استیکر نه). یک عکس بفرستید یا «❌ لغو» را بزنید.'
                        : '✍️ پست کانال فقط می‌تواند «متن» یا «عکس همراه کپشن» باشد. یکی از این دو را بفرستید یا «❌ لغو» را بزنید.');

                    return;
                }
            }

            // The invite page's banner image. Same reason as every capture around it, and this is the
            // one that was reported: «this is wrong for upload image. also not work» — the referral
            // hub's «🖼 بنر» asked for text, and the photo an admin sent instead fell through to the
            // receipt handler, which answered «در حال حاضر سفارشی در انتظار رسید ندارید».
            if ($botUser && $awaiting === 'refbannerphoto' && self::isAdmin($tenant, (int) $tid)) {
                $photos = $bot->message()?->photo ?? [];
                if (! empty($photos)) {
                    $file = end($photos);
                    app(ReferralAdminScreen::class)->saveBannerPhoto(self::context($bot, $tenant), $botUser, (string) $file->file_id);

                    return;
                }
            }

            // The main menu's welcome picture («🖼 عکس خوش‌آمد»). Same reason as the banner above: a
            // photo nothing claims here is filed as somebody's card-to-card receipt.
            if ($botUser && $awaiting === 'welcomeimg' && self::isAdmin($tenant, (int) $tid)) {
                $photos = $bot->message()?->photo ?? [];
                if (! empty($photos)) {
                    $file = end($photos);
                    app(BotTextScreen::class)->saveWelcomePhoto(self::context($bot, $tenant), $botUser, (string) $file->file_id);

                    return;
                }
            }

            // The mini app's background picture («🖼 عکس پس‌زمینه»): same reason as the welcome photo.
            if ($botUser && $awaiting === 'mbgphoto' && self::isAdmin($tenant, (int) $tid)) {
                $photos = $bot->message()?->photo ?? [];
                if (! empty($photos)) {
                    $file = end($photos);
                    app(MiniAppBackgroundScreen::class)->save(self::context($bot, $tenant), $botUser, (string) $file->file_id);

                    return;
                }
                // The picture sent as a FILE (a document / video): said, not dropped in silence.
                if ($bot->message()?->document !== null || $bot->message()?->video !== null) {
                    app(MiniAppBackgroundScreen::class)->text(self::context($bot, $tenant), $botUser, '');

                    return;
                }
            }

            // Anti-spam: cap updates per user in a short window (skip admins).
            if ($tid && $tenant->switch('antispam', true) && ! self::isAdmin($tenant, (int) $tid)) {
                $hits = self::floodHits($tenant, (int) $tid);
                if ($hits > self::FLOOD_LIMIT) {
                    // Exactly once per window, on the first update over the line.
                    if ($hits === self::FLOOD_LIMIT + 1 && self::isPrivateChat($bot)) {
                        try {
                            $bot->sendMessage(text: '⏳ کمی آرام‌تر! لطفاً چند لحظه صبر کنید.');
                        } catch (Throwable) {
                        }
                    }

                    return; // drop excess updates
                }
            }

            // «📱 احراز شماره» → «کل ربات»: until the number is shared, every customer message and tap
            // is answered with the request instead of its screen. Let through: the contact itself,
            // `/start` (it records a referral first, then asks — see start()) and the
            // gate's own button. Admins are never locked (PhoneGate::lockedFor).
            if ($botUser && self::isPrivateChat($bot) && PhoneGate::lockedFor($tenant, $botUser) && ! self::phoneLockAllows($bot)) {
                $data = (string) ($bot->callbackQuery()?->data ?? '');
                OnboardingGate::passes($bot, $tenant, $botUser, OnboardingGate::START, ['tap' => $data !== '' ? $data : 'menu:main']);

                return;
            }

            $next($bot);
        });

        // Phone verification: store the user's shared contact (only their own).
        $bot->onContact(function (Nutgram $bot) use ($tenant) {
            $contact = $bot->message()?->contact;
            $user = self::user($bot, $tenant);
            if (! $contact || (int) $contact->user_id !== (int) $bot->userId()) {
                $bot->sendMessage(text: 'لطفاً شماره «خودتان» را با دکمه به اشتراک بگذارید.');

                return;
            }
            if ($tenant->switch('iranian_only', false) && ! Phone::isIranianMobile($contact->phone_number)) {
                $bot->sendMessage(text: '❌ فقط شماره موبایل ایران (۰۹…) پذیرفته می‌شود.');

                return;
            }
            PhoneGate::record($user, (string) $contact->phone_number);
            // Shared at the phone question of the reseller application form: the form goes on.
            if (app(ResellerApplyScreen::class)->contact(self::context($bot, $tenant), $user->fresh() ?? $user, (string) $contact->phone_number)) {
                return;
            }
            // new ReplyKeyboardRemove() REQUIRES remove_keyboard; calling it with no arg throws
            // an ArgumentCountError that the webhook swallows → the user saw no reply at all.
            $bot->sendMessage(text: '✅ شماره شما ثبت شد. متشکریم!', reply_markup: new ReplyKeyboardRemove(true));
            // A customer who was stopped for the number (the whole-bot lock, or a section) goes on to
            // what they were doing — a deep link, a tap — rather than to the menu.
            $fresh = $user->fresh() ?? $user;
            $kept = $fresh->meta[OnboardingGate::RESUME_KEY] ?? null;
            if (is_array($kept) && ! PhoneGate::lockedFor($tenant, $fresh)
                && OnboardingGate::isClear(OnboardingGate::pending($bot, $tenant, $fresh, OnboardingGate::stageOf($fresh)))) {
                $resume = OnboardingGate::consume($fresh);
                if (isset($resume['start'])) {
                    self::startRoute($bot, $tenant, $resume['start'], resumed: true);

                    return;
                }
                $tap = $resume['tap'] ?? 'menu:main';
                if ($tap !== 'menu:main' && SyntheticTap::open($bot, $tap)) {
                    return;
                }
            }
            self::mainMenu($bot, $tenant);
        });

        // The bot's own membership changed somewhere (added / promoted / removed). Delivered by
        // default — only `chat_member` needs opting into — and it is how a notification channel
        // gets bound without anyone typing a numeric chat id.
        $bot->onMyChatMember(function (Nutgram $bot) use ($tenant): void {
            // In a PRIVATE chat the bot's own status changing means one thing: the customer blocked
            // it (`kicked`) or unblocked it (`member`). Telegram says so explicitly, which is what
            // makes skipping blocked customers safe — see BroadcastReach. A channel or group is the
            // notification-channel binding below.
            if (! BroadcastReach::observe($tenant, $bot->chatMember())) {
                app(NotifyChannelScreen::class)->capture(self::context($bot, $tenant));
            }
        });
        // Somebody else's membership changed in a chat the bot administers — a required channel among
        // them. ChannelLeaveScreen tells the admins when a customer leaves one.
        $bot->onChatMember(fn (Nutgram $bot) => app(ChannelLeaveScreen::class)->changed(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('chlback:{id}:{percent}:{key}', fn (Nutgram $bot, string $id, string $percent, string $key) => app(ChannelLeaveScreen::class)->winBack(self::context($bot, $tenant), (int) $id, (int) $percent, $key))->whereNumber('id')->whereNumber('percent')->whereAlphaNumeric('key');

        // Something was written straight into a channel the bot posts to — the shop answering a
        // ticket where it reads them. Registered as a real handler so these never reach the
        // fallback, whose very first move is to resolve a BotUser from the update: a channel post
        // has no author, so that used to throw (telegram_id cannot be null) and the admin's reply
        // vanished with no ticket message, no delivery and not one word of warning.
        $bot->onChannelPost(fn (Nutgram $bot) => app(ChannelReplyScreen::class)->handlePost(self::context($bot, $tenant)));

        // The new state of a poll this bot sent — Telegram sends it after every vote, from the channel
        // and from every forwarded copy alike. It has no author, so it must never reach the fallback.
        $bot->onUpdatePoll(fn (Nutgram $bot) => app(PollScreen::class)->updated(self::context($bot, $tenant)));

        $bot->onCommand('start', fn (Nutgram $bot) => self::start($bot, $tenant));
        // Deep links arrive as «/start <payload>». In this Nutgram version onCommand('start')
        // matches ONLY the bare «/start», so a payload variant must be registered separately or
        // every deep link (referral, topup, gift-claim) silently falls through. start() reads the
        // payload from the message text itself.
        $bot->onCommand('start {payload}', fn (Nutgram $bot, ?string $payload = null) => self::start($bot, $tenant));
        // What «🔄 شروع مجدد» on the compact bottom bar does, as a command a customer can also type —
        // the spelling another shop's bot taught them. Identical to a bare /start on purpose: two
        // ways to start over that behaved differently would be one more thing to explain.
        $bot->onCommand('restart', fn (Nutgram $bot) => self::start($bot, $tenant));
        // A door straight into the panel. Reaching it used to mean /start, then finding «🔧 مدیریت
        // ربات» among the customer's menu buttons — a detour a seller takes dozens of times a day.
        // To anyone who is not an admin it behaves exactly like /start, because a command that
        // answers differently to strangers tells any stranger who types it whether this account runs
        // the shop.
        $bot->onCommand('admin', fn (Nutgram $bot) => self::openAdmin($bot, $tenant));
        $bot->onCommand('panel', fn (Nutgram $bot) => self::openAdmin($bot, $tenant));

        $bot->onCallbackQueryData('cbtn:{id}', fn (Nutgram $bot, string $id) => app(HomeScreen::class)->customButton(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('menu:main', fn (Nutgram $bot) => self::mainMenu($bot, $tenant, edit: true));
        // The onboarding gate's one button (Support\OnboardingGate) — accept, re-check, and carry on
        // to wherever the customer was stopped.
        $bot->onCallbackQueryData('gateok:{v}', fn (Nutgram $bot, string $v) => self::gateContinue($bot, $tenant, (int) $v));
        $bot->onCallbackQueryData('cancel', fn (Nutgram $bot) => self::cancel($bot, $tenant));
        $bot->onCallbackQueryData('wizback', fn (Nutgram $bot) => self::wizardBack($bot, $tenant));
        $bot->onCallbackQueryData('cancelkeep', fn (Nutgram $bot) => self::cancelResume($bot, $tenant));
        $bot->onCallbackQueryData('cancelyes', fn (Nutgram $bot) => self::cancelConfirmed($bot, $tenant));
        $bot->onCallbackQueryData('menu:buy', fn (Nutgram $bot) => app(BuyScreen::class)->panels(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('buyp:{id}', fn (Nutgram $bot, string $id) => app(BuyScreen::class)->categoriesOf(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('buypc:{pid}:{cid}', fn (Nutgram $bot, string $pid, string $cid) => app(BuyScreen::class)->plansOf(self::context($bot, $tenant), (int) $pid, (int) $cid));
        $bot->onCallbackQueryData('buypp:{pid}:{planId}', fn (Nutgram $bot, string $pid, string $planId) => app(BuyScreen::class)->confirmFromPanel(self::context($bot, $tenant), (int) $pid, (int) $planId));
        // A duration tab above the plans — see BuyScreen::durationTabs(). Named apart from `buypc:` so
        // that pattern cannot swallow it: Nutgram runs EVERY handler whose pattern matches.
        $bot->onCallbackQueryData('buyptab:{pid}:{cid}:{days}', fn (Nutgram $bot, string $pid, string $cid, string $days) => app(BuyScreen::class)->plansOf(self::context($bot, $tenant), (int) $pid, (int) $cid, (int) $days));
        // «⚙️ تنظیمات فروشگاه»: the store's settings in one place, each switch flipped in place.
        $bot->onCallbackQueryData('vssettings', fn (Nutgram $bot) => app(ManualSaleScreen::class)->settings(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('vstoggle:{key}', fn (Nutgram $bot, string $key) => app(ManualSaleScreen::class)->settingsToggle(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('vsmenubtn', fn (Nutgram $bot) => app(ManualSaleScreen::class)->toggleMenuButton(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mcat:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->askCategory(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('mcatset:{id}:{cat}', fn (Nutgram $bot, string $id, string $cat) => app(ManualSaleScreen::class)->setCategory(self::context($bot, $tenant), (int) $id, (int) $cat));

        $bot->onCallbackQueryData('buyproducts', fn (Nutgram $bot) => app(BuyScreen::class)->products(self::context($bot, $tenant)));
        // «🛍 سرویس‌های آماده» on the main menu: the same shelf, entered without «خرید سرویس».
        $bot->onCallbackQueryData('menu:store', fn (Nutgram $bot) => app(BuyScreen::class)->store(self::context($bot, $tenant)));
        // A ready product on the «🛍 سرویس‌های آماده» shelf — no server, straight to its invoice.
        $bot->onCallbackQueryData('buyprod:{id}', fn (Nutgram $bot, string $id) => app(BuyScreen::class)->product(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('buypcat:{id}', fn (Nutgram $bot, string $id) => app(BuyScreen::class)->productsOf(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('buymanual', fn (Nutgram $bot) => app(BuyScreen::class)->manual(self::context($bot, $tenant)));
        // «🔙» sent back along the path the chat took instead of to the screen's fixed parent. See BackTrail.
        $bot->onCallbackQueryData(BackTrail::PREFIX.'{target}', fn (Nutgram $bot, string $target) => BackTrail::goBack($bot, $tenant, $target));
        // A step's «-» / «0» answer as a button instead of a character to type. See TypedShortcut.
        $bot->onCallbackQueryData(TypedShortcut::PREFIX.'{value}:{stamp}', fn (Nutgram $bot, string $value, string $stamp) => TypedShortcut::answer($bot, $tenant, $value, $stamp));
        $bot->onCallbackQueryData('menu:services', fn (Nutgram $bot) => app(MyServicesScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('svcpage:{page}', fn (Nutgram $bot, string $page) => app(MyServicesScreen::class)->index(self::context($bot, $tenant), (int) $page));
        // «🔍 جستجوی سرویس» — a customer with forty configs looking for the one they named.
        $bot->onCallbackQueryData('svcfind', fn (Nutgram $bot) => app(MyServicesScreen::class)->askSearch(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('svcfindpage:{page}', fn (Nutgram $bot, string $page) => app(MyServicesScreen::class)->results(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('svcimport', fn (Nutgram $bot) => app(ImportServiceScreen::class)->askConfig(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('svc:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svccfg:{id}:{index}', fn (Nutgram $bot, string $id, string $index) => app(ServiceScreen::class)->sendConfig(self::context($bot, $tenant), (int) $id, (int) $index));
        $bot->onCallbackQueryData('svcmore:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->manage(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svcstatus:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->toggleStatus(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svcpause:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->confirmPause(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svclink:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->link(self::context($bot, $tenant), (int) $id));
        // «🔗 همهٔ لینک‌های ساب» and «📋 کپی همه کانفیگ‌ها». Numeric constraints on every segment so
        // none of these four can ever match one of the others, or a `svc…` route added later.
        $bot->onCallbackQueryData('svcsub:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(ServiceScreen::class)->subLinks(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id')->whereNumber('page');
        $bot->onCallbackQueryData('svcsubp:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(ServiceScreen::class)->subLinks(self::context($bot, $tenant), (int) $id, (int) $page, edit: true))->whereNumber('id')->whereNumber('page');
        $bot->onCallbackQueryData('svcsubc:{id}:{index}', fn (Nutgram $bot, string $id, string $index) => app(ServiceScreen::class)->subLink(self::context($bot, $tenant), (int) $id, (int) $index))->whereNumber('id')->whereNumber('index');
        $bot->onCallbackQueryData('svcsubcp:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->copySubLinks(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svccopy:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->copyConfigs(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svcrenew:{id}', fn (Nutgram $bot, string $id) => app(InvoiceScreen::class)->renew(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcrenewp:{id}:{plan}', fn (Nutgram $bot, string $id, string $plan) => app(InvoiceScreen::class)->renewOn(self::context($bot, $tenant), (int) $id, (int) $plan));
        $bot->onCallbackQueryData('svcrenewalt:{id}', fn (Nutgram $bot, string $id) => app(InvoiceScreen::class)->renewOther(self::context($bot, $tenant), (int) $id));
        // «⭐ تمدید ماهانه خودکار با استارز» — named apart from each other and from `svc:` so no
        // pattern swallows another (Nutgram runs every match).
        $bot->onCallbackQueryData('svcstarsub:{id}', fn (Nutgram $bot, string $id) => app(StarSubscriptionScreen::class)->offer(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svcstarsubx:{id}', fn (Nutgram $bot, string $id) => app(StarSubscriptionScreen::class)->confirmCancel(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svcstarsubxok:{id}', fn (Nutgram $bot, string $id) => app(StarSubscriptionScreen::class)->cancel(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svcstarsubon:{id}', fn (Nutgram $bot, string $id) => app(StarSubscriptionScreen::class)->resume(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svcautoon:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->enableAutoRenew(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('svcauto:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->toggleAutoRenew(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcrevoke:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->confirmRevoke(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcrevokeok:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->revoke(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcnote:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->askNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcnotedelask:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->confirmDeleteNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcnotedelok:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->deleteNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcrename:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->askName(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcrefgo:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->askRefundReason(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcref:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->refundRequest(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcdelask:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcdelok:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcclean', fn (Nutgram $bot) => app(ServiceScreen::class)->confirmClean(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('svccleanok', fn (Nutgram $bot) => app(ServiceScreen::class)->clean(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('menu:wallet', fn (Nutgram $bot) => app(WalletScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('wallet:history', fn (Nutgram $bot) => app(WalletScreen::class)->history(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('whpage:{page}', fn (Nutgram $bot, string $page) => app(WalletScreen::class)->history(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('menu:orders', fn (Nutgram $bot) => app(MyServicesScreen::class)->orders(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ordpage:{page}', fn (Nutgram $bot, string $page) => app(MyServicesScreen::class)->orders(self::context($bot, $tenant), (int) $page));
        // «🧾 گزارش خرید» — the customer's own purchases over a date range.
        $bot->onCallbackQueryData('ordrep', fn (Nutgram $bot) => app(PurchaseReportScreen::class)->customerMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ordrepp:{preset}', fn (Nutgram $bot, string $preset) => app(PurchaseReportScreen::class)->customerPreset(self::context($bot, $tenant), $preset));
        $bot->onCallbackQueryData('ordrepc', fn (Nutgram $bot) => app(PurchaseReportScreen::class)->customerAskFrom(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ordrept', fn (Nutgram $bot) => app(PurchaseReportScreen::class)->customerToToday(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ordrepv:{from}:{to}:{page}', fn (Nutgram $bot, string $from, string $to, string $page) => app(PurchaseReportScreen::class)->customerView(self::context($bot, $tenant), $from, $to, (int) $page));
        $bot->onCallbackQueryData('ordrepd:{from}:{to}', fn (Nutgram $bot, string $from, string $to) => app(PurchaseReportScreen::class)->customerFile(self::context($bot, $tenant), $from, $to));
        $bot->onCallbackQueryData('discrm:{id}', fn (Nutgram $bot, string $id) => app(DiscountEntryScreen::class)->remove(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:export:{kind}', fn (Nutgram $bot, string $kind) => app(ShopConfigScreen::class)->export(self::context($bot, $tenant), $kind));
        // «📦 خروجی کامل اطلاعات» — the whole shop as a ZIP (Screens\ShopExportScreen). `admin:dataexport`,
        // not `admin:export:…`, so the parameterised CSV route above can never swallow it.
        $bot->onCallbackQueryData('admin:dataexport', fn (Nutgram $bot) => app(ShopExportScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('dxask', fn (Nutgram $bot) => app(ShopExportScreen::class)->confirm(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('dxgo', fn (Nutgram $bot) => app(ShopExportScreen::class)->start(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('dxauto', fn (Nutgram $bot) => app(ShopExportScreen::class)->autoMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('dxautoset:{hours}', fn (Nutgram $bot, string $hours) => app(ShopExportScreen::class)->autoSet(self::context($bot, $tenant), (int) $hours));
        $bot->onCallbackQueryData('dxautooff', fn (Nutgram $bot) => app(ShopExportScreen::class)->autoOff(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('dxpass', fn (Nutgram $bot) => app(ShopExportScreen::class)->askPassword(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('menu:trial', fn (Nutgram $bot) => app(TrialScreenCustomer::class)->claim(self::context($bot, $tenant)));
        // «تست رایگان» lists the servers the seller opened for testing; this is the one chosen.
        $bot->onCallbackQueryData('trialpanel:{panelId}', fn (Nutgram $bot, string $panelId) => app(TrialScreenCustomer::class)->claimPanel(self::context($bot, $tenant), (int) $panelId));
        // «📍 لوکیشن تست: انتخاب مشتری» — the location picked after the server.
        $bot->onCallbackQueryData('trialloc:{panelId}:{locationId}', fn (Nutgram $bot, string $panelId, string $locationId) => app(TrialScreenCustomer::class)->claimPanel(self::context($bot, $tenant), (int) $panelId, (int) $locationId));
        $bot->onCallbackQueryData('menu:invite', fn (Nutgram $bot) => app(InviteScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('svctraffic:{id}', fn (Nutgram $bot, string $id) => app(ServiceTopUpScreen::class)->volume(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcaddgb:{id}:{gb}', fn (Nutgram $bot, string $id, string $gb) => app(ServiceTopUpScreen::class)->buyVolume(self::context($bot, $tenant), (int) $id, (int) $gb));
        $bot->onCallbackQueryData('svcaddgbc:{id}', fn (Nutgram $bot, string $id) => app(ServiceTopUpScreen::class)->askVolume(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcaddtime:{id}', fn (Nutgram $bot, string $id) => app(ServiceTopUpScreen::class)->time(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcaddtimec:{id}', fn (Nutgram $bot, string $id) => app(ServiceTopUpScreen::class)->askDays(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcaddtimeset:{id}:{days}', fn (Nutgram $bot, string $id, string $days) => app(ServiceTopUpScreen::class)->buyDays(self::context($bot, $tenant), (int) $id, (int) $days));
        $bot->onCallbackQueryData('svcusers:{id}', fn (Nutgram $bot, string $id) => app(ServiceTopUpScreen::class)->devices(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcusersc:{id}', fn (Nutgram $bot, string $id) => app(ServiceTopUpScreen::class)->askDevices(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcusersset:{id}:{n}', fn (Nutgram $bot, string $id, string $n) => app(ServiceTopUpScreen::class)->buyDevices(self::context($bot, $tenant), (int) $id, (int) $n));
        // «🧭 راهنمای اتصال»: the device picker, then the guide for the device (remembered per customer).
        $bot->onCallbackQueryData('cguide:{id}', fn (Nutgram $bot, string $id) => app(ConnectGuideScreen::class)->show(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cgdev:{id}:{device}', fn (Nutgram $bot, string $id, string $device) => app(ConnectGuideScreen::class)->show(self::context($bot, $tenant), (int) $id, $device));
        $bot->onCallbackQueryData('wconfirm:{id}', fn (Nutgram $bot, string $id) => app(BuyScreen::class)->confirmWallet(self::context($bot, $tenant), (int) $id));
        // «پرداخت ترکیبی» — what is in the wallet, plus the rest on any rail. See BuyScreen::hybrid.
        $bot->onCallbackQueryData('hybrid:{id}', fn (Nutgram $bot, string $id) => app(BuyScreen::class)->hybrid(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcmigrate:{id}', fn (Nutgram $bot, string $id) => app(ServiceMigrationScreen::class)->index(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcmigrateto:{id}:{locId}', fn (Nutgram $bot, string $id, string $locId) => app(ServiceMigrationScreen::class)->moveTo(self::context($bot, $tenant), (int) $id, (int) $locId));
        // A route with its own coefficient shows «۱۰ گیگ ← ۸ گیگ» first; this is the confirmation.
        $bot->onCallbackQueryData('svcmigrateok:{id}:{locId}', fn (Nutgram $bot, string $id, string $locId) => app(ServiceMigrationScreen::class)->moveTo(self::context($bot, $tenant), (int) $id, (int) $locId, confirmed: true));
        $bot->onCallbackQueryData('orderback:{orderId}', fn (Nutgram $bot, string $orderId) => app(BuyScreen::class)->resumePayment(self::context($bot, $tenant), (int) $orderId));
        // «🛒 خرید ناتمام» — the owner's reminder settings and list, and the customer's «دیگر یادآوری نکن» on the nudge itself.
        $bot->onCallbackQueryData('admin:abandoned', fn (Nutgram $bot) => app(AbandonedCartScreen::class)->carts(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('abpage:{page}', fn (Nutgram $bot, string $page) => app(AbandonedCartScreen::class)->carts(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('abandoned:toggle', fn (Nutgram $bot) => app(AbandonedCartScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('abandonset:{key}', fn (Nutgram $bot, string $key) => app(AbandonedCartScreen::class)->askSetting(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('abandon:{id}', fn (Nutgram $bot, string $id) => app(AbandonedCartScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('abandondismiss:{id}', fn (Nutgram $bot, string $id) => app(AbandonedCartScreen::class)->dismiss(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('abdelask:{id}', fn (Nutgram $bot, string $id) => app(AbandonedCartScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('abdel:{id}', fn (Nutgram $bot, string $id) => app(AbandonedCartScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('abstop:{id}', fn (Nutgram $bot, string $id) => app(AbandonedCartScreen::class)->stopReminders(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('abstageadd', fn (Nutgram $bot) => app(AbandonedCartScreen::class)->addStage(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('abstagedelask:{i}', fn (Nutgram $bot, string $i) => app(AbandonedCartScreen::class)->confirmDeleteStage(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('abstagedel:{i}', fn (Nutgram $bot, string $i) => app(AbandonedCartScreen::class)->deleteStage(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('discount:{orderId}', fn (Nutgram $bot, string $orderId) => app(DiscountEntryScreen::class)->askCode(self::context($bot, $tenant), (int) $orderId));
        $bot->onCallbackQueryData('ffrefund:{orderId}', fn (Nutgram $bot, string $orderId) => app(RefundScreen::class)->refundFulfilment(self::context($bot, $tenant), (int) $orderId));
        $bot->onCallbackQueryData('ffretry:{orderId}', fn (Nutgram $bot, string $orderId) => app(RefundScreen::class)->retryFulfilment(self::context($bot, $tenant), (int) $orderId));
        $bot->onCallbackQueryData('admin:broadcast', fn (Nutgram $bot) => app(BroadcastScreen::class)->index(self::context($bot, $tenant)));
        // «🎯 هدف‌گیری دقیق‌تر» — one picker for every screen that asks «who» (`for`: bc / fwd / bcaud).
        $bot->onCallbackQueryData('aud:{for}', fn (Nutgram $bot, string $for) => app(AudienceScreen::class)->index(self::context($bot, $tenant), $for));
        $bot->onCallbackQueryData('audk:{for}:{kind}', fn (Nutgram $bot, string $for, string $kind) => app(AudienceScreen::class)->rows(self::context($bot, $tenant), $for, $kind));
        $bot->onCallbackQueryData('audkp:{for}:{kind}:{page}', fn (Nutgram $bot, string $for, string $kind, string $page) => app(AudienceScreen::class)->rows(self::context($bot, $tenant), $for, $kind, (int) $page));
        $bot->onCallbackQueryData('audp:{for}:{kind}:{id}', fn (Nutgram $bot, string $for, string $kind, string $id) => app(AudienceScreen::class)->pick(self::context($bot, $tenant), $for, $kind, (int) $id));
        // «👥 مخاطب‌ها» — saved, rule-based audiences: list, create, view, edit, archive.
        $bot->onCallbackQueryData('audlist', fn (Nutgram $bot) => app(AudiencesScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('audarch', fn (Nutgram $bot) => app(AudiencesScreen::class)->index(self::context($bot, $tenant), true));
        $bot->onCallbackQueryData('audnew', fn (Nutgram $bot) => app(AudiencesScreen::class)->askName(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('audv:{id}', fn (Nutgram $bot, string $id) => app(AudiencesScreen::class)->view(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('audcount:{id}', fn (Nutgram $bot, string $id) => app(AudiencesScreen::class)->view(self::context($bot, $tenant), (int) $id, true));
        $bot->onCallbackQueryData('audwhy:{id}:{user}', fn (Nutgram $bot, string $id, string $user) => app(AudiencesScreen::class)->why(self::context($bot, $tenant), (int) $id, (int) $user));
        $bot->onCallbackQueryData('audren:{id}', fn (Nutgram $bot, string $id) => app(AudiencesScreen::class)->askName(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('audadd:{id}', fn (Nutgram $bot, string $id) => app(AudiencesScreen::class)->pickField(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('audf:{id}:{field}', fn (Nutgram $bot, string $id, string $field) => app(AudiencesScreen::class)->pickOp(self::context($bot, $tenant), (int) $id, $field));
        $bot->onCallbackQueryData('audo:{id}:{field}:{op}', fn (Nutgram $bot, string $id, string $field, string $op) => app(AudiencesScreen::class)->pickValue(self::context($bot, $tenant), (int) $id, $field, $op));
        $bot->onCallbackQueryData('audval:{id}:{field}:{op}:{value}', fn (Nutgram $bot, string $id, string $field, string $op, string $value) => app(AudiencesScreen::class)->chooseValue(self::context($bot, $tenant), (int) $id, $field, $op, $value));
        $bot->onCallbackQueryData('audrmlist:{id}', fn (Nutgram $bot, string $id) => app(AudiencesScreen::class)->removeList(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('audrmq:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(AudiencesScreen::class)->confirmRemove(self::context($bot, $tenant), (int) $id, (int) $i));
        $bot->onCallbackQueryData('audrm:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(AudiencesScreen::class)->remove(self::context($bot, $tenant), (int) $id, (int) $i));
        $bot->onCallbackQueryData('audmatch:{id}', fn (Nutgram $bot, string $id) => app(AudiencesScreen::class)->toggleMatch(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('auddup:{id}', fn (Nutgram $bot, string $id) => app(AudiencesScreen::class)->duplicate(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('audarc:{id}', fn (Nutgram $bot, string $id) => app(AudiencesScreen::class)->toggleArchive(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:refreq', fn (Nutgram $bot) => app(RefundRequestScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refreqok:{id}', fn (Nutgram $bot, string $id) => app(RefundRequestScreen::class)->approve(self::context($bot, $tenant), (int) $id, false));
        $bot->onCallbackQueryData('refreqfull:{id}', fn (Nutgram $bot, string $id) => app(RefundRequestScreen::class)->approve(self::context($bot, $tenant), (int) $id, true));
        $bot->onCallbackQueryData('refreqnoask:{id}', fn (Nutgram $bot, string $id) => app(RefundRequestScreen::class)->askNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('refreqnoother:{id}', fn (Nutgram $bot, string $id) => app(RefundRequestScreen::class)->askOtherNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('refreqrj:{id}:{code}', fn (Nutgram $bot, string $id, string $code) => app(RefundRequestScreen::class)->rejectWithReason(self::context($bot, $tenant), (int) $id, $code));
        $bot->onCallbackQueryData('refreq:{id}', fn (Nutgram $bot, string $id) => app(RefundRequestScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:bulkgift', fn (Nutgram $bot) => app(BulkGiftScreen::class)->index(self::context($bot, $tenant)));
        // «🎈 هدیهٔ سرویس»: the owner gives one customer a whole service — list, view, void and the wizard.
        $bot->onCallbackQueryData('admin:servicegifts', fn (Nutgram $bot) => app(ServiceGiftAdminScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('sgifts:{page}', fn (Nutgram $bot, string $page) => app(ServiceGiftAdminScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('sgift:{id}', fn (Nutgram $bot, string $id) => app(ServiceGiftAdminScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sgiftvoidask:{id}', fn (Nutgram $bot, string $id) => app(ServiceGiftAdminScreen::class)->confirmVoid(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sgiftvoid:{id}', fn (Nutgram $bot, string $id) => app(ServiceGiftAdminScreen::class)->void(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sgnew', fn (Nutgram $bot) => app(ServiceGiftAdminScreen::class)->start(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('sgnewfor:{id}', fn (Nutgram $bot, string $id) => app(ServiceGiftAdminScreen::class)->startFor(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sgplans:{page}', fn (Nutgram $bot, string $page) => app(ServiceGiftAdminScreen::class)->plans(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('sgplan:{id}', fn (Nutgram $bot, string $id) => app(ServiceGiftAdminScreen::class)->pickPlan(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sgloc:{id}', fn (Nutgram $bot, string $id) => app(ServiceGiftAdminScreen::class)->pickLocation(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sgkeepvol', fn (Nutgram $bot) => app(ServiceGiftAdminScreen::class)->keepVolume(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('sgkeepdays', fn (Nutgram $bot) => app(ServiceGiftAdminScreen::class)->keepDays(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('sgnonote', fn (Nutgram $bot) => app(ServiceGiftAdminScreen::class)->noNote(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('sgback:{to}', fn (Nutgram $bot, string $to) => app(ServiceGiftAdminScreen::class)->back(self::context($bot, $tenant), $to));
        $bot->onCallbackQueryData('sgdo', fn (Nutgram $bot) => app(ServiceGiftAdminScreen::class)->issue(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:notifychannels', fn (Nutgram $bot) => app(NotifyChannelScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ncstream:{stream}', fn (Nutgram $bot, string $stream) => app(NotifyChannelScreen::class)->stream(self::context($bot, $tenant), $stream));
        $bot->onCallbackQueryData('ncarm:{stream}', fn (Nutgram $bot, string $stream) => app(NotifyChannelScreen::class)->arm(self::context($bot, $tenant), $stream));
        $bot->onCallbackQueryData('ncuse:{stream}:{source}', fn (Nutgram $bot, string $stream, string $source) => app(NotifyChannelScreen::class)->reuse(self::context($bot, $tenant), $stream, $source));
        $bot->onCallbackQueryData('nctest:{stream}', fn (Nutgram $bot, string $stream) => app(NotifyChannelScreen::class)->test(self::context($bot, $tenant), $stream));
        $bot->onCallbackQueryData('ncstaff:{stream}', fn (Nutgram $bot, string $stream) => app(NotifyChannelScreen::class)->toggleStaff(self::context($bot, $tenant), $stream));
        $bot->onCallbackQueryData('ncdel:{stream}', fn (Nutgram $bot, string $stream) => app(NotifyChannelScreen::class)->delete(self::context($bot, $tenant), $stream));
        // «📍 مقصد رسیدها» on the orders stream: channel / DMs / both / chosen admins.
        $bot->onCallbackQueryData('ncrcpt', fn (Nutgram $bot) => app(NotifyChannelScreen::class)->receiptDestination(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ncrcptmode:{mode}', fn (Nutgram $bot, string $mode) => app(NotifyChannelScreen::class)->setReceiptMode(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('ncrcptadm:{id}', fn (Nutgram $bot, string $id) => app(NotifyChannelScreen::class)->toggleReceiptAdmin(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:notifyforum', fn (Nutgram $bot) => app(NotifyChannelScreen::class)->forumSetup(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ncforumbuild', fn (Nutgram $bot) => app(NotifyChannelScreen::class)->forumBuild(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('nctopic:{stream}', fn (Nutgram $bot, string $stream) => app(NotifyChannelScreen::class)->topicMenu(self::context($bot, $tenant), $stream));
        $bot->onCallbackQueryData('nctopicnew:{stream}', fn (Nutgram $bot, string $stream) => app(NotifyChannelScreen::class)->topicCreate(self::context($bot, $tenant), $stream));
        $bot->onCallbackQueryData('nctopicoff:{stream}', fn (Nutgram $bot, string $stream) => app(NotifyChannelScreen::class)->topicClear(self::context($bot, $tenant), $stream));
        $bot->onCallbackQueryData('bgscope:{scope}', fn (Nutgram $bot, string $scope) => app(BulkGiftScreen::class)->pickScope(self::context($bot, $tenant), $scope));
        $bot->onCallbackQueryData('bgkind:{kind}', fn (Nutgram $bot, string $kind) => app(BulkGiftScreen::class)->pickKind(self::context($bot, $tenant), $kind));
        $bot->onCallbackQueryData('bgrun', fn (Nutgram $bot) => app(BulkGiftScreen::class)->run(self::context($bot, $tenant)));
        // «🏭 ساخت انبوه»: server → plan → location → count, each step cancelable.
        $bot->onCallbackQueryData('admin:bulk', fn (Nutgram $bot) => app(BulkCreateScreen::class)->index(self::context($bot, $tenant)));
        // «bulksrv:{panelId}:{page}» — the plan list, filtered to one server (0 = every server).
        $bot->onCallbackQueryData('bulksrv:{panelId}:{page}', fn (Nutgram $bot, string $panelId, string $page) => app(BulkCreateScreen::class)->plans(self::context($bot, $tenant), (int) $panelId, (int) $page));
        $bot->onCallbackQueryData('bulkplanp:{id}:{panelId}', fn (Nutgram $bot, string $id, string $panelId) => app(BulkCreateScreen::class)->pickPlan(self::context($bot, $tenant), (int) $id, (int) $panelId));
        $bot->onCallbackQueryData('bulkloc:{planId}:{locId}', fn (Nutgram $bot, string $planId, string $locId) => app(BulkCreateScreen::class)->pickLocation(self::context($bot, $tenant), (int) $planId, (int) $locId));
        // «💱 تغییر گروهی قیمت» and «📏 بر اساس قیمت هر گیگ» — scope → operation → amount → preview → apply.
        $bot->onCallbackQueryData('bulkprice', fn (Nutgram $bot) => app(BulkPriceScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('gbp:{category}', fn (Nutgram $bot, string $category) => app(GbPriceScreen::class)->start(self::context($bot, $tenant), (int) $category))->whereNumber('category');
        $bot->onCallbackQueryData('gbpv:{category}', fn (Nutgram $bot, string $category) => app(GbPriceScreen::class)->show(self::context($bot, $tenant), (int) $category))->whereNumber('category');
        $bot->onCallbackQueryData('gbpr:{category}:{hours}', fn (Nutgram $bot, string $category, string $hours) => app(GbPriceScreen::class)->askRate(self::context($bot, $tenant), (int) $category, (int) $hours))->whereNumber('category')->whereNumber('hours');
        $bot->onCallbackQueryData('gbpround:{category}', fn (Nutgram $bot, string $category) => app(GbPriceScreen::class)->cycleRounding(self::context($bot, $tenant), (int) $category))->whereNumber('category');
        $bot->onCallbackQueryData('gbpp:{category}', fn (Nutgram $bot, string $category) => app(GbPriceScreen::class)->preview(self::context($bot, $tenant), (int) $category))->whereNumber('category');
        $bot->onCallbackQueryData('gbpok:{token}', fn (Nutgram $bot, string $token) => app(GbPriceScreen::class)->apply(self::context($bot, $tenant), $token))->whereAlphaNumeric('token');
        $bot->onCallbackQueryData('bpscope:{category}', fn (Nutgram $bot, string $category) => app(BulkPriceScreen::class)->operations(self::context($bot, $tenant), (int) $category))->whereNumber('category');
        $bot->onCallbackQueryData('bpopc:{op}:{category}', fn (Nutgram $bot, string $op, string $category) => app(BulkPriceScreen::class)->askValue(self::context($bot, $tenant), $op, (int) $category))->whereAlpha('op')->whereNumber('category');
        $bot->onCallbackQueryData('bpgoc:{op}:{value}:{category}', fn (Nutgram $bot, string $op, string $value, string $category) => app(BulkPriceScreen::class)->apply(self::context($bot, $tenant), $op, (int) $value, (int) $category))->whereAlpha('op')->whereNumber('value')->whereNumber('category');
        // «💸 افزایش و کاهش گروهی کیف پول»: direction → group → amount → confirm (with the notice choice) → run.
        $bot->onCallbackQueryData('admin:masscredit', fn (Nutgram $bot) => app(MassCreditScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mcdir:{dir}', fn (Nutgram $bot, string $dir) => app(MassCreditScreen::class)->direction(self::context($bot, $tenant), $dir));
        $bot->onCallbackQueryData('mcredit:{seg}', fn (Nutgram $bot, string $seg) => app(MassCreditScreen::class)->askAmount(self::context($bot, $tenant), $seg));
        $bot->onCallbackQueryData('mccont:{batch}', fn (Nutgram $bot, string $batch) => app(MassCreditScreen::class)->resume(self::context($bot, $tenant), $batch));
        $bot->onCallbackQueryData('mcgo:{seg}:{amount}:{notify}', fn (Nutgram $bot, string $seg, string $amount, string $notify) => app(MassCreditScreen::class)->confirm(self::context($bot, $tenant), $seg, (int) $amount, $notify === '1'));
        // «🗑 صفر کردن همگانی کیف پول»: segment → scope (step 1) → count, total and notice (step 2) → run.
        $bot->onCallbackQueryData('mzeroask', fn (Nutgram $bot) => app(MassZeroScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mzeroseg:{seg}', fn (Nutgram $bot, string $seg) => app(MassZeroScreen::class)->scope(self::context($bot, $tenant), $seg));
        $bot->onCallbackQueryData('mzeroscope:{seg}:{scope}', fn (Nutgram $bot, string $seg, string $scope) => app(MassZeroScreen::class)->confirm(self::context($bot, $tenant), $seg, $scope));
        $bot->onCallbackQueryData('mzerogo:{seg}:{scope}:{n}', fn (Nutgram $bot, string $seg, string $scope, string $n) => app(MassZeroScreen::class)->run(self::context($bot, $tenant), $seg, $scope, $n === '1'));
        // «🆘 کانفیگ اضطراری» — the lifeline handed to an expired customer: settings here, the request from an expired service or the status page.
        $bot->onCallbackQueryData('svcemg:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->emergency(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:emergency', fn (Nutgram $bot) => app(EmergencyScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emergency:toggle', fn (Nutgram $bot) => app(EmergencyScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emergency:autotoggle', fn (Nutgram $bot) => app(EmergencyScreen::class)->toggleAuto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emgset:{key}', fn (Nutgram $bot, string $key) => app(EmergencyScreen::class)->askField(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('emgpanel', fn (Nutgram $bot) => app(EmergencyScreen::class)->panels(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emgpanelset:{id}', fn (Nutgram $bot, string $id) => app(EmergencyScreen::class)->setPanel(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('emgreq', fn (Nutgram $bot) => app(EmergencyScreen::class)->request(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcseg:{seg}', fn (Nutgram $bot, string $seg) => app(BroadcastScreen::class)->pickSegment(self::context($bot, $tenant), $seg));
        $bot->onCallbackQueryData('bcsend', fn (Nutgram $bot) => app(BroadcastScreen::class)->send(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcsendpin', fn (Nutgram $bot) => app(BroadcastScreen::class)->send(self::context($bot, $tenant), true));
        $bot->onCallbackQueryData('bccancel', fn (Nutgram $bot) => app(BroadcastScreen::class)->discard(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcstop:{ref}', fn (Nutgram $bot, string $ref) => app(BroadcastScreen::class)->stop(self::context($bot, $tenant), $ref))->whereAlphaNumeric('ref');
        $bot->onCallbackQueryData('bcdel:{ref}', fn (Nutgram $bot, string $ref) => app(BroadcastScreen::class)->askDelete(self::context($bot, $tenant), $ref))->whereAlphaNumeric('ref');
        $bot->onCallbackQueryData('bcdelok:{ref}', fn (Nutgram $bot, string $ref) => app(BroadcastScreen::class)->delete(self::context($bot, $tenant), $ref))->whereAlphaNumeric('ref');
        $bot->onCallbackQueryData('bclinkpreview', fn (Nutgram $bot) => app(BroadcastScreen::class)->toggleLinkPreview(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcbutton', fn (Nutgram $bot) => app(BroadcastScreen::class)->buttonMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcwho:{page}', fn (Nutgram $bot, string $page) => app(BroadcastScreen::class)->audience(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('bcpreview', fn (Nutgram $bot) => app(BroadcastScreen::class)->reopenPreview(self::context($bot, $tenant)));
        // «👥 تغییر گیرندگان» on the confirm panel: the picker again, answering into the written draft.
        $bot->onCallbackQueryData('bcaud', fn (Nutgram $bot) => app(BroadcastScreen::class)->changeAudience(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcaudseg:{seg}', fn (Nutgram $bot, string $seg) => app(BroadcastScreen::class)->repickSegment(self::context($bot, $tenant), $seg));
        $bot->onCallbackQueryData('bcaudback', fn (Nutgram $bot) => app(BroadcastScreen::class)->closeAudience(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bctest', fn (Nutgram $bot) => app(BroadcastScreen::class)->testSend(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcbtnnone', fn (Nutgram $bot) => app(BroadcastScreen::class)->clearButton(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcbtnurl', fn (Nutgram $bot) => app(BroadcastScreen::class)->askButtonLabel(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcbtn:{id}', fn (Nutgram $bot, string $id) => app(BroadcastScreen::class)->pickButton(self::context($bot, $tenant), $id));
        // «🔘 دکمه‌های زیر پیام» as a list: ➕ add, 🗑 one, move between rows, and where a new one sits.
        $bot->onCallbackQueryData('bcbtnadd', fn (Nutgram $bot) => app(BroadcastScreen::class)->askAddButton(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcbtnrm:{i}', fn (Nutgram $bot, string $i) => app(BroadcastScreen::class)->removeButton(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('bcbtnrow:{i}', fn (Nutgram $bot, string $i) => app(BroadcastScreen::class)->toggleButtonRow(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('bcbtnclr:{i}', fn (Nutgram $bot, string $i) => app(BroadcastScreen::class)->cycleButtonColor(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('bcbtnplace:{where}', fn (Nutgram $bot, string $where) => app(BroadcastScreen::class)->placeButton(self::context($bot, $tenant), $where));
        $bot->onCallbackQueryData('admin:forward', fn (Nutgram $bot) => app(BroadcastScreen::class)->forwardIndex(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('fwdseg:{seg}', fn (Nutgram $bot, string $seg) => app(BroadcastScreen::class)->pickForwardSegment(self::context($bot, $tenant), $seg));
        $bot->onCallbackQueryData('fwdsend', fn (Nutgram $bot) => app(BroadcastScreen::class)->sendForward(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('fwdsendpin', fn (Nutgram $bot) => app(BroadcastScreen::class)->sendForward(self::context($bot, $tenant), true));
        $bot->onCallbackQueryData('fwdsendorig', fn (Nutgram $bot) => app(BroadcastScreen::class)->sendForward(self::context($bot, $tenant), false, true));
        $bot->onCallbackQueryData('fwdtest', fn (Nutgram $bot) => app(BroadcastScreen::class)->testForward(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('fwdtestorig', fn (Nutgram $bot) => app(BroadcastScreen::class)->testForward(self::context($bot, $tenant), true));
        $bot->onCallbackQueryData('admin:chanpost', fn (Nutgram $bot) => app(ChannelPostScreen::class)->index(self::context($bot, $tenant)));
        // «📊 نظرسنجی» — a native Telegram poll, published once and forwarded everywhere else.
        $bot->onCallbackQueryData('admin:polls', fn (Nutgram $bot) => app(PollScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pollpg:{page}', fn (Nutgram $bot, string $page) => app(PollScreen::class)->index(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('pollnew', fn (Nutgram $bot) => app(PollScreen::class)->start(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('polldraft', fn (Nutgram $bot) => app(PollScreen::class)->draft(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('polleq', fn (Nutgram $bot) => app(PollScreen::class)->editQuestion(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('polled', fn (Nutgram $bot) => app(PollScreen::class)->editDescription(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('polldescclear', fn (Nutgram $bot) => app(PollScreen::class)->clearDescription(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('polladd', fn (Nutgram $bot) => app(PollScreen::class)->addOption(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('polldone', fn (Nutgram $bot) => app(PollScreen::class)->optionsDone(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pollrm:{i}', fn (Nutgram $bot, string $i) => app(PollScreen::class)->removeOption(self::context($bot, $tenant), (int) $i))->whereNumber('i');
        $bot->onCallbackQueryData('pollmulti', fn (Nutgram $bot) => app(PollScreen::class)->toggleMultiple(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pollpin', fn (Nutgram $bot) => app(PollScreen::class)->togglePin(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pollch:{key}', fn (Nutgram $bot, string $key) => app(PollScreen::class)->toggleChannel(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('pollaud', fn (Nutgram $bot) => app(PollScreen::class)->audienceMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pollaudset:{seg}', fn (Nutgram $bot, string $seg) => app(PollScreen::class)->pickAudience(self::context($bot, $tenant), $seg))->whereAlphaNumeric('seg');
        $bot->onCallbackQueryData('polltest', fn (Nutgram $bot) => app(PollScreen::class)->testSend(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pollsend', fn (Nutgram $bot) => app(PollScreen::class)->confirm(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pollgo:{mode}', fn (Nutgram $bot, string $mode) => app(PollScreen::class)->publish(self::context($bot, $tenant), $mode))->whereIn('mode', ['direct', 'forward']);
        $bot->onCallbackQueryData('pollcancel', fn (Nutgram $bot) => app(PollScreen::class)->discard(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pollv:{id}', fn (Nutgram $bot, string $id) => app(PollScreen::class)->view(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('pollcloseask:{id}', fn (Nutgram $bot, string $id) => app(PollScreen::class)->askClose(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('pollclose:{id}', fn (Nutgram $bot, string $id) => app(PollScreen::class)->close(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('polldelask:{id}', fn (Nutgram $bot, string $id) => app(PollScreen::class)->askDelete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('polldel:{id}', fn (Nutgram $bot, string $id) => app(PollScreen::class)->delete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('cptg:{key}', fn (Nutgram $bot, string $key) => app(ChannelPostScreen::class)->toggle(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('cpall', fn (Nutgram $bot) => app(ChannelPostScreen::class)->toggleAll(self::context($bot, $tenant), true));
        $bot->onCallbackQueryData('cpnone', fn (Nutgram $bot) => app(ChannelPostScreen::class)->toggleAll(self::context($bot, $tenant), false));
        $bot->onCallbackQueryData('cpadd', fn (Nutgram $bot) => app(ChannelPostScreen::class)->askChannel(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpmanage', fn (Nutgram $bot) => app(ChannelPostScreen::class)->manage(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpdelask:{chat}', fn (Nutgram $bot, string $chat) => app(ChannelPostScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $chat));
        $bot->onCallbackQueryData('cpdel:{chat}', fn (Nutgram $bot, string $chat) => app(ChannelPostScreen::class)->delete(self::context($bot, $tenant), (int) $chat));
        $bot->onCallbackQueryData('cpwrite', fn (Nutgram $bot) => app(ChannelPostScreen::class)->askPost(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cppreview', fn (Nutgram $bot) => app(ChannelPostScreen::class)->reopenPreview(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cptest', fn (Nutgram $bot) => app(ChannelPostScreen::class)->testSend(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cplink', fn (Nutgram $bot) => app(ChannelPostScreen::class)->toggleLinkPreview(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cppin', fn (Nutgram $bot) => app(ChannelPostScreen::class)->togglePin(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpbutton', fn (Nutgram $bot) => app(ChannelPostScreen::class)->buttonMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpbtnnone', fn (Nutgram $bot) => app(ChannelPostScreen::class)->clearButton(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpbtnurl', fn (Nutgram $bot) => app(ChannelPostScreen::class)->askButtonLabel(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpbtn:{id}', fn (Nutgram $bot, string $id) => app(ChannelPostScreen::class)->pickButton(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('cpbtnadd', fn (Nutgram $bot) => app(ChannelPostScreen::class)->askAddButton(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpbtnrm:{i}', fn (Nutgram $bot, string $i) => app(ChannelPostScreen::class)->removeButton(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('cpbtnrow:{i}', fn (Nutgram $bot, string $i) => app(ChannelPostScreen::class)->toggleButtonRow(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('cpbtnclr:{i}', fn (Nutgram $bot, string $i) => app(ChannelPostScreen::class)->cycleButtonColor(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('cpbtnplace:{where}', fn (Nutgram $bot, string $where) => app(ChannelPostScreen::class)->placeButton(self::context($bot, $tenant), $where));
        $bot->onCallbackQueryData('cpphoto', fn (Nutgram $bot) => app(ChannelPostScreen::class)->askPhoto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpnophoto', fn (Nutgram $bot) => app(ChannelPostScreen::class)->clearPhoto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpsend', fn (Nutgram $bot) => app(ChannelPostScreen::class)->send(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpcancel', fn (Nutgram $bot) => app(ChannelPostScreen::class)->discard(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpsched', fn (Nutgram $bot) => app(ChannelPostScreen::class)->scheduleMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpschedgo:{hours}', fn (Nutgram $bot, string $hours) => app(ChannelPostScreen::class)->scheduleIn(self::context($bot, $tenant), (int) $hours));
        $bot->onCallbackQueryData('cpschedcustom', fn (Nutgram $bot) => app(ChannelPostScreen::class)->askCustomDelay(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpschlist', fn (Nutgram $bot) => app(ChannelPostScreen::class)->scheduledList(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cpschpg:{page}', fn (Nutgram $bot, string $page) => app(ChannelPostScreen::class)->scheduledList(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('cpschview:{id}', fn (Nutgram $bot, string $id) => app(ChannelPostScreen::class)->scheduledView(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cpschpv:{id}', fn (Nutgram $bot, string $id) => app(ChannelPostScreen::class)->scheduledPreview(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cpschcxask:{id}', fn (Nutgram $bot, string $id) => app(ChannelPostScreen::class)->confirmCancelSchedule(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cpschcx:{id}', fn (Nutgram $bot, string $id) => app(ChannelPostScreen::class)->cancelSchedule(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cpschedit:{id}', fn (Nutgram $bot, string $id) => app(ChannelPostScreen::class)->unschedule(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('bcsched', fn (Nutgram $bot) => app(BroadcastScreen::class)->scheduleMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcschedgo:{hours}', fn (Nutgram $bot, string $hours) => app(BroadcastScreen::class)->scheduleIn(self::context($bot, $tenant), (int) $hours));
        $bot->onCallbackQueryData('bcschedcustom', fn (Nutgram $bot) => app(BroadcastScreen::class)->askCustomDelay(self::context($bot, $tenant)));
        // «🗓 پیام‌های زمان‌بندی‌شده» — the broadcasts waiting for their hour: list, view, preview, edit, cancel.
        $bot->onCallbackQueryData('bcschlist', fn (Nutgram $bot) => app(BroadcastScreen::class)->scheduledList(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('bcschpg:{page}', fn (Nutgram $bot, string $page) => app(BroadcastScreen::class)->scheduledList(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('bcschview:{id}', fn (Nutgram $bot, string $id) => app(BroadcastScreen::class)->scheduledView(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('bcschpv:{id}', fn (Nutgram $bot, string $id) => app(BroadcastScreen::class)->scheduledPreview(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('bcschedit:{id}', fn (Nutgram $bot, string $id) => app(BroadcastScreen::class)->unschedule(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('bcschcxask:{id}', fn (Nutgram $bot, string $id) => app(BroadcastScreen::class)->confirmCancelSchedule(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('bcschcx:{id}', fn (Nutgram $bot, string $id) => app(BroadcastScreen::class)->cancelSchedule(self::context($bot, $tenant), (int) $id))->whereNumber('id');

        // The supplier's own catalogue: pull it, look through it, take things off it.
        $bot->onCallbackQueryData('manualpage:{page}', fn (Nutgram $bot, string $page) => app(ManualSaleScreen::class)->index(self::context($bot, $tenant), (int) $page));

        // «📝 فرم سفارش» — the seller's own questions. The admin half builds them; the customer half
        // answers them before any invoice exists.
        $bot->onCallbackQueryData('admin:planform', fn (Nutgram $bot) => app(PlanFormScreen::class)->picker(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pform:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->index(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfpreview:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->preview(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfadd:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->add(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pftype:{id}:{type}', fn (Nutgram $bot, string $id, string $type) => app(PlanFormScreen::class)->pickType(self::context($bot, $tenant), (int) $id, $type));
        $bot->onCallbackQueryData('pfreq:{id}:{req}', fn (Nutgram $bot, string $id, string $req) => app(PlanFormScreen::class)->pickRequired(self::context($bot, $tenant), (int) $id, (int) $req));
        $bot->onCallbackQueryData('pfhelpskip:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->skipHelp(self::context($bot, $tenant), (int) $id));
        // The options of a choice being BUILT ride the plan; the ones of a saved field ride the field.
        $bot->onCallbackQueryData('pfoptlist:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->options(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfoptadd:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->askOption(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfoptdrop:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(PlanFormScreen::class)->dropOption(self::context($bot, $tenant), (int) $id, (int) $i));
        $bot->onCallbackQueryData('pfoptdone:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->optionsDone(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pf:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfset:{what}:{id}', fn (Nutgram $bot, string $what, string $id) => app(PlanFormScreen::class)->askField(self::context($bot, $tenant), $what, (int) $id));
        $bot->onCallbackQueryData('pftoggle:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->toggleRequired(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfup:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->move(self::context($bot, $tenant), (int) $id, -1));
        $bot->onCallbackQueryData('pfdown:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->move(self::context($bot, $tenant), (int) $id, 1));
        $bot->onCallbackQueryData('pfopts:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->fieldOptions(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfoptnew:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->askFieldOption(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfoptdel:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(PlanFormScreen::class)->deleteFieldOption(self::context($bot, $tenant), (int) $id, (int) $i));
        $bot->onCallbackQueryData('pfdelask:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfdel:{id}', fn (Nutgram $bot, string $id) => app(PlanFormScreen::class)->delete(self::context($bot, $tenant), (int) $id));

        // The customer answering one.
        $bot->onCallbackQueryData('sfpick:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(ServiceFormScreen::class)->pick(self::context($bot, $tenant), (int) $id, (int) $i));
        $bot->onCallbackQueryData('sfme:{id}', fn (Nutgram $bot, string $id) => app(ServiceFormScreen::class)->useMine(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sfskip:{id}', fn (Nutgram $bot, string $id) => app(ServiceFormScreen::class)->skip(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sfcancel:{id}', fn (Nutgram $bot, string $id) => app(ServiceFormScreen::class)->cancel(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('sfback:{id}', fn (Nutgram $bot, string $id) => app(ServiceFormScreen::class)->back(self::context($bot, $tenant), (int) $id));

        $bot->onCallbackQueryData('admin:stars', fn (Nutgram $bot) => app(StarsScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:starsrate', fn (Nutgram $bot) => app(StarsScreen::class)->askRate(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:starsbalance', fn (Nutgram $bot) => app(StarsScreen::class)->balance(self::context($bot, $tenant)));
        // «⏱ تأیید خودکار رسید با تأخیر»: the switch and its three limits, each its own cancelable step.
        $bot->onCallbackQueryData('admin:autoreceipt', fn (Nutgram $bot) => app(AutoReceiptScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('arset:{field}', fn (Nutgram $bot, string $field) => app(AutoReceiptScreen::class)->askField(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('arclear:{field}', fn (Nutgram $bot, string $field) => app(AutoReceiptScreen::class)->clear(self::context($bot, $tenant), $field));
        // «💎 ارز دیجیتال (واریز دستی)»: the wallet list and its wizard, one wallet's view/edit, and the customer's network pick + proof.
        $bot->onCallbackQueryData('admin:offlinecrypto', fn (Nutgram $bot) => app(OfflineCryptoScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ochelp', fn (Nutgram $bot) => app(OfflineCryptoScreen::class)->helpView(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ochelpset', fn (Nutgram $bot) => app(OfflineCryptoScreen::class)->helpAsk(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ochelpview', fn (Nutgram $bot) => app(OfflineCryptoScreen::class)->helpPreview(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ochelpdelask', fn (Nutgram $bot) => app(OfflineCryptoScreen::class)->helpDeleteAsk(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ochelpdel', fn (Nutgram $bot) => app(OfflineCryptoScreen::class)->helpDelete(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ocwnew', fn (Nutgram $bot) => app(OfflineCryptoScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ocwcoin:{symbol}', fn (Nutgram $bot, string $symbol) => app(OfflineCryptoScreen::class)->pickCoin(self::context($bot, $tenant), $symbol));
        $bot->onCallbackQueryData('ocwnet:{index}', fn (Nutgram $bot, string $index) => app(OfflineCryptoScreen::class)->pickNetwork(self::context($bot, $tenant), $index));
        $bot->onCallbackQueryData('ocwskip:{step}', fn (Nutgram $bot, string $step) => app(OfflineCryptoScreen::class)->skip(self::context($bot, $tenant), $step));
        $bot->onCallbackQueryData('ocwmarket', fn (Nutgram $bot) => app(OfflineCryptoScreen::class)->useMarket(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ocw:{id}', fn (Nutgram $bot, string $id) => app(OfflineCryptoScreen::class)->view(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('ocwtog:{id}', fn (Nutgram $bot, string $id) => app(OfflineCryptoScreen::class)->toggle(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('ocwdelask:{id}', fn (Nutgram $bot, string $id) => app(OfflineCryptoScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('ocwdel:{id}', fn (Nutgram $bot, string $id) => app(OfflineCryptoScreen::class)->delete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('ocwedit:{id}:{field}', fn (Nutgram $bot, string $id, string $field) => app(OfflineCryptoScreen::class)->askEdit(self::context($bot, $tenant), (int) $id, $field))->whereNumber('id');
        $bot->onCallbackQueryData('payoc:{orderId}:{walletId}', fn (Nutgram $bot, string $orderId, string $walletId) => app(BuyScreen::class)->pay(self::context($bot, $tenant), (int) $orderId, 'offlinecrypto', (int) $walletId))->whereNumber('orderId')->whereNumber('walletId');
        $bot->onCallbackQueryData('octx:{paymentId}', fn (Nutgram $bot, string $paymentId) => app(OfflineCryptoScreen::class)->askProof(self::context($bot, $tenant), (int) $paymentId))->whereNumber('paymentId');
        $bot->onCallbackQueryData('admin:paycard', fn (Nutgram $bot) => app(PayCardScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:cardstatus', fn (Nutgram $bot) => app(PayCardScreen::class)->toggleEnabled(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:cardexact', fn (Nutgram $bot) => app(PayCardScreen::class)->toggleExactAmount(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:cardprotect', fn (Nutgram $bot) => app(PayCardScreen::class)->toggleProtect(self::context($bot, $tenant)));

        // «👥 مشتریان من» — a reseller's own bot's customers (ResellerCustomersScreen).
        $bot->onCallbackQueryData('rcu', fn (Nutgram $bot) => app(ResellerCustomersScreen::class)->index(self::context($bot, $tenant)));
        // «📦 پلن‌ها و ترتیب» — a reseller's own catalogue choices (ResellerCatalogScreen).
        $bot->onCallbackQueryData('rcat', fn (Nutgram $bot) => app(ResellerCatalogScreen::class)->index(self::context($bot, $tenant)));
        // «💰 قیمت‌گذاری من» — a reseller's own margins over the shop's prices, for their bot's customers.
        $bot->onCallbackQueryData('rprice', fn (Nutgram $bot) => app(ResellerPricingScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rprice:pan', fn (Nutgram $bot) => app(ResellerPricingScreen::class)->panels(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rpvm:{page}', fn (Nutgram $bot, string $page) => app(ResellerPricingScreen::class)->virtual(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('rpclr:vmp:{id}', fn (Nutgram $bot, string $id) => app(ResellerPricingScreen::class)->clearOwn(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rprice:ct', fn (Nutgram $bot) => app(ResellerPricingScreen::class)->customTariff(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rpclr:ct:0', fn (Nutgram $bot) => app(ResellerPricingScreen::class)->clearTariff(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rprice:lc', fn (Nutgram $bot) => app(ResellerPricingScreen::class)->locationChange(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rpclr:lc:0', fn (Nutgram $bot) => app(ResellerPricingScreen::class)->clearLocation(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rpask:{kind}:{id}', fn (Nutgram $bot, string $kind, string $id) => app(ResellerPricingScreen::class)->askField(self::context($bot, $tenant), $kind, (int) $id));
        $bot->onCallbackQueryData('rcat:p:{page}', fn (Nutgram $bot, string $page) => app(ResellerCatalogScreen::class)->products(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('rcat:s:{page}', fn (Nutgram $bot, string $page) => app(ResellerCatalogScreen::class)->servers(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rcath:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(ResellerCatalogScreen::class)->toggle(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('rcatm:{kind}:{id}:{step}:{page}', fn (Nutgram $bot, string $kind, string $id, string $step, string $page) => app(ResellerCatalogScreen::class)->move(self::context($bot, $tenant), $kind, (int) $id, (int) $step, (int) $page));
        $bot->onCallbackQueryData('rcup:{page}', fn (Nutgram $bot, string $page) => app(ResellerCustomersScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('rcufind', fn (Nutgram $bot) => app(ResellerCustomersScreen::class)->askSearch(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rcuu:{id}', fn (Nutgram $bot, string $id) => app(ResellerCustomersScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rcuref:{id}', fn (Nutgram $bot, string $id) => app(ResellerCustomersScreen::class)->refresh(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rcusvc:{id}', fn (Nutgram $bot, string $id) => app(ResellerCustomersScreen::class)->services(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rcumsg:{id}', fn (Nutgram $bot, string $id) => app(ResellerCustomersScreen::class)->askMessage(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rcunote:{id}', fn (Nutgram $bot, string $id) => app(ResellerCustomersScreen::class)->askNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rcubanask:{id}', fn (Nutgram $bot, string $id) => app(ResellerCustomersScreen::class)->confirmBan(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rcuban:{id}', fn (Nutgram $bot, string $id) => app(ResellerCustomersScreen::class)->toggleBan(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('discrandom', fn (Nutgram $bot) => app(DiscountScreen::class)->randomCode(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cardadd', fn (Nutgram $bot) => app(PayCardScreen::class)->create(self::context($bot, $tenant)));
        // Per-card buttons carry a `{index}-{last four}{check}` reference (BankCards::resolve), passed through
        // as a string so a stale or forged one resolves to nothing rather than to another card.
        $bot->onCallbackQueryData('cardview:{r}', fn (Nutgram $bot, ?string $r) => app(PayCardScreen::class)->detail(self::context($bot, $tenant), (string) $r));
        $bot->onCallbackQueryData('cardoff:{r}', fn (Nutgram $bot, ?string $r) => app(PayCardScreen::class)->disable(self::context($bot, $tenant), (string) $r));
        $bot->onCallbackQueryData('cardoffok:{r}', fn (Nutgram $bot, ?string $r) => app(PayCardScreen::class)->disable(self::context($bot, $tenant), (string) $r, confirmed: true));
        $bot->onCallbackQueryData('cardon:{r}', fn (Nutgram $bot, ?string $r) => app(PayCardScreen::class)->enable(self::context($bot, $tenant), (string) $r));
        $bot->onCallbackQueryData('cardhold:{r}', fn (Nutgram $bot, ?string $r) => app(PayCardScreen::class)->askHolder(self::context($bot, $tenant), (string) $r));
        $bot->onCallbackQueryData('carddelask:{i}', fn (Nutgram $bot, ?string $i) => app(PayCardScreen::class)->confirmDelete(self::context($bot, $tenant), (string) $i));
        $bot->onCallbackQueryData('carddel:{i}', fn (Nutgram $bot, ?string $i) => app(PayCardScreen::class)->delete(self::context($bot, $tenant), (string) $i));
        $bot->onCallbackQueryData('admin:gateway', fn (Nutgram $bot) => app(GatewayScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('agwdrv:{driver}', fn (Nutgram $bot, string $driver) => app(GatewayScreen::class)->pickDriver(self::context($bot, $tenant), $driver));
        $bot->onCallbackQueryData('admin:gwcred', fn (Nutgram $bot) => app(GatewayScreen::class)->askCredentials(self::context($bot, $tenant)));
        // Online payments a person has to decide, and the customer's «✅ پرداخت کردم» on an online invoice.
        $bot->onCallbackQueryData('admin:heldpays', fn (Nutgram $bot) => app(OnlinePaymentScreen::class)->held(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:heldpays:{page}', fn (Nutgram $bot, string $page) => app(OnlinePaymentScreen::class)->held(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('heldpay:{paymentId}', fn (Nutgram $bot, string $paymentId) => app(OnlinePaymentScreen::class)->show(self::context($bot, $tenant), (int) $paymentId))->whereNumber('paymentId');
        $bot->onCallbackQueryData('heldpayok:{paymentId}', fn (Nutgram $bot, string $paymentId) => app(OnlinePaymentScreen::class)->decide(self::context($bot, $tenant), (int) $paymentId, true))->whereNumber('paymentId');
        $bot->onCallbackQueryData('heldpayno:{paymentId}', fn (Nutgram $bot, string $paymentId) => app(OnlinePaymentScreen::class)->decide(self::context($bot, $tenant), (int) $paymentId, false))->whereNumber('paymentId');
        $bot->onCallbackQueryData('paychk:{paymentId}', fn (Nutgram $bot, string $paymentId) => app(OnlinePaymentScreen::class)->check(self::context($bot, $tenant), (int) $paymentId))->whereNumber('paymentId');
        $bot->onCallbackQueryData('admin:gwtest', fn (Nutgram $bot) => app(GatewayScreen::class)->test(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:customgw', fn (Nutgram $bot) => app(CustomGatewayScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cgadd', fn (Nutgram $bot) => app(CustomGatewayScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cg:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cgset:{field}:{id}', fn (Nutgram $bot, string $field, string $id) => app(CustomGatewayScreen::class)->askField(self::context($bot, $tenant), $field, (int) $id));
        $bot->onCallbackQueryData('cgcolor:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->colors(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cgcolorset:{color}:{id}', fn (Nutgram $bot, string $color, string $id) => app(CustomGatewayScreen::class)->setColor(self::context($bot, $tenant), $color, (int) $id));
        $bot->onCallbackQueryData('cgon:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->toggle(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cgmove:{id}:{dir}', fn (Nutgram $bot, string $id, string $dir) => app(CustomGatewayScreen::class)->move(self::context($bot, $tenant), (int) $id, $dir));
        $bot->onCallbackQueryData('cgdelask:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cgdel:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cgx:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->extras(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cgxadd:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->askPairKey(self::context($bot, $tenant), 'extra', (int) $id));
        $bot->onCallbackQueryData('cgxdel:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(CustomGatewayScreen::class)->deletePair(self::context($bot, $tenant), 'extra', (int) $id, (int) $i));
        $bot->onCallbackQueryData('cgh:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->headers(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cghadd:{id}', fn (Nutgram $bot, string $id) => app(CustomGatewayScreen::class)->askPairKey(self::context($bot, $tenant), 'headers', (int) $id));
        $bot->onCallbackQueryData('cghdel:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(CustomGatewayScreen::class)->deletePair(self::context($bot, $tenant), 'headers', (int) $id, (int) $i));
        $bot->onCallbackQueryData('admin:trial', fn (Nutgram $bot) => app(TrialScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:trialreset', fn (Nutgram $bot) => app(TrialScreen::class)->confirmReset(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:trialresetok', fn (Nutgram $bot) => app(TrialScreen::class)->reset(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('atgb:{gb}', fn (Nutgram $bot, string $gb) => app(TrialScreen::class)->setVolume(self::context($bot, $tenant), (float) $gb));
        $bot->onCallbackQueryData('atgbcustom', fn (Nutgram $bot) => app(TrialScreen::class)->askField(self::context($bot, $tenant), 'gb'));
        $bot->onCallbackQueryData('atdayscustom', fn (Nutgram $bot) => app(TrialScreen::class)->askField(self::context($bot, $tenant), 'days'));
        $bot->onCallbackQueryData('athourscustom', fn (Nutgram $bot) => app(TrialScreen::class)->askField(self::context($bot, $tenant), 'hours'));
        $bot->onCallbackQueryData('attmax:{n}', fn (Nutgram $bot, string $n) => app(TrialScreen::class)->setMax(self::context($bot, $tenant), (int) $n));
        $bot->onCallbackQueryData('attmaxcustom', fn (Nutgram $bot) => app(TrialScreen::class)->askField(self::context($bot, $tenant), 'max'));
        $bot->onCallbackQueryData('attwindow:{n}', fn (Nutgram $bot, string $n) => app(TrialScreen::class)->setWindow(self::context($bot, $tenant), (int) $n));
        $bot->onCallbackQueryData('attwindowcustom', fn (Nutgram $bot) => app(TrialScreen::class)->askField(self::context($bot, $tenant), 'window'));
        $bot->onCallbackQueryData('attvol', fn (Nutgram $bot) => app(TrialScreen::class)->volume(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('atttime', fn (Nutgram $bot) => app(TrialScreen::class)->duration(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('attquota', fn (Nutgram $bot) => app(TrialScreen::class)->quota(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('attdur:{days}:{hours}', fn (Nutgram $bot, string $days, string $hours) => app(TrialScreen::class)->setDuration(self::context($bot, $tenant), (int) $days, (int) $hours));
        $bot->onCallbackQueryData('attrialsrv', fn (Nutgram $bot) => app(TrialScreen::class)->servers(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('attpq:{id}', fn (Nutgram $bot, string $id) => app(TrialScreen::class)->panelQuota(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('attpt:{id}', fn (Nutgram $bot, string $id) => app(TrialScreen::class)->togglePanelHere(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('attpgbcustom:{id}', fn (Nutgram $bot, string $id) => app(TrialScreen::class)->askPanelField(self::context($bot, $tenant), 'gb', (int) $id));
        $bot->onCallbackQueryData('attpgbclear:{id}', fn (Nutgram $bot, string $id) => app(TrialScreen::class)->clearPanelValue(self::context($bot, $tenant), (int) $id, 'gb'));
        $bot->onCallbackQueryData('attpgb:{id}:{gb}', fn (Nutgram $bot, string $id, string $gb) => app(TrialScreen::class)->setPanelVolume(self::context($bot, $tenant), (int) $id, (float) $gb));
        $bot->onCallbackQueryData('attpdurcustom:{id}', fn (Nutgram $bot, string $id) => app(TrialScreen::class)->askPanelField(self::context($bot, $tenant), 'days', (int) $id));
        $bot->onCallbackQueryData('attpdurclear:{id}', fn (Nutgram $bot, string $id) => app(TrialScreen::class)->clearPanelValue(self::context($bot, $tenant), (int) $id, 'duration'));
        $bot->onCallbackQueryData('attpdur:{id}:{days}:{hours}', fn (Nutgram $bot, string $id, string $days, string $hours) => app(TrialScreen::class)->setPanelDuration(self::context($bot, $tenant), (int) $id, (int) $days, (int) $hours));
        $bot->onCallbackQueryData('attpanel:{id}', fn (Nutgram $bot, string $id) => app(TrialScreen::class)->togglePanel(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('attpanelall', fn (Nutgram $bot) => app(TrialScreen::class)->allPanels(self::context($bot, $tenant)));
        // «📍 لوکیشن تست» — which of a server's locations a test is built on.
        $bot->onCallbackQueryData('attlocs', fn (Nutgram $bot) => app(TrialScreen::class)->locations(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('attlocmode:{mode}', fn (Nutgram $bot, string $mode) => app(TrialScreen::class)->setLocationMode(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('menu:support', fn (Nutgram $bot) => app(SupportScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('utpage:{page}', fn (Nutgram $bot, string $page) => app(SupportScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('utclosed:{page}', fn (Nutgram $bot, string $page) => app(SupportScreen::class)->closed(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('menu:help', fn (Nutgram $bot) => app(HomeScreen::class)->help(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('helppg:{page}', fn (Nutgram $bot, string $page) => app(HomeScreen::class)->help(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('faq:{i}', fn (Nutgram $bot, string $i) => app(HomeScreen::class)->faq(self::context($bot, $tenant), $i));
        // One FAQ category's questions, paged — the help screen opens on categories when there are two or more.
        $bot->onCallbackQueryData('helpcat:{c}', fn (Nutgram $bot, string $c) => app(HomeScreen::class)->helpCategory(self::context($bot, $tenant), $c));
        $bot->onCallbackQueryData('helpcatpg:{c}:{page}', fn (Nutgram $bot, string $c, string $page) => app(HomeScreen::class)->helpCategory(self::context($bot, $tenant), $c, (int) $page));
        $bot->onCallbackQueryData('menu:lottery', fn (Nutgram $bot) => app(LotteryScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('lotteryspin', fn (Nutgram $bot) => app(LotteryScreen::class)->play(self::context($bot, $tenant)));
        // «👤 حساب کاربری» — the customer's own card, with the mini app on it.
        $bot->onCallbackQueryData('menu:account', fn (Nutgram $bot) => app(AccountScreen::class)->show(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:help', fn (Nutgram $bot) => app(HelpAdminScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('hadmpg:{page}', fn (Nutgram $bot, string $page) => app(HelpAdminScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('hfaqadd', fn (Nutgram $bot) => app(HelpAdminScreen::class)->createFaq(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('happadd', fn (Nutgram $bot) => app(HelpAdminScreen::class)->createApp(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('faqdelask:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->confirmDeleteFaq(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('appdelask:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->confirmDeleteApp(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('faqdel:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->deleteFaq(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('appdel:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->deleteApp(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('faqedit:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->editFaq(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('appedit:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->editApp(self::context($bot, $tenant), $i));
        // An app's card (platform, button colour, order) and the FAQ categories — see HelpAdminScreen.
        $bot->onCallbackQueryData('appcard:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->appCard(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('appplat:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->appPlatforms(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('appplatset:{i}:{p}', fn (Nutgram $bot, string $i, string $p) => app(HelpAdminScreen::class)->setAppPlatform(self::context($bot, $tenant), $i, $p));
        $bot->onCallbackQueryData('appcolor:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->appColors(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('appcolset:{i}:{c}', fn (Nutgram $bot, string $i, string $c) => app(HelpAdminScreen::class)->setAppColor(self::context($bot, $tenant), $i, $c));
        $bot->onCallbackQueryData('appmv:{i}:{d}', fn (Nutgram $bot, string $i, string $d) => app(HelpAdminScreen::class)->moveApp(self::context($bot, $tenant), $i, $d));
        $bot->onCallbackQueryData('hcats', fn (Nutgram $bot) => app(HelpAdminScreen::class)->categories(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('hcatadd', fn (Nutgram $bot) => app(HelpAdminScreen::class)->createCategory(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('hcatnewcol:{c}', fn (Nutgram $bot, string $c) => app(HelpAdminScreen::class)->createCategoryWithColor(self::context($bot, $tenant), $c));
        $bot->onCallbackQueryData('hcat:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->categoryCard(self::context($bot, $tenant), $i));
        // The two pagers: the category list, and one category's questions.
        $bot->onCallbackQueryData('hcatlist:{page}', fn (Nutgram $bot, string $page) => app(HelpAdminScreen::class)->categories(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('hcatq:{i}:{page}', fn (Nutgram $bot, string $i, string $page) => app(HelpAdminScreen::class)->categoryCard(self::context($bot, $tenant), $i, (int) $page));
        $bot->onCallbackQueryData('hcatname:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->askCategoryName(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('hcatemoji:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->askCategoryEmoji(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('hcatcolor:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->categoryColors(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('hcatcolset:{i}:{c}', fn (Nutgram $bot, string $i, string $c) => app(HelpAdminScreen::class)->setCategoryColor(self::context($bot, $tenant), $i, $c));
        $bot->onCallbackQueryData('hcatmv:{i}:{d}', fn (Nutgram $bot, string $i, string $d) => app(HelpAdminScreen::class)->moveCategory(self::context($bot, $tenant), $i, $d));
        $bot->onCallbackQueryData('hcatdelask:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->confirmDeleteCategory(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('hcatdel:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->deleteCategory(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('faqnewcat:{c}', fn (Nutgram $bot, string $c) => app(HelpAdminScreen::class)->createFaqIn(self::context($bot, $tenant), $c));
        $bot->onCallbackQueryData('faqmv:{i}', fn (Nutgram $bot, string $i) => app(HelpAdminScreen::class)->moveFaqPicker(self::context($bot, $tenant), $i));
        // The two category pickers, paged: «new question → which category» and «move to…».
        $bot->onCallbackQueryData('faqnewpg:{page}', fn (Nutgram $bot, string $page) => app(HelpAdminScreen::class)->createFaq(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('faqmvpg:{i}:{page}', fn (Nutgram $bot, string $i, string $page) => app(HelpAdminScreen::class)->moveFaqPicker(self::context($bot, $tenant), $i, (int) $page));
        $bot->onCallbackQueryData('faqmvto:{i}:{c}', fn (Nutgram $bot, string $i, string $c) => app(HelpAdminScreen::class)->moveFaq(self::context($bot, $tenant), $i, $c));
        $bot->onCallbackQueryData('admin:lottery', fn (Nutgram $bot) => app(LotteryAdminScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('lotterytoggle', fn (Nutgram $bot) => app(LotteryAdminScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('lotteryprizes', fn (Nutgram $bot) => app(LotteryAdminScreen::class)->prizes(self::context($bot, $tenant)));
        // «🎲 قرعه‌کشی» — see RaffleAdminScreen. Every admin callback is `araf…`, named apart from
        // `araf:{id}` (the card) so no pattern swallows another; the customer's join is `rafjoin:`.
        $bot->onCallbackQueryData('admin:raffles', fn (Nutgram $bot) => app(RaffleAdminScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('arafnew', fn (Nutgram $bot) => app(RaffleAdminScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('arafcnt:{n}', fn (Nutgram $bot, string $n) => app(RaffleAdminScreen::class)->pickCount(self::context($bot, $tenant), (int) $n));
        $bot->onCallbackQueryData('araf:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        // «📢 انتشار در کانال»: the channel list (with ➕) → one channel's preview → publish.
        $bot->onCallbackQueryData('arafch:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->channels(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafchadd:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->addChannel(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafchpick:{id}:{key}', fn (Nutgram $bot, string $id, string $key) => app(RaffleAdminScreen::class)->pickChannel(self::context($bot, $tenant), (int) $id, $key));
        $bot->onCallbackQueryData('arafchok:{id}:{key}', fn (Nutgram $bot, string $id, string $key) => app(RaffleAdminScreen::class)->publishToChannel(self::context($bot, $tenant), (int) $id, $key));
        $bot->onCallbackQueryData('araftitle:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->askTitle(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafdesc:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->askDescription(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafprizes:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->prizes(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafrank:{id}:{rank}', fn (Nutgram $bot, string $id, string $rank) => app(RaffleAdminScreen::class)->editRank(self::context($bot, $tenant), (int) $id, (int) $rank));
        $bot->onCallbackQueryData('arafrankadd:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->addRank(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafrankdel:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->removeLastRank(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafpk:{id}:{rank}:{kind}', fn (Nutgram $bot, string $id, string $rank, string $kind) => app(RaffleAdminScreen::class)->pickKind(self::context($bot, $tenant), (int) $id, (int) $rank, $kind));
        $bot->onCallbackQueryData('arafplan:{id}:{rank}:{plan}', fn (Nutgram $bot, string $id, string $rank, string $plan) => app(RaffleAdminScreen::class)->pickPlan(self::context($bot, $tenant), (int) $id, (int) $rank, (int) $plan));
        $bot->onCallbackQueryData('arafplp:{id}:{rank}:{page}', fn (Nutgram $bot, string $id, string $rank, string $page) => app(RaffleAdminScreen::class)->planPage(self::context($bot, $tenant), (int) $id, (int) $rank, (int) $page));
        $bot->onCallbackQueryData('arafcond:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->conditions(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafcondt:{id}:{rule}', fn (Nutgram $bot, string $id, string $rule) => app(RaffleAdminScreen::class)->toggleCondition(self::context($bot, $tenant), (int) $id, $rule));
        $bot->onCallbackQueryData('arafconddone:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->conditionsDone(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafend:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->endPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafendset:{id}:{days}', fn (Nutgram $bot, string $id, string $days) => app(RaffleAdminScreen::class)->setEnd(self::context($bot, $tenant), (int) $id, (int) $days));
        $bot->onCallbackQueryData('arafendtype:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->askEndDays(self::context($bot, $tenant), (int) $id));
        // «قرعه‌کشی شبانه»: how often → (weekday) → hour → minute, all picked; `none` stops it.
        $bot->onCallbackQueryData('arafrep:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->repeatPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafrepset:{id}:{mode}', fn (Nutgram $bot, string $id, string $mode) => app(RaffleAdminScreen::class)->setRepeat(self::context($bot, $tenant), (int) $id, $mode));
        $bot->onCallbackQueryData('arafrepd:{id}:{day}', fn (Nutgram $bot, string $id, string $day) => app(RaffleAdminScreen::class)->pickRepeatDay(self::context($bot, $tenant), (int) $id, (int) $day));
        $bot->onCallbackQueryData('arafreph:{id}:{day}:{hour}', fn (Nutgram $bot, string $id, string $day, string $hour) => app(RaffleAdminScreen::class)->pickRepeatHour(self::context($bot, $tenant), (int) $id, (int) $day, (int) $hour));
        $bot->onCallbackQueryData('arafrepm:{id}:{day}:{hour}:{min}', fn (Nutgram $bot, string $id, string $day, string $hour, string $min) => app(RaffleAdminScreen::class)->saveRepeat(self::context($bot, $tenant), (int) $id, (int) $day, (int) $hour, (int) $min));
        $bot->onCallbackQueryData('arafent:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(RaffleAdminScreen::class)->entries(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('arafopen:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->open(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafclose:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->close(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafann:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->confirmAnnounce(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafannok:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->announce(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafdraw:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->confirmDraw(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafdrawok:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->draw(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafresend:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->resend(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafrepl:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->confirmReplace(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafreplok:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->replace(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafdelask:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arafdel:{id}', fn (Nutgram $bot, string $id) => app(RaffleAdminScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rafjoin:{id}', fn (Nutgram $bot, string $id) => app(RaffleScreen::class)->join(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('lprizeadd', fn (Nutgram $bot) => app(LotteryAdminScreen::class)->addPrize(self::context($bot, $tenant)));
        // Cash, a percentage coupon, or a fixed-amount coupon — the wheel pays all three now.
        $bot->onCallbackQueryData('lprizekind:{kind}', fn (Nutgram $bot, string $kind) => app(LotteryAdminScreen::class)->pickKind(self::context($bot, $tenant), $kind));
        // By the prize's stable id (FairLottery::id), never its position — a stale 🗑 names nothing.
        $bot->onCallbackQueryData('lprizedelask:{i}', fn (Nutgram $bot, string $i) => app(LotteryAdminScreen::class)->confirmDelete(self::context($bot, $tenant), $i));
        $bot->onCallbackQueryData('lprizedel:{i}', fn (Nutgram $bot, string $i) => app(LotteryAdminScreen::class)->delete(self::context($bot, $tenant), $i));
        // «🎁 کانفیگ» picks a plan; «🎲 حالت شانسی» gives each prize (and «پوچ») its own percentage.
        $bot->onCallbackQueryData('lprizeplan:{id}', fn (Nutgram $bot, string $id) => app(LotteryAdminScreen::class)->pickPlan(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('lprizeplp:{page}', fn (Nutgram $bot, string $page) => app(LotteryAdminScreen::class)->planPicker(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('lprizewt:{id}', fn (Nutgram $bot, string $id) => app(LotteryAdminScreen::class)->editWeight(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('lotterymode', fn (Nutgram $bot) => app(LotteryAdminScreen::class)->toggleMode(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('lotteryanim', fn (Nutgram $bot) => app(LotteryAdminScreen::class)->toggleAnimation(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('lotterycd', fn (Nutgram $bot) => app(LotteryAdminScreen::class)->askCooldown(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('lotterymin', fn (Nutgram $bot) => app(LotteryAdminScreen::class)->askCodeMinimum(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('menu:serverstatus', fn (Nutgram $bot) => app(SupportScreen::class)->serverStatus(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('reportproblem', fn (Nutgram $bot) => app(SupportScreen::class)->reportForm(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ticketnew', fn (Nutgram $bot) => app(SupportScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('uticket:{id}', fn (Nutgram $bot, string $id) => app(SupportScreen::class)->view(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('utreply:{id}', fn (Nutgram $bot, string $id) => app(SupportScreen::class)->askReply(self::context($bot, $tenant), (int) $id));
        // «🎫 پاسخ / تیکت» under an admin's private message (DirectMessages).
        $bot->onCallbackQueryData('dmreply:{id}', fn (Nutgram $bot, string $id) => app(SupportScreen::class)->replyToDirect(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('treply:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->askReply(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aticket:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->view(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('tclose:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->close(self::context($bot, $tenant), (int) $id));
        // «🗄 آرشیو» — off the queue, never deleted
        $bot->onCallbackQueryData('tarch:{id}', fn (Nutgram $bot, string $id) => app(TicketArchiveScreen::class)->set(self::context($bot, $tenant), (int) $id, true));
        $bot->onCallbackQueryData('tunarch:{id}', fn (Nutgram $bot, string $id) => app(TicketArchiveScreen::class)->set(self::context($bot, $tenant), (int) $id, false));
        $bot->onCallbackQueryData('tarchmenu', fn (Nutgram $bot) => app(TicketArchiveScreen::class)->menu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tarchask:{kind}', fn (Nutgram $bot, string $kind) => app(TicketArchiveScreen::class)->confirm(self::context($bot, $tenant), $kind));
        $bot->onCallbackQueryData('tarchgo:{kind}:{asof}', fn (Nutgram $bot, string $kind, string $asof) => app(TicketArchiveScreen::class)->run(self::context($bot, $tenant), $kind, (int) $asof));
        // «👤 واگذاری» — `tickets.assigned_to` had no reader, no writer and no button anywhere.
        $bot->onCallbackQueryData('tassign:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->assignPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('tassignto:{id}:{admin}', fn (Nutgram $bot, string $id, string $admin) => app(TicketAdminScreen::class)->assign(self::context($bot, $tenant), (int) $id, (int) $admin));
        // «📎 پیوست‌ها» — a ticket's photos and files, and one sent into the admin's chat.
        $bot->onCallbackQueryData('tatts:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(TicketAdminScreen::class)->attachments(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('tatt:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->sendAttachment(self::context($bot, $tenant), (int) $id));
        // «📝 یادداشت داخلی» — staff-only notes on a ticket: list, view, ➕, ✏️, 🗑 (two taps).
        $bot->onCallbackQueryData('tnotes:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(TicketAdminScreen::class)->notes(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('tnote:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->note(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('tnoteadd:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->askNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('tnoteedit:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->askNoteEdit(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('tnotedelask:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->askNoteDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('tnotedelok:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->deleteNote(self::context($bot, $tenant), (int) $id));
        // «✏️ ویرایش پاسخ‌هایم» — an admin corrects their own reply, and the customer's copy with it.
        $bot->onCallbackQueryData('tedits:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(TicketAdminScreen::class)->ownReplies(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('tedit:{id}', fn (Nutgram $bot, string $id) => app(TicketAdminScreen::class)->askEdit(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:cfgfile', fn (Nutgram $bot) => app(ConfigFileTemplateScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cfgfask:{field}', fn (Nutgram $bot, string $field) => app(ConfigFileTemplateScreen::class)->askField(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('admin:supportcfg', fn (Nutgram $bot) => app(SupportConfigScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:tickets', fn (Nutgram $bot) => app(TicketAdminScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:quiethours', fn (Nutgram $bot) => app(NotificationScreen::class)->quietHours(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('quiettoggle', fn (Nutgram $bot) => app(NotificationScreen::class)->toggleQuiet(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('quietset:{edge}', fn (Nutgram $bot, string $edge) => app(NotificationScreen::class)->askQuietHour(self::context($bot, $tenant), $edge));
        $bot->onCallbackQueryData('admin:audit', fn (Nutgram $bot) => app(AuditScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('audit:{filter}:{page}', fn (Nutgram $bot, string $filter, string $page) => app(AuditScreen::class)->index(self::context($bot, $tenant), (int) $page, $filter));
        $bot->onCallbackQueryData('admin:canned', fn (Nutgram $bot) => app(CannedReplyScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cannednew', fn (Nutgram $bot) => app(CannedReplyScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cannedv:{i}', fn (Nutgram $bot, string $i) => app(CannedReplyScreen::class)->view(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('cannededit:{i}:{field}', fn (Nutgram $bot, string $i, string $field) => app(CannedReplyScreen::class)->askEdit(self::context($bot, $tenant), (int) $i, $field));
        $bot->onCallbackQueryData('canneddelask:{i}', fn (Nutgram $bot, string $i) => app(CannedReplyScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('canneddel:{i}', fn (Nutgram $bot, string $i) => app(CannedReplyScreen::class)->delete(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('tcanpick:{id}', fn (Nutgram $bot, string $id) => app(CannedReplyScreen::class)->pick(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('tcanned:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(CannedReplyScreen::class)->send(self::context($bot, $tenant), (int) $id, (int) $i));
        $bot->onCallbackQueryData('atq:{filter}:{page}', fn (Nutgram $bot, string $filter, string $page) => app(TicketAdminScreen::class)->index(self::context($bot, $tenant), (int) $page, $filter));
        $bot->onCallbackQueryData('atpage:{page}', fn (Nutgram $bot, string $page) => app(TicketAdminScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('wallet:gift', fn (Nutgram $bot) => app(GiftCodeScreen::class)->redeemPrompt(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:gift', fn (Nutgram $bot) => app(GiftCodeScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('giftpage:{page}', fn (Nutgram $bot, string $page) => app(GiftCodeScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('giftnew', fn (Nutgram $bot) => app(GiftCodeScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('gift:{id}', fn (Nutgram $bot, string $id) => app(GiftCodeScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('gifttoggle:{id}', fn (Nutgram $bot, string $id) => app(GiftCodeScreen::class)->toggle(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('gset:{key}:{id}', fn (Nutgram $bot, string $key, string $id) => app(GiftCodeScreen::class)->askField(self::context($bot, $tenant), $key, (int) $id));
        $bot->onCallbackQueryData('giftdelask:{id}', fn (Nutgram $bot, string $id) => app(GiftCodeScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('giftdel:{id}', fn (Nutgram $bot, string $id) => app(GiftCodeScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:discounts', fn (Nutgram $bot) => app(DiscountScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('discpage:{page}', fn (Nutgram $bot, string $page) => app(DiscountScreen::class)->index(self::context($bot, $tenant), (int) $page));
        // The seller's own codes filtered (همه / فعال / غیرفعال / منقضی), the search, and the bot's own codes apart.
        $bot->onCallbackQueryData('discf:{filter}:{page}', fn (Nutgram $bot, string $filter, string $page) => app(DiscountScreen::class)->index(self::context($bot, $tenant), (int) $page, $filter));
        $bot->onCallbackQueryData('discfind', fn (Nutgram $bot) => app(DiscountScreen::class)->search(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('discauto', fn (Nutgram $bot) => app(DiscountScreen::class)->autoIndex(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('discautol:{source}:{page}', fn (Nutgram $bot, string $source, string $page) => app(DiscountScreen::class)->autoList(self::context($bot, $tenant), $source, (int) $page));
        $bot->onCallbackQueryData('disccleanask', fn (Nutgram $bot) => app(DiscountScreen::class)->confirmCleanup(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('discclean', fn (Nutgram $bot) => app(DiscountScreen::class)->cleanup(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:refund', fn (Nutgram $bot) => app(RefundScreen::class)->askTracking(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refundask:{orderId}', fn (Nutgram $bot, string $orderId) => app(RefundScreen::class)->confirm(self::context($bot, $tenant), (int) $orderId, false));
        $bot->onCallbackQueryData('refunddelask:{orderId}', fn (Nutgram $bot, string $orderId) => app(RefundScreen::class)->confirm(self::context($bot, $tenant), (int) $orderId, true));
        $bot->onCallbackQueryData('refund:{id}', fn (Nutgram $bot, string $id) => app(RefundScreen::class)->refund(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('refunddel:{id}', fn (Nutgram $bot, string $id) => app(RefundScreen::class)->refund(self::context($bot, $tenant), (int) $id, true));
        $bot->onCallbackQueryData('discnew', fn (Nutgram $bot) => app(DiscountScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:tptiers', fn (Nutgram $bot) => app(TopUpTierScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tpbrkadd:{kind}', fn (Nutgram $bot, string $kind) => app(TopUpTierScreen::class)->addStart(self::context($bot, $tenant), $kind));
        $bot->onCallbackQueryData('tpbrkdelask:{id}', fn (Nutgram $bot, string $id) => app(TopUpTierScreen::class)->deleteAsk(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('tpbrkdel:{id}', fn (Nutgram $bot, string $id) => app(TopUpTierScreen::class)->delete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('discglobal', fn (Nutgram $bot) => app(DiscountScreen::class)->askGlobal(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('discceiling', fn (Nutgram $bot) => app(DiscountScreen::class)->askCeiling(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('disctype:{t}', fn (Nutgram $bot, string $t) => app(DiscountScreen::class)->pickType(self::context($bot, $tenant), $t));
        // The wizard's last step: how many times ONE person may use the code. Named `discpu` so it
        // cannot be swallowed by `disc:{id}` — the literal has to differ before the colon.
        $bot->onCallbackQueryData('discpu:{n}', fn (Nutgram $bot, string $n) => app(DiscountScreen::class)->pickPerUser(self::context($bot, $tenant), (int) $n));
        $bot->onCallbackQueryData('disc:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('disctoggle:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->toggle(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('discdelask:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('discdel:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        // A used code is switched off or archived rather than deleted: its redemptions are its customers' history.
        $bot->onCallbackQueryData('discoff:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->switchOff(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('discarch:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->archive(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dset:{key}:{id}', fn (Nutgram $bot, string $key, string $id) => app(DiscountScreen::class)->askField(self::context($bot, $tenant), $key, (int) $id));
        $bot->onCallbackQueryData('dfirst:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->toggleFirstPurchaseOnly(self::context($bot, $tenant), (int) $id));
        // «⏳ تاریخ انقضا» — the column has always been enforced at redemption; nothing could set it.
        $bot->onCallbackQueryData('dexp:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->expiryPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dexpask:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->askExpiryDate(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dexpset:{id}:{days}', fn (Nutgram $bot, string $id, string $days) => app(DiscountScreen::class)->setExpiry(self::context($bot, $tenant), (int) $id, (int) $days));
        // «🟡 زمان شروع» — the other end of the same window, and the same story: `starts_at` has been
        // enforced at redemption by DiscountEntryScreen and OrderPricing since they were written,
        // and only the campaign wizard could ever write it.
        $bot->onCallbackQueryData('dstart:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->startPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dstartask:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->askStartDate(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dstartset:{id}:{days}', fn (Nutgram $bot, string $id, string $days) => app(DiscountScreen::class)->setStart(self::context($bot, $tenant), (int) $id, (int) $days));
        $bot->onCallbackQueryData('dscope:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->cycleScope(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dscopeset:{id}:{scope}', fn (Nutgram $bot, string $id, string $scope) => app(DiscountScreen::class)->setScope(self::context($bot, $tenant), (int) $id, $scope));
        $bot->onCallbackQueryData('dkind:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->cycleKind(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dplan:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->planPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dplanpg:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(DiscountScreen::class)->planPicker(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('dsetplan:{id}:{planId}', fn (Nutgram $bot, string $id, string $planId) => app(DiscountScreen::class)->setPlan(self::context($bot, $tenant), (int) $id, (int) $planId));
        $bot->onCallbackQueryData('dpanels:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->panelPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dsetpanels:{id}:{panelId}', fn (Nutgram $bot, string $id, string $panelId) => app(DiscountScreen::class)->togglePanel(self::context($bot, $tenant), (int) $id, (int) $panelId));
        $bot->onCallbackQueryData('dgrp:{id}', fn (Nutgram $bot, string $id) => app(DiscountScreen::class)->groupPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('dsetgrp:{id}:{groupId}', fn (Nutgram $bot, string $id, string $groupId) => app(DiscountScreen::class)->setGroup(self::context($bot, $tenant), (int) $id, (int) $groupId));
        $bot->onCallbackQueryData('admin:catalog', fn (Nutgram $bot) => app(AdminHubScreen::class)->catalog(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:vpn', fn (Nutgram $bot) => app(AdminHubScreen::class)->vpn(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:money', fn (Nutgram $bot) => app(AdminHubScreen::class)->money(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:tiers', fn (Nutgram $bot) => app(PriceTierScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tieradd', fn (Nutgram $bot) => app(PriceTierScreen::class)->addStart(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tiergrp:{id}', fn (Nutgram $bot, string $id) => app(PriceTierScreen::class)->pickGroup(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('tierpt:{type}', fn (Nutgram $bot, string $type) => app(PriceTierScreen::class)->pickPanelType(self::context($bot, $tenant), $type));
        $bot->onCallbackQueryData('tierdel:{id}', fn (Nutgram $bot, string $id) => app(PriceTierScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        // «📏 محدودهٔ سرویس دلخواه» — min/max volume and days a customer may build.
        $bot->onCallbackQueryData('cslimits', fn (Nutgram $bot) => app(CustomLimitsScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cslimset:{field}', fn (Nutgram $bot, string $field) => app(CustomLimitsScreen::class)->askLimit(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('cslimreset:{field}', fn (Nutgram $bot, string $field) => app(CustomLimitsScreen::class)->reset(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('cslimresetall', fn (Nutgram $bot) => app(CustomLimitsScreen::class)->confirmResetAll(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cslimresetallok', fn (Nutgram $bot) => app(CustomLimitsScreen::class)->resetAll(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('custom:start', fn (Nutgram $bot) => app(CustomServiceScreen::class)->start(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('customrand', fn (Nutgram $bot) => app(CustomServiceScreen::class)->randomName(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('customloc:{id}', fn (Nutgram $bot, string $id) => app(CustomServiceScreen::class)->confirm(self::context($bot, $tenant), (int) $id));
        // From a plan's location page: the wizard with that location already chosen.
        $bot->onCallbackQueryData('custom:loc:{id}', fn (Nutgram $bot, string $id) => app(CustomServiceScreen::class)->startAt(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        // «👥 تعداد کاربر» — the custom wizard's count step.
        $bot->onCallbackQueryData('customusr:{n}', fn (Nutgram $bot, string $n) => app(CustomServiceScreen::class)->chooseUsers(self::context($bot, $tenant), (int) $n))->whereNumber('n');
        // «🖥 سرورهای سرویس دلخواه» — which servers the custom build may land on.
        $bot->onCallbackQueryData('cspanels', fn (Nutgram $bot) => app(CustomServersScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cspanel:{id}', fn (Nutgram $bot, string $id) => app(CustomServersScreen::class)->toggle(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        // «👥 تعداد کاربر هنگام خرید» — the seller's settings, and the chooser on a plan's invoice.
        $bot->onCallbackQueryData('admin:usercount', fn (Nutgram $bot) => app(UserCountScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ucntcustom', fn (Nutgram $bot) => app(UserCountScreen::class)->toggle(self::context($bot, $tenant), 'custom'));
        $bot->onCallbackQueryData('ucntbuy', fn (Nutgram $bot) => app(UserCountScreen::class)->toggle(self::context($bot, $tenant), 'buy'));
        $bot->onCallbackQueryData('ucntplans:{page}', fn (Nutgram $bot, string $page) => app(UserCountScreen::class)->plans(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('ucntplan:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(UserCountScreen::class)->togglePlan(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id')->whereNumber('page');
        // «👥 کاربر اضافه بعد از خرید» — on every service, on the picked plans and categories, or off.
        $bot->onCallbackQueryData('ucntafter', fn (Nutgram $bot) => app(UserCountScreen::class)->after(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ucntafter:{mode}', fn (Nutgram $bot, string $mode) => app(UserCountScreen::class)->setAfter(self::context($bot, $tenant), $mode))->whereIn('mode', UserCount::AFTER_MODES);
        $bot->onCallbackQueryData('ucntap:{page}', fn (Nutgram $bot, string $page) => app(UserCountScreen::class)->afterPlans(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('ucntapt:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(UserCountScreen::class)->toggleAfterPlan(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id')->whereNumber('page');
        $bot->onCallbackQueryData('ucntac:{page}', fn (Nutgram $bot, string $page) => app(UserCountScreen::class)->afterCategories(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('ucntact:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(UserCountScreen::class)->toggleAfterCategory(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id')->whereNumber('page');
        $bot->onCallbackQueryData('ousers:{orderId}', fn (Nutgram $bot, string $orderId) => app(UserCountScreen::class)->pick(self::context($bot, $tenant), (int) $orderId))->whereNumber('orderId');
        $bot->onCallbackQueryData('ouset:{orderId}:{n}', fn (Nutgram $bot, string $orderId, string $n) => app(UserCountScreen::class)->set(self::context($bot, $tenant), (int) $orderId, (int) $n))->whereNumber('orderId')->whereNumber('n');
        $bot->onCallbackQueryData('admin:manual', fn (Nutgram $bot) => app(ManualSaleScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('manualnew', fn (Nutgram $bot) => app(ManualSaleScreen::class)->newProduct(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mnewcat:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->pickCategory(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('manualp:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('manualmore:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->more(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('manualshape:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->shape(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('manualadd:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->addConfigStart(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('manualbulk:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->bulkStart(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcfile:{id}', fn (Nutgram $bot, string $id) => app(ServiceScreen::class)->sendFile(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('repask:{id}', fn (Nutgram $bot, string $id) => app(ReplacementScreen::class)->offer(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('repgo:{id}', fn (Nutgram $bot, string $id) => app(ReplacementScreen::class)->askReason(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:replacements', fn (Nutgram $bot) => app(ReplacementScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('reppage:{page}', fn (Nutgram $bot, string $page) => app(ReplacementScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('rep:{id}', fn (Nutgram $bot, string $id) => app(ReplacementScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('repok:{id}', fn (Nutgram $bot, string $id) => app(ReplacementScreen::class)->approve(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('repnoask:{id}', fn (Nutgram $bot, string $id) => app(ReplacementScreen::class)->askNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('mstock:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(ManualSaleScreen::class)->stock(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('msold:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(ManualSaleScreen::class)->sold(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('msoldsend:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->resend(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('mitem:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->item(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('mset:{field}:{id}', fn (Nutgram $bot, string $field, string $id) => app(ManualSaleScreen::class)->askItemField(self::context($bot, $tenant), $field, (int) $id));
        $bot->onCallbackQueryData('mitemdelask:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->confirmItemDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('mitemdel:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->deleteItem(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('manualclear:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->clearUnsold(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('manualdelask:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('manualdel:{id}', fn (Nutgram $bot, string $id) => app(ManualSaleScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:cats', fn (Nutgram $bot) => app(CategoryScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('catnew', fn (Nutgram $bot) => app(CategoryScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('acat:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cattoggle:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->toggle(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catdelask:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catclone:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->clone(self::context($bot, $tenant), (int) $id));
        // Ordering among siblings. Named apart from `catmove:` (which re-parents) and from `cat:{id}`
        // so neither pattern can swallow it — Nutgram runs every handler whose pattern matches.
        $bot->onCallbackQueryData('catord:{dir}:{id}', fn (Nutgram $bot, string $dir, string $id) => app(CategoryScreen::class)->reorder(self::context($bot, $tenant), (int) $id, $dir));
        $bot->onCallbackQueryData('catsubask:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->askSubtitle(self::context($bot, $tenant), (int) $id));
        // «📄 متن بالای محصولات» — the paragraph above a category's list. `catintro…`, never `catdesc…`,
        // which is the plans' own description (CategoryDescriptionScreen).
        $bot->onCallbackQueryData('catintroask:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->askIntro(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catintrodelask:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->confirmClearIntro(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catintrodelok:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->clearIntro(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catnameask:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->askEdit(self::context($bot, $tenant), 'name', (int) $id));
        $bot->onCallbackQueryData('caticonask:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->askEdit(self::context($bot, $tenant), 'icon', (int) $id));
        $bot->onCallbackQueryData('catdurask:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->askEdit(self::context($bot, $tenant), 'dur', (int) $id));
        $bot->onCallbackQueryData('catdel:{id}', fn (Nutgram $bot, string $id) => app(CategoryScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        // «📝 توضیح همهٔ پلن‌ها» / «🗑 حذف توضیح همه» on the card. All under `catdesc…`, each name a
        // full word before its colon, so no one of them is a prefix the others' `{id}` could swallow.
        $bot->onCallbackQueryData('catdescask:{id}', fn (Nutgram $bot, string $id) => app(CategoryDescriptionScreen::class)->askText(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catdescok:{id}', fn (Nutgram $bot, string $id) => app(CategoryDescriptionScreen::class)->apply(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catdescno:{id}', fn (Nutgram $bot, string $id) => app(CategoryDescriptionScreen::class)->discard(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catdescclrask:{id}', fn (Nutgram $bot, string $id) => app(CategoryDescriptionScreen::class)->confirmClear(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('catdescclrok:{id}', fn (Nutgram $bot, string $id) => app(CategoryDescriptionScreen::class)->clear(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rgrp:{group}', fn (Nutgram $bot, string $group) => app(ResellerMenuScreen::class)->group(self::context($bot, $tenant), $group));
        $bot->onCallbackQueryData('admin:setup', fn (Nutgram $bot) => app(SetupScreen::class)->setup(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('setupdismiss', fn (Nutgram $bot) => app(SetupScreen::class)->dismissSetup(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:plans', fn (Nutgram $bot) => app(PlanScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('aplanpg:{page}', fn (Nutgram $bot, string $page) => app(PlanScreen::class)->index(self::context($bot, $tenant), (int) $page));
        // «🖥 سرور» on the plan list — named apart from `aplan:{id}` / `aplanpg:{page}` so neither swallows it.
        $bot->onCallbackQueryData('aplansrvs', fn (Nutgram $bot) => app(PlanScreen::class)->serverPicker(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('aplansrv:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->setServerFilter(self::context($bot, $tenant), (int) $id));
        // Section headings in list keyboards are buttons with nothing behind them; Telegram has no
        // other way to break a keyboard into groups. Answering the tap stops the client spinning.
        $bot->onCallbackQueryData('noop', fn (Nutgram $bot) => $bot->answerCallbackQuery());
        $bot->onCallbackQueryData('plannew', fn (Nutgram $bot) => app(PlanScreen::class)->create(self::context($bot, $tenant)));
        // «🪄 چند پلن با قیمت هر گیگ» — the same wizard in batch mode; PlanBatchScreen owns its own steps.
        $bot->onCallbackQueryData('planbatch', fn (Nutgram $bot) => app(PlanScreen::class)->create(self::context($bot, $tenant), batch: true));
        $bot->onCallbackQueryData('pbv:{gb}', fn (Nutgram $bot, string $gb) => app(PlanBatchScreen::class)->toggle(self::context($bot, $tenant), $gb));
        $bot->onCallbackQueryData('pbvok', fn (Nutgram $bot) => app(PlanBatchScreen::class)->volumesDone(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pbround', fn (Nutgram $bot) => app(PlanBatchScreen::class)->cycleRounding(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pbgo:{rate}:{rounding}', fn (Nutgram $bot, string $rate, string $rounding) => app(PlanBatchScreen::class)->create(self::context($bot, $tenant), (int) $rate, (int) $rounding))->whereNumber('rate')->whereNumber('rounding');
        $bot->onCallbackQueryData('plannewon:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->createOn(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('planlike:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->createLike(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        // One tap for the common answers of the plan wizard's typed steps (StepRenderer::CHOICES).
        $bot->onCallbackQueryData('planq:{step}:{value}', fn (Nutgram $bot, string $step, string $value) => app(PlanScreen::class)->quickAnswer(self::context($bot, $tenant), $step, $value))->whereAlpha('step')->whereAlphaNumeric('value');
        $bot->onCallbackQueryData('planpriceok:{price}', fn (Nutgram $bot, string $price) => app(PlanScreen::class)->confirmPrice(self::context($bot, $tenant), (int) $price))->whereNumber('price');
        $bot->onCallbackQueryData('plancatnew', fn (Nutgram $bot) => app(PlanScreen::class)->askNewCategory(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('plancatsug:{days}', fn (Nutgram $bot, string $days) => app(PlanScreen::class)->suggestedCategory(self::context($bot, $tenant), (int) $days))->whereNumber('days');
        $bot->onCallbackQueryData('planp:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->pickPanel(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planwloc:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->toggleWizardLocation(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planwlocall:{on}', fn (Nutgram $bot, string $on) => app(PlanScreen::class)->bulkWizardLocations(self::context($bot, $tenant), $on === '1'));
        $bot->onCallbackQueryData('planwmode', fn (Nutgram $bot) => app(PlanScreen::class)->fanOut(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('planwlocok', fn (Nutgram $bot) => app(PlanScreen::class)->locationsDone(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('plancat:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->pickCategory(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aplan:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planadv:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->advanced(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planfair:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->toggleFairUse(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planusers:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->toggleUsers(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('planhold:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->toggleHold(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planbulk:{mode}', fn (Nutgram $bot, string $mode) => app(PlanScreen::class)->bulkToggle(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('planbulkok:{mode}', fn (Nutgram $bot, string $mode) => app(PlanScreen::class)->bulkToggleApply(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('planprice:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->priceHistory(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planpreview:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->preview(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plantoggle:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->toggle(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pset:{key}:{id}', fn (Nutgram $bot, string $key, string $id) => app(PlanScreen::class)->askField(self::context($bot, $tenant), $key, (int) $id));
        // A plan's length in days or hours: the create wizard's unit step, and the edit field's
        // «⏱ به ساعت / 📅 به روز» switch.
        $bot->onCallbackQueryData('planunit:{unit}', fn (Nutgram $bot, string $unit) => app(PlanScreen::class)->pickDurationUnit(self::context($bot, $tenant), $unit));
        $bot->onCallbackQueryData('pdurunit:{unit}:{id}', fn (Nutgram $bot, string $unit, string $id) => app(PlanScreen::class)->durationUnit(self::context($bot, $tenant), $unit, (int) $id));
        $bot->onCallbackQueryData('planproto:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->protocols(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planprotot:{id}:{proto}', fn (Nutgram $bot, string $id, string $proto) => app(PlanScreen::class)->toggleProtocol(self::context($bot, $tenant), (int) $id, $proto));
        // Two callbacks per action, `…x` being the expanded (all-servers) view, so the screen keeps
        // the view the admin is in. Distinct names rather than an optional segment: `planloc:{id}`
        // would otherwise also match `planloc:{id}:all` and silently swallow the flag.
        $bot->onCallbackQueryData('planloc:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->locations(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planlocx:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->locations(self::context($bot, $tenant), (int) $id, showAll: true));
        $bot->onCallbackQueryData('planloctog:{id}:{locId}', fn (Nutgram $bot, string $id, string $locId) => app(PlanScreen::class)->toggleLocation(self::context($bot, $tenant), (int) $id, (int) $locId));
        $bot->onCallbackQueryData('planloctogx:{id}:{locId}', fn (Nutgram $bot, string $id, string $locId) => app(PlanScreen::class)->toggleLocation(self::context($bot, $tenant), (int) $id, (int) $locId, showAll: true));
        $bot->onCallbackQueryData('planlocbulk:{id}:{panelId}:{on}', fn (Nutgram $bot, string $id, string $panelId, string $on) => app(PlanScreen::class)->bulkLocations(self::context($bot, $tenant), (int) $id, (int) $panelId, $on === '1'));
        $bot->onCallbackQueryData('planbilling:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->toggleBilling(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('planclone:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->clone(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plandelask:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plandel:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        // «📨 متن تحویل» — a VPN plan's own activation message (PlanDeliveryTextScreen).
        $bot->onCallbackQueryData('pdtext:{id}', fn (Nutgram $bot, string $id) => app(PlanDeliveryTextScreen::class)->show(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pdtextset:{id}', fn (Nutgram $bot, string $id) => app(PlanDeliveryTextScreen::class)->askText(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pdtextdel:{id}', fn (Nutgram $bot, string $id) => app(PlanDeliveryTextScreen::class)->reset(self::context($bot, $tenant), (int) $id));
        // «📚 دکمهٔ کانال آموزش» — the link button under every delivered service (TutorialButtonScreen).
        $bot->onCallbackQueryData('admin:tutbtn', fn (Nutgram $bot) => app(TutorialButtonScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tutbtnurl', fn (Nutgram $bot) => app(TutorialButtonScreen::class)->askUrl(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tutbtnpick:{i}', fn (Nutgram $bot, string $i) => app(TutorialButtonScreen::class)->pick(self::context($bot, $tenant), (int) $i))->whereNumber('i');
        $bot->onCallbackQueryData('tutbtnlbl', fn (Nutgram $bot) => app(TutorialButtonScreen::class)->askLabel(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tutbtnlblok', fn (Nutgram $bot) => app(TutorialButtonScreen::class)->keepDefaultLabel(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tutbtnprev', fn (Nutgram $bot) => app(TutorialButtonScreen::class)->preview(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tutbtndelask', fn (Nutgram $bot) => app(TutorialButtonScreen::class)->confirmRemove(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('tutbtndelok', fn (Nutgram $bot) => app(TutorialButtonScreen::class)->remove(self::context($bot, $tenant)));
        // «👁 نمایش» on the plan card — public → hidden → reseller-only (PlanScreen::cycleVisibility).
        $bot->onCallbackQueryData('planvis:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->cycleVisibility(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        // «🔁 نوع ریست حجم» — the plan-card picker and the create wizard's callback step (PlanResetScreen).
        $bot->onCallbackQueryData('pdreset:{id}', fn (Nutgram $bot, string $id) => app(PlanResetScreen::class)->picker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pdresetset:{id}:{key}', fn (Nutgram $bot, string $id, string $key) => app(PlanResetScreen::class)->set(self::context($bot, $tenant), (int) $id, $key));
        $bot->onCallbackQueryData('pwreset:{key}', fn (Nutgram $bot, string $key) => app(PlanResetScreen::class)->wizardPick(self::context($bot, $tenant), $key));
        // «📂 تغییر دسته» — move an existing plan to another category (PlanCategoryScreen).
        $bot->onCallbackQueryData('plancatmv:{id}', fn (Nutgram $bot, string $id) => app(PlanCategoryScreen::class)->picker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plancatmvset:{id}:{cat}', fn (Nutgram $bot, string $id, string $cat) => app(PlanCategoryScreen::class)->move(self::context($bot, $tenant), (int) $id, (int) $cat));
        // «🎨 رنگ دکمه» — a plan's and a category's colour in the shop (CatalogColorScreen).
        $bot->onCallbackQueryData('pcolor:{id}', fn (Nutgram $bot, string $id) => app(CatalogColorScreen::class)->planPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pcolorset:{id}:{key}', fn (Nutgram $bot, string $id, string $key) => app(CatalogColorScreen::class)->setPlan(self::context($bot, $tenant), (int) $id, $key));
        $bot->onCallbackQueryData('catcolor:{id}', fn (Nutgram $bot, string $id) => app(CatalogColorScreen::class)->categoryPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('customcolor', fn (Nutgram $bot) => app(CatalogColorScreen::class)->customPicker(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('customcolorset:{key}', fn (Nutgram $bot, string $key) => app(CatalogColorScreen::class)->setCustom(self::context($bot, $tenant), $key))->whereAlpha('key');
        $bot->onCallbackQueryData('catcolorset:{id}:{key}', fn (Nutgram $bot, string $id, string $key) => app(CatalogColorScreen::class)->setCategory(self::context($bot, $tenant), (int) $id, $key));
        // «🗂 بلوک‌های اطلاعات» — FAQ/tip/warning/description/perk cards on a plan or a category (InfoBlockScreen).
        $bot->onCallbackQueryData('ibp:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->planList(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ibc:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->categoryList(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ibpnew:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->start(self::context($bot, $tenant), 'p', (int) $id));
        $bot->onCallbackQueryData('ibcnew:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->start(self::context($bot, $tenant), 'c', (int) $id));
        $bot->onCallbackQueryData('ibtype:{type}', fn (Nutgram $bot, string $type) => app(InfoBlockScreen::class)->pickType(self::context($bot, $tenant), $type));
        $bot->onCallbackQueryData('ibv:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->view(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ibet:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->askType(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ibsett:{id}:{type}', fn (Nutgram $bot, string $id, string $type) => app(InfoBlockScreen::class)->setType(self::context($bot, $tenant), (int) $id, $type));
        $bot->onCallbackQueryData('ibetitle:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->askField(self::context($bot, $tenant), 'title', (int) $id));
        $bot->onCallbackQueryData('ibebody:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->askField(self::context($bot, $tenant), 'body', (int) $id));
        $bot->onCallbackQueryData('ibup:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->move(self::context($bot, $tenant), (int) $id, 'up'));
        $bot->onCallbackQueryData('ibdown:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->move(self::context($bot, $tenant), (int) $id, 'down'));
        $bot->onCallbackQueryData('ibdelask:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ibdel:{id}', fn (Nutgram $bot, string $id) => app(InfoBlockScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:panels', fn (Nutgram $bot) => app(PanelScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('panelnew', fn (Nutgram $bot) => app(PanelScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('paneltype:{t}', fn (Nutgram $bot, string $t) => app(PanelScreen::class)->pickType(self::context($bot, $tenant), $t));
        // «کلید API» vs «نام کاربری و رمز» — only the panels that accept both ever show this.
        $bot->onCallbackQueryData('panelcred:{mode}', fn (Nutgram $bot, string $mode) => app(PanelScreen::class)->pickCredential(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('panelnamedef', fn (Nutgram $bot) => app(PanelScreen::class)->useSuggestedName(self::context($bot, $tenant)));
        // After a connection that failed in the add wizard: retry, correct one answer, skip the certificate, use a proxy.
        $bot->onCallbackQueryData('panelfix:{what}', fn (Nutgram $bot, string $what) => app(PanelScreen::class)->fixConnection(self::context($bot, $tenant), $what))->whereAlpha('what');
        $bot->onCallbackQueryData('apanel:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelsale:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->sale(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('apaneladv:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->advanced(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelautoloc:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleAutoLocations(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelautodet:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleAutoDetach(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelgrp:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->groupSettings(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelgrptog:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleGroup(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcsync:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->syncServices(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcsyncrm:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->syncRemoveConfirm(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('svcsyncgo:{id}:{action}', fn (Nutgram $bot, string $id, string $action) => app(NodeScreen::class)->syncApply(self::context($bot, $tenant), (int) $id, $action));
        $bot->onCallbackQueryData('paneltest:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->test(self::context($bot, $tenant), (int) $id));
        // «🔔 اعلان لحظه‌ای» — WGPanel's webhook (Services\WgPanelWebhooks).
        $bot->onCallbackQueryData('pwh:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->webhook(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pwhgo:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->webhookRegister(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pwhask:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->webhookAskOff(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pwhoff:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->webhookOff(self::context($bot, $tenant), (int) $id));
        // «🧹 مانده روی پنل» — services the bot deleted while the panel kept them (PanelLeftovers).
        $bot->onCallbackQueryData('plo:{id}', fn (Nutgram $bot, string $id) => app(PanelLeftoverScreen::class)->index(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plor:{id}', fn (Nutgram $bot, string $id) => app(PanelLeftoverScreen::class)->retry(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plora:{id}', fn (Nutgram $bot, string $id) => app(PanelLeftoverScreen::class)->retryAll(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plofask:{id}', fn (Nutgram $bot, string $id) => app(PanelLeftoverScreen::class)->confirmDismiss(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plof:{id}', fn (Nutgram $bot, string $id) => app(PanelLeftoverScreen::class)->dismiss(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('paneldisc:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->rediscover(self::context($bot, $tenant), (int) $id));
        // «🎨 نمایش برای مشتری» — the server's button colour and emoji (Support\PanelDisplay).
        $bot->onCallbackQueryData('paneldisp:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->display(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pdcolor:{color}:{id}', fn (Nutgram $bot, string $color, string $id) => app(PanelScreen::class)->setDisplayColor(self::context($bot, $tenant), $color, (int) $id));
        $bot->onCallbackQueryData('pdemoji:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->askDisplayEmoji(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pdemojinone:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->hideDisplayEmoji(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pdemojiclear:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->clearDisplayEmoji(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('peset:{field}:{id}', fn (Nutgram $bot, string $field, string $id) => app(PanelScreen::class)->askField(self::context($bot, $tenant), $field, (int) $id));
        // «panelon:{id}» / «paneloff:{id}» name the state asked for, so a second tap or an old card
        // cannot flip a panel back. An old card's bare «paneltoggle:{id}» changes nothing.
        $bot->onCallbackQueryData('panelon:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggle(self::context($bot, $tenant), (int) $id, 'on'))->whereNumber('id');
        $bot->onCallbackQueryData('paneloff:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggle(self::context($bot, $tenant), (int) $id, 'off'))->whereNumber('id');
        $bot->onCallbackQueryData('paneltoggle:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggle(self::context($bot, $tenant), (int) $id, null))->whereNumber('id');
        $bot->onCallbackQueryData('panelaud:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->cycleAudience(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelallib:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->inboundModes(self::context($bot, $tenant), (int) $id));
        // «📌 لوکیشن ثابت» and «👤 مثل کاربر الگو» — the seller's own placement for a whole panel.
        $bot->onCallbackQueryData('panelpin:{id}', fn (Nutgram $bot, string $id) => app(PanelPlacementScreen::class)->pinned(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('panelpinp:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(PanelPlacementScreen::class)->pinned(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id');
        $bot->onCallbackQueryData('panelpint:{id}:{loc}:{page}', fn (Nutgram $bot, string $id, string $loc, string $page) => app(PanelPlacementScreen::class)->togglePin(self::context($bot, $tenant), (int) $id, (int) $loc, (int) $page))->whereNumber('id');
        $bot->onCallbackQueryData('panelpinon:{id}', fn (Nutgram $bot, string $id) => app(PanelPlacementScreen::class)->pinOn(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('paneltpl:{id}', fn (Nutgram $bot, string $id) => app(PanelPlacementScreen::class)->template(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('paneltplset:{id}', fn (Nutgram $bot, string $id) => app(PanelPlacementScreen::class)->askTemplate(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('paneltplon:{id}', fn (Nutgram $bot, string $id) => app(PanelPlacementScreen::class)->templateOn(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('paneltplclearask:{id}', fn (Nutgram $bot, string $id) => app(PanelPlacementScreen::class)->confirmTemplateClear(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('paneltplclear:{id}', fn (Nutgram $bot, string $id) => app(PanelPlacementScreen::class)->clearTemplate(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('panelallibset:{id}:{mode}', fn (Nutgram $bot, string $id, string $mode) => app(PanelScreen::class)->setInboundMode(self::context($bot, $tenant), (int) $id, $mode));
        $bot->onCallbackQueryData('panelverify:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleVerifyTls(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelhostclear:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->clearHost(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelproxyclear:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->clearProxy(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelshop:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleShopVisible(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('notice:{target}', function (Nutgram $bot) use ($tenant) {
            $target = NoticeAction::target((string) ($bot->callbackQuery()?->data ?? ''));

            if ($target === null) {
                $bot->answerCallbackQuery();

                return;
            }

            // Inside a reseller bot, the owner's customer/service screens become the reseller's own.
            $target = NoticeAction::forTenant($target, $tenant);

            // Falls back to answering the tap rather than doing nothing visible, so a notification
            // whose anchor could not be posted does not look like a dead button.
            // Worded for EITHER reader. This handler was built for admin alerts and said «از منوی
            // مدیریت باز کنید», but it now carries customer buttons too — the ones on a discount
            // offer — and a customer has no admin menu to open anything from.
            if (! SyntheticTap::open($bot, $target)) {
                $bot->answerCallbackQuery(text: 'باز کردن این صفحه ممکن نشد؛ لطفاً از منوی ربات باز کنید.', show_alert: true);
            }
        });

        $bot->onCallbackQueryData('paneltrial:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleTrial(self::context($bot, $tenant), (int) $id));
        // «سهمیهٔ فروش» — the panel's own sellable-volume ceiling and its meter. Named apart from one
        // another rather than sharing a prefix: `panelquota:{id}` would otherwise swallow the reset
        // and clear taps, since Nutgram runs EVERY matching handler and `{id}` casts «qreset» to 0.
        $bot->onCallbackQueryData('panelquota:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->quota(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelqclear:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->clearQuota(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelqresetask:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->confirmQuotaReset(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelqreset:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->resetQuota(self::context($bot, $tenant), (int) $id));
        // What a renewal DOES, per panel — the list and the choice. See App\Support\RenewMode.
        $bot->onCallbackQueryData('panelrenew:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->renewModes(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelrenewset:{id}:{mode}', fn (Nutgram $bot, string $id, string $mode) => app(PanelScreen::class)->setRenewMode(self::context($bot, $tenant), (int) $id, $mode));
        // Per-panel policies: «📱 محدودیت دستگاه» (3x-ui, DeviceMode) and «🗓 تمدید رزروی» (PasarGuard,
        // NextPlanRenewal). Distinct prefixes — `paneldev:{id}` must not swallow `paneldevset:…`.
        $bot->onCallbackQueryData('paneldev:{id}', fn (Nutgram $bot, string $id) => app(PanelPolicyScreen::class)->deviceModes(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('paneldevset:{id}:{mode}', fn (Nutgram $bot, string $id, string $mode) => app(PanelPolicyScreen::class)->setDeviceMode(self::context($bot, $tenant), (int) $id, $mode))->whereNumber('id');
        $bot->onCallbackQueryData('panelnext:{id}', fn (Nutgram $bot, string $id) => app(PanelPolicyScreen::class)->nextPlan(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('panelnextset:{id}:{mode}', fn (Nutgram $bot, string $id, string $mode) => app(PanelPolicyScreen::class)->setNextPlan(self::context($bot, $tenant), (int) $id, $mode))->whereNumber('id');
        $bot->onCallbackQueryData('asvcnpask:{id}', fn (Nutgram $bot, string $id) => app(PanelPolicyScreen::class)->cancelReservationAsk(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('asvcnpok:{id}', fn (Nutgram $bot, string $id) => app(PanelPolicyScreen::class)->cancelReservation(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('panelxgb:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleTopUp(self::context($bot, $tenant), (int) $id, 'sell_extra_gb'));
        $bot->onCallbackQueryData('panelxday:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleTopUp(self::context($bot, $tenant), (int) $id, 'sell_extra_days'));
        $bot->onCallbackQueryData('panelcustom:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleCustom(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('panelnorenew:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleAction(self::context($bot, $tenant), (int) $id, 'no_renew'));
        $bot->onCallbackQueryData('panelmovein:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleAction(self::context($bot, $tenant), (int) $id, 'no_move_in'));
        $bot->onCallbackQueryData('panelmoveout:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleAction(self::context($bot, $tenant), (int) $id, 'no_move_out'));
        // «🔀 قوانین انتقال» — see PanelTransferScreen. Every callback is `ptr…`, each name distinct so
        // no `{param}` pattern swallows another.
        $bot->onCallbackQueryData('ptrlist:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->index(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ptrlistp:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(PanelTransferScreen::class)->index(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('ptrnew:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->create(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ptrpick:{id}:{to}', fn (Nutgram $bot, string $id, string $to) => app(PanelTransferScreen::class)->pickTarget(self::context($bot, $tenant), (int) $id, (int) $to));
        $bot->onCallbackQueryData('ptrallow:{id}:{to}:{a}', fn (Nutgram $bot, string $id, string $to, string $a) => app(PanelTransferScreen::class)->pickAllowed(self::context($bot, $tenant), (int) $id, (int) $to, $a === '1'));
        $bot->onCallbackQueryData('ptrvskip', fn (Nutgram $bot) => app(PanelTransferScreen::class)->skipVolume(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ptrtskip', fn (Nutgram $bot) => app(PanelTransferScreen::class)->skipTime(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ptrview:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ptrtog:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->toggle(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ptredv:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->askRatio(self::context($bot, $tenant), (int) $id, 'v'));
        $bot->onCallbackQueryData('ptredt:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->askRatio(self::context($bot, $tenant), (int) $id, 't'));
        $bot->onCallbackQueryData('ptrclrv:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->clearRatio(self::context($bot, $tenant), (int) $id, 'v'));
        $bot->onCallbackQueryData('ptrclrt:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->clearRatio(self::context($bot, $tenant), (int) $id, 't'));
        $bot->onCallbackQueryData('ptrdelask:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ptrdel:{id}', fn (Nutgram $bot, string $id) => app(PanelTransferScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('panelsub:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleDelivery(self::context($bot, $tenant), (int) $id, 'send_sub'));
        $bot->onCallbackQueryData('panelcfg:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleDelivery(self::context($bot, $tenant), (int) $id, 'send_config'));
        $bot->onCallbackQueryData('panellocp:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(NodeScreen::class)->index(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('panelloc:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->index(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aloc:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('loctoggle:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->toggleSale(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('locname:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->askName(self::context($bot, $tenant), (int) $id));
        // «🔐 Vision» per inbound: the screen, the auto/on/off pick, and the confirmed pass over the
        // clients already on it.
        $bot->onCallbackQueryData('locvision:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->vision(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('locvisset:{id}:{mode}', fn (Nutgram $bot, string $id, string $mode) => app(NodeScreen::class)->setVision(self::context($bot, $tenant), (int) $id, $mode))->whereNumber('id');
        $bot->onCallbackQueryData('locvisold:{id}:{on}', fn (Nutgram $bot, string $id, string $on) => app(NodeScreen::class)->confirmVisionOld(self::context($bot, $tenant), (int) $id, $on === '1'))->whereNumber('id');
        $bot->onCallbackQueryData('locvisoldok:{id}:{on}', fn (Nutgram $bot, string $id, string $on) => app(NodeScreen::class)->applyVisionOld(self::context($bot, $tenant), (int) $id, $on === '1'))->whereNumber('id');
        $bot->onCallbackQueryData('nodenew:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->create(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('nodeproto:{proto}', fn (Nutgram $bot, string $proto) => app(NodeScreen::class)->saveProtocol(self::context($bot, $tenant), $proto));
        $bot->onCallbackQueryData('nodefield:{field}:{id}', fn (Nutgram $bot, string $field, string $id) => app(NodeScreen::class)->askField(self::context($bot, $tenant), $field, (int) $id));
        $bot->onCallbackQueryData('nodeeditproto:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->protocolPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('nodesetproto:{id}:{proto}', fn (Nutgram $bot, string $id, string $proto) => app(NodeScreen::class)->setProtocol(self::context($bot, $tenant), (int) $id, $proto));
        $bot->onCallbackQueryData('nodeplansp:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(NodeScreen::class)->plans(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('nodeplans:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->plans(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('nodeplantogp:{id}:{planId}:{page}', fn (Nutgram $bot, string $id, string $planId, string $page) => app(NodeScreen::class)->togglePlan(self::context($bot, $tenant), (int) $id, (int) $planId, (int) $page));
        $bot->onCallbackQueryData('nodeplantog:{id}:{planId}', fn (Nutgram $bot, string $id, string $planId) => app(NodeScreen::class)->togglePlan(self::context($bot, $tenant), (int) $id, (int) $planId));
        // «✅ همهٔ پلن‌ها» / «⬜️ هیچ‌کدام» on the same picker; the second asks first.
        $bot->onCallbackQueryData('nodeplanall:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(NodeScreen::class)->confirmAttachAll(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id');
        $bot->onCallbackQueryData('nodeplanallok:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(NodeScreen::class)->attachAllPlans(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id');
        $bot->onCallbackQueryData('nodeplansrv:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(NodeScreen::class)->confirmAttachAll(self::context($bot, $tenant), (int) $id, (int) $page, true))->whereNumber('id');
        $bot->onCallbackQueryData('nodeplansrvok:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(NodeScreen::class)->attachAllPlans(self::context($bot, $tenant), (int) $id, (int) $page, true))->whereNumber('id');
        $bot->onCallbackQueryData('nodeplannoneask:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(NodeScreen::class)->confirmDetachAll(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id');
        $bot->onCallbackQueryData('nodeplannone:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(NodeScreen::class)->detachAllPlans(self::context($bot, $tenant), (int) $id, (int) $page))->whereNumber('id');
        $bot->onCallbackQueryData('nodesale:{id}:{state}', fn (Nutgram $bot, string $id, string $state) => app(NodeScreen::class)->bulkSale(self::context($bot, $tenant), (int) $id, (bool) $state));
        $bot->onCallbackQueryData('nodetest:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->test(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('nodedelask:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('nodedel:{id}', fn (Nutgram $bot, string $id) => app(NodeScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('paneldelask:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('paneldel:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        // «+ محصولات» / «+ سفارش‌ها»: the same delete, sweeping what the panel leaves behind.
        $bot->onCallbackQueryData('paneldelx:{id}:{mode}', fn (Nutgram $bot, string $id, string $mode) => app(PanelScreen::class)->deleteWith(self::context($bot, $tenant), (int) $id, $mode));
        // «⚠️ حذف بدون انتقال سرویس‌ها»: the screen (and its notify toggle), then the delete itself.
        $bot->onCallbackQueryData('paneldelf:{id}:{notify}', fn (Nutgram $bot, string $id, string $notify) => app(PanelScreen::class)->forceConfirm(self::context($bot, $tenant), (int) $id, $notify === '1'));
        $bot->onCallbackQueryData('paneldelfx:{id}:{mode}:{notify}', fn (Nutgram $bot, string $id, string $mode, string $notify) => app(PanelScreen::class)->forceDelete(self::context($bot, $tenant), (int) $id, $mode, $notify === '1'));
        $bot->onCallbackQueryData('admin:growth', fn (Nutgram $bot) => app(AdminHubScreen::class)->growth(self::context($bot, $tenant)));
        // «🎁 هدیه عضویت» — the customer's claim, and the seller's settings (Support\JoinGift).
        $bot->onCallbackQueryData('menu:joingift', fn (Nutgram $bot) => app(JoinGiftScreen::class)->claim(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:joingift', fn (Nutgram $bot) => app(JoinGiftScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('jgtoggle', fn (Nutgram $bot) => app(JoinGiftScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('jgtype', fn (Nutgram $bot) => app(JoinGiftScreen::class)->types(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('jgtypeset:{type}', fn (Nutgram $bot, string $type) => app(JoinGiftScreen::class)->setType(self::context($bot, $tenant), $type));
        $bot->onCallbackQueryData('jgamount', fn (Nutgram $bot) => app(JoinGiftScreen::class)->askAmount(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('jgdays', fn (Nutgram $bot) => app(JoinGiftScreen::class)->askDays(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('jgnew', fn (Nutgram $bot) => app(JoinGiftScreen::class)->toggleNewOnly(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('jgresetask', fn (Nutgram $bot) => app(JoinGiftScreen::class)->confirmReset(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('jgresetok', fn (Nutgram $bot) => app(JoinGiftScreen::class)->reset(self::context($bot, $tenant)));

        // Notifications & alerts control centre (batch of small notification features).
        $bot->onCallbackQueryData('admin:notifications', fn (Nutgram $bot) => app(NotificationScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:notifythresholds', fn (Nutgram $bot) => app(NotificationScreen::class)->thresholds(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('nfset:{key}', fn (Nutgram $bot, string $key) => app(NotificationScreen::class)->askThreshold(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('admin:maintenance', fn (Nutgram $bot) => app(MaintenanceScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mtnew', fn (Nutgram $bot) => app(MaintenanceScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mtclear', fn (Nutgram $bot) => app(MaintenanceScreen::class)->clear(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:people', fn (Nutgram $bot) => app(AdminHubScreen::class)->people(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:users', fn (Nutgram $bot) => app(UserAdminScreen::class)->index(self::context($bot, $tenant)));
        // «✉️ پیام مستقیم به کاربر» — offered from the support desk and the user list, so it carries
        // where «لغو» should return to.
        $bot->onCallbackQueryData('audm:{origin}', fn (Nutgram $bot, string $origin) => app(UserAdminScreen::class)->askDirect(self::context($bot, $tenant), $origin));
        $bot->onCallbackQueryData('ausearch', fn (Nutgram $bot) => app(UserAdminScreen::class)->search(self::context($bot, $tenant)));
        // One customer's service, from the operator's side: what plan it came from, and the volume
        // and days an operator can hand over or take back by hand.
        $bot->onCallbackQueryData('asvc:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('asvcsend:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->resend(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('asvcvol:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->volume(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('asvcvolset:{id}:{dir}:{amount}', fn (Nutgram $bot, string $id, string $dir, string $amount) => app(AdminServiceScreen::class)->changeVolume(self::context($bot, $tenant), (int) $id, $dir, $amount));
        $bot->onCallbackQueryData('asvcvolask:{id}:{dir}', fn (Nutgram $bot, string $id, string $dir) => app(AdminServiceScreen::class)->askVolume(self::context($bot, $tenant), (int) $id, $dir));
        $bot->onCallbackQueryData('asvctime:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->time(self::context($bot, $tenant), (int) $id));
        // «👥 تعداد کاربر» on one service — set outright, via the panel's setIpLimit, audited.
        $bot->onCallbackQueryData('asvcusers:{id}', fn (Nutgram $bot, string $id) => app(UserCountScreen::class)->askService(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        // «تمدید سرویس» from the admin side — the real renewal path, not two manual adjustments.
        $bot->onCallbackQueryData('asvcrenew:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->confirmRenew(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('asvcdelok:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->destroy(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('asvcdelforce:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->destroy(self::context($bot, $tenant), (int) $id, force: true));
        $bot->onCallbackQueryData('asvcdelask:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('asvcrefok:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->refundAndDelete(self::context($bot, $tenant), (int) $id, false));
        $bot->onCallbackQueryData('asvcreffull:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->refundAndDelete(self::context($bot, $tenant), (int) $id, true));
        $bot->onCallbackQueryData('asvcref:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->refundOptions(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('asvcrenewgo:{id}', fn (Nutgram $bot, string $id) => app(AdminServiceScreen::class)->renew(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('asvctimeset:{id}:{dir}:{amount}', fn (Nutgram $bot, string $id, string $dir, string $amount) => app(AdminServiceScreen::class)->changeTime(self::context($bot, $tenant), (int) $id, $dir, $amount));
        $bot->onCallbackQueryData('asvctimeask:{id}:{dir}', fn (Nutgram $bot, string $id, string $dir) => app(AdminServiceScreen::class)->askTime(self::context($bot, $tenant), (int) $id, $dir));
        $bot->onCallbackQueryData('ausmode:{mode}', fn (Nutgram $bot, string $mode) => app(UserAdminScreen::class)->list(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('ausmodep:{mode}:{page}', fn (Nutgram $bot, string $mode, string $page) => app(UserAdminScreen::class)->list(self::context($bot, $tenant), $mode, (int) $page));
        $bot->onCallbackQueryData('auser:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aussvc:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->services(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aussvcp:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(UserAdminScreen::class)->services(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('auswal:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->askWallet(self::context($bot, $tenant), (int) $id));
        // «گردش کیف پول» — the ledger behind the balance, for the admin looking at this customer.
        $bot->onCallbackQueryData('auswlog:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->walletLog(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('auswlogp:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(UserAdminScreen::class)->walletLog(self::context($bot, $tenant), (int) $id, (int) $page));
        // «🗑 صفر کردن کیف پول»: the confirmation, then the zero — carrying the balance the admin
        // confirmed and whether the customer is told (UserAdminScreen::askZeroWallet).
        $bot->onCallbackQueryData('auszeroask:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->askZeroWallet(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('auszerodo:{id}:{bal}:{n}', fn (Nutgram $bot, string $id, string $bal, string $n) => app(UserAdminScreen::class)->zeroWalletConfirmed(self::context($bot, $tenant), (int) $id, (int) $bal, $n === '1'))->whereNumber('id')->whereNumber('bal');
        $bot->onCallbackQueryData('ausgrp:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->groupPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aussetgrp:{id}:{gid}', fn (Nutgram $bot, string $id, string $gid) => app(UserAdminScreen::class)->setGroup(self::context($bot, $tenant), (int) $id, (int) $gid));
        $bot->onCallbackQueryData('ausnote:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->askNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ausmsg:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->askMessage(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ausban:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->toggleBan(self::context($bot, $tenant), (int) $id));
        // The state the button asked for, so a stale card cannot undo another admin's ban (or unban).
        $bot->onCallbackQueryData('ausbanset:{id}:{v}', fn (Nutgram $bot, string $id, string $v) => app(UserAdminScreen::class)->toggleBan(self::context($bot, $tenant), (int) $id, $v === '1'))->whereNumber('id');
        $bot->onCallbackQueryData('ausbonus:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->bonus(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ausbonusadd:{id}:{n}', fn (Nutgram $bot, string $id, string $n) => app(UserAdminScreen::class)->changeBonus(self::context($bot, $tenant), (int) $id, (int) $n));
        $bot->onCallbackQueryData('aushidegw:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->toggleHiddenGateways(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ausbioask:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->askClearBiometric(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('ausbiodo:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->clearBiometricConfirmed(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('ausjoinex:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->toggleJoinExempt(self::context($bot, $tenant), (int) $id));
        // «⭐ کاربر قابل اعتماد» — the per-customer mark, and the shop's rules for what it opens.
        // «🧾 گزارش خرید» for one customer, from their page in the admin area.
        $bot->onCallbackQueryData('ausrep:{id}', fn (Nutgram $bot, string $id) => app(PurchaseReportScreen::class)->adminMenu(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ausrepp:{id}:{preset}', fn (Nutgram $bot, string $id, string $preset) => app(PurchaseReportScreen::class)->adminPreset(self::context($bot, $tenant), (int) $id, $preset));
        $bot->onCallbackQueryData('ausrepc:{id}', fn (Nutgram $bot, string $id) => app(PurchaseReportScreen::class)->adminAskFrom(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ausrept:{id}', fn (Nutgram $bot, string $id) => app(PurchaseReportScreen::class)->adminToToday(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ausrepv:{id}:{from}:{to}:{page}', fn (Nutgram $bot, string $id, string $from, string $to, string $page) => app(PurchaseReportScreen::class)->adminView(self::context($bot, $tenant), (int) $id, $from, $to, (int) $page));
        $bot->onCallbackQueryData('ausrepd:{id}:{from}:{to}', fn (Nutgram $bot, string $id, string $from, string $to) => app(PurchaseReportScreen::class)->adminFile(self::context($bot, $tenant), (int) $id, $from, $to));
        $bot->onCallbackQueryData('austrust:{id}', fn (Nutgram $bot, string $id) => app(UserAdminScreen::class)->toggleTrusted(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:paytrust', fn (Nutgram $bot) => app(TrustedPaymentScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('paytrustrail:{rail}', fn (Nutgram $bot, string $rail) => app(TrustedPaymentScreen::class)->toggleRail(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('paytrustn', fn (Nutgram $bot) => app(TrustedPaymentScreen::class)->askAutoAfter(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('paytrustlist', fn (Nutgram $bot) => app(TrustedPaymentScreen::class)->list(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('paytrustlistp:{page}', fn (Nutgram $bot, string $page) => app(TrustedPaymentScreen::class)->list(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('paytrustrmask:{id}', fn (Nutgram $bot, string $id) => app(TrustedPaymentScreen::class)->confirmRemove(self::context($bot, $tenant), (int) $id));
        // «🧹 حذف خودکار پیام‌های پرداخت».
        $bot->onCallbackQueryData('admin:paymsg', fn (Nutgram $bot) => app(PaymentMessageScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('paymsgtoggle', fn (Nutgram $bot) => app(PaymentMessageScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('paymsghours', fn (Nutgram $bot) => app(PaymentMessageScreen::class)->askHours(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:xferlim', fn (Nutgram $bot) => app(TransferLimitScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('xferlimtog', fn (Nutgram $bot) => app(TransferLimitScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('xferlimcap', fn (Nutgram $bot) => app(TransferLimitScreen::class)->askCap(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('xferlimpool', fn (Nutgram $bot) => app(TransferLimitScreen::class)->askPool(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('paytrustrmok:{id}', fn (Nutgram $bot, string $id) => app(TrustedPaymentScreen::class)->remove(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:finance', fn (Nutgram $bot) => app(AdminHubScreen::class)->finance(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:storeconsole', fn (Nutgram $bot) => app(StoreConsoleScreen::class)->show(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('storekey', fn (Nutgram $bot) => app(StoreConsoleScreen::class)->issue(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:config', fn (Nutgram $bot) => app(AdminHubScreen::class)->config(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:look', fn (Nutgram $bot) => app(AdminHubScreen::class)->look(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:tools', fn (Nutgram $bot) => app(AdminHubScreen::class)->tools(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:find', fn (Nutgram $bot) => app(AdminSearchScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:core', fn (Nutgram $bot) => app(SettingsScreen::class)->core(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:access', fn (Nutgram $bot) => app(SettingsScreen::class)->access(self::context($bot, $tenant)));
        // «📱 احراز شماره»: the per-section phone requirement.
        $bot->onCallbackQueryData('phonegate', fn (Nutgram $bot) => app(PhoneGateScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('phonegt:{section}', fn (Nutgram $bot, string $section) => app(PhoneGateScreen::class)->toggle(self::context($bot, $tenant), $section))->whereAlpha('section');
        $bot->onCallbackQueryData('admin:features', fn (Nutgram $bot) => app(SettingsScreen::class)->features(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:menulayout', fn (Nutgram $bot) => app(MainMenuScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mlbtn:{id}', fn (Nutgram $bot, string $id) => app(MainMenuScreen::class)->button(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('mlmove:{id}:{direction}', fn (Nutgram $bot, string $id, string $direction) => app(MainMenuScreen::class)->move(self::context($bot, $tenant), $id, $direction));
        $bot->onCallbackQueryData('mlrow:{id}', fn (Nutgram $bot, string $id) => app(MainMenuScreen::class)->toggleRow(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('mlstyle:{id}:{style}', fn (Nutgram $bot, string $id, string $style) => app(MainMenuScreen::class)->setStyle(self::context($bot, $tenant), $id, $style));
        $bot->onCallbackQueryData('mlapp', fn (Nutgram $bot) => app(MainMenuScreen::class)->toggleApp(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mltoggle:{id}', fn (Nutgram $bot, string $id) => app(MainMenuScreen::class)->toggleVisible(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('mlshortcuts', fn (Nutgram $bot) => app(MainMenuScreen::class)->shortcuts(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mlreply', fn (Nutgram $bot) => app(MainMenuScreen::class)->toggleReplyMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mlreplycompact', fn (Nutgram $bot) => app(MainMenuScreen::class)->toggleCompactReplyMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mlresetask', fn (Nutgram $bot) => app(MainMenuScreen::class)->confirmReset(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mlresetok', fn (Nutgram $bot) => app(MainMenuScreen::class)->reset(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:payments', fn (Nutgram $bot) => app(SettingsScreen::class)->payments(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:railadd', fn (Nutgram $bot) => app(SettingsScreen::class)->addRail(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('payrail:{rail}', fn (Nutgram $bot, string $rail) => app(SettingsScreen::class)->rail(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('admin:payrules', fn (Nutgram $bot) => app(SettingsScreen::class)->payRules(self::context($bot, $tenant)));
        // «🧩 پرداخت ترکیبی» — on/off and the rails that may pay the shortfall.
        $bot->onCallbackQueryData('admin:hybrid', fn (Nutgram $bot) => app(HybridPayScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('hybridrail:{rail}', fn (Nutgram $bot, string $rail) => app(HybridPayScreen::class)->toggleRail(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('hybridall', fn (Nutgram $bot) => app(HybridPayScreen::class)->all(self::context($bot, $tenant)));
        // «📏 حداقل و حداکثر مبلغ» — per rail, per customer group. See RailLimitsScreen.
        $bot->onCallbackQueryData('admin:raillimits', fn (Nutgram $bot) => app(RailLimitsScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rlimview:{rail}', fn (Nutgram $bot, string $rail) => app(RailLimitsScreen::class)->view(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('rlimadd:{rail}', fn (Nutgram $bot, string $rail) => app(RailLimitsScreen::class)->addGroup(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('rlimset:{rail}:{key}', fn (Nutgram $bot, string $rail, string $key) => app(RailLimitsScreen::class)->start(self::context($bot, $tenant), $rail, $key));
        $bot->onCallbackQueryData('rlimskipmin', fn (Nutgram $bot) => app(RailLimitsScreen::class)->skipMin(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rlimskipmax', fn (Nutgram $bot) => app(RailLimitsScreen::class)->skipMax(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rlimdelask:{rail}:{key}', fn (Nutgram $bot, string $rail, string $key) => app(RailLimitsScreen::class)->deleteAsk(self::context($bot, $tenant), $rail, $key));
        $bot->onCallbackQueryData('rlimdelok:{rail}:{key}', fn (Nutgram $bot, string $rail, string $key) => app(RailLimitsScreen::class)->delete(self::context($bot, $tenant), $rail, $key));
        $bot->onCallbackQueryData('admin:cashback', fn (Nutgram $bot) => app(CashbackScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cbnew', fn (Nutgram $bot) => app(CashbackScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cb:{id}', fn (Nutgram $bot, string $id) => app(CashbackScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cbset:{field}:{id}', fn (Nutgram $bot, string $field, string $id) => app(CashbackScreen::class)->edit(self::context($bot, $tenant), $field, (int) $id));
        $bot->onCallbackQueryData('cbrails', fn (Nutgram $bot) => app(CashbackScreen::class)->moreRails(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cbq:{field}', fn (Nutgram $bot, string $field) => app(CashbackScreen::class)->quick(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('cbrail:{rail}', fn (Nutgram $bot, string $rail) => app(CashbackScreen::class)->pickRail(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('cbtype:{type}', fn (Nutgram $bot, string $type) => app(CashbackScreen::class)->pickType(self::context($bot, $tenant), $type));
        $bot->onCallbackQueryData('cbtoggle:{id}', fn (Nutgram $bot, string $id) => app(CashbackScreen::class)->toggle(self::context($bot, $tenant), (int) $id));
        // «شامل: شارژ کیف پول / خرید سرویس / هر دو» — what this rule pays on.
        $bot->onCallbackQueryData('cbscope:{id}', fn (Nutgram $bot, string $id) => app(CashbackScreen::class)->cycleScope(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cbdelask:{id}', fn (Nutgram $bot, string $id) => app(CashbackScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cbdel:{id}', fn (Nutgram $bot, string $id) => app(CashbackScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('admin:channels', fn (Nutgram $bot) => app(ChannelScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('chadd', fn (Nutgram $bot) => app(ChannelScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('chdelask:{idx}', fn (Nutgram $bot, string $idx) => app(ChannelScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $idx));
        $bot->onCallbackQueryData('chdel:{idx}', fn (Nutgram $bot, string $idx) => app(ChannelScreen::class)->delete(self::context($bot, $tenant), (int) $idx));
        // Private channels/groups for force-join, and WHEN membership is asked (Support\RequiredChannels).
        $bot->onCallbackQueryData('chgate', fn (Nutgram $bot) => app(ChannelScreen::class)->toggleMode(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('chaddpriv', fn (Nutgram $bot) => app(ChannelScreen::class)->createPrivate(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('chprivauto', fn (Nutgram $bot) => app(ChannelScreen::class)->autoInvite(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('chpv:{idx}', fn (Nutgram $bot, string $idx) => app(ChannelScreen::class)->viewPrivate(self::context($bot, $tenant), (int) $idx));
        $bot->onCallbackQueryData('chpinv:{idx}', fn (Nutgram $bot, string $idx) => app(ChannelScreen::class)->askPrivateInvite(self::context($bot, $tenant), (int) $idx));
        $bot->onCallbackQueryData('chpauto:{idx}', fn (Nutgram $bot, string $idx) => app(ChannelScreen::class)->autoPrivateInvite(self::context($bot, $tenant), (int) $idx));
        $bot->onCallbackQueryData('chpdelask:{idx}', fn (Nutgram $bot, string $idx) => app(ChannelScreen::class)->confirmDeletePrivate(self::context($bot, $tenant), (int) $idx));
        $bot->onCallbackQueryData('chpdel:{id}', fn (Nutgram $bot, string $id) => app(ChannelScreen::class)->deletePrivate(self::context($bot, $tenant), (int) $id));
        // «📜 قوانین ربات» — the terms a customer accepts before using the shop (Support\ShopRules).
        $bot->onCallbackQueryData('admin:rules', fn (Nutgram $bot) => app(RulesScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rulesedit', fn (Nutgram $bot) => app(RulesScreen::class)->askText(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rulestoggle', fn (Nutgram $bot) => app(RulesScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rulesreaccept', fn (Nutgram $bot) => app(RulesScreen::class)->toggleReaccept(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rulesview', fn (Nutgram $bot) => app(RulesScreen::class)->preview(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rulesbumpask', fn (Nutgram $bot) => app(RulesScreen::class)->confirmBump(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rulesbumpok', fn (Nutgram $bot) => app(RulesScreen::class)->bump(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rulesdelask', fn (Nutgram $bot) => app(RulesScreen::class)->confirmDelete(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rulesdelok', fn (Nutgram $bot) => app(RulesScreen::class)->delete(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:admins', fn (Nutgram $bot) => app(AdminTeamScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admadd', fn (Nutgram $bot) => app(AdminTeamScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admdelask:{id}', fn (Nutgram $bot, string $id) => app(AdminTeamScreen::class)->confirmRemove(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('admdel:{id}', fn (Nutgram $bot, string $id) => app(AdminTeamScreen::class)->remove(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('admscopes:{id}', fn (Nutgram $bot, string $id) => app(AdminTeamScreen::class)->scopes(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('admscopeall:{id}', fn (Nutgram $bot, string $id) => app(AdminTeamScreen::class)->grantAll(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('admscope:{id}:{scope}', fn (Nutgram $bot, string $id, string $scope) => app(AdminTeamScreen::class)->toggleScope(self::context($bot, $tenant), $id, $scope));
        // «🖥 پنل‌های قابل مشاهده» of one admin (Support\AdminPanelScope).
        $bot->onCallbackQueryData('admpnl:{id}', fn (Nutgram $bot, string $id) => app(AdminTeamScreen::class)->panels(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('admpnlt:{id}:{panel}', fn (Nutgram $bot, string $id, string $panel) => app(AdminTeamScreen::class)->togglePanel(self::context($bot, $tenant), $id, $panel));
        $bot->onCallbackQueryData('admpnla:{id}', fn (Nutgram $bot, string $id) => app(AdminTeamScreen::class)->allPanels(self::context($bot, $tenant), $id));
        // «🆓 معافیت» — the per-admin draft panel (toggle → 💾 save), and the audit list of free draws.
        $bot->onCallbackQueryData('admexm:{id}', fn (Nutgram $bot, string $id) => app(ExemptionScreen::class)->adminPanel(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('admexmt:{id}:{kind}', fn (Nutgram $bot, string $id, string $kind) => app(ExemptionScreen::class)->adminToggle(self::context($bot, $tenant), $id, $kind));
        $bot->onCallbackQueryData('admexms:{id}', fn (Nutgram $bot, string $id) => app(ExemptionScreen::class)->adminSave(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('admexmd:{id}', fn (Nutgram $bot, string $id) => app(ExemptionScreen::class)->adminReset(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('resexm:{id}', fn (Nutgram $bot, string $id) => app(ExemptionScreen::class)->resellerPanel(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('resexmt:{id}:{kind}', fn (Nutgram $bot, string $id, string $kind) => app(ExemptionScreen::class)->resellerToggle(self::context($bot, $tenant), (int) $id, $kind));
        $bot->onCallbackQueryData('resexms:{id}', fn (Nutgram $bot, string $id) => app(ExemptionScreen::class)->resellerSave(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('exmlog:{page}', fn (Nutgram $bot, string $page) => app(ExemptionScreen::class)->log(self::context($bot, $tenant), (int) $page));
        // «🔢 گزینه‌های افزایش حجم / زمان» — the quick-pick buttons on the customer's top-up screens.
        foreach (['gb' => 'Gb', 'days' => 'Days'] as $kind => $suffix) {
            $bot->onCallbackQueryData("tp{$kind}", fn (Nutgram $bot) => app(TopUpPresetScreen::class)->{$kind}(self::context($bot, $tenant)));
            $bot->onCallbackQueryData("tp{$kind}add", fn (Nutgram $bot) => app(TopUpPresetScreen::class)->{'ask'.$suffix}(self::context($bot, $tenant)));
            $bot->onCallbackQueryData("tp{$kind}def", fn (Nutgram $bot) => app(TopUpPresetScreen::class)->{'reset'.$suffix}(self::context($bot, $tenant)));
            $bot->onCallbackQueryData("tp{$kind}del:{n}", fn (Nutgram $bot, string $n) => app(TopUpPresetScreen::class)->{'remove'.$suffix}(self::context($bot, $tenant), (int) $n));
        }
        $bot->onCallbackQueryData('admin:values', fn (Nutgram $bot) => app(ShopValuesScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:referral', fn (Nutgram $bot) => app(ReferralAdminScreen::class)->index(self::context($bot, $tenant)));

        $bot->onCallbackQueryData('refalerts', fn (Nutgram $bot) => app(ReferralAlertsScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refalerttoggle', fn (Nutgram $bot) => app(ReferralAlertsScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refalertok:{id}', fn (Nutgram $bot, string $id) => app(ReferralAlertsScreen::class)->review(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('refalertset:{field}', fn (Nutgram $bot, string $field) => app(ReferralAlertsScreen::class)->askField(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('refpreview', fn (Nutgram $bot) => app(ReferralAdminScreen::class)->preview(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refpayfrequency', fn (Nutgram $bot) => app(ReferralAdminScreen::class)->toggleFrequency(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refreceipttoggle', fn (Nutgram $bot) => app(ReferralAdminScreen::class)->toggleReceipt(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refbanner', fn (Nutgram $bot) => app(ReferralAdminScreen::class)->banner(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refbannerphoto', fn (Nutgram $bot) => app(ReferralAdminScreen::class)->askBannerPhoto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refbannerclear:{half}', fn (Nutgram $bot, string $half) => app(ReferralAdminScreen::class)->clearBanner(self::context($bot, $tenant), $half));
        $bot->onCallbackQueryData('admin:refreward', fn (Nutgram $bot) => app(ReferralRewardScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refmodeset:{mode}', fn (Nutgram $bot, string $mode) => app(ReferralRewardScreen::class)->setMode(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('admin:refgift', fn (Nutgram $bot) => app(ReferralGiftScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refgiftset:{mode}', fn (Nutgram $bot, string $mode) => app(ReferralGiftScreen::class)->setMode(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('refplan', fn (Nutgram $bot) => app(ReferralRewardScreen::class)->planPicker(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('refplanset:{id}', fn (Nutgram $bot, string $id) => app(ReferralRewardScreen::class)->setPlan(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('refmode', fn (Nutgram $bot) => app(ShopValuesScreen::class)->toggleReferralMode(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pmove:{dir}:{id}', fn (Nutgram $bot, string $dir, string $id) => app(PlanScreen::class)->moveSort(self::context($bot, $tenant), $dir, (int) $id));
        $bot->onCallbackQueryData('plandelrefundask:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->confirmDeleteWithRefund(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('plandelrefund:{id}', fn (Nutgram $bot, string $id) => app(PlanScreen::class)->deleteWithRefund(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('cardgrp:{i}', fn (Nutgram $bot, ?string $i) => app(PayCardScreen::class)->groupPicker(self::context($bot, $tenant), (string) $i));
        $bot->onCallbackQueryData('cardgrpset:{i}:{g}', fn (Nutgram $bot, ?string $i, ?string $g) => app(PayCardScreen::class)->setGroup(self::context($bot, $tenant), (string) $i, (int) $g));
        $bot->onCallbackQueryData('cardsec:{i}', fn (Nutgram $bot, ?string $i) => app(PayCardScreen::class)->sectionPicker(self::context($bot, $tenant), (string) $i));
        $bot->onCallbackQueryData('cardsecset:{i}:{s}', fn (Nutgram $bot, ?string $i, ?string $s) => app(PayCardScreen::class)->setSection(self::context($bot, $tenant), (string) $i, (string) $s));
        $bot->onCallbackQueryData('cardpnl:{i}', fn (Nutgram $bot, ?string $i) => app(PayCardScreen::class)->panelPicker(self::context($bot, $tenant), (string) $i));
        $bot->onCallbackQueryData('cardpnlset:{i}:{p}', fn (Nutgram $bot, ?string $i, ?string $p) => app(PayCardScreen::class)->setPanel(self::context($bot, $tenant), (string) $i, (string) $p));
        $bot->onCallbackQueryData('admin:custombtns', fn (Nutgram $bot) => app(CustomButtonScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cbtnadd', fn (Nutgram $bot) => app(CustomButtonScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cbtnkind:{kind}', fn (Nutgram $bot, string $kind) => app(CustomButtonScreen::class)->pickKind(self::context($bot, $tenant), $kind));
        $bot->onCallbackQueryData('cbtnedit:{id}', fn (Nutgram $bot, string $id) => app(CustomButtonScreen::class)->edit(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('cbtnfield:{field}:{id}', fn (Nutgram $bot, string $field, string $id) => app(CustomButtonScreen::class)->askField(self::context($bot, $tenant), $field, $id));
        $bot->onCallbackQueryData('cbtndelask:{id}', fn (Nutgram $bot, string $id) => app(CustomButtonScreen::class)->confirmDelete(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('cbtndel:{id}', fn (Nutgram $bot, string $id) => app(CustomButtonScreen::class)->delete(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('admin:railorder', fn (Nutgram $bot) => app(RailOrderScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rlmove:{rail}:{dir}', fn (Nutgram $bot, string $rail, string $dir) => app(RailOrderScreen::class)->move(self::context($bot, $tenant), $rail, $dir));
        $bot->onCallbackQueryData('rlreset', fn (Nutgram $bot) => app(RailOrderScreen::class)->reset(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:usernamestyle', fn (Nutgram $bot) => app(UsernameStyleScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('unstyle:{style}', fn (Nutgram $bot, string $style) => app(UsernameStyleScreen::class)->pick(self::context($bot, $tenant), $style));
        $bot->onCallbackQueryData('unprefix', fn (Nutgram $bot) => app(UsernameStyleScreen::class)->askPrefix(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('unrndpfx', fn (Nutgram $bot) => app(UsernameStyleScreen::class)->toggleRandomPrefix(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('unrndlen', fn (Nutgram $bot) => app(UsernameStyleScreen::class)->askNumber(self::context($bot, $tenant), 'len'));
        $bot->onCallbackQueryData('unseqpad', fn (Nutgram $bot) => app(UsernameStyleScreen::class)->askNumber(self::context($bot, $tenant), 'pad'));
        // «🖼 عکس پس‌زمینه مینی‌اپ»; the photo itself is caught in the middleware (awaiting `mbgphoto`).
        $bot->onCallbackQueryData('mbg', fn (Nutgram $bot) => app(MiniAppBackgroundScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mbgset', fn (Nutgram $bot) => app(MiniAppBackgroundScreen::class)->askPhoto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mbgview', fn (Nutgram $bot) => app(MiniAppBackgroundScreen::class)->view(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mbgclearask', fn (Nutgram $bot) => app(MiniAppBackgroundScreen::class)->confirmClear(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mbgclear', fn (Nutgram $bot) => app(MiniAppBackgroundScreen::class)->clear(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:palette', fn (Nutgram $bot) => app(ShopConfigScreen::class)->palette(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:miniapplink', fn (Nutgram $bot) => app(ShopConfigScreen::class)->miniAppLink(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mpal:{key}', fn (Nutgram $bot, string $key) => app(ShopConfigScreen::class)->setPalette(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('admin:installapps', fn (Nutgram $bot) => app(ShopConfigScreen::class)->apps(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('iapp:{key}', fn (Nutgram $bot, string $key) => app(ShopConfigScreen::class)->toggleApp(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('admin:texts', fn (Nutgram $bot) => app(BotTextScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:emoji', fn (Nutgram $bot) => app(EmojiScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emojipage:{page}', fn (Nutgram $bot, string $page) => app(EmojiScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('emojiadd', fn (Nutgram $bot) => app(EmojiScreen::class)->askName(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emojiscan', fn (Nutgram $bot) => app(EmojiScreen::class)->askScan(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emojitest', fn (Nutgram $bot) => app(EmojiScreen::class)->test(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emojioff', fn (Nutgram $bot) => app(EmojiScreen::class)->disable(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emojiglyphadd:{name}', fn (Nutgram $bot, string $name) => app(EmojiScreen::class)->askGlyph(self::context($bot, $tenant), $name));
        $bot->onCallbackQueryData('emojiglyphdel:{name}:{i}', fn (Nutgram $bot, string $name, string $i) => app(EmojiScreen::class)->deleteGlyph(self::context($bot, $tenant), $name, (int) $i));
        $bot->onCallbackQueryData('emojikwadd:{name}', fn (Nutgram $bot, string $name) => app(EmojiScreen::class)->askKeyword(self::context($bot, $tenant), $name));
        $bot->onCallbackQueryData('emojikwdel:{name}:{i}', fn (Nutgram $bot, string $name, string $i) => app(EmojiScreen::class)->deleteKeyword(self::context($bot, $tenant), $name, (int) $i));
        $bot->onCallbackQueryData('emojikwauto', fn (Nutgram $bot) => app(EmojiScreen::class)->toggleKeywordAuto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emojientryauto:{name}', fn (Nutgram $bot, string $name) => app(EmojiScreen::class)->toggleEntryAuto(self::context($bot, $tenant), $name));
        $bot->onCallbackQueryData('emojiauto', fn (Nutgram $bot) => app(EmojiScreen::class)->toggleAuto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emojipos', fn (Nutgram $bot) => app(EmojiScreen::class)->togglePosition(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emojichan', fn (Nutgram $bot) => app(EmojiScreen::class)->toggleChannel(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('emoji:{name}', fn (Nutgram $bot, string $name) => app(EmojiScreen::class)->detail(self::context($bot, $tenant), $name));
        $bot->onCallbackQueryData('emojidelask:{name}', fn (Nutgram $bot, string $name) => app(EmojiScreen::class)->confirmDelete(self::context($bot, $tenant), $name));
        $bot->onCallbackQueryData('emojidel:{name}', fn (Nutgram $bot, string $name) => app(EmojiScreen::class)->delete(self::context($bot, $tenant), $name));
        $bot->onCallbackQueryData('admin:menunames', fn (Nutgram $bot) => app(MenuLabelScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('mlname:{id}', fn (Nutgram $bot, string $id) => app(MenuLabelScreen::class)->askName(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('mlnamedef:{id}', fn (Nutgram $bot, string $id) => app(MenuLabelScreen::class)->reset(self::context($bot, $tenant), $id));
        $bot->onCallbackQueryData('txtedit:{s}:{k}', fn (Nutgram $bot, string $s, string $k) => app(BotTextScreen::class)->detail(self::context($bot, $tenant), $s, $k));
        $bot->onCallbackQueryData('txtset:{s}:{k}', fn (Nutgram $bot, string $s, string $k) => app(BotTextScreen::class)->askValue(self::context($bot, $tenant), $s, $k));
        $bot->onCallbackQueryData('txtdef:{s}:{k}', fn (Nutgram $bot, string $s, string $k) => app(BotTextScreen::class)->reset(self::context($bot, $tenant), $s, $k));
        // «🖼 عکس خوش‌آمد» — the picture the main menu is sent under. The upload is caught in the
        // middleware (awaiting `welcomeimg`), before the card-receipt queue can take it.
        $bot->onCallbackQueryData('welcomeimg', fn (Nutgram $bot) => app(BotTextScreen::class)->welcomePhoto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('welcomeimgset', fn (Nutgram $bot) => app(BotTextScreen::class)->askWelcomePhoto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('welcomeimgview', fn (Nutgram $bot) => app(BotTextScreen::class)->previewWelcomePhoto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('welcomeimgclear', fn (Nutgram $bot) => app(BotTextScreen::class)->deleteWelcomePhoto(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('setval:{key}', fn (Nutgram $bot, string $key) => app(ShopValuesScreen::class)->askValue(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('admin:locmode', fn (Nutgram $bot) => app(ShopValuesScreen::class)->cycleUpgradeMode(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('reseller:menu', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('reseller:request', fn (Nutgram $bot) => app(ResellerApplyScreen::class)->start(self::context($bot, $tenant)));
        // The application form, one question at a time (ResellerApplyScreen), and where it stands once filed.
        $bot->onCallbackQueryData('rapphome', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rappopt:{pos}:{opt}', fn (Nutgram $bot, string $pos, string $opt) => app(ResellerApplyScreen::class)->pick(self::context($bot, $tenant), (int) $pos, (int) $opt))->whereNumber('pos')->whereNumber('opt');
        $bot->onCallbackQueryData('rappskip:{pos}', fn (Nutgram $bot, string $pos) => app(ResellerApplyScreen::class)->skip(self::context($bot, $tenant), (int) $pos))->whereNumber('pos');
        $bot->onCallbackQueryData('rappprev', fn (Nutgram $bot) => app(ResellerApplyScreen::class)->previous(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rappredo', fn (Nutgram $bot) => app(ResellerApplyScreen::class)->restart(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rappsend', fn (Nutgram $bot) => app(ResellerApplyScreen::class)->send(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rappmsg', fn (Nutgram $bot) => app(ResellerApplyScreen::class)->chat(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rappwd', fn (Nutgram $bot) => app(ResellerApplyScreen::class)->confirmWithdraw(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rappwdok', fn (Nutgram $bot) => app(ResellerApplyScreen::class)->withdraw(self::context($bot, $tenant)));
        // The owner's side: the waiting list, the decided ones, one file, and the decision (ResellerApplicationScreen).
        $bot->onCallbackQueryData('rapps', fn (Nutgram $bot) => app(ResellerApplicationScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rappspg:{page}', fn (Nutgram $bot, string $page) => app(ResellerApplicationScreen::class)->index(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('rappsh:{page}', fn (Nutgram $bot, string $page) => app(ResellerApplicationScreen::class)->history(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('rapp:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->show(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rapptalk:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->talk(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rappok:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->approve(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rapptr:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->approveTrial(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rapprej:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->askReason(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rapprr:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(ResellerApplicationScreen::class)->pickReason(self::context($bot, $tenant), (int) $id, (int) $i))->whereNumber('id')->whereNumber('i');
        $bot->onCallbackQueryData('rapprn:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->noReason(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rapprt:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->askTypedReason(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rapprd:{id}:{days}', fn (Nutgram $bot, string $id, string $days) => app(ResellerApplicationScreen::class)->reject(self::context($bot, $tenant), (int) $id, (int) $days))->whereNumber('id')->whereNumber('days');
        $bot->onCallbackQueryData('rapprp:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->reject(self::context($bot, $tenant), (int) $id, null, true))->whereNumber('id');
        $bot->onCallbackQueryData('rapprel:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->release(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rappdelask:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rappdelok:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->delete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rappset', fn (Nutgram $bot) => app(ResellerApplicationSettingsScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rshrr', fn (Nutgram $bot) => app(ResellerApplicationSettingsScreen::class)->reasons(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rshrrnew', fn (Nutgram $bot) => app(ResellerApplicationSettingsScreen::class)->askNewReason(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rshrred:{i}', fn (Nutgram $bot, string $i) => app(ResellerApplicationSettingsScreen::class)->askEditReason(self::context($bot, $tenant), (int) $i))->whereNumber('i');
        $bot->onCallbackQueryData('rshrrdel:{i}', fn (Nutgram $bot, string $i) => app(ResellerApplicationSettingsScreen::class)->deleteReason(self::context($bot, $tenant), (int) $i))->whereNumber('i');
        // «📝 فرم درخواست نمایندگی» (ResellerFormScreen): the list, adding one, one question, its options.
        $bot->onCallbackQueryData('rform', fn (Nutgram $bot) => app(ResellerFormScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rfqprev', fn (Nutgram $bot) => app(ResellerFormScreen::class)->preview(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rfqnew', fn (Nutgram $bot) => app(ResellerFormScreen::class)->add(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rfqtype:{type}', fn (Nutgram $bot, string $type) => app(ResellerFormScreen::class)->pickType(self::context($bot, $tenant), $type))->whereIn('type', ['choice', 'text', 'phone']);
        $bot->onCallbackQueryData('rfqwopts', fn (Nutgram $bot) => app(ResellerFormScreen::class)->wizardOptions(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rfqwoptadd', fn (Nutgram $bot) => app(ResellerFormScreen::class)->askWizardOption(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rfqwoptdel:{i}', fn (Nutgram $bot, string $i) => app(ResellerFormScreen::class)->dropWizardOption(self::context($bot, $tenant), (int) $i))->whereNumber('i');
        $bot->onCallbackQueryData('rfqwoptdone', fn (Nutgram $bot) => app(ResellerFormScreen::class)->wizardOptionsDone(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rfqwreq:{r}', fn (Nutgram $bot, string $r) => app(ResellerFormScreen::class)->create(self::context($bot, $tenant), (int) $r))->whereIn('r', ['0', '1']);
        $bot->onCallbackQueryData('rfq:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->detail(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rfqedit:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->askLabel(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rfqreq:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->toggleRequired(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rfqon:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->toggleActive(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rfqup:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->move(self::context($bot, $tenant), (int) $id, -1))->whereNumber('id');
        $bot->onCallbackQueryData('rfqdn:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->move(self::context($bot, $tenant), (int) $id, 1))->whereNumber('id');
        $bot->onCallbackQueryData('rfqopts:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->options(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rfqoptadd:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->askOption(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rfqoptdel:{id}:{i}', fn (Nutgram $bot, string $id, string $i) => app(ResellerFormScreen::class)->deleteOption(self::context($bot, $tenant), (int) $id, (int) $i))->whereNumber('id')->whereNumber('i');
        $bot->onCallbackQueryData('rfqdelask:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rfqdelok:{id}', fn (Nutgram $bot, string $id) => app(ResellerFormScreen::class)->delete(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        // «💳 شارژ اعتبار» — a reseller paying the shop to raise their credit line.
        $bot->onCallbackQueryData('rcredit', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->creditMenu(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rcreditamt:{amount}', fn (Nutgram $bot, string $amount) => app(ResellerSelfScreen::class)->creditAmount(self::context($bot, $tenant), (int) $amount));
        $bot->onCallbackQueryData('rcreditask', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->askCreditAmount(self::context($bot, $tenant)));
        // The old single-bot «ساخت/تغییر ربات اختصاصی» button, still in last week's messages, opens the bot list.
        $bot->onCallbackQueryData('reseller:setbot', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->bots(self::context($bot, $tenant)));
        // «🤖 ربات‌های من» — a reseller's several bots (parent bot, reseller side).
        $bot->onCallbackQueryData('resbots', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->bots(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('resbotnew', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->askNewBot(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('resbot:{id}', fn (Nutgram $bot, string $id) => app(ResellerSelfScreen::class)->bot(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('resbottok:{id}', fn (Nutgram $bot, string $id) => app(ResellerSelfScreen::class)->askReplaceToken(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('resbotbrand:{id}', fn (Nutgram $bot, string $id) => app(ResellerSelfScreen::class)->askBotBrand(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('resbotpause:{id}', fn (Nutgram $bot, string $id) => app(ResellerSelfScreen::class)->togglePause(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('resbotdelask:{id}', fn (Nutgram $bot, string $id) => app(ResellerSelfScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('resbotdelok:{id}', fn (Nutgram $bot, string $id) => app(ResellerSelfScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        // …and the parent admin's side of the same bots.
        $bot->onCallbackQueryData('aresbots:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->bots(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresbot:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->botDetail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresbotoff:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->confirmDisableBot(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresbotoffok:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->disableBot(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresboton:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->enableBot(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresmaxbots:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->askField(self::context($bot, $tenant), 'maxbots', (int) $id));
        // …and the same two switches on one reseller: «پیش‌فرض» → «روشن» → «خاموش».
        $bot->onCallbackQueryData('arescode:{id}:{case}', fn (Nutgram $bot, string $id, string $case) => app(ResellerAdminScreen::class)->cycleCodes(self::context($bot, $tenant), (int) $id, $case))->whereNumber('id')->whereIn('case', ['own', 'sub']);
        $bot->onCallbackQueryData('reseller:limits', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->limits(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:resellers', fn (Nutgram $bot) => app(ResellerAdminScreen::class)->index(self::context($bot, $tenant)));
        // «⚙️ تنظیمات نمایندگی» — the programme's settings hub, and «➕ افزودن نماینده».
        $bot->onCallbackQueryData('rshub', fn (Nutgram $bot) => app(ResellerSettingsScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rshapps', fn (Nutgram $bot) => app(ResellerSettingsScreen::class)->toggleApplications(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rshtier', fn (Nutgram $bot) => app(ResellerSettingsScreen::class)->cycleTier(self::context($bot, $tenant)));
        // «🎟 کد تخفیف …» — the programme defaults for the reseller's own purchases and their bot.
        $bot->onCallbackQueryData('rshcode:{case}', fn (Nutgram $bot, string $case) => app(ResellerSettingsScreen::class)->toggleCodes(self::context($bot, $tenant), $case))->whereIn('case', ['own', 'sub']);
        $bot->onCallbackQueryData('rshnt:{key}', fn (Nutgram $bot, string $key) => app(ResellerSettingsScreen::class)->toggleNotify(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('rshnum:{field}', fn (Nutgram $bot, string $field) => app(ResellerSettingsScreen::class)->askNumber(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('rshpanels', fn (Nutgram $bot) => app(ResellerSettingsScreen::class)->panels(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rshpan:{id}', fn (Nutgram $bot, string $id) => app(ResellerSettingsScreen::class)->togglePanel(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rshtxt:{field}', fn (Nutgram $bot, string $field) => app(ResellerSettingsScreen::class)->text(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('rshtxtset:{field}', fn (Nutgram $bot, string $field) => app(ResellerSettingsScreen::class)->askText(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('rshtxtdel:{field}', fn (Nutgram $bot, string $field) => app(ResellerSettingsScreen::class)->clearText(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('rshadd', fn (Nutgram $bot) => app(ResellerSettingsScreen::class)->askAdd(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rshaddok', fn (Nutgram $bot) => app(ResellerSettingsScreen::class)->confirmAdd(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('respage:{page}', fn (Nutgram $bot, string $page) => app(ResellerAdminScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('adminres:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresdisc:{id}:{pct}', fn (Nutgram $bot, string $id, string $pct) => app(ResellerAdminScreen::class)->askDiscount(self::context($bot, $tenant), (int) $id, (int) $pct));
        $bot->onCallbackQueryData('arescred:{id}:{amt}', fn (Nutgram $bot, string $id, string $amt) => app(ResellerAdminScreen::class)->askCredit(self::context($bot, $tenant), (int) $id, (int) $amt));
        // «✏️ درصد دلخواه» (0 = no discount); «🗑 حذف تخفیف» is `aresdisc:{id}:0` above.
        $bot->onCallbackQueryData('aresdiscset:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->askField(self::context($bot, $tenant), 'disc', (int) $id));
        // «➖ کسر از اعتبار» — amount, reason (skippable), then a confirm carrying the figure.
        $bot->onCallbackQueryData('aresdebit:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->askDebit(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresdebskip:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->skipDebitNote(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresdebok:{id}:{amount}', fn (Nutgram $bot, string $id, string $amount) => app(ResellerAdminScreen::class)->confirmDebit(self::context($bot, $tenant), (int) $id, (int) $amount));
        $bot->onCallbackQueryData('aressuspask:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->confirmSuspend(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aressusp:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->suspend(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresreac:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->reactivate(self::context($bot, $tenant), (int) $id));
        // «🗑 حذف نماینده» — confirm, then remove; a debt must be written off by its exact figure.
        $bot->onCallbackQueryData('aresdelask:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresdelok:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('aresdelwo:{id}:{amount}', fn (Nutgram $bot, string $id, string $amount) => app(ResellerAdminScreen::class)->delete(self::context($bot, $tenant), (int) $id, max(0, (int) $amount)));
        $bot->onCallbackQueryData('rapprove:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->decide(self::context($bot, $tenant), (int) $id, true));
        // «❌ رد» on an alert from before applications had a file: the reason-and-way-back flow on one made now.
        $bot->onCallbackQueryData('rreject:{id}', fn (Nutgram $bot, string $id) => app(ResellerApplicationScreen::class)->rejectReseller(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('reseller:brand', fn (Nutgram $bot) => app(ResellerSelfScreen::class)->askBrand(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rbuy', fn (Nutgram $bot) => app(ResellerBuyScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rbuycat:{id}', fn (Nutgram $bot, string $id) => app(ResellerBuyScreen::class)->plans(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rbuycatpg:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(ResellerBuyScreen::class)->plans(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('rbuyplan:{id}', fn (Nutgram $bot, string $id) => app(ResellerBuyScreen::class)->locations(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rbuyloc:{planId}:{locId}', fn (Nutgram $bot, string $planId, string $locId) => app(ResellerBuyScreen::class)->buy(self::context($bot, $tenant), (int) $planId, (int) $locId));
        // An exempt reseller is asked first: pay from credit, or take it free.
        $bot->onCallbackQueryData('rbuypay:{planId}:{locId}', fn (Nutgram $bot, string $planId, string $locId) => app(ResellerBuyScreen::class)->payFromCredit(self::context($bot, $tenant), (int) $planId, (int) $locId));
        $bot->onCallbackQueryData('rbuyfree:{planId}:{locId}', fn (Nutgram $bot, string $planId, string $locId) => app(ResellerBuyScreen::class)->takeFree(self::context($bot, $tenant), (int) $planId, (int) $locId));
        $bot->onCallbackQueryData('arestier:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->cycleTier(self::context($bot, $tenant), (int) $id));
        // «💲 سطح قیمت» on a reseller's card: pick one of the shop's price levels, or none.
        $bot->onCallbackQueryData('areslvl:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->levelPicker(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('areslvlset:{id}:{level}', fn (Nutgram $bot, string $id, string $level) => app(ResellerAdminScreen::class)->setLevel(self::context($bot, $tenant), (int) $id, (int) $level));
        // «💲 سطح‌های قیمت نمایندگی» — the price list by level, and «📦 پلن‌های نمایندگی».
        $bot->onCallbackQueryData('rlvls', fn (Nutgram $bot) => app(ResellerLevelScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rlvlnew', fn (Nutgram $bot) => app(ResellerLevelScreen::class)->addStart(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rlvl:{id}', fn (Nutgram $bot, string $id) => app(ResellerLevelScreen::class)->detail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rlvlname:{id}', fn (Nutgram $bot, string $id) => app(ResellerLevelScreen::class)->askName(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rlvlprice:{id}', fn (Nutgram $bot, string $id) => app(ResellerLevelScreen::class)->askPrice(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rlvldelask:{id}', fn (Nutgram $bot, string $id) => app(ResellerLevelScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rlvldel:{id}', fn (Nutgram $bot, string $id) => app(ResellerLevelScreen::class)->delete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('rlvlplans', fn (Nutgram $bot) => app(ResellerLevelScreen::class)->plans(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rlvlplanpg:{page}', fn (Nutgram $bot, string $page) => app(ResellerLevelScreen::class)->plans(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('rlvlplannew', fn (Nutgram $bot) => app(ResellerLevelScreen::class)->newPlan(self::context($bot, $tenant)));
        // «🎖 امتیاز اعتماد و سطح خودکار» (Support\ResellerTrust) and «⚡️ تأیید خودکار» (ResellerAutoApproval).
        $bot->onCallbackQueryData('rtrust', fn (Nutgram $bot) => app(ResellerTrustScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rtrusttoggle', fn (Nutgram $bot) => app(ResellerTrustScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rtrustw', fn (Nutgram $bot) => app(ResellerTrustScreen::class)->weights(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rtrustnum:{field}', fn (Nutgram $bot, string $field) => app(ResellerTrustScreen::class)->askNumber(self::context($bot, $tenant), $field));
        $bot->onCallbackQueryData('rtrustlvls', fn (Nutgram $bot) => app(ResellerTrustScreen::class)->levels(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rtrustmin:{id}', fn (Nutgram $bot, string $id) => app(ResellerTrustScreen::class)->askMin(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rtrustminclear:{id}', fn (Nutgram $bot, string $id) => app(ResellerTrustScreen::class)->clearMin(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('rtrustlist:{page}', fn (Nutgram $bot, string $page) => app(ResellerTrustScreen::class)->ranking(self::context($bot, $tenant), (int) $page))->whereNumber('page');
        $bot->onCallbackQueryData('rtrustrun', fn (Nutgram $bot) => app(ResellerTrustScreen::class)->runAll(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('aresscore:{id}', fn (Nutgram $bot, string $id) => app(ResellerTrustScreen::class)->card(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('aresscorerun:{id}', fn (Nutgram $bot, string $id) => app(ResellerTrustScreen::class)->recompute(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('areslock:{id}', fn (Nutgram $bot, string $id) => app(ResellerTrustScreen::class)->toggleLock(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('reseller:mylevel', fn (Nutgram $bot) => app(ResellerTrustScreen::class)->mine(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('pmlvl:{id}', fn (Nutgram $bot, string $id) => app(ResellerTrustScreen::class)->panelPicker(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        $bot->onCallbackQueryData('pmlvlset:{id}:{level}', fn (Nutgram $bot, string $id, string $level) => app(ResellerTrustScreen::class)->setPanelLevel(self::context($bot, $tenant), (int) $id, (int) $level))->whereNumber('id')->whereNumber('level');
        $bot->onCallbackQueryData('rauto', fn (Nutgram $bot) => app(ResellerAutoApprovalScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rautotoggle', fn (Nutgram $bot) => app(ResellerAutoApprovalScreen::class)->toggle(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rautoflag:{key}', fn (Nutgram $bot, string $key) => app(ResellerAutoApprovalScreen::class)->flag(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('rautonum:{key}', fn (Nutgram $bot, string $key) => app(ResellerAutoApprovalScreen::class)->askNumber(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('rautoclear:{key}', fn (Nutgram $bot, string $key) => app(ResellerAutoApprovalScreen::class)->clear(self::context($bot, $tenant), $key));
        $bot->onCallbackQueryData('rautorun', fn (Nutgram $bot) => app(ResellerAutoApprovalScreen::class)->recheck(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('aresexp:{id}:{days}', fn (Nutgram $bot, string $id, string $days) => app(ResellerAdminScreen::class)->cycleExpiry(self::context($bot, $tenant), (int) $id, (int) $days));
        $bot->onCallbackQueryData('aresceil:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->askField(self::context($bot, $tenant), 'ceiling', (int) $id));
        $bot->onCallbackQueryData('aresmin:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->askField(self::context($bot, $tenant), 'min', (int) $id));
        $bot->onCallbackQueryData('arespanels:{id}', fn (Nutgram $bot, string $id) => app(ResellerAdminScreen::class)->panels(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('arespaneltog:{id}:{pid}', fn (Nutgram $bot, string $id, string $pid) => app(ResellerAdminScreen::class)->togglePanel(self::context($bot, $tenant), (int) $id, (int) $pid));
        $bot->onCallbackQueryData('admin:groups', fn (Nutgram $bot) => app(UserGroupScreen::class)->index(self::context($bot, $tenant)));
        // «🆕 فقط مشتری‌های جدید» on one server (Support\PanelNewCustomers).
        $bot->onCallbackQueryData('pnewc:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleNewCustomers(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pfirst:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->toggleFirstPurchase(self::context($bot, $tenant), (int) $id))->whereNumber('id');
        // «🛠 رنگ دکمهٔ سرویس دلخواه» on one server (Support\CustomServiceName::panelStyle).
        $bot->onCallbackQueryData('pcsc:{id}', fn (Nutgram $bot, string $id) => app(PanelScreen::class)->customServiceColor(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('pcscs:{color}:{id}', fn (Nutgram $bot, string $color, string $id) => app(PanelScreen::class)->setCustomServiceColor(self::context($bot, $tenant), $color, (int) $id));
        $bot->onCallbackQueryData('ugpage:{page}', fn (Nutgram $bot, string $page) => app(UserGroupScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('ugdisc:{id}', fn (Nutgram $bot, string $id) => app(UserGroupScreen::class)->askDiscount(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ugadd', fn (Nutgram $bot) => app(UserGroupScreen::class)->create(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('ugdefault:{id}', fn (Nutgram $bot, string $id) => app(UserGroupScreen::class)->setDefault(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ugdelask:{id}', fn (Nutgram $bot, string $id) => app(UserGroupScreen::class)->confirmDelete(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ugdel:{id}:{target}', fn (Nutgram $bot, string $id, string $target) => app(UserGroupScreen::class)->delete(self::context($bot, $tenant), (int) $id, (int) $target));
        // «💰 قیمت اختصاصی پلن‌ها» — a group's own price per plan: list, add (category → plan → price), edit, delete.
        $bot->onCallbackQueryData('ugpr:{id}', fn (Nutgram $bot, string $id) => app(UserGroupScreen::class)->prices(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ugprpg:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(UserGroupScreen::class)->prices(self::context($bot, $tenant), (int) $id, (int) $page));
        $bot->onCallbackQueryData('ugpradd:{id}', fn (Nutgram $bot, string $id) => app(UserGroupScreen::class)->pickPlan(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ugprpick:{id}:{cat}:{page}', fn (Nutgram $bot, string $id, string $cat, string $page) => app(UserGroupScreen::class)->pickPlan(self::context($bot, $tenant), (int) $id, $cat, (int) $page));
        $bot->onCallbackQueryData('ugprset:{id}:{plan}', fn (Nutgram $bot, string $id, string $plan) => app(UserGroupScreen::class)->askPrice(self::context($bot, $tenant), (int) $id, (int) $plan));
        $bot->onCallbackQueryData('ugprdelask:{id}:{plan}', fn (Nutgram $bot, string $id, string $plan) => app(UserGroupScreen::class)->confirmDeletePrice(self::context($bot, $tenant), (int) $id, (int) $plan));
        $bot->onCallbackQueryData('ugprdel:{id}:{plan}', fn (Nutgram $bot, string $id, string $plan) => app(UserGroupScreen::class)->deletePrice(self::context($bot, $tenant), (int) $id, (int) $plan));
        $bot->onCallbackQueryData('wallet:topup', fn (Nutgram $bot) => app(WalletScreen::class)->topUp(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('wallet:chargecustom', fn (Nutgram $bot) => app(WalletScreen::class)->askAmount(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('wallet:transfer', fn (Nutgram $bot) => app(WalletScreen::class)->transfer(self::context($bot, $tenant)));
        // The last screen before money leaves a wallet for good — see WalletScreen::execute().
        $bot->onCallbackQueryData('wtok:{to}:{amount}', fn (Nutgram $bot, string $to, string $amount) => app(WalletScreen::class)->confirmTransfer(self::context($bot, $tenant), (int) $to, (int) $amount));
        $bot->onCallbackQueryData('wallet:charge:{amount}', fn (Nutgram $bot, string $amount) => app(WalletScreen::class)->charge(self::context($bot, $tenant), (int) $amount));

        // One way to buy a service: «🛒 خرید سرویس» → server → category → plan (`buyp:` / `buypc:` / `buypp:`).
        // The category-first route (`cat:` / `cattab:` / `plan:` / `loc:`) is gone; these four only
        // answer a button still sitting in an old chat — see BuyScreen::legacyTap().
        $bot->onCallbackQueryData('cat:{id}', fn (Nutgram $bot) => app(BuyScreen::class)->legacyTap(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('cattab:{id}:{days}', fn (Nutgram $bot) => app(BuyScreen::class)->legacyTap(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('plan:{id}', fn (Nutgram $bot, string $id) => app(BuyScreen::class)->legacyTap(self::context($bot, $tenant), (int) $id));

        $bot->onCallbackQueryData('loc:{planId}:{locId}', fn (Nutgram $bot) => app(BuyScreen::class)->legacyTap(self::context($bot, $tenant)));
        // «رد کردن» / «همان نام قبلی» on the «نام اشتراک» step — the typed answer is routed by TextRouter.
        $bot->onCallbackQueryData('svcnm:{orderId}:{mode}', fn (Nutgram $bot, string $orderId, string $mode) => app(BuyScreen::class)->serviceNameShortcut(self::context($bot, $tenant), (int) $orderId, $mode));
        $bot->onCallbackQueryData('paygrp:{orderId}:{group}', fn (Nutgram $bot, string $orderId, string $group) => app(BuyScreen::class)->paymentGroup(self::context($bot, $tenant), (int) $orderId, $group))->whereNumber('orderId');
        $bot->onCallbackQueryData('pay:{orderId}:{rail}', fn (Nutgram $bot, string $orderId, string $rail) => app(BuyScreen::class)->pay(self::context($bot, $tenant), (int) $orderId, $rail));
        // «✅ دریافت رایگان (معاف)» — the exemption is re-checked on the tap, see ExemptCheckout.
        $bot->onCallbackQueryData('payexempt:{orderId}', fn (Nutgram $bot, string $orderId) => app(ExemptionScreen::class)->claim(self::context($bot, $tenant), (int) $orderId));
        // A custom gateway needs its own callback because the rail alone no longer identifies one:
        // a shop may have several, and `pay:{order}:{rail}` has no room for which.
        $bot->onCallbackQueryData('paycg:{orderId}:{gw}', fn (Nutgram $bot, string $orderId, string $gw) => app(BuyScreen::class)->pay(self::context($bot, $tenant), (int) $orderId, 'customgw', (int) $gw));

        // Admin panel — handlers self-guard on isAdmin().
        $bot->onCallbackQueryData('admin:menu', fn (Nutgram $bot) => app(AdminHubScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:requests', fn (Nutgram $bot) => app(PaymentReviewScreen::class)->queue(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('areqpage:{page}', fn (Nutgram $bot, string $page) => app(PaymentReviewScreen::class)->queue(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('admin:settings', fn (Nutgram $bot) => app(SettingsScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:deliverymode', fn (Nutgram $bot) => app(SettingsScreen::class)->deliveryMode(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:crons', fn (Nutgram $bot) => app(SettingsScreen::class)->crons(self::context($bot, $tenant)));
        // «🗓 حذف منقضی‌ها پس از» — the purge window (ExpiredPurge). `purgedayask` is not `purgeday:…`, so the {days} pattern never swallows it.
        $bot->onCallbackQueryData('admin:purgedays', fn (Nutgram $bot) => app(SettingsScreen::class)->purgeDays(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('purgeday:{days}', fn (Nutgram $bot, string $days) => app(SettingsScreen::class)->setPurgeDays(self::context($bot, $tenant), (int) $days));
        $bot->onCallbackQueryData('purgedayask', fn (Nutgram $bot) => app(SettingsScreen::class)->askPurgeDays(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('admin:toggle:{key}', fn (Nutgram $bot, string $key) => app(SettingsScreen::class)->toggle(self::context($bot, $tenant), $key));
        // «🎛 مدیریت قابلیت‌ها» — every switch on one paged screen; each flip goes through the feature's own code.
        $bot->onCallbackQueryData('admin:featurehub', fn (Nutgram $bot) => app(FeatureHubScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('fhpg:{page}', fn (Nutgram $bot, string $page) => app(FeatureHubScreen::class)->index(self::context($bot, $tenant), (int) $page));
        $bot->onCallbackQueryData('fhtg:{id}:{page}', fn (Nutgram $bot, string $id, string $page) => app(FeatureHubScreen::class)->toggle(self::context($bot, $tenant), $id, (int) $page));
        $bot->onCallbackQueryData('admin:hooshpay', fn (Nutgram $bot) => app(IranGatewayScreen::class)->index(self::context($bot, $tenant), 'hooshpay'));
        $bot->onCallbackQueryData('admin:tonpays', fn (Nutgram $bot) => app(IranGatewayScreen::class)->index(self::context($bot, $tenant), 'tonpays'));
        $bot->onCallbackQueryData('admin:variza', fn (Nutgram $bot) => app(IranGatewayScreen::class)->index(self::context($bot, $tenant), 'variza'));
        $bot->onCallbackQueryData('admin:cubepay', fn (Nutgram $bot) => app(IranGatewayScreen::class)->index(self::context($bot, $tenant), 'cubepay'));
        $bot->onCallbackQueryData('admin:iranpay', fn (Nutgram $bot) => app(IranGatewayScreen::class)->index(self::context($bot, $tenant), 'iranpay'));
        $bot->onCallbackQueryData('admin:abangateway', fn (Nutgram $bot) => app(IranGatewayScreen::class)->index(self::context($bot, $tenant), 'abangateway'));
        $bot->onCallbackQueryData('admin:cubecrypto', fn (Nutgram $bot) => app(IranGatewayScreen::class)->index(self::context($bot, $tenant), 'cubecrypto'));
        $bot->onCallbackQueryData('igstart:{rail}', fn (Nutgram $bot, string $rail) => app(IranGatewayScreen::class)->start(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('igset:{rail}:{field}', fn (Nutgram $bot, string $rail, string $field) => app(IranGatewayScreen::class)->askField(self::context($bot, $tenant), $rail, $field));
        $bot->onCallbackQueryData('igfeepick:{rail}', fn (Nutgram $bot, string $rail) => app(IranGatewayScreen::class)->pickFeeMode(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('igfee:{mode}', fn (Nutgram $bot, string $mode) => app(IranGatewayScreen::class)->setFeeMode(self::context($bot, $tenant), $mode));
        $bot->onCallbackQueryData('igtest:{rail}', fn (Nutgram $bot, string $rail) => app(IranGatewayScreen::class)->test(self::context($bot, $tenant), $rail));
        // The third-party crypto gateways (NowPayments, Cryptomus, Plisio): key, secret, rate, sandbox, connection test.
        $bot->onCallbackQueryData('admin:nowpay', fn (Nutgram $bot) => app(CryptoRailScreen::class)->index(self::context($bot, $tenant), 'nowpay'));
        $bot->onCallbackQueryData('admin:crypto', fn (Nutgram $bot) => app(CryptoRailScreen::class)->index(self::context($bot, $tenant), 'crypto'));
        $bot->onCallbackQueryData('admin:plisio', fn (Nutgram $bot) => app(CryptoRailScreen::class)->index(self::context($bot, $tenant), 'plisio'));
        $bot->onCallbackQueryData('cryset:{rail}:{field}', fn (Nutgram $bot, string $rail, string $field) => app(CryptoRailScreen::class)->askField(self::context($bot, $tenant), $rail, $field));
        $bot->onCallbackQueryData('crysandbox:{rail}', fn (Nutgram $bot, string $rail) => app(CryptoRailScreen::class)->toggleSandbox(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('crytest:{rail}', fn (Nutgram $bot, string $rail) => app(CryptoRailScreen::class)->test(self::context($bot, $tenant), $rail));

        $bot->onCallbackQueryData('admin:migrate', fn (Nutgram $bot) => app(MigrationScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('wzupload', fn (Nutgram $bot) => app(MigrationScreen::class)->askFile(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('wzmap', fn (Nutgram $bot) => app(MigrationScreen::class)->mapping(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('wzsrv:{i}', fn (Nutgram $bot, string $i) => app(MigrationScreen::class)->pickPanel(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('wzset:{i}:{panel}', fn (Nutgram $bot, string $i, string $panel) => app(MigrationScreen::class)->setPanel(self::context($bot, $tenant), (int) $i, (int) $panel));
        $bot->onCallbackQueryData('wzskip:{i}', fn (Nutgram $bot, string $i) => app(MigrationScreen::class)->skipServer(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('wzplans', fn (Nutgram $bot) => app(MigrationScreen::class)->planMapping(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('wzpln:{i}', fn (Nutgram $bot, string $i) => app(MigrationScreen::class)->pickPlan(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('wzplnset:{i}:{plan}', fn (Nutgram $bot, string $i, string $plan) => app(MigrationScreen::class)->setPlan(self::context($bot, $tenant), (int) $i, (int) $plan));
        $bot->onCallbackQueryData('wzplnskip:{i}', fn (Nutgram $bot, string $i) => app(MigrationScreen::class)->skipPlan(self::context($bot, $tenant), (int) $i));
        $bot->onCallbackQueryData('wzstart', fn (Nutgram $bot) => app(MigrationScreen::class)->start(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('wzcancel', fn (Nutgram $bot) => app(MigrationScreen::class)->cancel(self::context($bot, $tenant)));

        // «🧾 کارمزد درگاه با مشتری» — the customer's share of an online rail's fee, per rail.
        $bot->onCallbackQueryData('admin:railsurcharge', fn (Nutgram $bot) => app(RailSurchargeScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rsur:{rail}', fn (Nutgram $bot, string $rail) => app(RailSurchargeScreen::class)->rail(self::context($bot, $tenant), $rail));
        $bot->onCallbackQueryData('rsurmode:{rail}:{mode}', fn (Nutgram $bot, string $rail, string $mode) => app(RailSurchargeScreen::class)->pickMode(self::context($bot, $tenant), $rail, $mode));
        $bot->onCallbackQueryData('rsurval:{rail}', fn (Nutgram $bot, string $rail) => app(RailSurchargeScreen::class)->askValue(self::context($bot, $tenant), $rail));

        $bot->onCallbackQueryData('admin:stats', fn (Nutgram $bot) => app(StatsScreen::class)->index(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('stats:day:{day}', fn (Nutgram $bot, string $day) => app(StatsScreen::class)->index(self::context($bot, $tenant), $day));
        $bot->onCallbackQueryData('stats:plans', fn (Nutgram $bot) => app(StatsScreen::class)->byPlan(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('stats:plans:{days}', fn (Nutgram $bot, string $days) => app(StatsScreen::class)->byPlan(self::context($bot, $tenant), (int) $days));
        $bot->onCallbackQueryData('stats:panels', fn (Nutgram $bot) => app(StatsScreen::class)->byPanel(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('stats:rails', fn (Nutgram $bot) => app(StatsScreen::class)->byRail(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('stats:rails:{days}', fn (Nutgram $bot, string $days) => app(StatsScreen::class)->byRail(self::context($bot, $tenant), (int) $days));
        $bot->onCallbackQueryData('stats:top', fn (Nutgram $bot) => app(StatsScreen::class)->leaderboards(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('topu:{kind}', fn (Nutgram $bot, string $kind) => app(StatsScreen::class)->topUsers(self::context($bot, $tenant), $kind));
        $bot->onCallbackQueryData('stats:groups', fn (Nutgram $bot) => app(StatsScreen::class)->byGroup(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('stats:resellers', fn (Nutgram $bot) => app(StatsScreen::class)->resellers(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('rstat:{id}', fn (Nutgram $bot, string $id) => app(StatsScreen::class)->resellerDetail(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('ustats:{id}', fn (Nutgram $bot, string $id) => app(StatsScreen::class)->forUser(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('stats:sources', fn (Nutgram $bot) => app(StatsScreen::class)->bySource(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('stats:sources:{days}', fn (Nutgram $bot, string $days) => app(StatsScreen::class)->bySource(self::context($bot, $tenant), (int) $days));
        $bot->onCallbackQueryData('stats:trial', fn (Nutgram $bot) => app(StatsScreen::class)->trials(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('stats:expiring', fn (Nutgram $bot) => app(StatsScreen::class)->expiring(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('stats:feedback', fn (Nutgram $bot) => app(StatsScreen::class)->feedback(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('trate:{id}:{score}', fn (Nutgram $bot, string $id, string $score) => app(StatsScreen::class)->rateTrial(self::context($bot, $tenant), (int) $id, (int) $score));
        $bot->onCallbackQueryData('approve:{paymentId}', fn (Nutgram $bot, string $paymentId) => app(PaymentReviewScreen::class)->decide(self::context($bot, $tenant), (int) $paymentId, true));
        $bot->onCallbackQueryData('reject:{paymentId}', fn (Nutgram $bot, string $paymentId) => app(PaymentReviewScreen::class)->reasonMenu(self::context($bot, $tenant), (int) $paymentId));
        $bot->onCallbackQueryData('review:{paymentId}', fn (Nutgram $bot, string $paymentId) => app(PaymentReviewScreen::class)->back(self::context($bot, $tenant), (int) $paymentId));
        $bot->onCallbackQueryData('prej:{paymentId}:{reason}', fn (Nutgram $bot, string $paymentId, string $reason) => app(PaymentReviewScreen::class)->reject(self::context($bot, $tenant), (int) $paymentId, $reason, false));
        $bot->onCallbackQueryData('prejban:{paymentId}:{reason}', fn (Nutgram $bot, string $paymentId, string $reason) => app(PaymentReviewScreen::class)->reject(self::context($bot, $tenant), (int) $paymentId, $reason, true));
        $bot->onCallbackQueryData('provretry:{id}', fn (Nutgram $bot, string $id) => app(RefundScreen::class)->retryProvisioning(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('provrefund:{id}', fn (Nutgram $bot, string $id) => app(RefundScreen::class)->refundProvisioning(self::context($bot, $tenant), (int) $id));

        // Card-to-card receipt photo.
        $bot->onPhoto(function (Nutgram $bot) use ($tenant) {
            $context = self::context($bot, $tenant);
            // An admin answering a ticket with a screenshot. Narrow: only while «✍️ پاسخ» is armed.
            if (app(TicketAdminScreen::class)->receiveAttachment($context)) {
                return;
            }
            // A customer writing to support with a screenshot. Narrow the same way: only while they
            // stand on a ticket step — every other photo of theirs is still a card receipt.
            if (app(SupportScreen::class)->receiveAttachment($context)) {
                return;
            }
            // A customer answering a 📎 question of an order form. Narrow too: it answers only while
            // the sender is standing on a file step of a form they are in the middle of.
            if (app(ServiceFormScreen::class)->receiveDocument($context)) {
                return;
            }
            app(PaymentReviewScreen::class)->receive($context);
        });
        // The WizWiz backup arrives as a document. The screen establishes it is being spoken to
        // before it touches anything — any other document belongs to somebody else.
        // One entry point for every document the bot receives, so each consumer decides for itself
        // whether the upload was meant for it — the bulk stock loader answers first because its
        // armed state is narrower, and falls through when it is not the one standing.
        $bot->onDocument(function (Nutgram $bot) use ($tenant) {
            $context = self::context($bot, $tenant);
            if (app(TicketAdminScreen::class)->receiveAttachment($context)) {
                return;
            }
            if (app(SupportScreen::class)->receiveAttachment($context)) {
                return;
            }
            if (app(ManualSaleScreen::class)->receiveDocument($context)) {
                return;
            }
            if (app(ServiceFormScreen::class)->receiveDocument($context)) {
                return;
            }
            app(MigrationScreen::class)->receive($context);
        });

        // Voice notes, audio, videos and round videos. Only a ticket wants them — an admin's reply or a
        // customer's message to support — so each goes to the two ticket claims and, unclaimed, to the
        // fallback, which tells somebody standing in a text step that it wants text. Registering these
        // takes them away from `fallback()` (Nutgram runs it only when nothing matched), hence the
        // explicit hand-off.
        $media = function (Nutgram $bot) use ($tenant) {
            $context = self::context($bot, $tenant);
            if (app(TicketAdminScreen::class)->receiveAttachment($context)) {
                return;
            }
            if (app(SupportScreen::class)->receiveAttachment($context)) {
                return;
            }
            // The help video of the manual crypto rail — only while an admin stands on that step.
            if (app(OfflineCryptoScreen::class)->receiveHelpVideo($context)) {
                return;
            }
            self::handleFallback($bot, $tenant);
        };
        $bot->onVoice($media);
        $bot->onAudio($media);
        $bot->onVideo($media);
        $bot->onVideoNote($media);

        // Telegram Stars. Two updates, and the shop is only allowed to say no in the first one:
        // once successful_payment arrives the customer's stars are already spent.
        $bot->onPreCheckoutQuery(fn (Nutgram $bot) => app(StarsScreen::class)->preCheckout(self::context($bot, $tenant)));
        $bot->onCallbackQueryData('starback:{id}', fn (Nutgram $bot, string $id) => app(StarsScreen::class)->askStarsBack(self::context($bot, $tenant), (int) $id));
        $bot->onCallbackQueryData('starbackok:{id}', fn (Nutgram $bot, string $id) => app(StarsScreen::class)->starsBack(self::context($bot, $tenant), (int) $id));
        $bot->onSuccessfulPayment(fn (Nutgram $bot) => app(StarsScreen::class)->paid(self::context($bot, $tenant)));
        // A Stars subscription changed from Telegram's side — cancelled in its settings, turned back
        // on, or a monthly charge that failed. See StarSubscriptionScreen.
        $bot->onBotSubscriptionUpdated(fn (Nutgram $bot) => app(StarSubscriptionScreen::class)->updated(self::context($bot, $tenant)));

        // The bottom menu answers a callback query Telegram never issued — see SyntheticTap. The
        // refusal lands after the screen is already drawn and means nothing, but without this it is
        // a reported exception on every tap. Stale real buttons produce the same error for the same
        // reason (a query that can no longer be answered), and they deserve the same silence.
        $bot->onApiError('.*query (is too old|ID is invalid).*', function (Nutgram $bot, TelegramException $e) {
            if (! SyntheticTap::isSentinelRefusal($e->getMessage())) {
                report($e);
            }

            return null;
        });

        // Re-tapping the value a screen is ALREADY showing — «۱ گیگ» on a shop whose trial is
        // already one gig, «۰ روز» on a duration the floor puts back at one day, a toggle switched
        // twice — redraws byte-identical text and markup, and Telegram answers that with a 400. The
        // screen was right, the tap changed nothing, and the admin saw the button spin until it timed
        // out: on the trial screen, whose value rows carry no ✅ to say which one is current, that
        // read as «I cannot change the volume, the bot is stuck». There is nothing to report and
        // nothing to fix at the call site — the message already says what it should say.
        $bot->onApiError('.*message is not modified.*', fn () => null);

        $bot->fallback(fn (Nutgram $bot) => self::handleFallback($bot, $tenant));

        if (self::$afterRegister !== null) {
            (self::$afterRegister)($bot, $tenant);
        }
    }

    /**
     * The BotUser for the update being handled, resolved once.
     *
     * This is called from about 150 places and several handlers call it more than once for the same
     * update; each call was an `updateOrCreate`, so a single button press paid for two to four
     * round-trips to re-read a row the registration middleware had already loaded. They are indexed
     * point reads on the unique (tenant_id, telegram_id) key, so this was never dramatic — but it is
     * free to stop doing.
     *
     * The memo is keyed by Telegram's own `update_id`, which changes on every update and so
     * invalidates itself; no reset hook to forget. When there is no update in flight — a scheduled
     * command, or a test invoking a handler directly — the memo is bypassed entirely, so those
     * callers keep seeing the database on every call exactly as before.
     *
     * Contexts in flight, keyed by update + tenant.
     *
     * A per-update cache still, but of the CONTEXT rather than of a BotUser — so the thing being
     * cached now owns its own request scope and the memo has one job: hand the same context to every
     * handler working on the same update. Cleared when the update id moves, and bypassed entirely
     * when there is no update in flight (a scheduled command, or a test invoking a handler directly),
     * so those callers keep seeing the database on every call exactly as before.
     *
     * @var array<string, BotContext>
     */
    private static array $contexts = [];

    private static ?int $contextUpdateId = null;

    /**
     * The BotContext for this update — the seam Stage 2 hangs off.
     *
     * Every static handler still calls self::user()/source()/isAdmin() and is unaffected; those are
     * now three-line shims over this. New screens take the context directly and can therefore be
     * ordinary objects with constructor dependencies instead of static methods.
     */
    protected static function context(Nutgram $bot, Tenant $tenant): BotContext
    {
        $updateId = $bot->update()?->update_id;

        if ($updateId === null) {
            return new BotContext($bot, $tenant);
        }

        if ($updateId !== self::$contextUpdateId) {
            self::$contextUpdateId = $updateId;
            self::$contexts = [];
        }

        $key = $tenant->id.':'.$bot->userId();

        return self::$contexts[$key] ??= new BotContext($bot, $tenant);
    }

    protected static function user(Nutgram $bot, Tenant $tenant): BotUser
    {
        $context = self::context($bot, $tenant);
        $user = $context->user();

        // Announcing a new member is a bot concern, not an identity one, so it stays here — but it
        // must happen once per person, not once per user() call. See claimNewMemberAnnouncement().
        //
        // NOT on a `/start`, though, and that exception is the whole reason the notification could
        // say anything useful. `start()` is where a referral payload is read, and
        // it calls user() on its FIRST line — so announcing here meant the message was composed
        // before `referrer_id` existed and could only ever report «direct».
        // On a /start the claim is left for start() to consume once the payload has been handled;
        // any other kind of first update (there is barely one — Telegram sends /start when a person
        // opens a bot) still announces here, so no arrival goes unreported.
        if (! self::isStartUpdate($bot) && $context->claimNewMemberAnnouncement()) {
            app(InviteScreen::class)->announce(self::context($bot, $tenant), $user);
        }

        return $user;
    }

    /** Is the update in hand a `/start` (with or without a deep-link payload)? */
    protected static function isStartUpdate(Nutgram $bot): bool
    {
        return str_starts_with(trim((string) ($bot->message()?->text ?? '')), '/start');
    }

    /** The tenant whose catalog to show — the parent seller for a reseller's own bot. */
    protected static function source(Tenant $tenant): Tenant
    {
        return OfferCode::source($tenant);
    }

    /**
     * `/start`, with the new-member announcement held back until the payload has been read.
     *
     * The body has a dozen early returns — a mini-app deep link, a channel-post button, a gift
     * claim, a plan landing — and the announcement has to happen on every one of them, so it lives
     * in a `finally` around the whole route rather than being repeated at each exit. That is also
     * why the routing moved into its own method: wrapping it in place would have re-indented a
     * hundred lines and hidden the change.
     */
    protected static function start(Nutgram $bot, Tenant $tenant): void
    {
        // A `/start` typed in a group (the shop's own group, a required-join one) is somebody talking
        // to the room. Answering it posted the main menu there, put the shop's bottom keyboard under
        // every member's message box, and read `/start@bot <id>` as a referral. Silence, as for any
        // other group message the bot was not asked for (see handleFallback).
        if (! self::isPrivateChat($bot)) {
            self::pointToPrivateChat($bot, $tenant);

            return;
        }

        $context = self::context($bot, $tenant);
        // Claimed BEFORE the route runs, so the flag survives an early return, and consumed here so
        // user() cannot also announce inside the route.
        $isNewMember = $context->claimNewMemberAnnouncement();

        try {
            self::startRoute($bot, $tenant);
            // The membership gift, offered once to somebody who has just joined (nothing is sent while
            // it is off or not theirs). After the route, so it sits under the menu or the gate prompt
            // and never delays them; best-effort like the announcement below.
            if ($isNewMember) {
                try {
                    app(JoinGiftScreen::class)->offerToNewMember($context);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        } finally {
            if ($isNewMember) {
                // Best-effort: an admin notification must never turn a customer's first visit into a
                // failed update. `announce()` re-reads the user, so it sees the attribution the route
                // just wrote.
                try {
                    app(InviteScreen::class)->announce($context, $context->user());
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
    }

    /**
     * @param  string|null  $payload  the deep-link payload; null reads it off the message (a real /start)
     * @param  bool  $resumed  replayed by the onboarding gate after the customer accepted: the arrival
     *                         itself (a referral) was already recorded the first time
     */
    private static function startRoute(Nutgram $bot, Tenant $tenant, ?string $payload = null, bool $resumed = false): void
    {
        $user = self::user($bot, $tenant);

        // /start is also an escape hatch: discard every partial wizard and pending action.
        $cleanMeta = self::withoutTransientMeta($user->meta ?? []);
        if ($cleanMeta !== ($user->meta ?? [])) {
            $user->update(['meta' => $cleanMeta]);
        }

        $payload ??= trim(explode(' ', $bot->message()?->text ?? '', 2)[1] ?? '');

        // «شمارهٔ خود را در ربات تأیید کنید» — where the mini app and a section's refusal send a customer
        // (t.me/<bot>?start=phone). Asks for the number; already verified (or an admin) it is just /start.
        if ($payload === 'phone' && PhoneGate::sections($tenant) !== [] && ! PhoneGate::verified($user)
            && ! self::isAdmin($tenant, (int) $user->telegram_id) && BuyGate::invited($bot, $tenant, $user)) {
            PhoneGate::markBlockedUser($user);
            PhoneGate::ask($bot, $tenant);

            return;
        }

        // Back from a gateway that returns its customer to the bot rather than to a web page (تتراپی): their payment is
        // asked about now. Somebody else's id falls through to an ordinary /start.
        if (preg_match('/^paid-(\d{1,18})$/', $payload, $paid) && app(OnlinePaymentScreen::class)->returned(self::context($bot, $tenant), (int) $paid[1])) {
            return;
        }

        // The two shortcut payloads below open a screen straight away, so they would otherwise run
        // BEFORE the invite-only gate further down — and a stranger holding a `menu_invite` link from
        // a channel bio got the invite screen (with a referral link of their own, which then admits
        // anybody), support, or a custom button, past the door that turns them away at a bare
        // `/start`. Neither payload carries an invitation, so the gate can be asked first.
        if (($payload === 'topup' || TopUpHandoff::amountFrom($payload) !== null || str_starts_with($payload, BroadcastButton::DEEP_LINK) || str_starts_with($payload, BroadcastButton::RAFFLE_LINK))
            && ! BuyGate::invited($bot, $tenant, $user)) {
            return;
        }

        // The onboarding gate (rules, and channels when the shop enforces them on /start) stands in
        // front of every payload that opens a screen by itself. The payload is kept with the gate and
        // replayed once the customer is through, so a deep link is never swallowed by the rules.
        if (($payload === 'topup' || TopUpHandoff::amountFrom($payload) !== null || str_starts_with($payload, BroadcastButton::DEEP_LINK))
            && ! OnboardingGate::passes($bot, $tenant, $user, OnboardingGate::START, ['start' => $payload])) {
            return;
        }

        // «👤 پروندهٔ مشتری در ربات» on a mini-app ticket (MiniApp::ADMIN_USER_START): the customer's card,
        // for an admin who holds `users` as an owner. UserAdminScreen::detail() checks the same scope and
        // the shop again, so an id from another shop is «not found». Anyone else gets the plain /start.
        if (preg_match('/^'.MiniApp::ADMIN_USER_START.'(\d{1,18})$/', $payload, $adminUser) === 1
            && app(Guards::class)->owner($tenant, (int) $user->telegram_id, 'users')->allowed) {
            if (SyntheticTap::open($bot, 'auser:'.$adminUser[1], '⏳ …')) {
                return;
            }
        }

        // Mini-app deep link: t.me/<bot>?start=topup → jump straight to the wallet top-up menu.
        if ($payload === 'topup') {
            app(WalletScreen::class)->topUpMenu(self::context($bot, $tenant));

            return;
        }

        // The mini app's «این مبلغ را از داخل ربات پرداخت کنید»: t.me/<bot>?start=topup_<amount> → the
        // top-up invoice for that amount (every limit is asked again by the invoice and by pay()).
        if (($topupAmount = TopUpHandoff::amountFrom($payload)) !== null) {
            app(WalletScreen::class)->topUpFor(self::context($bot, $tenant), $topupAmount);

            return;
        }

        // A reseller sent here by their sub-bot to pay for one stock purchase through the gateway
        // (ResellerCredit::directPayUrl): the shop's own invoice for that plan and server, the very
        // screen «🛒 خرید» ends on. Only a trading reseller gets it — anybody else, and a purchase
        // that is no longer sellable, lands on the menu — and `buypp:` asks every gate again.
        if (preg_match('/^'.ResellerCredit::BUY_PREFIX.'(\d{1,12})_(\d{1,12})$/', $payload, $rbuy) === 1) {
            $panelId = $user->reseller?->isTrading()
                ? Location::whereKey((int) $rbuy[2])->value('panel_id')
                : null;
            if ($panelId !== null && SyntheticTap::open($bot, "buypp:{$panelId}:{$rbuy[1]}", '⏳ …')) {
                return;
            }
            self::mainMenu($bot, $tenant);

            return;
        }

        if (str_starts_with($payload, MiniAppInvoice::PAYMENT_PREFIX)) {
            $id = substr($payload, strlen(MiniAppInvoice::PAYMENT_PREFIX));
            $order = ctype_digit($id) && strlen($id) <= 18
                ? Order::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->where('status', 'pending')->find($id)
                : null;
            if (! $order || ! MiniAppInvoice::minted($order) || $order->payments()->awaitingReview()->exists()) {
                $bot->sendMessage(
                    text: 'این فاکتور برای پرداخت در دسترس نیست.',
                    reply_markup: new InlineKeyboardMarkup()->addRow(
                        new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main'),
                    ),
                );

                return;
            }

            if (($order->type !== 'renew' && ! BuyGate::invited($bot, $tenant, $user))
                || ! OnboardingGate::passes($bot, $tenant, $user, OnboardingGate::BUY, ['start' => $payload])) {
                return;
            }

            app(BuyScreen::class)->sendInvoice(self::context($bot, $tenant), $order);

            return;
        }

        // A channel post's own button: t.me/<bot>?start=menu_buy.
        //
        // A post in a channel cannot carry a `callback_data` button — the follower who taps it is not
        // in a chat with the bot, so the tap goes nowhere and the shop's «🛒 خرید» is dead in front of
        // its whole audience. The button is a deep link instead, and this is the other half of it:
        // the same screen the in-bot menu button draws, opened by name. Every main-menu button has
        // one (the admin's «🔗 لینک‌های میان‌بر» lists them), but only a main-menu button: the id is
        // looked up in this shop's layout and mapped to that button's own callback, so the payload
        // cannot address an admin screen, and the button's switches apply exactly as they do in
        // the menu. See MenuShortcuts.
        if (str_starts_with($payload, BroadcastButton::DEEP_LINK)) {
            $menu = substr($payload, strlen(BroadcastButton::DEEP_LINK));
            if (MenuShortcuts::reachable($tenant, $user, $menu, self::isAdmin($tenant, (int) $user->telegram_id))) {
                // A web_app button is opened by Telegram, never by a callback, so there is nothing
                // to replay: hand the mini app over as a button of its own.
                if ($menu === 'miniapp') {
                    app(HomeScreen::class)->openMiniApp(self::context($bot, $tenant));

                    return;
                }
                $callback = MenuShortcuts::callback($tenant, $menu);
                if ($callback !== null && SyntheticTap::open($bot, $callback, '⏳ …')) {
                    return;
                }
            }

            // An id that is no longer offered (a menu the shop has since hidden) falls through to the
            // front door rather than telling somebody about a section they cannot use.
            self::mainMenu($bot, $tenant);

            return;
        }

        // A raffle posted in a channel: t.me/<bot>?start=raffle_<id> — «🎟 شرکت در قرعه‌کشی» under the
        // post. A follower who taps it lands here, often for the first time, and is entered exactly as
        // the in-bot button enters a customer: RaffleScreen::join() asks the shop's rules and channels
        // first (and replays the join once they are through), then every raffle rule; its alerts are
        // written into the anchor message, since there is no tap here to alert on.
        if (preg_match('/^'.BroadcastButton::RAFFLE_LINK.'(\d+)$/', $payload, $raffleLink) === 1) {
            if (SyntheticTap::open($bot, 'rafjoin:'.$raffleLink[1], '⏳ …')) {
                return;
            }
            self::mainMenu($bot, $tenant);

            return;
        }

        // Own referral link → clear feedback instead of a silent no-op (also confirms the deep
        // link actually reached the bot).
        if (! $resumed && $payload !== '' && ctype_digit($payload) && (int) $payload === (int) $user->telegram_id) {
            $bot->sendMessage(text: '❌ نمی‌توانید با لینک دعوت خودتان وارد شوید؛ این لینک را برای دوستانتان بفرستید.');
            self::mainMenu($bot, $tenant);

            return;
        }

        // Referral deep link: t.me/<bot>?start=<referrer_telegram_id>
        //
        // Only for a GENUINELY NEW member: the row this very /start created, or one that has never bought
        // anything (a stranger turned away at an invite-only door, or a /start in a group, leaves a row
        // behind). An existing customer opening somebody's link is not being invited, and attributing them
        // handed out the welcome credit and the referrer's milestones and commission for people the shop
        // already had.
        if ($payload && self::isNewMember($user) && ! $user->referrer_id && ctype_digit($payload) && (int) $payload !== (int) $user->telegram_id) {
            $ref = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', (int) $payload)->first();
            // Never somebody this person invited themselves — see ReferralRewards::inDownline().
            if ($ref && ! ReferralRewards::inDownline($ref, $user)) {
                $user->update(['referrer_id' => $ref->id]);
                // «🚨 دعوت مشکوک»: alert-only — the rewards below are paid exactly as before.
                ReferralAlerts::check($tenant, $ref);

                // The welcome gift, the referrer's milestones and trial reward — paid now if this
                // person is already through the rules and channels, OWED until they are otherwise, so
                // a link opened by accounts that never accept anything pays nobody. See ReferralRewards.
                ReferralRewards::attributed(self::context($bot, $tenant), $user, $ref);
            }
        }

        // Invite-only shops: checked AFTER the referral payload above, so somebody arriving on a
        // link is admitted by the same /start that would otherwise turn them away.
        if (! BuyGate::invited($bot, $tenant, $user->fresh() ?? $user)) {
            return;
        }

        // …and the onboarding gate AFTER the attribution above, for the same reason: accepting the
        // rules later must not lose who brought this person. What is left to do — a campaign's plan,
        // its greeting, the menu — is what gets replayed.
        if (! OnboardingGate::passes($bot, $tenant, $user->fresh() ?? $user, OnboardingGate::START, ['start' => $payload])) {
            return;
        }

        self::mainMenu($bot, $tenant);
    }

    /** Created by this update, or a row that has never paid for or held a service. */
    protected static function isNewMember(BotUser $user): bool
    {
        if ($user->wasRecentlyCreated) {
            return true;
        }

        return ! Order::where('bot_user_id', $user->id)->whereIn('status', Order::PAID_STATES)->exists()
            && ! Account::where('bot_user_id', $user->id)->exists();
    }

    protected static function mainMenu(Nutgram $bot, Tenant $tenant, bool $edit = false): void
    {
        app(HomeScreen::class)->show(self::context($bot, $tenant), $edit);
    }

    /**
     * «✅ قوانین را می‌پذیرم» / «✅ بررسی و ادامه» — then carry on where the gate stopped them.
     *
     * GateScreen decides whether they are through; this replays the journey, because both halves of
     * a journey live here: a /start payload goes back through the start route (a deep link survives
     * the rules), and a tap is drawn in a fresh message under the gate, which stays in the chat as
     * the record of what was accepted.
     */
    protected static function gateContinue(Nutgram $bot, Tenant $tenant, int $version): void
    {
        $resume = app(GateScreen::class)->confirm(self::context($bot, $tenant), $version);
        if ($resume === null) {
            return;
        }

        // Through the gate: whatever an invite earned while it was up is paid now.
        ReferralRewards::settle(self::context($bot, $tenant), self::user($bot, $tenant)->fresh() ?? self::user($bot, $tenant));

        if (isset($resume['start'])) {
            self::startRoute($bot, $tenant, $resume['start'], resumed: true);

            return;
        }

        $tap = $resume['tap'] ?? 'menu:main';
        if ($tap === 'menu:main' || ! SyntheticTap::open($bot, $tap)) {
            self::mainMenu($bot, $tenant);
        }
    }

    /**
     * `/admin` — the panel, opened directly.
     *
     * A non-admin gets the shop's main menu, exactly as /start would give them — not a refusal.
     * «شما ادمین نیستید» is a yes/no oracle for whether an account runs this shop, answered to
     * anybody who types one word.
     */
    protected static function openAdmin(Nutgram $bot, Tenant $tenant): void
    {
        // Private chats only, like /start: in the shop's group «/admin» drew the whole admin panel —
        // revenue, customers, every switch — for every member to read, and a non-admin got the main
        // menu (and its bottom keyboard, which in a group is everybody's).
        if (! self::isPrivateChat($bot)) {
            // The same sentence for admins and everyone else: «/admin» must not become a way to
            // learn who runs the shop.
            self::pointToPrivateChat($bot, $tenant);

            return;
        }
        if (! self::isAdmin($tenant, (int) $bot->userId())) {
            self::mainMenu($bot, $tenant);

            return;
        }

        app(AdminHubScreen::class)->open(self::context($bot, $tenant));
    }

    /** What the whole-bot phone lock lets through: the contact, /start, and the onboarding gate's button. */
    protected static function phoneLockAllows(Nutgram $bot): bool
    {
        $message = $bot->message();
        if ($message !== null) {
            // A Stars payment already made: its stars are spent, so the handler must record it.
            if ($message->contact !== null || $message->successful_payment !== null) {
                return true;
            }
            $text = trim((string) ($message->text ?? ''));

            return $text === '/start' || str_starts_with($text, '/start ') || str_starts_with($text, '/start@');
        }
        $callback = $bot->callbackQuery();
        if ($callback !== null) {
            return str_starts_with((string) $callback->data, 'gateok:');
        }

        return true; // not a message or a tap: nothing to answer
    }

    /** Ask the user to share their phone (Telegram contact). Returns true if already verified. */
    protected static function requirePhone(Nutgram $bot, Tenant $tenant): bool
    {
        return BuyGate::sharedPhone($bot, $tenant, self::user($bot, $tenant));
    }

    // ── Help / FAQ / apps (customer self-service) ────────────────────────

    // ── Lottery / spin-to-win (growth) ───────────────────────────────────

    protected static function statusEmoji(string $status): string
    {
        return Ui::statusDot($status);
    }

    protected static function statusLabel(string $status): string
    {
        return Ui::serviceStatus($status);
    }

    /** Persian label for an order's lifecycle status — admin screens must never show the raw enum. */
    protected static function orderStatusLabel(string $status): string
    {
        return Ui::orderStatus($status);
    }

    /** Persian label for a reseller's account status. */
    protected static function resellerStatusLabel(string $status): string
    {
        return Ui::resellerStatus($status);
    }

    /** Customer-facing service name — their custom label, else the panel id. */
    protected static function accountLabel(Account $account): string
    {
        return Ui::accountName($account);
    }

    /**
     * Shown when the customer asks for a panel-side change on a pool-sold (manual) config.
     * Those are handed out from a pre-loaded pool and belong to no panel, so there is nothing to
     * renew, extend or top up — the seller has to issue a fresh config by hand.
     */
    protected const NO_PANEL_NOTICE = PanelBacked::NOTICE;

    protected static function findAccount(Nutgram $bot, Tenant $tenant, int $id): ?Account
    {
        $user = self::user($bot, $tenant);
        $account = Account::where('tenant_id', $tenant->id)->where('bot_user_id', $user->id)->find($id);

        if (! $account) {
            $bot->answerCallbackQuery(text: 'سرویس یافت نشد.', show_alert: true);
        }

        return $account;
    }

    /**
     * Public bridges for migrated screens whose neighbours have not moved yet.
     *
     * A screen reaching back into the handler layer is a temporary edge, and naming it is what keeps
     * it temporary: each of these is one call site to repoint when its domain migrates, rather than a
     * grep for a protected static across thirty files.
     */
    public static function renderPaymentScreenFor(Nutgram $bot, Tenant $tenant, Order $order): void
    {
        app(InvoiceScreen::class)->show(self::context($bot, $tenant), $order);
    }

    /** @return array<string, mixed> */
    public static function resellerAdjustFor(BotUser $user, int $price): int
    {
        return self::resellerAdjust($user, $price);
    }

    public static function findByUsernameFor(Tenant $tenant, string $username): ?BotUser
    {
        return self::findByUsername($tenant, $username);
    }

    public static function tellUserFrom(Nutgram $bot, ?BotUser $user, string $text, ?InlineKeyboardMarkup $keyboard = null): void
    {
        CustomerNotice::tell($bot, $user, $text, $keyboard);
    }

    protected static function backKeyboard(): InlineKeyboardMarkup
    {
        return new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('🏠 منوی اصلی', callback_data: 'menu:main'));
    }

    protected static function cancelKeyboard(): InlineKeyboardMarkup
    {
        return new InlineKeyboardMarkup()
            ->addRow(new InlineKeyboardButton('❌ لغو', callback_data: 'cancel'));
    }

    // ── wizard steps: trail, back navigation, progress ───────────────────

    protected static function stepKeyboardFor(BotUser $user): InlineKeyboardMarkup
    {
        return app(StepRenderer::class)->keyboardFor($user);
    }

    /**
     * Ask for one wizard step: arm the state, remember the question, and render it.
     *
     * The trail stores each step's prompt TEXT alongside its state, which is what makes going back
     * possible without a registry of every prompt in the bot. The question was already composed here
     * at arming time; keeping a copy costs a few hundred bytes of `meta` and means "back" can re-ask
     * a step verbatim without any handler knowing it is being replayed.
     *
     * Passing $step/$total also puts the «(۴ از ۶)» marker on every prompt from one place, so a
     * wizard cannot ship half its steps numbered and half not.
     */
    protected static function askStep(
        Nutgram $bot,
        BotUser $user,
        string $state,
        string $prompt,
        int $step = 0,
        int $total = 0,
        bool $edit = false,
        ?string $parseMode = null,
    ): void {
        app(StepRenderer::class)->ask($bot, $user, $state, $prompt, $step, $total, $edit, $parseMode);
    }

    /**
     * Record a BUTTON step on the trail — one that picks from a keyboard rather than typing.
     *
     * A picker's screen cannot be replayed from stored text the way a question can, so the trail
     * stores the callback that renders it instead. Those renderers are idempotent (choosing the same
     * panel again just redraws the category list), which is what makes replaying one safe.
     *
     * Without this, «back» from the first TYPED step of the plan wizard would leave the wizard
     * altogether — so the two choices the admin had already made would be thrown away to correct the
     * third, which is the whole complaint about cancel-only wizards, just moved.
     */
    protected static function pushNavStep(BotUser $user, string $target, int $step = 0, int $total = 0): void
    {
        $trail = self::pushStep($user->meta['step_trail'] ?? [], $target, '', $step, $total);
        $trail[count($trail) - 1]['nav'] = true;

        $user->update(['meta' => array_merge($user->meta ?? [], ['step_trail' => $trail])]);
    }

    /**
     * Re-render a button step from its callback.
     *
     * Deliberately a closed list: replaying an arbitrary callback on the user's behalf would be a way
     * to reach handlers without their own guards. Everything here is a wizard picker that redraws a
     * screen and writes nothing but the choice it is re-offering.
     */
    protected static function renderStepScreen(Nutgram $bot, Tenant $tenant, string $target): bool
    {
        [$action, $arg] = array_pad(explode(':', $target, 2), 2, null);

        return match ($action) {
            'plannew' => app(PlanScreen::class)->create(self::context($bot, $tenant)) ?? true,
            // «➕ پلن نمایندگی تازه»: the same step one, born reseller-only (owner-gated, as its button).
            'rlvlplannew' => app(ResellerLevelScreen::class)->newPlan(self::context($bot, $tenant)) ?? true,
            'planp' => app(PlanScreen::class)->pickPanel(self::context($bot, $tenant), (int) $arg) ?? true,
            'planwcat' => app(PlanScreen::class)->categoryPicker(self::context($bot, $tenant)) ?? true,
            'planbatch' => app(PlanScreen::class)->create(self::context($bot, $tenant), batch: true) ?? true,
            'pbunit' => app(PlanScreen::class)->durationUnitStep(self::context($bot, $tenant)) ?? true,
            'pbvols' => app(PlanBatchScreen::class)->redraw(self::context($bot, $tenant)) ?? true,
            'panelnew' => app(PanelScreen::class)->create(self::context($bot, $tenant)) ?? true,
            'discnew' => app(DiscountScreen::class)->create(self::context($bot, $tenant)) ?? true,
            // The switch-schedule wizard's four picker screens. Every one of its steps is a keyboard
            // rather than a question, so without these «◀️ مرحله قبل» had nothing to replay: it fell
            // through to the cancel path and threw away the answers instead of stepping back one.
            default => false,
        };
    }

    protected static function stepPrompt(string $prompt, int $step, int $total): string
    {
        return app(StepRenderer::class)->prompt($prompt, $step, $total);
    }

    protected static function pushStep(
        array $trail,
        string $state,
        string $prompt,
        int $step = 0,
        int $total = 0,
        ?string $parseMode = null,
    ): array {
        return app(WizardState::class)->push($trail, $state, $prompt, $step, $total, $parseMode);
    }

    /**
     * «◀️ مرحله قبل» — drop the current step and re-ask the one before it.
     *
     * The value the user already gave for the earlier step stays in the wizard payload until they
     * answer again, so nothing needs unwinding: answering overwrites it. Backing out of the FIRST
     * step leaves the wizard, which is the same journey as cancelling — and cancelling from step one
     * discards nothing, so it goes straight through without asking.
     */
    protected static function wizardBack(Nutgram $bot, Tenant $tenant): void
    {
        $user = self::user($bot, $tenant);
        $trail = array_values(array_filter(
            $user->meta['step_trail'] ?? [],
            fn ($entry) => is_array($entry) && isset($entry['s']),
        ));

        // Pop only when the trail's tail IS the screen being left.
        //
        // Some wizards interleave a keyboard picker between two typed steps without recording it —
        // the picker is drawn by the handler of the question before it. On those screens the tail of
        // the trail is already the previous step, so popping would skip a step, and from step two it
        // would drop the admin out of the wizard entirely. Re-asking the tail is the right move there.
        $tail = end($trail) ?: null;
        $onRecordedScreen = is_array($tail)
            && (($tail['nav'] ?? false) || $tail['s'] === ($user->meta['awaiting'] ?? null));

        if ($onRecordedScreen) {
            array_pop($trail);
        }

        $previous = end($trail) ?: null;

        if (! is_array($previous)) {
            $awaiting = (string) ($user->meta['awaiting'] ?? '');
            $target = $awaiting !== ''
                ? self::cancelDestination($awaiting, self::isAdmin($tenant, (int) $bot->userId()), $tenant->type === 'reseller')
                : self::cancelDestinationFromMeta($user->meta ?? [], 'admin:menu');

            // The same journey as cancelling, so the same draft survives it: backing out of a
            // broadcast's link-button step to the button list must not throw the broadcast away.
            $meta = self::withoutTransientMeta($user->meta ?? []);
            $draftKey = app(CancelRouter::class)->keepsDraft($target);
            if ($draftKey !== null && ! empty($user->meta[$draftKey])) {
                $meta[$draftKey] = $user->meta[$draftKey];
            }
            $user->update(['meta' => $meta]);
            self::navigateAfterCancel($bot, $tenant, $user, $target);

            return;
        }

        // A button step: disarm any typed state and let the picker redraw itself. Its renderer pushes
        // the same trail entry back on, so the trail stays the route the user is standing on.
        if ($previous['nav'] ?? false) {
            $user->update(['meta' => array_merge($user->meta ?? [], [
                'awaiting' => null,
                'step_trail' => $trail,
            ])]);

            if (self::renderStepScreen($bot, $tenant, (string) $previous['s'])) {
                return;
            }

            // The screen is no longer replayable (a renderer was removed). Leaving the user on a dead
            // prompt would be worse than putting them back on the list they started from.
            self::cancelNow($bot, $tenant, $user->fresh() ?? $user);

            return;
        }

        $user->update(['meta' => array_merge($user->meta ?? [], [
            'awaiting' => $previous['s'],
            'step_trail' => $trail,
        ])]);

        app(StepRenderer::class)->replay($bot, $previous, count($trail));
    }

    protected static function cancel(Nutgram $bot, Tenant $tenant): void
    {
        $user = self::user($bot, $tenant);
        // A reply given up on: the customer's «پشتیبانی در حال نوشتن…» goes now, not 90 seconds later.
        app(TicketAdminScreen::class)->abandonReply($tenant, $user);

        // Cancelling a reply that was armed from a notify channel: drop the arm and put the ticket
        // card back where the prompt stood. The normal navigation below would publish the private
        // admin menu into the channel, in front of the shop's subscribers.
        $channelReply = $user->meta['channel_reply'] ?? null;
        $chatId = (int) ($bot->chatId() ?? 0);
        if (is_array($channelReply) && $chatId !== 0 && $chatId === (int) ($channelReply['chat_id'] ?? 0)) {
            app(ChannelReplyScreen::class)->clear($user);
            $ticketId = (int) ($channelReply['ticket_id'] ?? 0);
            if ($ticketId > 0) {
                app(TicketAdminScreen::class)->view(self::context($bot, $tenant), $ticketId);
            } else {
                $bot->editMessageText(text: '❌ لغو شد.');
                $bot->answerCallbackQuery();
            }

            return;
        }

        // Several steps in, cancelling silently destroys work the user cannot get back. Ask — but
        // only then: confirming a cancel that discards nothing is friction for its own sake, and it
        // would land on the single-question flows, which are most of them.
        if (self::wizardWorkAtRisk($user) >= 3) {
            $bot->editMessageText(
                text: "⚠️ لغو کردن، پاسخ‌هایی که تا این‌جا داده‌اید را پاک می‌کند.\nمطمئنید؟",
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    new InlineKeyboardButton('❌ بله، لغو کن', callback_data: 'cancelyes'),
                    new InlineKeyboardButton('↩️ ادامه می‌دهم', callback_data: 'cancelkeep'),
                ),
            );
            $bot->answerCallbackQuery();

            return;
        }

        self::cancelNow($bot, $tenant, $user);
    }

    /** «🗑 بله، لغو کن» — they were asked and said yes. */
    protected static function cancelConfirmed(Nutgram $bot, Tenant $tenant): void
    {
        self::cancelNow($bot, $tenant, self::user($bot, $tenant));
    }

    /**
     * «↩️ ادامه می‌دهم» — put the question back, unchanged.
     *
     * The trail still holds the current step's wording, so the prompt they were looking at before the
     * confirmation replaced it can be restored exactly rather than approximated.
     */
    protected static function cancelResume(Nutgram $bot, Tenant $tenant): void
    {
        $user = self::user($bot, $tenant);
        $trail = array_values(array_filter(
            $user->meta['step_trail'] ?? [],
            fn ($entry) => is_array($entry) && isset($entry['s']),
        ));
        $current = end($trail) ?: null;

        if (! is_array($current)) {
            self::cancelNow($bot, $tenant, $user);

            return;
        }

        app(StepRenderer::class)->replay($bot, $current, count($trail));
    }

    protected static function wizardWorkAtRisk(BotUser $user): int
    {
        return app(WizardState::class)->answersAtRisk($user);
    }

    /** Clear the wizard and go to its nearest safe parent screen. */
    protected static function cancelNow(Nutgram $bot, Tenant $tenant, BotUser $user): void
    {
        $awaiting = (string) ($user->meta['awaiting'] ?? '');
        $target = self::cancelDestination($awaiting, self::isAdmin($tenant, (int) $bot->userId()), $tenant->type === 'reseller');
        if ($awaiting === '') {
            $target = self::cancelDestinationFromMeta($user->meta ?? [], $target);
            if ($paymentId = (int) ($user->meta['awaiting_payment'] ?? 0)) {
                $payment = Payment::where('tenant_id', $tenant->id)->whereKey($paymentId)
                    ->whereHas('order', fn ($query) => $query->where('bot_user_id', $user->id))->first();
                if ($payment?->order_id) {
                    $target = 'orderback:'.$payment->order_id;
                }
            }
        }

        // Clear all transient wizard/awaiting state, not just awaiting + broadcast — except the
        // composed draft when the cancel lands on a screen drawn from it (CancelRouter::keepsDraft).
        $meta = self::withoutTransientMeta($user->meta ?? []);
        $draftKey = app(CancelRouter::class)->keepsDraft($target);
        if ($draftKey !== null && ! empty($user->meta[$draftKey])) {
            $meta[$draftKey] = $user->meta[$draftKey];
        }
        $user->update(['meta' => $meta]);

        self::navigateAfterCancel($bot, $tenant, $user, $target);
    }

    protected static function withoutTransientMeta(array $meta): array
    {
        return app(WizardState::class)->withoutTransient($meta);
    }

    /**
     * A number the user actually typed, or null when they typed no digits at all.
     *
     * Every numeric step in the bot normalises Persian digits and strips non-digits, and for a long
     * time they all then cast the result to int — so «صد هزار» and «ten gigs» and an emoji all became
     * 0, and 0 is a legal value almost everywhere. The consequences ranged from harmless (a reminder
     * threshold of 0 means «off») to giving product away: a plan at price 0, a custom service with
     * unlimited traffic, a per-GB rate of 0.
     *
     * Distinguishing «they typed zero» from «they typed nothing numeric» is the whole job, which is
     * why this returns null rather than a sentinel int — every deliberate 0 keeps working, and only
     * input with no number in it is refused.
     */
    protected static function digitsOrNull(string $input): ?int
    {
        return Num::intOrNull($input);
    }

    /**
     * Trim a free-text value to something that can safely be rendered back into a keyboard label.
     *
     * Length caps were applied uncomfortably unevenly — a reseller's brand name was cut to 60
     * characters while a plan name was taken whole and then drawn into every buy keyboard, where an
     * over-long one pushes the row out of shape on a phone. Control characters are stripped for the
     * same reason: a newline inside a button label breaks the layout of the whole markup.
     */
    protected static function sanitizeName(string $value, int $limit = 60): string
    {
        return Ui::label($value, $limit);
    }

    protected static function rearm(BotUser $user, string $awaiting): void
    {
        app(WizardState::class)->arm($user, $awaiting);
    }

    protected static function stepHasExpired(BotUser $user): bool
    {
        return app(WizardState::class)->hasExpired($user);
    }

    protected static function cancelDestinationFromMeta(array $meta, string $default): string
    {
        return app(CancelRouter::class)->destinationFromMeta($meta, $default);
    }

    /**
     * Resolve a wizard's nearest safe parent screen.
     *
     * The 90-arm routing table itself moved to CancelRouter, where it can be held without a bot. This
     * shim stays because ~20 call sites and two source-scanning guards name it, and because a static
     * facade over an injected service is how every other kernel extraction here was landed.
     */
    protected static function cancelDestination(string $awaiting, bool $isAdmin, bool $isResellerBot = false): string
    {
        return app(CancelRouter::class)->destination($awaiting, $isAdmin, $isResellerBot);
    }

    /**
     * Where a cancelled wizard lands.
     *
     * One line now: App\Bot\Kernel\CancelRouter owns the whole table, because every destination is a
     * screen and the router is the thing that knows how to reach one. This was 114 lines of match
     * arms whose only job was to translate a callback string into a method call — the same shape as
     * the fallback router, and it belongs in the same place for the same reason.
     *
     * An unknown target lands on the admin root rather than nowhere: a wizard cancelled from a screen
     * that has since been renamed should still put the person somewhere they can navigate from.
     */
    protected static function navigateAfterCancel(Nutgram $bot, Tenant $tenant, BotUser $user, string $target): void
    {
        // The main menu is drawn here, not by a Screen the router knows: without this arm a CUSTOMER's
        // «❌ انصراف» with nothing armed (e.g. a crypto-gateway invoice) fell through to the admin hub below and was
        // answered «دسترسی ندارید».
        if ($target === 'menu:main') {
            self::mainMenu($bot, $tenant, edit: true);

            return;
        }
        if (! app(CancelRouter::class)->navigate(self::context($bot, $tenant), $target)) {
            // Somewhere they can navigate from — the admin root only for an admin.
            self::isAdmin($tenant, (int) $bot->userId())
                ? app(AdminHubScreen::class)->index(self::context($bot, $tenant))
                : self::mainMenu($bot, $tenant, edit: true);
        }
    }

    // ── Admin panel ───────────────────────────────────────

    /**
     * Should this update be handled at all, with the shop's master switch off?
     *
     * Staff, not admins, and the difference is the point. A shop turned off is a shop whose only way
     * back on is somebody reaching the settings screen from inside Telegram — so the gate that
     * decides who may still knock has to be the widest reading of «works here» the tenant has, or
     * turning the bot off becomes a way to lock its own owner out permanently. Guards::isStaff is
     * that reading; it grants nothing on its own, because every admin screen behind this asks
     * isAdmin() again for itself.
     */
    protected static function canProcessBotUpdate(Tenant $tenant, ?int $telegramId): bool
    {
        return $tenant->switch('bot', true)
            || ($telegramId !== null && app(Guards::class)->isStaff($tenant, $telegramId));
    }

    /**
     * Is the bot talking to one person, or standing in a room?
     *
     * `chat()->type` is a BACKED ENUM in this Nutgram version, and the field is declared
     * `#[EnumOrScalar]` — so it can arrive as ChatType::PRIVATE or as the plain string a hand-built
     * update carries. Comparing it to `'private'` is therefore false for every real chat, which is
     * the sort of mistake that reads correct and silences the bot everywhere. Normalise, then compare.
     *
     * No chat at all (a poll answer, an inline query) is treated as private: those are one person's
     * action, and there is no room to interrupt.
     */
    /**
     * A command typed in a group, answered to its sender ALONE (Bot API 10.2 ephemeral messages):
     * «open me in private», with the button that does. Before this the bot said nothing, and the
     * person who typed «/start» in the shop's group was left wondering whether it was broken.
     *
     * Nothing else: no payload is carried into the link, so a `/start <referrer>` typed in a group
     * still attributes nobody. Groups only — a channel has no sender to whisper to — and any refusal
     * (an older group, a bot without the right to post) is the old silence, never an error.
     */
    protected static function pointToPrivateChat(Nutgram $bot, Tenant $tenant): void
    {
        $user = $bot->userId();
        $type = $bot->chat()?->type;
        $type = $type instanceof ChatType ? $type->value : (string) $type;
        $username = ltrim((string) $tenant->bot_username, '@');

        if ($user === null || $username === '' || ! in_array($type, ['group', 'supergroup'], true)) {
            return;
        }

        try {
            $bot->sendMessage(
                text: '👋 برای استفاده از ربات، آن را در چت خصوصی باز کنید.',
                chat_id: $bot->chatId(),
                reply_markup: new InlineKeyboardMarkup()->addRow(
                    new InlineKeyboardButton('🤖 باز کردن ربات', url: "https://t.me/{$username}"),
                ),
                ephemeral_message_parameters: new EphemeralMessageParameters(receiver_user_id: (int) $user),
            );
        } catch (Throwable) {
            // An older group, or a bot that may not post here: the old silence.
        }
    }

    protected static function isPrivateChat(Nutgram $bot): bool
    {
        $type = $bot->chat()?->type;

        if ($type === null) {
            return true;
        }

        return ($type instanceof ChatType ? $type->value : (string) $type) === 'private';
    }

    protected static function isSalesCallback(string $callbackData): bool
    {
        // `buyproducts` and `buypcat:` are the categorised product root and its categories. They
        // shipped after this list was written, so a closed shop answered them with the screen's own
        // «فروش موقتاً غیرفعال است» instead of this gate's wording — the shop was never open, only
        // inconsistent about saying so.
        foreach (['menu:buy', 'menu:store', 'buyp:', 'buypc:', 'buypp:', 'buyptab:', 'buymanual', 'buyproducts', 'buypcat:', 'buyprod:', 'cat:', 'cattab:', 'plan:', 'loc:', 'orderback:', 'custom:start', 'custom:loc:', 'customrand', 'customloc:', 'customusr:', 'svcnm:'] as $prefix) {
            if ($callbackData === $prefix || str_starts_with($callbackData, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected static function menuButtonForCallback(string $callbackData): ?string
    {
        return [
            'menu:buy' => 'buy',
            'menu:trial' => 'trial',
            'menu:services' => 'services',
            'menu:wallet' => 'wallet',
            'menu:invite' => 'invite',
            'menu:support' => 'support',
            'menu:lottery' => 'lottery',
            'lotteryspin' => 'lottery',
            'menu:account' => 'account',
            'menu:help' => 'help',
            'menu:store' => 'store',
            // NOT `reseller:menu` => 'reseller'. That one callback serves two buttons — the offer to
            // apply and an approved reseller's way into their own panel — so refusing it here would
            // close a shop's applications by locking its resellers out. ResellerSelfScreen asks the
            // same question of the application path alone (see applicationsOpen()).
        ][$callbackData] ?? null;
    }

    protected static function isAdmin(Tenant $tenant, int $telegramId): bool
    {
        return app(Guards::class)->isAdmin($tenant, $telegramId);
    }

    /**
     * Count this user's updates inside a FIXED FLOOD_WINDOW, atomically.
     *
     * Extracted so the window's edges are testable — the two bugs it replaces were both invisible
     * from the middleware that called it.
     *
     * `Cache::get()` + `Cache::put()` was a read-modify-write: two updates arriving together both
     * read the same value and both wrote the same increment, so the cap undercounted during exactly
     * the burst it exists to stop.
     *
     * `put()` also re-set the TTL on every hit, which quietly turned the window into a sliding one
     * that never closed. Anyone sustaining more than two updates per ten seconds — a customer
     * thumbing down a long plan list — kept pushing the expiry forward, crossed the limit after a
     * few seconds, and then stayed throttled for as long as they kept tapping. `add()` seeds the
     * window and only that seed carries a TTL, so the count now resets FLOOD_WINDOW seconds after
     * the FIRST update in the window, whatever happens in between.
     *
     * …and `add()` + `increment()` had a hole of its own. When the counter expired between the two
     * calls, Redis INCRBY re-created it with NO expiry: that customer's count then never reset, and
     * twenty updates later every message and tap of theirs — `/start` included — was dropped in
     * silence, for good (the mini app, outside this middleware, kept working). The window's clock is
     * now a key of its own, set only when a window opens: no clock means the window is over, and the
     * count starts again whatever the counter holds — which also frees anyone already stuck.
     */
    protected static function floodHits(Tenant $tenant, int $telegramId): int
    {
        $key = "flood:{$tenant->id}:{$telegramId}";

        if (Cache::add($key.':window', 1, self::FLOOD_WINDOW)) {
            Cache::put($key, 1, self::FLOOD_WINDOW);

            return 1;
        }

        $hits = (int) Cache::increment($key);
        // The counter was gone (it outlived nothing, or was forgotten) and the increment re-created it
        // without an expiry: give it one, as the first hit it is.
        if ($hits <= 1) {
            Cache::put($key, 1, self::FLOOD_WINDOW);

            return 1;
        }

        return $hits;
    }

    /**
     * Find one of this tenant's users by @username.
     *
     * The exact match goes first because it is the only form the (tenant_id, username) index can
     * serve — wrapping the column in LOWER() makes it unusable and turns the lookup into a scan of
     * the tenant's whole user table. People type the handle as Telegram displays it, so the indexed
     * probe answers almost every call; the case-folded comparison stays behind it as a fallback so
     * a differently-cased handle still resolves.
     */
    protected static function findByUsername(Tenant $tenant, string $username): ?BotUser
    {
        if ($username === '') {
            return null;
        }

        return BotUser::where('tenant_id', $tenant->id)->where('username', $username)->first()
            ?? BotUser::where('tenant_id', $tenant->id)
                ->whereRaw('LOWER(username) = ?', [mb_strtolower($username)])
                ->first();
    }

    /**
     * What an admin can be given access to, and what to call it.
     *
     * `branding['admin_ids']` is a flat list, so every admin held every power: adding somebody to
     * answer support tickets also handed them panel credentials, retail pricing, mass wallet credit,
     * broadcast-to-everyone, and the ability to remove the other admins. There was no way to hire
     * help — which is the same problem guardOrderReviewer() already works around for one screen.
     *
     * @deprecated Moved to Guards::SCOPES; kept so existing references keep resolving.
     *
     * @var array<string, string>
     */
    public const ADMIN_SCOPES = Guards::SCOPES;

    protected static function adminScopes(Tenant $tenant, int $telegramId): array
    {
        return app(Guards::class)->scopesFor($tenant, $telegramId);
    }

    protected static function isFullAdmin(Tenant $tenant, int $telegramId): bool
    {
        return app(Guards::class)->isFullAdmin($tenant, $telegramId);
    }

    /** Does this admin hold at least one of these scopes? For hubs that gather several sections. */
    protected static function hasAnyScope(Tenant $tenant, int $telegramId, array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if (self::hasScope($tenant, $telegramId, $scope)) {
                return true;
            }
        }

        return false;
    }

    protected static function hasScope(Tenant $tenant, int $telegramId, ?string $scope): bool
    {
        return app(Guards::class)->hasScope($tenant, $telegramId, $scope);
    }

    /**
     * Decide, then render the refusal.
     *
     * The decision moved to Guards; what stays here is the answering, because a rejected tap has to
     * be told something and only the bot layer can say it. Same split for guardOwner/guardFullAdmin.
     */
    protected static function guardAdmin(Nutgram $bot, Tenant $tenant, ?string $scope = null): bool
    {
        return self::enforce($bot, $tenant, app(Guards::class)->admin($tenant, (int) $bot->userId(), $scope));
    }

    protected static function guardFullAdmin(Nutgram $bot, Tenant $tenant): bool
    {
        return self::enforce($bot, $tenant, app(Guards::class)->fullAdmin($tenant, (int) $bot->userId()));
    }

    /**
     * Answer a refusal the way that refusal deserves.
     *
     * Most are an alert. A reseller who reached for the owner's section is instead shown their OWN
     * admin menu — a redirect rather than a rejection, and the reason Guards cannot render its own
     * verdicts: it would have to depend on a screen that depends on it.
     */
    private static function enforce(Nutgram $bot, Tenant $tenant, Verdict $verdict): bool
    {
        if ($verdict->allowed) {
            return true;
        }

        if ($verdict->reason === Verdict::RESELLER_NOT_OWNER) {
            self::resellerAdminMenu($bot, $tenant);

            return false;
        }

        if ($alert = $verdict->alert()) {
            $bot->answerCallbackQuery(text: $alert, show_alert: true);
        }

        return false;
    }

    protected static function guardOwner(Nutgram $bot, Tenant $tenant, ?string $scope = null): bool
    {
        return self::enforce($bot, $tenant, app(Guards::class)->owner($tenant, (int) $bot->userId(), $scope));
    }

    /** Public bridge: ResellerSelfScreen fans out to the admins of a stream. */
    public static function fanoutTargets(Tenant $tenant, string $stream): array
    {
        return self::adminFanoutTargets($tenant, $stream);
    }

    /** Public bridge: ResellerSelfScreen returns a reseller to the admin menu. */
    public static function openAdminMenu(Nutgram $bot, Tenant $tenant, bool $edit = false): void
    {
        app(AdminHubScreen::class)->index(self::context($bot, $tenant), $edit);
    }

    protected static function adminFanoutTargets(Tenant $tenant, string $stream): array
    {
        $channel = NotificationChannels::for($tenant, $stream);

        // DMs go to the admins whose section the stream is — the same rule as AdminNotifier.
        return $channel ? [$channel['chat_id']] : AdminNotifier::recipients($tenant, $stream);
    }

    /** Scoped admin for a reseller's own bot: sells the owner's catalog, funded by credit. */
    protected static function resellerAdminMenu(Nutgram $bot, Tenant $tenant): void
    {
        app(ResellerMenuScreen::class)->show(self::context($bot, $tenant));
    }

    // ── Reseller buy-from-credit (spend prepaid credit on the owner's catalog) ─────

    /**
     * The «expiry» line for a service — which for a held service is not a date at all.
     *
     * A service sold as «شروع پس از اولین استفاده» has no end date until the customer first connects,
     * so `Jalali::date(null)` rendered it as «انقضا: —». Technically true and completely unhelpful: it
     * looks like missing data on something they just paid for, and it hides the one fact that makes
     * the purchase make sense — the clock has not started yet, and how long they will get when it does.
     */
    protected static function expiryLine(Account $account): string
    {
        if ($account->starts_on_first_use && ! $account->expires_at) {
            $days = (int) ($account->hold_days ?? 0);
            $duration = $days > 0
                ? ' — با اولین اتصال، '.Num::persian((string) $days).' روز آغاز می‌شود'
                : '';

            return '⏳ هنوز شروع نشده'.$duration;
        }

        return '📅 انقضا: '.Jalali::date($account->expires_at);
    }

    /** Small header showing the service's current usage + expiry, shared by add-flows. */
    protected static function serviceStatusLine(Account $account): string
    {
        $used = round($account->used_traffic_bytes / 1073741824, 2);
        $limit = $account->usageCapLabel();

        return "📊 مصرف: {$used} GB از {$limit}\n".self::expiryLine($account);
    }

    /**
     * When a sale happens inside a reseller's bot, the reseller's prepaid credit covers its
     * cost. Return a customer-facing reason to block the sale (lapsed reseller, or cost would
     * push credit past the allowed floor), or null to allow it.
     */
    protected static function resellerSaleBlock(Tenant $tenant, Order $order): ?string
    {
        // The rule itself lives beside the charge it guards (OrderService::chargeResellerCredit),
        // so the bot and the mini-app can never drift into enforcing different ones.
        return app(OrderService::class)->resellerSaleBlockForOrder($tenant, $order);
    }

    /** Apply the reseller discount (if any) to a computed top-up price. */
    protected static function resellerAdjust(BotUser $user, int $price): int
    {
        // Trading, as every other price path asks: a lapsed N2 kept this discount on the
        // location-change fee alone.
        if ($user->activeReseller() !== null) {
            return (int) round($price * (1 - ((float) $user->reseller->discount_percent / 100)));
        }

        return $price;
    }

    /** Custom-amount entry arrives as a text message (no callback to edit/answer). */

    // ── Extra time (خرید زمان اضافه) ─────────────────────────────────────

    /** Custom-amount entry arrives as a text message (no callback to edit/answer). */

    // ── Buy extra user / concurrent connection (خرید کاربر اضافه) ─────────

    // ── Enable / disable a service (تغییر وضعیت کانفیگ) ───────────────────

    /** A one-button "back to X" keyboard. */
    protected static function backTo(string $callback): InlineKeyboardMarkup
    {
        return new InlineKeyboardMarkup()->addRow(new InlineKeyboardButton('🔙 بازگشت', callback_data: $callback));
    }

    // ── Custom service builder (سرویس دلخواه) ────────────────────────────

    /**
     * Step 3/4 of the custom wizard: the buyer typed a name.
     *
     * Step 4/4 of the custom wizard: the sellable-location picker for the buyer's audience.
     */

    // ── Reseller program ──────────────────────────────────────

    protected static function handleFallback(Nutgram $bot, Tenant $tenant): void
    {
        $text = $bot->message()?->text;

        // Everything below is keyed to a Telegram user. Author-less updates (channel posts and
        // their edits) carry a message but no `from`, so resolving a BotUser here inserted a null
        // telegram_id and threw — losing the update, in silence, mid-flow. Channel posts have their
        // own handler; anything else without an author has nothing to route.
        if ($bot->userId() === null) {
            return;
        }

        // Is this a one-to-one conversation, or a room full of people?
        //
        // The difference decides whether the bot may say anything UNPROMPTED. Added to a shop's
        // channel or group — as a required-join channel, a notify channel, or just because — it used
        // to answer every message it could not route with «برای شروع دستور /start را بزنید», in
        // front of everybody, for as long as anyone kept talking: «هر چند دقیقه یکبار پیام میذاره تو
        // کانال که دکمه شروع رو بزنید».
        //
        // In a group the bot answers only what is addressed to it — a command, or a step somebody
        // armed (which is how an admin replies to a ticket from the notify group). Everything else
        // is silence, because the alternative is a shop's channel being talked over by its own bot.
        $private = self::isPrivateChat($bot);

        if ($text !== null && $text !== '' && ! str_starts_with($text, '/')) {
            $user = self::user($bot, $tenant);
            $awaiting = (string) ($user->meta['awaiting'] ?? '');

            // A tap on the bottom keyboard, which reaches the bot as the button's own words.
            //
            // Private only: the bottom keyboard exists in a private chat, and a group member typing
            // «👛 کیف پول» is talking to the room, not tapping a button. Opening their wallet screen
            // there would publish their balance to everyone in it.
            //
            // The label may belong to the shop's main menu OR to the section keyboard the customer
            // is standing on — a server, a category, a plan, one of their services. ReplyNav answers
            // the second, and it also builds the keyboard for wherever this tap is GOING, which rides
            // on the anchor SyntheticTap is about to send. That is what makes the bottom menu move
            // with the customer instead of staying on the top level for the whole visit.
            //
            // ── A tap wins over an armed step, and that is a change ─────────────────────────
            //
            // This used to run only when nothing was armed, on the reasoning that a wizard asked a
            // question and this message is its answer. True of something a person TYPED. Not true of
            // the words on a button the bot itself put under their thumb one message ago — and the
            // buy flow arms a step on the very tap that opens a plan («🏷 نام اشتراک»), so the
            // customer was left holding a keyboard of plans, «🔙 بازگشت» and «🏠 منوی اصلی» where
            // every single button answered «❌ این نام قابل استفاده نیست». There was one way out, the
            // inline «❌ لغو», and it scrolls away with the message it came on.
            //
            // So a resolved label abandons the step like a cancel would (withoutTransientMeta is what
            // «❌ لغو» itself uses) and navigates. The trade is real and small: somebody whose answer
            // is character-for-character a button on their own current keyboard — emoji included —
            // gets navigation instead. That answer was already ambiguous, and this way the ambiguity
            // costs a retry rather than trapping a customer mid-purchase.
            // «🔄 شروع مجدد» on the compact bar is the whole of `/start`, not a screen to open: the
            // welcome, the membership gates re-checked, every armed step dropped, the keyboard put
            // back. Routed ahead of the tap resolver so it is never mistaken for an ordinary label,
            // and through the same entry point the command uses so the two cannot drift apart.
            if ($private && ReplyMenu::isRestart($tenant, $text)) {
                self::start($bot, $tenant);

                return;
            }

            if ($private && ($tap = ReplyMenu::actionFor($tenant, $text, $user)) !== null) {
                if ($awaiting !== '') {
                    $user->update(['meta' => self::withoutTransientMeta($user->meta ?? [])]);
                    $awaiting = '';
                }
                $context = self::context($bot, $tenant);
                $keyboard = app(ReplyNav::class)->install($context, $tap);

                // …and the screen it draws does not repeat those buttons inline: one menu, not two.
                // Read from the context's own BotUser, which is the instance install() just wrote to —
                // `$user` above is a separate row object and would still be holding the old map.
                $opened = ReplyMirror::during(
                    $keyboard === null ? [] : ReplyNav::installedCallbacks($context->user()),
                    $bot->chatId(),
                    fn (): bool => SyntheticTap::open($bot, $tap, keyboard: $keyboard),
                );

                if ($opened) {
                    return;
                }
            }

            // Waiting for a card receipt but the user sent TEXT → a receipt must be a bare photo.
            //
            // The marker alone is not the question. `awaiting_payment` is cleared on «انصراف» and on
            // a filed receipt, and on nothing else: an approved, rejected or expired payment leaves
            // it behind for ever, and this branch read the bare key. A customer whose card payment
            // closed months ago then had every ordinary sentence — «سلام», a search, a coupon code —
            // answered with «فقط یک عکس از رسید بفرستید» and SWALLOWED, with no way out that does
            // not involve knowing the word «لغو». `awaiting` has a 30-minute TTL; this had none.
            //
            // PaymentReviewScreen owns the definition (the photo path asks the same question of the
            // same marker), and a marker that resolves to no live payment is dropped here rather
            // than left to redirect the next message too.
            if ($private && $awaiting === '' && ($user->meta['awaiting_payment'] ?? null) !== null) {
                if (PaymentReviewScreen::promptedPayment(self::context($bot, $tenant), $user) !== null) {
                    $bot->sendMessage(text: '📸 برای ثبت رسید، لطفاً «فقط یک عکس» از رسید پرداخت بفرستید — بدون هیچ متنی.');

                    return;
                }

                PaymentReviewScreen::forgetStalePrompt($user);
                $user->refresh();
            }

            // A step that has been sitting armed for STEP_TTL_MINUTES is almost certainly abandoned.
            // Consuming this message as its answer is the wrong guess twice over: the value lands in
            // a wizard the user has forgotten, and whatever they actually meant to say is lost. Say
            // the step expired and put them back on the screen it belonged to.
            if ($awaiting !== '' && self::stepHasExpired($user)) {
                $target = self::cancelDestination($awaiting, self::isAdmin($tenant, (int) $bot->userId()), $tenant->type === 'reseller');
                $user->update(['meta' => self::withoutTransientMeta($user->meta ?? [])]);
                $bot->sendMessage(text: '⌛ این مرحله منقضی شد چون مدتی بی‌پاسخ ماند. اگر می‌خواهید ادامه دهید، دوباره از ابتدا شروع کنید.');
                self::navigateAfterCancel($bot, $tenant, $user, $target);

                return;
            }

            if ($awaiting !== '') {
                $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null])]);
                [$action, $context] = array_pad(explode(':', $awaiting, 2), 2, null);

                // Steps whose screen has migrated are dispatched by TextRouter; the match below is
                // what has not moved yet, and it shrinks by an arm each time a domain does.
                if (app(TextRouter::class)->route(self::context($bot, $tenant), $user, (string) $action, $context, $text)) {
                    return;
                }

                match ($action) {
                    'reseller_token' => app(ResellerSelfScreen::class)->saveToken(self::context($bot, $tenant), $user, trim($text)),
                    'resbrand' => app(ResellerSelfScreen::class)->saveBrand(self::context($bot, $tenant), $user, trim($text)),
                    // Safety net: capture a TEXT message for mass-forward here too, in case the
                    // global middleware didn't grab it (handlers are the proven path for text).
                    'refundlookup' => app(RefundScreen::class)->lookup(self::context($bot, $tenant), $user, trim($text)),
                    // An `awaiting` nothing claims is a stale state, not a conversation to restart —
                    // and in a group, saying so out loud is the spam this guard exists to stop.
                    default => $private ? $bot->sendMessage(text: 'برای شروع دستور /start را بزنید.') : null,
                };

                return;
            }
        }

        // Nothing routable. If the person is standing IN a step — they sent a sticker, a voice note,
        // or something starting with «/» where the step wants a value — then «press /start» is the
        // wrong answer twice over: it describes a state they are not in, and it hides the fact that
        // the step is still armed and still waiting. Say what the step wants and leave it armed.
        if ($bot->message() !== null) {
            $user = self::user($bot, $tenant);
            // Said wherever the step was armed, group included: an admin part-way through a ticket
            // reply in the notify group has to be told their sticker was not the answer. (The comment
            // sits above the test on purpose: BotUiIntegrityTest reads back six lines from the
            // `return` to prove a «لغو» prompt left the step armed, and prose inside that window
            // pushes the proof out of sight.)
            if ((string) ($user->meta['awaiting'] ?? '') !== '') {
                $bot->sendMessage(
                    text: '⌨️ این مرحله منتظر یک پیام متنی است. مقدار را به‌صورت متن بفرستید، یا «❌ لغو» را بزنید.',
                    reply_markup: self::cancelKeyboard(),
                );

                return;
            }
        }

        if (! $private) {
            return;   // nothing addressed to the bot, and a room is no place to say so
        }

        // An admin who types a word into the panel is looking for something. «برای شروع /start را
        // بزنید» answers a question they did not ask — they are already started, and the thing they
        // want is three taps down a tree they cannot guess. AdminSearchScreen returns false when
        // nothing matched, so an ordinary «سلام» still gets the ordinary answer.
        if ($text !== null && $text !== '' && ! str_starts_with($text, '/')
            && app(AdminSearchScreen::class)->fromLooseText(self::context($bot, $tenant), $text)) {
            return;
        }

        // A customer pasting their subscription link is asking about that service.
        if ($text !== null && $text !== '' && app(MyServicesScreen::class)->fromLink(self::context($bot, $tenant), $text)) {
            return;
        }

        $bot->sendMessage(text: 'برای شروع دستور /start را بزنید.');
    }
}
