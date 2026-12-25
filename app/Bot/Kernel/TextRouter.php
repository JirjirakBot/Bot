<?php

namespace App\Bot\Kernel;

use App\Bot\Screens\AbandonedCartScreen;
use App\Bot\Screens\AdminSearchScreen;
use App\Bot\Screens\AdminServiceScreen;
use App\Bot\Screens\AdminTeamScreen;
use App\Bot\Screens\AudiencesScreen;
use App\Bot\Screens\AutoReceiptScreen;
use App\Bot\Screens\BotTextScreen;
use App\Bot\Screens\BroadcastScreen;
use App\Bot\Screens\BulkCreateScreen;
use App\Bot\Screens\BulkGiftScreen;
use App\Bot\Screens\BulkPriceScreen;
use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\CannedReplyScreen;
use App\Bot\Screens\CashbackScreen;
use App\Bot\Screens\CategoryDescriptionScreen;
use App\Bot\Screens\CategoryScreen;
use App\Bot\Screens\ChannelPostScreen;
use App\Bot\Screens\ChannelScreen;
use App\Bot\Screens\ConfigFileTemplateScreen;
use App\Bot\Screens\CryptoRailScreen;
use App\Bot\Screens\CustomButtonScreen;
use App\Bot\Screens\CustomGatewayScreen;
use App\Bot\Screens\CustomLimitsScreen;
use App\Bot\Screens\CustomServiceScreen;
use App\Bot\Screens\DiscountEntryScreen;
use App\Bot\Screens\DiscountScreen;
use App\Bot\Screens\EmergencyScreen;
use App\Bot\Screens\EmojiScreen;
use App\Bot\Screens\GatewayScreen;
use App\Bot\Screens\GbPriceScreen;
use App\Bot\Screens\GiftCodeScreen;
use App\Bot\Screens\HelpAdminScreen;
use App\Bot\Screens\ImportServiceScreen;
use App\Bot\Screens\InfoBlockScreen;
use App\Bot\Screens\IranGatewayScreen;
use App\Bot\Screens\JoinGiftScreen;
use App\Bot\Screens\LotteryAdminScreen;
use App\Bot\Screens\MaintenanceScreen;
use App\Bot\Screens\ManualSaleScreen;
use App\Bot\Screens\MassCreditScreen;
use App\Bot\Screens\MenuLabelScreen;
use App\Bot\Screens\MigrationScreen;
use App\Bot\Screens\MiniAppBackgroundScreen;
use App\Bot\Screens\MyServicesScreen;
use App\Bot\Screens\NodeScreen;
use App\Bot\Screens\NotificationScreen;
use App\Bot\Screens\OfflineCryptoScreen;
use App\Bot\Screens\PanelPlacementScreen;
use App\Bot\Screens\PanelScreen;
use App\Bot\Screens\PanelTransferScreen;
use App\Bot\Screens\PayCardScreen;
use App\Bot\Screens\PaymentMessageScreen;
use App\Bot\Screens\PlanBatchScreen;
use App\Bot\Screens\PlanDeliveryTextScreen;
use App\Bot\Screens\PlanFormScreen;
use App\Bot\Screens\PlanResetScreen;
use App\Bot\Screens\PlanScreen;
use App\Bot\Screens\PollScreen;
use App\Bot\Screens\PriceTierScreen;
use App\Bot\Screens\PurchaseReportScreen;
use App\Bot\Screens\RaffleAdminScreen;
use App\Bot\Screens\RailLimitsScreen;
use App\Bot\Screens\RailSurchargeScreen;
use App\Bot\Screens\ReferralAlertsScreen;
use App\Bot\Screens\RefundRequestScreen;
use App\Bot\Screens\ReplacementScreen;
use App\Bot\Screens\ResellerAdminScreen;
use App\Bot\Screens\ResellerApplicationScreen;
use App\Bot\Screens\ResellerApplicationSettingsScreen;
use App\Bot\Screens\ResellerApplyScreen;
use App\Bot\Screens\ResellerAutoApprovalScreen;
use App\Bot\Screens\ResellerCustomersScreen;
use App\Bot\Screens\ResellerFormScreen;
use App\Bot\Screens\ResellerLevelScreen;
use App\Bot\Screens\ResellerPricingScreen;
use App\Bot\Screens\ResellerSelfScreen;
use App\Bot\Screens\ResellerSettingsScreen;
use App\Bot\Screens\ResellerTrustScreen;
use App\Bot\Screens\RulesScreen;
use App\Bot\Screens\ServiceFormScreen;
use App\Bot\Screens\ServiceGiftAdminScreen;
use App\Bot\Screens\ServiceScreen;
use App\Bot\Screens\ServiceTopUpScreen;
use App\Bot\Screens\SettingsScreen;
use App\Bot\Screens\ShopExportScreen;
use App\Bot\Screens\ShopValuesScreen;
use App\Bot\Screens\StarsScreen;
use App\Bot\Screens\SupportScreen;
use App\Bot\Screens\TicketAdminScreen;
use App\Bot\Screens\TopUpPresetScreen;
use App\Bot\Screens\TopUpTierScreen;
use App\Bot\Screens\TransferLimitScreen;
use App\Bot\Screens\TrialScreen;
use App\Bot\Screens\TrustedPaymentScreen;
use App\Bot\Screens\TutorialButtonScreen;
use App\Bot\Screens\UserAdminScreen;
use App\Bot\Screens\UserCountScreen;
use App\Bot\Screens\UserGroupScreen;
use App\Bot\Screens\UsernameStyleScreen;
use App\Bot\Screens\WalletScreen;
use App\Models\BotUser;
use App\Support\MessageHtml;
use App\Support\Num;

/**
 * Where a typed answer goes — the other half of the router, and the twin of CancelRouter.
 *
 * A wizard step arms `meta.awaiting`, and the next plain message belongs to whatever armed it. That
 * dispatch was a 125-arm `match` in the middle of handleFallback: the largest single decision in the
 * bot, expressed as the one construct that cannot be read except in full.
 *
 * The shape is CancelRouter's, for the same reasons. A declarative map resolved through the container
 * has no mutable state to leak between tenants under Octane, adding a migrated step is one line, and
 * `route()` returns false for everything it does not know — so BotHandlers' match runs only for what
 * has not moved yet, and a domain can migrate on its own instead of thirty having to move together.
 *
 * ── The shapes, and the one that keeps being got wrong ──────────────────────────────────────
 *
 * Steps differ along two axes: what the screen needs BESIDE the text, and whether the text arrives
 * trimmed. The first axis is mechanical — nothing, a string payload from after the colon, an id, a
 * literal the map supplies, or the parsed int a top-up wants.
 *
 * The second is the one worth stating. Trimming is the default, because a stray space around a typed
 * name is a slip and nobody means it. The exceptions are the steps where whitespace IS the content: a
 * pasted config blob whose line breaks separate the configs, a broadcast whose blank lines are its paragraphs. Trimming those does not tidy
 * the input, it destroys it — silently, and only for the customer who pasted something with a
 * trailing newline.
 *
 * Anything that does not fit stays in the match until it earns a shape rather than being bent into one.
 */
final class TextRouter
{
    /** ($context, $user, trim($text)) — the ordinary wizard step. */
    private const ANSWER = 'answer';

    /** ($context, $user, $text) — untrimmed, because here whitespace is content. */
    private const RAW = 'raw';

    /** ($context, $user, $payload, trim($text)) — the step carries a field name or an id. */
    private const KEYED = 'keyed';

    private const KEYED_RAW = 'keyed_raw';

    private const KEYED_ID = 'keyed_id';

    /** ($context, $user, (int) $payload, trim($text)) — an id AND a value worth tidying. */
    private const KEYED_INT = 'keyed_int';

    /**
     * ANSWER, but the premium emoji the admin typed survives the trip.
     *
     * Telegram does not put a custom emoji IN the text — the text carries its plain fallback glyph
     * and the emoji itself is an entity beside it. So a step that reads only `$text` stores the plain
     * glyph and the admin, who typed the emoji they wanted and can see it in their own message,
     * reasonably reports that the bot swapped it for something else. These two shapes re-attach it,
     * for the steps whose value is DISPLAYED later: bot texts, button labels.
     */
    private const PREMIUM = 'premium';

    /** KEYED_RAW's premium-emoji twin — untrimmed, because a stored text's whitespace is its layout. */
    private const KEYED_PREMIUM = 'keyed_premium';

    /** KEYED_ID's premium-emoji twin — a row id, and a name that is displayed later. */
    private const KEYED_ID_PREMIUM = 'keyed_id_premium';

    /** ($context, $user, <the literal in slot 3>, $text) — several steps, one handler. */
    private const FIXED = 'fixed';

    /** FIXED's numeric sibling: the literal is an int, and the text is trimmed. */
    private const RANKED = 'ranked';

    /**
     * ($context, $user, $payload, the Message itself) — for a step whose answer is not text.
     *
     * The forward-broadcast capture wants the message OBJECT: an admin forwards something to be
     * relayed verbatim, and its identity — photo, album, formatting, the original author — is the
     * content. Reducing it to `$text` would be re-typing the message instead of forwarding it.
     */
    private const MESSAGE = 'message';

    /** ($context, (int) $payload, <parsed int>) — a top-up, also reachable from a preset button. */
    private const AMOUNT = 'amount';

    /**
     * `awaiting` key => [screen, method, shape].
     *
     * @var array<string, array{0:class-string,1:string,2:string,3?:string}>
     */
    private const STEPS = [
        // «🔢 گزینه‌های افزایش حجم / زمان»: one whole number per step.
        'tpgbval' => [TopUpPresetScreen::class, 'saveGb', self::ANSWER],
        'tpdaysval' => [TopUpPresetScreen::class, 'saveDays', self::ANSWER],
        'manualname' => [ManualSaleScreen::class, 'saveName', self::ANSWER],
        'manualprice' => [ManualSaleScreen::class, 'savePrice', self::ANSWER],
        'manualdays' => [ManualSaleScreen::class, 'saveDays', self::ANSWER],
        'manualcfg' => [ManualSaleScreen::class, 'saveConfig', self::KEYED_ID],
        // «mitemset:title:12» — the field and the item both ride in the payload, so one handler
        // covers the three per-item fields rather than three near-identical steps.
        'mitemset' => [ManualSaleScreen::class, 'saveItemField', self::KEYED],
        'purgedays' => [SettingsScreen::class, 'savePurgeDays', self::ANSWER],
        // «👥 مشتریان من» in a reseller's own bot.
        // «💰 قیمت‌گذاری من»: one step for every typed margin — «rpset:pan:12» says which field.
        'rpset' => [ResellerPricingScreen::class, 'save', self::KEYED],
        'rcufind' => [ResellerCustomersScreen::class, 'runSearch', self::ANSWER],
        'rcreditamt' => [ResellerSelfScreen::class, 'saveCreditAmount', self::ANSWER],
        'rcumsg' => [ResellerCustomersScreen::class, 'sendMessage', self::KEYED_INT],
        'rcunote' => [ResellerCustomersScreen::class, 'saveNote', self::KEYED_INT],
        'manualbulk' => [ManualSaleScreen::class, 'saveBulk', self::KEYED_ID],
        // A dollar price typed onto an EXISTING product. KEYED_INT rather than AMOUNT: the value has
        // cents in it, and Num::intOrNull would throw the decimal point away.

        // The two halves of finishing a promise. RAW on both: a delivery payload is a credential
        // block whose line breaks are its structure, and a refusal is prose the customer reads.

        'fwdcapture' => [BroadcastScreen::class, 'captureForward', self::MESSAGE],

        // «📊 نظرسنجی»: the question, its description and each answer option, one step apiece. PREMIUM
        // on all three — a premium emoji the admin typed is the whole point of a poll that carries one.
        'pollq' => [PollScreen::class, 'saveQuestion', self::PREMIUM],
        'polld' => [PollScreen::class, 'saveDescription', self::PREMIUM],
        'pollopt' => [PollScreen::class, 'saveOption', self::PREMIUM],

        'gift' => [GiftCodeScreen::class, 'redeem', self::ANSWER],

        'transferamt' => [WalletScreen::class, 'execute', self::KEYED],

        'giftcode' => [GiftCodeScreen::class, 'saveCode', self::ANSWER],
        'jgamount' => [JoinGiftScreen::class, 'saveAmount', self::ANSWER],
        'jgdays' => [JoinGiftScreen::class, 'saveDays', self::ANSWER],
        'giftamount' => [GiftCodeScreen::class, 'saveAmount', self::ANSWER],
        'giftmaxuses' => [GiftCodeScreen::class, 'saveMaxUses', self::ANSWER],
        'gfield' => [GiftCodeScreen::class, 'saveField', self::KEYED],

        'discount' => [DiscountEntryScreen::class, 'apply', self::KEYED_INT],
        // Naming the subscription before paying for it: «ali» becomes `ali_6788755` on the panel.
        'buysvcname' => [BuyScreen::class, 'saveServiceName', self::KEYED],
        'bulkgiftamount' => [BulkGiftScreen::class, 'saveAmount', self::ANSWER],
        // «🎈 هدیهٔ سرویس» wizard: who, volume, days, message.
        'sgwho' => [ServiceGiftAdminScreen::class, 'saveWho', self::ANSWER],
        'sgvol' => [ServiceGiftAdminScreen::class, 'saveVolume', self::ANSWER],
        'sgdays' => [ServiceGiftAdminScreen::class, 'saveDays', self::ANSWER],
        'sgnote' => [ServiceGiftAdminScreen::class, 'saveNote', self::RAW],
        // «🏭 ساخت انبوه»: «bulkcount:{plan}:{location}» — how many.
        'bulkcount' => [BulkCreateScreen::class, 'saveCount', self::KEYED],
        // «💸 افزایش و کاهش گروهی کیف پول»: «masscredit:{segment}» — the amount.
        'masscredit' => [MassCreditScreen::class, 'saveAmount', self::KEYED],
        // «💱 تغییر گروهی قیمت»: «bulkprice:{op}:{category}»; «📏 قیمت هر گیگ»: «gbprate:{category}:{hours}».
        'bulkprice' => [BulkPriceScreen::class, 'save', self::KEYED],
        'gbprate' => [GbPriceScreen::class, 'saveRate', self::KEYED],
        // «🆘 کانفیگ اضطراری»: «emergencyset:{gb|hours|cooldown}».
        'emergencyset' => [EmergencyScreen::class, 'saveField', self::KEYED_RAW],
        'refalertfield' => [ReferralAlertsScreen::class, 'saveField', self::KEYED],
        'importcfg' => [ImportServiceScreen::class, 'save', self::ANSWER],

        // RAW on the body: a canned reply is a paragraph, and its line breaks are its paragraphs.
        // «quiethour:from» / «quiethour:to» — the edge rides in the payload, one handler for both.
        'quiethour' => [NotificationScreen::class, 'saveQuietHour', self::KEYED],

        'abandonsetting' => [AbandonedCartScreen::class, 'saveSetting', self::KEYED_RAW],
        'abstagenum' => [AbandonedCartScreen::class, 'saveStageHours', self::ANSWER],
        'abstagepct' => [AbandonedCartScreen::class, 'saveStagePercent', self::ANSWER],

        'audname' => [AudiencesScreen::class, 'saveName', self::KEYED],
        'audvalue' => [AudiencesScreen::class, 'saveValue', self::KEYED],

        'cannedtitle' => [CannedReplyScreen::class, 'saveTitle', self::ANSWER],
        'cannedbody' => [CannedReplyScreen::class, 'saveBody', self::RAW],
        // «cannedset:body:2» — editing one field of a saved reply. RAW for the same reason as above.
        'cannedset' => [CannedReplyScreen::class, 'saveEdit', self::KEYED_RAW],

        'support' => [SupportScreen::class, 'saveMessage', self::RAW],
        'reportproblem' => [SupportScreen::class, 'saveReport', self::RAW],
        'utreply' => [SupportScreen::class, 'saveReply', self::KEYED_ID],
        // A customer's answer to an admin's private message — opens a ticket quoting it.
        'dmreply' => [SupportScreen::class, 'saveDirectReply', self::KEYED_ID],
        'treply' => [TicketAdminScreen::class, 'saveReply', self::KEYED_ID],
        'tnote' => [TicketAdminScreen::class, 'saveNote', self::KEYED_ID],
        'tnoteedit' => [TicketAdminScreen::class, 'saveNoteEdit', self::KEYED],
        'tedit' => [TicketAdminScreen::class, 'saveEdit', self::KEYED],

        'transferto' => [WalletScreen::class, 'saveRecipient', self::ANSWER],
        // «مبلغ دلخواه» on the wallet top-up: the presets are five round numbers, and an invoice is
        // rarely one of them.
        'topupamount' => [WalletScreen::class, 'saveAmount', self::ANSWER],

        'svcname' => [ServiceScreen::class, 'saveName', self::KEYED],
        'svcnote' => [ServiceScreen::class, 'saveNote', self::KEYED],

        'discceiling' => [DiscountScreen::class, 'saveCeiling', self::ANSWER],
        'tpbrkmin' => [TopUpTierScreen::class, 'saveMin', self::ANSWER],
        'tpbrkprice' => [TopUpTierScreen::class, 'savePrice', self::ANSWER],
        'discglobal' => [DiscountScreen::class, 'saveGlobalPercent', self::ANSWER],
        'discglobalend' => [DiscountScreen::class, 'saveGlobalHours', self::ANSWER],

        'cbname' => [CashbackScreen::class, 'saveName', self::ANSWER],
        'cbmin' => [CashbackScreen::class, 'saveMinimum', self::ANSWER],
        'cbvalue' => [CashbackScreen::class, 'saveValue', self::ANSWER],
        'cbcap' => [CashbackScreen::class, 'saveCap', self::ANSWER],
        'cbstart' => [CashbackScreen::class, 'saveStart', self::ANSWER],
        'cbend' => [CashbackScreen::class, 'saveEnd', self::ANSWER],

        // PREMIUM, like `panelname`: an FAQ's question and answer and an app's name are displayed
        // later (the help screen's text, its buttons' icons), so a premium emoji the admin typed has
        // to survive as a tag rather than collapse to its fallback glyph.
        'faqq' => [HelpAdminScreen::class, 'saveQuestion', self::PREMIUM],
        'faqa' => [HelpAdminScreen::class, 'saveAnswer', self::PREMIUM],
        'appname' => [HelpAdminScreen::class, 'saveAppName', self::PREMIUM],
        'appurl' => [HelpAdminScreen::class, 'saveAppUrl', self::ANSWER],
        // A FAQ category's name and emoji — «hcatname» creating, «hcatname:h1a2b3» editing that one.
        'hcatname' => [HelpAdminScreen::class, 'saveCategoryName', self::KEYED_PREMIUM],
        'hcatemoji' => [HelpAdminScreen::class, 'saveCategoryEmoji', self::KEYED_PREMIUM],

        // «🔎 جستجو در پنل مدیریت» — the typed word, looked up in AdminMap.
        'adminfind' => [AdminSearchScreen::class, 'run', self::ANSWER],

        'addchannel' => [ChannelScreen::class, 'save', self::ANSWER],
        'addprivch' => [ChannelScreen::class, 'savePrivateId', self::ANSWER],
        'addprivinv' => [ChannelScreen::class, 'savePrivateInvite', self::ANSWER],
        'chpinvset' => [ChannelScreen::class, 'savePrivateInviteEdit', self::KEYED_INT],
        'addadmin' => [AdminTeamScreen::class, 'save', self::ANSWER],
        'setval' => [ShopValuesScreen::class, 'saveValue', self::KEYED],
        // The prefix the two «prefix_*» username styles build on.
        'unprefix' => [UsernameStyleScreen::class, 'savePrefix', self::ANSWER],
        'unrndlen' => [UsernameStyleScreen::class, 'saveRandomLength', self::ANSWER],
        'unseqpad' => [UsernameStyleScreen::class, 'savePadding', self::ANSWER],
        // The shop's own menu buttons: label → kind → value, then per-field edits.
        'cbtnlabel' => [CustomButtonScreen::class, 'saveLabel', self::PREMIUM],
        // RAW: a «text» button's message is a paragraph, and its line breaks are its paragraphs.
        'cbtnvalue' => [CustomButtonScreen::class, 'saveValue', self::RAW],
        'cbtnset' => [CustomButtonScreen::class, 'saveField', self::KEYED_PREMIUM],
        // The shop's own name for a built-in menu button — premium emoji included, as typed.
        'mlabel' => [MenuLabelScreen::class, 'save', self::KEYED_PREMIUM],
        // The plain glyphs one premium emoji stands in for: «emojiglyph:money».
        'emojiglyph' => [EmojiScreen::class, 'saveGlyph', self::KEYED],
        'emojikw' => [EmojiScreen::class, 'saveKeyword', self::KEYED],

        'disccode' => [DiscountScreen::class, 'saveCode', self::ANSWER],
        'discfind' => [DiscountScreen::class, 'saveSearch', self::ANSWER],
        'discvalue' => [DiscountScreen::class, 'saveValue', self::ANSWER],
        'discmaxuses' => [DiscountScreen::class, 'saveMaxUses', self::ANSWER],
        'dfield' => [DiscountScreen::class, 'saveField', self::KEYED],
        'dexpdate' => [DiscountScreen::class, 'saveExpiryDate', self::KEYED_INT],
        'dstartdate' => [DiscountScreen::class, 'saveStartDate', self::KEYED_INT],

        'groupname' => [UserGroupScreen::class, 'saveName', self::ANSWER],
        'groupdisc' => [UserGroupScreen::class, 'saveDiscount', self::ANSWER],
        'ugdisc' => [UserGroupScreen::class, 'saveDiscountPercent', self::KEYED],
        'ugprice' => [UserGroupScreen::class, 'savePrice', self::KEYED],

        'aresfield' => [ResellerAdminScreen::class, 'saveField', self::KEYED],
        // «➖ کسر از اعتبار»: «aresdebamt:{reseller}» then «aresdebnote:{reseller}».
        'aresdebamt' => [ResellerAdminScreen::class, 'saveDebitAmount', self::KEYED_INT],
        'aresdebnote' => [ResellerAdminScreen::class, 'saveDebitNote', self::KEYED_INT],
        // «🧾 کارمزد درگاه با مشتری»: «rsurval:gateway» — the rail rides in the payload.
        'rsurval' => [RailSurchargeScreen::class, 'saveValue', self::KEYED],
        // «⚙️ تنظیمات نمایندگی»: a default («rshnum:disc»), an applicant's text, and the add wizard's id.
        'rshnum' => [ResellerSettingsScreen::class, 'saveNumber', self::KEYED],
        'rshtext' => [ResellerSettingsScreen::class, 'saveText', self::KEYED_RAW],
        'rshaddid' => [ResellerSettingsScreen::class, 'saveAddId', self::ANSWER],
        // Reseller applications: the applicant's typed answers, a refusal's typed reason, the saved
        // reasons list, and the form's questions and options (one per step, never a separator).
        'rappans' => [ResellerApplyScreen::class, 'answer', self::ANSWER],
        'rapprtxt' => [ResellerApplicationScreen::class, 'saveReason', self::KEYED_INT],
        'rshrradd' => [ResellerApplicationSettingsScreen::class, 'saveNewReason', self::ANSWER],
        'rshrred' => [ResellerApplicationSettingsScreen::class, 'saveEditReason', self::KEYED_INT],
        'rfqlabel' => [ResellerFormScreen::class, 'saveLabel', self::ANSWER],
        'rfqopt' => [ResellerFormScreen::class, 'saveWizardOption', self::ANSWER],
        'rfqset' => [ResellerFormScreen::class, 'saveLabelEdit', self::KEYED_INT],
        'rfqoptput' => [ResellerFormScreen::class, 'saveOption', self::KEYED_INT],

        // «🤖 ربات‌های من» — add a bot; replace one bot's token; rename one bot. The id rides the step.
        'resbotadd' => [ResellerSelfScreen::class, 'saveNewBot', self::ANSWER],
        'resbottoken' => [ResellerSelfScreen::class, 'saveReplacedToken', self::KEYED_INT],
        'resbotbrand' => [ResellerSelfScreen::class, 'saveBotBrand', self::KEYED_INT],

        // «add:12» / «sub:12» — the direction and the service, so one handler covers both ways.
        'asvcvol' => [AdminServiceScreen::class, 'saveVolume', self::KEYED],
        'asvctime' => [AdminServiceScreen::class, 'saveTime', self::KEYED],
        // «👥 تعداد کاربر» on one service: the service is the payload, the count the answer.
        'asvcusers' => [UserCountScreen::class, 'saveService', self::KEYED],

        // The id/username of somebody to message directly; step two is `ausmsg` below, unchanged.
        'dmwho' => [UserAdminScreen::class, 'resolveDirect', self::KEYED],
        'usersearch' => [UserAdminScreen::class, 'runSearch', self::ANSWER],
        'userwallet' => [UserAdminScreen::class, 'saveWallet', self::KEYED_INT],
        'usernote' => [UserAdminScreen::class, 'saveNote', self::KEYED_ID],
        'ausmsg' => [UserAdminScreen::class, 'sendMessageTo', self::KEYED_ID],
        // «⭐ کاربران قابل اعتماد» — confirmed payments after which trust is automatic.
        'paytrustn' => [TrustedPaymentScreen::class, 'saveAutoAfter', self::ANSWER],
        // «🧹 حذف خودکار پیام‌های پرداخت» — after how many hours (1–47).
        'paymsghours' => [PaymentMessageScreen::class, 'saveHours', self::ANSWER],
        'xfercap' => [TransferLimitScreen::class, 'saveCap', self::ANSWER],
        'rlimmin' => [RailLimitsScreen::class, 'min', self::KEYED],
        'rlimmax' => [RailLimitsScreen::class, 'max', self::KEYED],
        'xferpool' => [TransferLimitScreen::class, 'savePool', self::ANSWER],
        // «🧾 گزارش خرید» — the custom range, first day then last. The admin's carry the customer.
        'ausrepfrom' => [PurchaseReportScreen::class, 'saveAdminFrom', self::KEYED_ID],
        'ausrepto' => [PurchaseReportScreen::class, 'saveAdminTo', self::KEYED_ID],
        'ordrepfrom' => [PurchaseReportScreen::class, 'saveCustomerFrom', self::ANSWER],
        'ordrepto' => [PurchaseReportScreen::class, 'saveCustomerTo', self::ANSWER],

        // Awaits a FILE. The arm exists so a typed reply is answered rather than swallowed.
        'migrationfile' => [MigrationScreen::class, 'rejectText', self::ANSWER],
        'cgname' => [CustomGatewayScreen::class, 'saveNewName', self::ANSWER],
        'cgpayurl' => [CustomGatewayScreen::class, 'saveNewPayUrl', self::ANSWER],
        'cgsecret' => [CustomGatewayScreen::class, 'saveNewSecret', self::ANSWER],
        // `cgfield:{field}:{id}` — the payload carries both, and the screen splits it.
        'cgfield' => [CustomGatewayScreen::class, 'saveField', self::KEYED],
        // Extra fields and headers share a pair of handlers; which collection is being added to
        // rides on the wizard payload, so the two names differ only to give «back» a distinct step.
        'cgxkey' => [CustomGatewayScreen::class, 'savePairKey', self::KEYED],
        'cgxval' => [CustomGatewayScreen::class, 'savePairValue', self::KEYED],
        'cghkey' => [CustomGatewayScreen::class, 'savePairKey', self::KEYED],
        'cghval' => [CustomGatewayScreen::class, 'savePairValue', self::KEYED],
        'gwcred' => [GatewayScreen::class, 'saveCredentials', self::ANSWER],

        'txtset' => [BotTextScreen::class, 'saveValue', self::KEYED_PREMIUM],
        // Wants a PHOTO (caught in BotHandlers' middleware); a typed answer is told so and re-asked.
        'welcomeimg' => [BotTextScreen::class, 'welcomePhotoText', self::ANSWER],
        'mbgphoto' => [MiniAppBackgroundScreen::class, 'text', self::ANSWER],
        // PREMIUM: the rules are displayed to customers, so a premium emoji typed into them survives.
        'rulestext' => [RulesScreen::class, 'saveText', self::PREMIUM],
        // RAW: a password is exactly what was typed, spaces included.
        'dxpassword' => [ShopExportScreen::class, 'savePassword', self::RAW],

        'notifyset' => [NotificationScreen::class, 'saveThreshold', self::KEYED_RAW],
        'mtstart' => [MaintenanceScreen::class, 'saveStart', self::ANSWER],
        'mtend' => [MaintenanceScreen::class, 'saveEnd', self::ANSWER],
        'mtmsg' => [MaintenanceScreen::class, 'saveMessage', self::RAW],

        // «afffield:percent:12» — the field and the affiliate, one handler for the three numbers.
        // «affbalamt:add:12» — the direction and the affiliate; «affdiramt:12» — a direct payout's amount.

        // «tlinkfield:cost:12» — the field and the link, so one handler covers the two editable ones.

        // RAW, like a broadcast: a post's blank lines are its paragraphs, and trimming them does not
        // tidy the input, it destroys the layout the seller wrote and previewed.
        'chanpost' => [ChannelPostScreen::class, 'compose', self::RAW],
        'cpcapture' => [ChannelPostScreen::class, 'captureForward', self::MESSAGE],
        'cpbtnlabel' => [ChannelPostScreen::class, 'saveButtonLabel', self::PREMIUM],
        'cpbtnurl' => [ChannelPostScreen::class, 'saveButtonUrl', self::ANSWER],
        'cpschedhours' => [ChannelPostScreen::class, 'saveDelay', self::ANSWER],
        // Text at the photo step: asked again, rather than falling through to «/start».
        'cpphoto' => [ChannelPostScreen::class, 'photoExpected', self::ANSWER],

        'broadcast' => [BroadcastScreen::class, 'compose', self::KEYED_RAW],
        'bcbtnlabel' => [BroadcastScreen::class, 'saveButtonLabel', self::PREMIUM],
        'bcbtnurl' => [BroadcastScreen::class, 'saveButtonUrl', self::ANSWER],
        'schedhours' => [BroadcastScreen::class, 'saveDelay', self::ANSWER],

        'starsrate' => [StarsScreen::class, 'saveRate', self::ANSWER],
        // «⏱ تأیید خودکار رسید با تأخیر»: one number per step.
        'ardelay' => [AutoReceiptScreen::class, 'saveDelay', self::ANSWER],
        'armax_amount' => [AutoReceiptScreen::class, 'saveMaxAmount', self::ANSWER],
        'armin_prior' => [AutoReceiptScreen::class, 'saveMinPrior', self::ANSWER],
        // «💎 ارز دیجیتال (واریز دستی)»: the add wizard (typed coin → typed network → address → memo → label → rate), a
        // single-field edit («ocedit:{id}:{field}») and the customer's proof («ocproof:{order}:{payment}»).
        'ocwcoin' => [OfflineCryptoScreen::class, 'saveCoin', self::ANSWER],
        'ocwnetx' => [OfflineCryptoScreen::class, 'saveNetwork', self::ANSWER],
        'ocwaddr' => [OfflineCryptoScreen::class, 'saveAddress', self::ANSWER],
        'ocwmemo' => [OfflineCryptoScreen::class, 'saveMemo', self::ANSWER],
        'ocwlabel' => [OfflineCryptoScreen::class, 'saveLabel', self::ANSWER],
        'ocwrate' => [OfflineCryptoScreen::class, 'saveRate', self::ANSWER],
        'ochelp' => [OfflineCryptoScreen::class, 'saveHelpText', self::RAW],
        'ocedit' => [OfflineCryptoScreen::class, 'saveEdit', self::KEYED],
        'ocproof' => [OfflineCryptoScreen::class, 'submitText', self::KEYED],
        // The bot-as-supplier half of the Stars screen: a purchase in two steps, the opening balance,

        // RAW: a one-line pitch is prose, and a seller may well write it across two lines.
        'cryfield' => [CryptoRailScreen::class, 'saveField', self::KEYED],
        'igfield' => [IranGatewayScreen::class, 'saveField', self::KEYED],

        'emojiname' => [EmojiScreen::class, 'saveName', self::ANSWER],
        // Both take the MESSAGE, not its text: a custom emoji lives in the entity list beside the
        // text, and the id — the only part worth having — is not in the words at all.
        'emojicapture' => [EmojiScreen::class, 'captureEmoji', self::MESSAGE],
        'emojiscan' => [EmojiScreen::class, 'scan', self::MESSAGE],

        'cardnumber' => [PayCardScreen::class, 'saveNumber', self::ANSWER],
        'cardholder' => [PayCardScreen::class, 'saveHolder', self::ANSWER],
        // Renaming one card's holder — the step carries the card's `{index}-{last four}{check}` reference (BankCards::ref).
        'cardholdedit' => [PayCardScreen::class, 'saveHolderEdit', self::KEYED],

        'atpq' => [TrialScreen::class, 'savePanelField', self::KEYED],
        'refreqwhy' => [ServiceScreen::class, 'saveRefundReason', self::KEYED],
        'repwhy' => [ReplacementScreen::class, 'saveReason', self::KEYED],
        'repno' => [ReplacementScreen::class, 'reject', self::KEYED],
        'refreqno' => [RefundRequestScreen::class, 'reject', self::KEYED],
        'trialgb' => [TrialScreen::class, 'saveField', self::FIXED, 'gb'],
        'trialdays' => [TrialScreen::class, 'saveField', self::FIXED, 'days'],
        'trialhours' => [TrialScreen::class, 'saveField', self::FIXED, 'hours'],
        // How many tests one person gets, and after how many days the allowance comes back.
        'trialmax' => [TrialScreen::class, 'saveField', self::FIXED, 'max'],
        'trialwindow' => [TrialScreen::class, 'saveField', self::FIXED, 'window'],

        'svcfind' => [MyServicesScreen::class, 'search', self::ANSWER],

        'planname' => [PlanScreen::class, 'saveName', self::PREMIUM],
        // «➕ دستهٔ جدید» without leaving the plan wizard.
        'plancatname' => [PlanScreen::class, 'saveNewCategory', self::PREMIUM],
        'plandur' => [PlanScreen::class, 'saveDuration', self::ANSWER],
        // The unit picker is a callback step, but a number typed at it is read as days.
        'plandurunit' => [PlanScreen::class, 'saveDuration', self::ANSWER],
        'plandurh' => [PlanScreen::class, 'saveDurationHours', self::ANSWER],
        'plangb' => [PlanScreen::class, 'saveVolume', self::ANSWER],
        'planiplimit' => [PlanScreen::class, 'saveIpLimit', self::ANSWER],
        'planprice' => [PlanScreen::class, 'savePrice', self::ANSWER],
        // «🪄 چند پلن با قیمت هر گیگ»: a volume of the seller's own, and the per-gigabyte rate.
        'pbvol' => [PlanBatchScreen::class, 'typedVolume', self::ANSWER],
        'pbrate' => [PlanBatchScreen::class, 'saveRate', self::ANSWER],
        'planreset' => [PlanResetScreen::class, 'typed', self::ANSWER],
        // Info blocks on a plan/category — «ibtitle:p:12»: the owner rides in the payload.
        'ibtype' => [InfoBlockScreen::class, 'typedType', self::KEYED],
        'ibtitle' => [InfoBlockScreen::class, 'saveTitle', self::KEYED_PREMIUM],
        'ibbody' => [InfoBlockScreen::class, 'saveBody', self::KEYED_PREMIUM],
        'ibedtitle' => [InfoBlockScreen::class, 'saveTitleEdit', self::KEYED_PREMIUM],
        'ibedbody' => [InfoBlockScreen::class, 'saveBodyEdit', self::KEYED_PREMIUM],
        'pfield' => [PlanScreen::class, 'saveField', self::KEYED],
        'pdtext' => [PlanDeliveryTextScreen::class, 'save', self::KEYED_PREMIUM],
        // «📎 پیام پس از تحویل» — «dfutxt:0» the shop default, «dfutxt:{plan}» one plan's own; and the
        // two typed steps of its button list (the broadcast composer's editor, prefix `dfu`).
        // «📚 دکمهٔ کانال آموزش» — its link, then its label.
        'tutbtnurl' => [TutorialButtonScreen::class, 'saveUrl', self::ANSWER],
        'tutbtnlbl' => [TutorialButtonScreen::class, 'saveLabel', self::ANSWER],

        'catname' => [CategoryScreen::class, 'saveName', self::PREMIUM],
        'caticon' => [CategoryScreen::class, 'saveIcon', self::ANSWER],
        'catdur' => [CategoryScreen::class, 'saveDuration', self::ANSWER],
        // The optional line beside a category's name, written from the category's card.
        'catsubed' => [CategoryScreen::class, 'saveSubtitleEdit', self::KEYED_ID],
        'catintroed' => [CategoryScreen::class, 'saveIntro', self::KEYED_ID],
        'raftitle' => [RaffleAdminScreen::class, 'saveTitle', self::ANSWER],
        'rafdesc' => [RaffleAdminScreen::class, 'saveDescription', self::ANSWER],
        'rafval' => [RaffleAdminScreen::class, 'saveValue', self::KEYED],
        'rafdays' => [RaffleAdminScreen::class, 'saveDays', self::KEYED],
        'raftext' => [RaffleAdminScreen::class, 'saveText', self::KEYED],
        'rafenddays' => [RaffleAdminScreen::class, 'saveEndDays', self::KEYED_INT],
        'raftitleed' => [RaffleAdminScreen::class, 'saveTitleEdit', self::KEYED_INT],
        'rafdesced' => [RaffleAdminScreen::class, 'saveDescriptionEdit', self::KEYED_INT],
        'catnameed' => [CategoryScreen::class, 'saveNameEdit', self::KEYED_ID_PREMIUM],
        'caticoned' => [CategoryScreen::class, 'saveIconEdit', self::KEYED_ID],
        'catdured' => [CategoryScreen::class, 'saveDurationEdit', self::KEYED_ID],
        // «📝 توضیح همهٔ پلن‌ها» — KEYED_ID, untrimmed, so its line breaks survive; the screen applies
        // the plan card's own rule (PlanScreen::typedDescription) before holding it for confirmation.
        'catdesced' => [CategoryDescriptionScreen::class, 'save', self::KEYED_ID],

        'tiermingb' => [PriceTierScreen::class, 'saveMinGb', self::ANSWER],
        'tierpergb' => [PriceTierScreen::class, 'savePerGb', self::ANSWER],
        'tierperday' => [PriceTierScreen::class, 'savePerDay', self::ANSWER],
        // «💲 سطح‌های قیمت نمایندگی»: ➕ is name then price; the card edits one field of one level.
        'rlvladdname' => [ResellerLevelScreen::class, 'saveNewName', self::ANSWER],
        'rtrustnum' => [ResellerTrustScreen::class, 'saveNumber', self::KEYED],
        'rtrustmin' => [ResellerTrustScreen::class, 'saveMin', self::KEYED_INT],
        'rautonum' => [ResellerAutoApprovalScreen::class, 'saveNumber', self::KEYED],
        'rlvladdprice' => [ResellerLevelScreen::class, 'saveNewPrice', self::ANSWER],
        'rlvlsetname' => [ResellerLevelScreen::class, 'saveName', self::KEYED_INT],
        'rlvlsetprice' => [ResellerLevelScreen::class, 'savePrice', self::KEYED_INT],
        'cslimit' => [CustomLimitsScreen::class, 'save', self::KEYED],

        // PREMIUM, not ANSWER: a premium emoji arrives as a fallback GLYPH plus a separate
        // `custom_emoji` entity, and reading `text` alone keeps the glyph and drops the entity —
        // so «اسم پنل رو با اموجی پریمیوم میذارم ولی بعد از ثبت نشون نمیده». A panel's name is
        // printed in message TEXT (the add/delete confirmations, and «در حال انتقال سرویس به …»),
        // which is where entities render; on the picker BUTTONS it degrades to the glyph by
        // itself, because no Telegram client renders an entity on a button.
        'panelname' => [PanelScreen::class, 'saveName', self::PREMIUM],
        'panelurl' => [PanelScreen::class, 'saveUrl', self::ANSWER],
        'paneltoken' => [PanelScreen::class, 'saveToken', self::ANSWER],
        'paneluser' => [PanelScreen::class, 'saveUsername', self::ANSWER],
        'panelpass' => [PanelScreen::class, 'savePassword', self::ANSWER],
        // «👤 مثل کاربر الگو» — `paneltplname:{panel}`.
        'paneltplname' => [PanelPlacementScreen::class, 'saveTemplate', self::KEYED],
        'panelproxy' => [PanelScreen::class, 'saveWizardProxy', self::ANSWER],
        'pefield' => [PanelScreen::class, 'saveField', self::KEYED],
        // The server's display emoji — KEYED_PREMIUM so a premium emoji survives as its tag.
        'pdemojiset' => [PanelScreen::class, 'saveDisplayEmoji', self::KEYED_PREMIUM],
        // «🔀 قوانین انتقال»: the create wizard carries the ORIGIN panel, an edit the rule.
        'ptrvol' => [PanelTransferScreen::class, 'saveVolume', self::KEYED_INT],
        'ptrtime' => [PanelTransferScreen::class, 'saveTime', self::KEYED_INT],
        'ptrvoled' => [PanelTransferScreen::class, 'saveVolumeEdit', self::KEYED_INT],
        'ptrtimeed' => [PanelTransferScreen::class, 'saveTimeEdit', self::KEYED_INT],

        'locname' => [NodeScreen::class, 'saveName', self::KEYED],
        'noderef' => [NodeScreen::class, 'saveRef', self::KEYED],
        'nodename' => [NodeScreen::class, 'saveNewName', self::KEYED],
        'nodefield' => [NodeScreen::class, 'saveField', self::KEYED],

        'customgb' => [CustomServiceScreen::class, 'saveVolume', self::ANSWER],
        'customdays' => [CustomServiceScreen::class, 'saveDays', self::ANSWER],
        'customname' => [CustomServiceScreen::class, 'saveName', self::ANSWER],

        'lprizeamt' => [LotteryAdminScreen::class, 'savePrize', self::ANSWER],
        'lprizedays' => [LotteryAdminScreen::class, 'savePrizeDays', self::ANSWER],
        // «lprizepct» — a new prize's share; «lprizepct:w1a2…» — an existing row's (or «پوچ»'s).
        'lprizepct' => [LotteryAdminScreen::class, 'saveWeight', self::KEYED],
        'lotterymin' => [LotteryAdminScreen::class, 'saveCodeMinimum', self::ANSWER],
        'lotterycd' => [LotteryAdminScreen::class, 'saveCooldown', self::ANSWER],
        // «📄 نام و توضیح فایل کانفیگ» — «cfgfval:filename» / «cfgfval:caption».
        'cfgfval' => [ConfigFileTemplateScreen::class, 'save', self::KEYED],

        // ⚡ تأمین‌کننده‌ها — the add wizard, the one-field edits, and the shop's own rates.
        // «📝 فرم سفارش». The admin's four are KEYED because each carries the plan or the field it
        // belongs to; the customer's one carries the product being bought.
        'pflabel' => [PlanFormScreen::class, 'saveLabel', self::KEYED],
        'pfhelp' => [PlanFormScreen::class, 'saveHelp', self::KEYED],
        'pfoptnew' => [PlanFormScreen::class, 'saveOption', self::KEYED],
        'pfoptput' => [PlanFormScreen::class, 'saveFieldOption', self::KEYED],
        // «pfset:help:12» — the field name and the field id both ride in the payload.
        'pfset' => [PlanFormScreen::class, 'saveField', self::KEYED],
        // RAW: a «متن بلند» answer is prose, and its line breaks are the customer's paragraphs.
        'sform' => [ServiceFormScreen::class, 'answer', self::KEYED_RAW],

        'addgbcustom' => [ServiceTopUpScreen::class, 'saveVolume', self::AMOUNT],
        'addtimecustom' => [ServiceTopUpScreen::class, 'saveDays', self::AMOUNT],
        'addusercustom' => [ServiceTopUpScreen::class, 'saveDevices', self::AMOUNT],
    ];

    /** Has this step migrated? */
    public function handles(string $key): bool
    {
        return isset(self::STEPS[$key]);
    }

    /**
     * Deliver the message to whichever screen armed the step; false if none has claimed it yet.
     *
     * @param  string  $key  the part of `awaiting` before the first colon
     * @param  string|null  $payload  the part after it, when the step carries one
     */
    public function route(BotContext $context, BotUser $user, string $key, ?string $payload, #[\SensitiveParameter] string $text): bool
    {
        $step = self::STEPS[$key] ?? null;

        if ($step === null) {
            return false;
        }

        [$class, $method, $shape] = $step;
        $screen = app($class);

        // Resolved before the dispatch, not inside it: withPremiumEmoji() checks that this text IS
        // the message in flight before touching it, so it has to see the text untrimmed.
        $premium = fn (): string => MessageHtml::withPremiumEmoji($context->bot->message(), $text);

        match ($shape) {
            self::PREMIUM => $screen->{$method}($context, $user, trim($premium())),
            self::KEYED_PREMIUM => $screen->{$method}($context, $user, (string) $payload, $premium()),
            self::KEYED_ID_PREMIUM => $screen->{$method}($context, $user, (int) $payload, trim($premium())),
            self::RAW => $screen->{$method}($context, $user, $text),
            self::KEYED => $screen->{$method}($context, $user, (string) $payload, trim($text)),
            self::KEYED_RAW => $screen->{$method}($context, $user, (string) $payload, $text),
            self::KEYED_ID => $screen->{$method}($context, $user, (int) $payload, $text),
            self::KEYED_INT => $screen->{$method}($context, $user, (int) $payload, trim($text)),
            self::FIXED => $screen->{$method}($context, $user, (string) $step[3], $text),
            self::MESSAGE => $screen->{$method}($context, $user, (string) $payload, $context->bot->message()),
            self::RANKED => $screen->{$method}($context, $user, (int) $step[3], trim($text)),
            // Parsed here rather than in the screen because these three take an int: they are
            // entered from a preset BUTTON as well as by typing, and the button's value was an int
            // long before the text path existed. `?? 0` keeps the old behaviour exactly — a message
            // with no digits in it arrives as 0 and is refused by the range check, where (int) on the
            // raw string would have read «abc10» as 0 instead of 10.
            self::AMOUNT => $screen->{$method}($context, (int) $payload, Num::intOrNull($text) ?? 0),
            default => $screen->{$method}($context, $user, trim($text)),
        };

        return true;
    }
}
