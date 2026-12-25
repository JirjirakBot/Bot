<?php

namespace App\Bot\Kernel;

use App\Bot\Screens\AbandonedCartScreen;
use App\Bot\Screens\AdminHubScreen;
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
use App\Bot\Screens\CategoryScreen;
use App\Bot\Screens\ChannelPostScreen;
use App\Bot\Screens\ChannelScreen;
use App\Bot\Screens\ConfigFileTemplateScreen;
use App\Bot\Screens\CustomButtonScreen;
use App\Bot\Screens\CustomGatewayScreen;
use App\Bot\Screens\CustomLimitsScreen;
use App\Bot\Screens\DiscountScreen;
use App\Bot\Screens\EmergencyScreen;
use App\Bot\Screens\EmojiScreen;
use App\Bot\Screens\GatewayScreen;
use App\Bot\Screens\GiftCodeScreen;
use App\Bot\Screens\HelpAdminScreen;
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
use App\Bot\Screens\NotifyChannelScreen;
use App\Bot\Screens\OfflineCryptoScreen;
use App\Bot\Screens\PanelPlacementScreen;
use App\Bot\Screens\PanelScreen;
use App\Bot\Screens\PanelTransferScreen;
use App\Bot\Screens\PayCardScreen;
use App\Bot\Screens\PaymentMessageScreen;
use App\Bot\Screens\PlanFormScreen;
use App\Bot\Screens\PlanScreen;
use App\Bot\Screens\PollScreen;
use App\Bot\Screens\PriceTierScreen;
use App\Bot\Screens\PurchaseReportScreen;
use App\Bot\Screens\RaffleAdminScreen;
use App\Bot\Screens\RailLimitsScreen;
use App\Bot\Screens\RailSurchargeScreen;
use App\Bot\Screens\ReferralAdminScreen;
use App\Bot\Screens\ReferralAlertsScreen;
use App\Bot\Screens\ReferralGiftScreen;
use App\Bot\Screens\ReferralRewardScreen;
use App\Bot\Screens\RefundRequestScreen;
use App\Bot\Screens\ReplacementScreen;
use App\Bot\Screens\ResellerAdminScreen;
use App\Bot\Screens\ResellerApplicationScreen;
use App\Bot\Screens\ResellerApplicationSettingsScreen;
use App\Bot\Screens\ResellerAutoApprovalScreen;
use App\Bot\Screens\ResellerCustomersScreen;
use App\Bot\Screens\ResellerFormScreen;
use App\Bot\Screens\ResellerLevelScreen;
use App\Bot\Screens\ResellerMenuScreen;
use App\Bot\Screens\ResellerPricingScreen;
use App\Bot\Screens\ResellerSelfScreen;
use App\Bot\Screens\ResellerSettingsScreen;
use App\Bot\Screens\ResellerTrustScreen;
use App\Bot\Screens\RulesScreen;
use App\Bot\Screens\ServiceGiftAdminScreen;
use App\Bot\Screens\ServiceScreen;
use App\Bot\Screens\SettingsScreen;
use App\Bot\Screens\ShopExportScreen;
use App\Bot\Screens\ShopValuesScreen;
use App\Bot\Screens\StarsScreen;
use App\Bot\Screens\SupportConfigScreen;
use App\Bot\Screens\SupportScreen;
use App\Bot\Screens\TicketAdminScreen;
use App\Bot\Screens\TopUpPresetScreen;
use App\Bot\Screens\TopUpTierScreen;
use App\Bot\Screens\TransferLimitScreen;
use App\Bot\Screens\TrialScreen;
use App\Bot\Screens\TrustedPaymentScreen;
use App\Bot\Screens\TutorialButtonScreen;
use App\Bot\Screens\UserAdminScreen;
use App\Bot\Screens\UserGroupScreen;
use App\Bot\Screens\UsernameStyleScreen;
use App\Bot\Screens\WalletScreen;
use App\Models\Order;
use App\Models\Plan;

/**
 * Where a cancelled or backed-out wizard lands.
 *
 * Cancelling is the one navigation in the bot with no button behind it: the user is somewhere with no
 * screen of its own — mid-way through a question — and the bot has to choose a parent for them. Get it
 * wrong and an admin who abandons a half-built plan is dropped on the top-level panel, several taps
 * from the list they were working in.
 *
 * ── Two halves, and why only one of them could move ──────────────────────────────────────────
 *
 * `destination()` is pure: an armed state in, a callback target out. It is the half worth having in
 * isolation, because it is the half that can be wrong invisibly — nothing crashes when a wizard
 * resolves to a target no screen renders, the user simply ends up somewhere odd.
 *
 * Actually DRAWING that target is a 105-arm match over every destination screen in the bot, and it
 * stays in BotHandlers until those screens are objects. `navigate()` is the seam: it claims the
 * targets whose screens have migrated and returns false for the rest, so BotHandlers' match runs
 * only for what is left. A domain can therefore migrate on its own, rather than 30 of them having to
 * move together.
 *
 * ── Why the migrated set is a const and not a registry ───────────────────────────────────────
 *
 * A mutable `register()` called from BotHandlers::register would hold closures bound to whichever
 * tenant armed them, and under Octane the object outlives the request — the same trap TenantContext
 * exists to avoid. A declarative map resolved through the container has no such state: adding a
 * migrated screen is one line, and it cannot be half-registered.
 */
final class CancelRouter
{
    /**
     * Targets whose screen is an object already. Everything absent falls through to BotHandlers.
     *
     * @var array<string, array{0:class-string,1:string}> target => [screen, method]
     */
    private const SCREENS = [
        'admin:lottery' => [LotteryAdminScreen::class, 'index'],
        'admin:cfgfile' => [ConfigFileTemplateScreen::class, 'index'],
        'admin:raffles' => [RaffleAdminScreen::class, 'index'],
        'lotteryprizes' => [LotteryAdminScreen::class, 'prizes'],
        'reseller:menu' => [ResellerMenuScreen::class, 'show'],
        'admin:manual' => [ManualSaleScreen::class, 'index'],
        'vssettings' => [ManualSaleScreen::class, 'settings'],
        'admin:planform' => [PlanFormScreen::class, 'picker'],
        'admin:migrate' => [MigrationScreen::class, 'index'],
        'admin:tiers' => [PriceTierScreen::class, 'index'],
        'admin:tptiers' => [TopUpTierScreen::class, 'index'],
        'rlvls' => [ResellerLevelScreen::class, 'index'],
        'rtrust' => [ResellerTrustScreen::class, 'index'],
        'rtrustw' => [ResellerTrustScreen::class, 'weights'],
        'rtrustlvls' => [ResellerTrustScreen::class, 'levels'],
        'rauto' => [ResellerAutoApprovalScreen::class, 'index'],
        'cslimits' => [CustomLimitsScreen::class, 'index'],
        'admin:cats' => [CategoryScreen::class, 'index'],
        'menu:buy' => [BuyScreen::class, 'panels'],
        'menu:services' => [MyServicesScreen::class, 'index'],
        'menu:wallet' => [WalletScreen::class, 'index'],
        'menu:support' => [SupportScreen::class, 'index'],
        'buymanual' => [BuyScreen::class, 'manual'],
        // The categorised product root, which shipped without a cancel destination: a wizard
        // abandoned from inside the product branch landed on the main menu instead of the shelf
        // the customer was standing at.
        'buyproducts' => [BuyScreen::class, 'products'],
        'buyproducts' => [BuyScreen::class, 'products'],
        'rcu' => [ResellerCustomersScreen::class, 'index'],
        'rcredit' => [ResellerSelfScreen::class, 'creditMenu'],
        'admin:help' => [HelpAdminScreen::class, 'index'],
        'hcats' => [HelpAdminScreen::class, 'categories'],
        'admin:finance' => [AdminHubScreen::class, 'finance'],
        'admin:money' => [AdminHubScreen::class, 'money'],
        'admin:vpn' => [AdminHubScreen::class, 'vpn'],
        'admin:bulkgift' => [BulkGiftScreen::class, 'index'],
        'admin:servicegifts' => [ServiceGiftAdminScreen::class, 'index'],
        'admin:bulk' => [BulkCreateScreen::class, 'index'],
        'bulkprice' => [BulkPriceScreen::class, 'index'],
        'admin:masscredit' => [MassCreditScreen::class, 'index'],
        'admin:emergency' => [EmergencyScreen::class, 'index'],
        'refalerts' => [ReferralAlertsScreen::class, 'index'],
        'admin:notifychannels' => [NotifyChannelScreen::class, 'index'],
        'admin:users' => [UserAdminScreen::class, 'index'],
        'admin:texts' => [BotTextScreen::class, 'index'],
        'welcomeimg' => [BotTextScreen::class, 'welcomePhoto'],
        'mbg' => [MiniAppBackgroundScreen::class, 'index'],
        'admin:rules' => [RulesScreen::class, 'index'],
        'admin:dataexport' => [ShopExportScreen::class, 'index'],
        'admin:gateway' => [GatewayScreen::class, 'index'],
        'admin:customgw' => [CustomGatewayScreen::class, 'index'],
        'admin:broadcast' => [BroadcastScreen::class, 'index'],
        'admin:polls' => [PollScreen::class, 'index'],
        'polldraft' => [PollScreen::class, 'draft'],
        'bcschlist' => [BroadcastScreen::class, 'scheduledList'],
        'bcbutton' => [BroadcastScreen::class, 'buttonMenu'],
        'admin:tutbtn' => [TutorialButtonScreen::class, 'index'],
        'bcpreview' => [BroadcastScreen::class, 'reopenPreview'],
        'admin:refreq' => [RefundRequestScreen::class, 'index'],
        'attvol' => [TrialScreen::class, 'volume'],
        'atttime' => [TrialScreen::class, 'duration'],
        'attquota' => [TrialScreen::class, 'quota'],
        'attrialsrv' => [TrialScreen::class, 'servers'],
        'admin:forward' => [BroadcastScreen::class, 'forwardIndex'],
        'admin:paycard' => [PayCardScreen::class, 'index'],
        'admin:stars' => [StarsScreen::class, 'index'],
        'admin:offlinecrypto' => [OfflineCryptoScreen::class, 'index'],
        'admin:autoreceipt' => [AutoReceiptScreen::class, 'index'],
        'ochelp' => [OfflineCryptoScreen::class, 'helpView'],
        // The channel-post composer. Its steps moved to TextRouter before this table did, so
        // every one of them cancelled to the admin ROOT — with a post half-composed in meta.
        'admin:chanpost' => [ChannelPostScreen::class, 'index'],
        'cppreview' => [ChannelPostScreen::class, 'reopenPreview'],
        'cpbutton' => [ChannelPostScreen::class, 'buttonMenu'],
        'admin:emoji' => [EmojiScreen::class, 'index'],
        'admin:trial' => [TrialScreen::class, 'index'],
        'admin:abandoned' => [AbandonedCartScreen::class, 'carts'],
        'audlist' => [AudiencesScreen::class, 'index'],
        'admin:tickets' => [TicketAdminScreen::class, 'index'],
        'admin:gift' => [GiftCodeScreen::class, 'index'],
        'admin:joingift' => [JoinGiftScreen::class, 'index'],
        'admin:discounts' => [DiscountScreen::class, 'index'],
        'admin:cashback' => [CashbackScreen::class, 'index'],
        'admin:canned' => [CannedReplyScreen::class, 'index'],
        'admin:replacements' => [ReplacementScreen::class, 'index'],
        'admin:quiethours' => [NotificationScreen::class, 'quietHours'],
        'admin:maintenance' => [MaintenanceScreen::class, 'index'],
        'admin:notifythresholds' => [NotificationScreen::class, 'thresholds'],
        'admin:channels' => [ChannelScreen::class, 'index'],
        'admin:admins' => [AdminTeamScreen::class, 'index'],
        'admin:values' => [ShopValuesScreen::class, 'index'],
        'tpgb' => [TopUpPresetScreen::class, 'gb'],
        'tpdays' => [TopUpPresetScreen::class, 'days'],
        // The two screens a shared `setval:` step can be asked FROM, besides the price list:
        // «🆔 آیدی پشتیبانی» and the two gateway-visibility rules. Without a row here a cancel
        // resolving to one of them falls through to the admin root.
        'admin:supportcfg' => [SupportConfigScreen::class, 'index'],
        'admin:payments' => [SettingsScreen::class, 'payments'],
        'admin:payrules' => [SettingsScreen::class, 'payRules'],
        'admin:features' => [SettingsScreen::class, 'features'],
        'admin:crons' => [SettingsScreen::class, 'crons'],
        'admin:paytrust' => [TrustedPaymentScreen::class, 'index'],
        'admin:paymsg' => [PaymentMessageScreen::class, 'index'],
        'admin:xferlim' => [TransferLimitScreen::class, 'index'],
        'admin:raillimits' => [RailLimitsScreen::class, 'index'],
        'ordrep' => [PurchaseReportScreen::class, 'customerMenu'],
        'admin:usernamestyle' => [UsernameStyleScreen::class, 'index'],
        'admin:custombtns' => [CustomButtonScreen::class, 'index'],
        'admin:menunames' => [MenuLabelScreen::class, 'index'],
        'admin:refreward' => [ReferralRewardScreen::class, 'index'],
        'admin:refgift' => [ReferralGiftScreen::class, 'index'],
        'admin:referral' => [ReferralAdminScreen::class, 'index'],
        'refbanner' => [ReferralAdminScreen::class, 'banner'],
        'admin:plans' => [PlanScreen::class, 'index'],
        'admin:panels' => [PanelScreen::class, 'index'],
        'admin:groups' => [UserGroupScreen::class, 'index'],
        'admin:resellers' => [ResellerAdminScreen::class, 'index'],
        'rshub' => [ResellerSettingsScreen::class, 'index'],
        'rapphome' => [ResellerSelfScreen::class, 'index'],
        'rapps' => [ResellerApplicationScreen::class, 'index'],
        'rappset' => [ResellerApplicationSettingsScreen::class, 'index'],
        'rshrr' => [ResellerApplicationSettingsScreen::class, 'reasons'],
        'rform' => [ResellerFormScreen::class, 'index'],
        'admin:railsurcharge' => [RailSurchargeScreen::class, 'index'],
        'resbots' => [ResellerSelfScreen::class, 'bots'],
        'rprice' => [ResellerPricingScreen::class, 'index'],
        'rprice:pan' => [ResellerPricingScreen::class, 'panels'],
        'rprice:ct' => [ResellerPricingScreen::class, 'customTariff'],
        'rprice:lc' => [ResellerPricingScreen::class, 'locationChange'],
    ];

    /**
     * The same, for targets that carry an id — `manualp:12` returns the admin to that product.
     *
     * Kept separate from SCREENS rather than pattern-matched into it because these are the only
     * targets where an untrusted number from a callback payload reaches a screen: the id is passed
     * through as an int and every screen re-scopes it to the tenant, which is easier to hold true
     * when the two kinds of target cannot be confused for one another.
     *
     * @var array<string, array{0:class-string,1:string}> prefix => [screen, method]
     */
    private const ID_SCREENS = [
        'manualp' => [ManualSaleScreen::class, 'detail'],
        'rpvm' => [ResellerPricingScreen::class, 'virtual'],
        'pform' => [PlanFormScreen::class, 'index'],
        'rapp' => [ResellerApplicationScreen::class, 'show'],
        'rfq' => [ResellerFormScreen::class, 'detail'],
        'rfqopts' => [ResellerFormScreen::class, 'options'],
        'pf' => [PlanFormScreen::class, 'detail'],
        'acat' => [CategoryScreen::class, 'detail'],
        'araf' => [RaffleAdminScreen::class, 'detail'],
        'arafch' => [RaffleAdminScreen::class, 'channels'],
        'svc' => [ServiceScreen::class, 'detail'],
        'auser' => [UserAdminScreen::class, 'detail'],
        'audv' => [AudiencesScreen::class, 'view'],
        'ausrep' => [PurchaseReportScreen::class, 'adminMenu'],
        'asvc' => [AdminServiceScreen::class, 'detail'],
        'uticket' => [SupportScreen::class, 'view'],
        'aticket' => [TicketAdminScreen::class, 'view'],
        'gift' => [GiftCodeScreen::class, 'detail'],
        'disc' => [DiscountScreen::class, 'detail'],
        'dexp' => [DiscountScreen::class, 'expiryPicker'],
        'dstart' => [DiscountScreen::class, 'startPicker'],
        'aplan' => [PlanScreen::class, 'detail'],
        'planadv' => [PlanScreen::class, 'advanced'],
        'ibp' => [InfoBlockScreen::class, 'planList'],
        'ibc' => [InfoBlockScreen::class, 'categoryList'],
        'ibv' => [InfoBlockScreen::class, 'view'],
        'apanel' => [PanelScreen::class, 'detail'],
        'panelsale' => [PanelScreen::class, 'sale'],
        'chpv' => [ChannelScreen::class, 'viewPrivate'],
        'paneldisp' => [PanelScreen::class, 'display'],
        'ptrlist' => [PanelTransferScreen::class, 'index'],
        'ptrview' => [PanelTransferScreen::class, 'detail'],
        'aloc' => [NodeScreen::class, 'detail'],
        'adminres' => [ResellerAdminScreen::class, 'detail'],
        'rlvl' => [ResellerLevelScreen::class, 'detail'],
        'resbot' => [ResellerSelfScreen::class, 'bot'],
        'panelloc' => [NodeScreen::class, 'index'],
        'cg' => [CustomGatewayScreen::class, 'detail'],
        'cgx' => [CustomGatewayScreen::class, 'extras'],
        'cgh' => [CustomGatewayScreen::class, 'headers'],
        'attpq' => [TrialScreen::class, 'panelQuota'],
        'paneltpl' => [PanelPlacementScreen::class, 'template'],
        'refreq' => [RefundRequestScreen::class, 'detail'],
        'buypcat' => [BuyScreen::class, 'productsOf'],
        'ugpr' => [UserGroupScreen::class, 'prices'],
        'rcuu' => [ResellerCustomersScreen::class, 'detail'],
    ];

    public function __construct(private readonly WizardState $wizard) {}

    /**
     * Resolve a wizard's nearest safe parent screen.
     *
     * Pure, so the whole routing table can be regression-tested without a bot — which is what
     * BotUiIntegrityTest does, both for individual states and for the round trip: every state the
     * fallback router can arm must resolve to a target something can actually render.
     */
    public function destination(string $awaiting, bool $isAdmin, bool $isResellerBot = false): string
    {
        [$action, $context] = array_pad(explode(':', $awaiting, 2), 2, null);
        $parts = explode(':', (string) $context);
        $last = (string) end($parts);

        return match ($action) {
            'noderef', 'nodename' => ctype_digit((string) $context) ? 'panelloc:'.$context : 'admin:panels',
            'nodefield' => ctype_digit($last) ? 'aloc:'.$last : 'admin:panels',
            'cbname', 'cbmin', 'cbvalue', 'cbcap', 'cbstart', 'cbend' => 'admin:cashback',
            'tpbrkmin', 'tpbrkprice' => 'admin:tptiers',
            'discceiling', 'discglobal', 'discglobalend' => 'admin:discounts',
            'notifyset' => 'admin:notifythresholds',
            'mtstart', 'mtend', 'mtmsg' => 'admin:maintenance',
            'purgedays' => 'admin:crons',
            'sbottoken' => 'sbot',
            'rcufind' => 'rcu',
            'rpset' => match ($parts[0]) {
                'pan' => 'rprice:pan',
                'vmd', 'vmp' => 'rpvm:0',
                'ctg', 'ctd' => 'rprice:ct',
                'lcf', 'lcn', 'lcw' => 'rprice:lc',
                default => 'rprice',
            },
            'rcreditamt' => 'rcredit',
            'rcumsg', 'rcunote' => ctype_digit((string) $context) ? 'rcuu:'.$context : 'rcu',
            'faqq', 'faqa', 'appname', 'appurl' => 'admin:help',
            'hcatname', 'hcatemoji' => 'hcats',
            'lprizeamt', 'lprizedays', 'lprizepct' => 'lotteryprizes',
            'lotterymin', 'lotterycd' => 'admin:lottery',
            'abandonsetting', 'abstagenum', 'abstagepct' => 'admin:abandoned',
            'audname' => (int) $context > 0 ? 'audv:'.(int) $context : 'audlist',
            'audvalue' => 'audv:'.(int) $context,
            'cfgfval' => 'admin:cfgfile',
            'importcfg' => 'menu:services',
            'svcname', 'svcnote', 'addgbcustom', 'addtimecustom',
            'addusercustom' => ctype_digit((string) $context) ? 'svc:'.$context : 'menu:services',
            'cannedtitle', 'cannedbody', 'cannedset' => 'admin:canned',
            'mitemset' => 'admin:manual',
            'quiethour' => 'admin:quiethours',
            'transferto', 'transferamt', 'gift', 'topupamount' => 'menu:wallet',
            'refundlookup' => 'admin:finance',
            'bulkgiftamount' => 'admin:bulkgift',
            'sgwho', 'sgvol', 'sgdays', 'sgnote' => 'admin:servicegifts',
            'bulkcount' => 'admin:bulk',
            'masscredit' => 'admin:masscredit',
            'emergencyset' => 'admin:emergency',
            'bulkprice', 'gbprate' => 'bulkprice',
            'refalertfield' => 'refalerts',
            'usersearch' => 'admin:users',
            // Offered from two places; the payload records which, so cancelling goes back there.
            'dmwho' => $context === 'tickets' ? 'admin:tickets' : 'admin:users',
            'userwallet', 'usernote', 'ausmsg' => ctype_digit((string) $context) ? 'auser:'.$context : 'admin:users',
            // «asvcvol:add:12» — the service is the LAST segment, the direction the first.
            'asvcvol', 'asvctime' => ctype_digit($last) ? 'asvc:'.$last : 'admin:users',
            'asvcusers' => ctype_digit((string) $context) ? 'asvc:'.$context : 'admin:users',
            'txtset' => count($parts) === 2 ? 'txtedit:'.$context : 'admin:texts',
            'mlabel' => 'admin:menunames',
            'gwcred' => 'admin:gateway',
            // The add wizard has no gateway yet, so it can only go back to the list.
            'migrationfile' => 'admin:migrate',
            'cgname', 'cgpayurl', 'cgsecret' => 'admin:customgw',
            // «cgfield:pay_url:3» — the gateway is the LAST segment, the field the first.
            'cgfield' => ctype_digit($last) ? 'cg:'.$last : 'admin:customgw',
            'cgxkey', 'cgxval' => ctype_digit((string) $context) ? 'cgx:'.$context : 'admin:customgw',
            'cghkey', 'cghval' => ctype_digit((string) $context) ? 'cgh:'.$context : 'admin:customgw',
            'broadcast' => 'admin:broadcast',
            // A poll step keeps its draft in pending_poll, which a cancel does not clear: the list offers
            // «📝 ادامهٔ پیش‌نویس», so abandoning one question never throws the whole poll away.
            'pollq', 'polld', 'pollopt' => 'admin:polls',
            // The label/url pair belongs to a broadcast that is already composed, so cancelling goes
            // back to the button picker rather than to the top of the broadcast screen — the message
            // itself is still sitting in meta and must not look lost.
            'bcbtnlabel', 'bcbtnurl' => 'bcbutton',
            'cpbtnlabel', 'cpbtnurl' => 'cpbutton',
            'chanpost', 'cpschedhours' => 'admin:chanpost',
            // Asked from a raffle's «📢 انتشار در کانال» it carries the raffle, and ❌ goes back there.
            'cpcapture' => ctype_digit((string) $context) ? 'arafch:'.$context : 'admin:chanpost',
            // The post itself is composed and sitting in meta, so cancelling one of these steps goes
            // back to its preview rather than to the top of the screen — it must not look lost.
            'cpphoto' => 'cppreview',
            'fwdcapture' => 'admin:forward',
            // The hour belongs to a broadcast that is already composed: back to its preview, where
            // the preset hours and «ارسال» are, not to the top of the screen.
            'schedhours' => 'bcpreview',
            'cardnumber', 'cardholder' => 'admin:paycard',
            // Renaming a card's holder starts on that card's screen, so ❌ returns to it.
            'cardholdedit' => preg_match('/^\d{1,4}-\d{8}$/', (string) $context) === 1 ? 'cardview:'.$context : 'admin:paycard',
            'starsrate' => 'admin:stars',
            'cryfield' => 'admin:payments',
            // «igfield:hooshpay:api_key:c» — the rail is the FIRST segment: back to ITS screen.
            'igfield' => in_array($parts[0], ['hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway', 'cubecrypto'], true) ? 'admin:'.$parts[0] : 'admin:payments',
            'ardelay', 'armax_amount', 'armin_prior' => 'admin:autoreceipt',
            // «💎 ارز دیجیتال (واریز دستی)»: the add wizard's steps return to its list; a field edit («ocedit:{id}:{field}») to
            // that wallet.
            'ocwcoin', 'ocwnetx', 'ocwaddr', 'ocwmemo', 'ocwlabel', 'ocwrate' => 'admin:offlinecrypto',
            'ochelp' => 'ochelp',
            'ocedit' => ctype_digit($parts[0]) ? 'ocw:'.$parts[0] : 'admin:offlinecrypto',
            // «ocproof:{order}:{payment}» — the proof step is armed ON the invoice, so it returns there.
            'ocproof' => ctype_digit($parts[0]) ? 'orderback:'.$parts[0] : 'menu:buy',
            'paytrustn' => 'admin:paytrust',
            'paymsghours' => 'admin:paymsg',
            'xfercap', 'xferpool' => 'admin:xferlim',
            'rlimmin', 'rlimmax' => 'admin:raillimits',
            'ausrepfrom', 'ausrepto' => ctype_digit((string) $context) ? 'ausrep:'.$context : 'admin:users',
            'ordrepfrom', 'ordrepto' => 'ordrep',
            'emojiname', 'emojicapture', 'emojiscan' => 'admin:emoji',
            // Back to the LIST rather than to «emoji:{name}»: the per-emoji screen is addressed by a
            // name, and every id-addressed cancel target here resolves through a numeric-id table. A
            // target the router cannot draw is worse than one tap more.
            'emojiglyph', 'emojikw' => 'admin:emoji',
            // Each typed value belongs to the screen that asked for it, not to the top of the
            // trial section — cancelling «حجم دلخواه» should put the volume screen back.
            'trialgb' => 'attvol',
            'trialdays', 'trialhours' => 'atttime',
            'trialmax', 'trialwindow' => 'attquota',
            // «atpq:gb:7» — the server is the LAST segment, the field the first.
            'atpq' => ctype_digit($last) ? 'attpq:'.$last : 'attrialsrv',
            // «تیکت جدید» is opened FROM the support screen, so that is where abandoning it returns
            // to. It used to say
            // `menu:main`, a target navigate() cannot draw: the fallback for an unknown target is the
            // ADMIN root, so a customer who tapped «❌ لغو» on a ticket they decided not to file was
            // answered with «شما ادمین نیستید» and left on the prompt.
            'support', 'reportproblem' => 'menu:support',
            'utreply' => ctype_digit((string) $context) ? 'uticket:'.$context : 'menu:support',
            // Answering an admin's private message is a ticket that has not opened yet.
            'dmreply' => 'menu:support',
            'treply' => ctype_digit((string) $context) ? 'aticket:'.$context : 'admin:tickets',
            // A note is written FROM a ticket, so abandoning it returns to that ticket's card. The
            // edit carries «ticketId:noteId» for exactly this.
            'tnote' => ctype_digit((string) $context) ? 'aticket:'.$context : 'admin:tickets',
            'tnoteedit', 'tedit' => ctype_digit($parts[0]) ? 'aticket:'.$parts[0] : 'admin:tickets',
            'giftcode', 'giftamount', 'giftmaxuses' => 'admin:gift',
            'jgamount', 'jgdays' => 'admin:joingift',
            'gfield' => ctype_digit($last) ? 'gift:'.$last : 'admin:gift',
            'disccode', 'discvalue', 'discmaxuses', 'discfind' => 'admin:discounts',
            'dfield' => ctype_digit($last) ? 'disc:'.$last : 'admin:discounts',
            // «تاریخ دلخواه» is asked from the expiry picker, so abandoning it returns there.
            'dexpdate' => ctype_digit($last) ? 'dexp:'.$last : 'admin:discounts',
            'dstartdate' => ctype_digit($last) ? 'dstart:'.$last : 'admin:discounts',
            'adminfind' => 'admin:menu',
            'addchannel', 'addprivch', 'addprivinv' => 'admin:channels',
            'chpinvset' => ctype_digit((string) $context) ? 'chpv:'.$context : 'admin:channels',
            'addadmin' => 'admin:admins',
            // The reward amounts are asked from the reward screen, so that is where a cancel goes.
            // The reward AMOUNT is asked from the reward screen; the numbers around it from the
            // referral hub. Neither is «مقادیر و قیمت‌ها» any more.
            'refreqwhy', 'repwhy' => ctype_digit((string) $context) ? 'svc:'.$context : 'menu:services',
            'repno' => 'admin:replacements',
            'refreqno' => ctype_digit($last) ? 'refreq:'.$last : 'admin:refreq',
            // `setval:{key}` is the bot's one shared «type a number» step, so its cancel has to land
            // where the BUTTON was — the same table ShopValuesScreen::saveValue() uses for its «🔙»
            // after a successful save, and for the same reason.
            //
            // It did not, and the two disagreeing was not cosmetic. «قیمت‌های پایه» is owner-only and
            // `catalog`-scoped, while «🆔 آیدی پشتیبانی» is asked from a `tickets` screen and the two
            // gateway rules from a `finance` one. So a support admin tapping «❌ لغو» got «این بخش در
            // دسترسی شما نیست» over the prompt they were trying to leave — a cancel button that
            // cannot cancel, on the one screen whose whole job is to let them out.
            'setval' => match (true) {
                in_array($context, ['referral_reward', 'referral_join_reward', 'referral_reward_days', 'referral_reward_gb'], true) => 'admin:refreward',
                in_array($context, ['referral_invitee_percent', 'referral_invitee_amount', 'referral_invitee_days', 'referral_signup_gift'], true) => 'admin:refgift',
                $context === 'refund_request_days' => 'admin:refreq',
                is_string($context) && str_starts_with($context, 'referral_') => 'admin:referral',
                is_string($context) && str_starts_with($context, 'gateway_') => 'admin:payrules',
                $context === 'support' => 'admin:supportcfg',
                $context === 'welcome_text' => 'admin:texts',
                default => 'admin:values',
            },
            'tpgbval' => 'tpgb',
            'tpdaysval' => 'tpdays',
            'unprefix', 'unrndlen', 'unseqpad' => 'admin:usernamestyle',
            'cbtnlabel', 'cbtnvalue', 'cbtnset' => 'admin:custombtns',
            'svcfind' => 'menu:services',
            'refbannerphoto' => 'refbanner',
            'welcomeimg' => 'welcomeimg',
            'mbgphoto' => 'mbg',
            'rulestext' => 'admin:rules',
            'dxpassword' => 'admin:dataexport',
            'manualname', 'manualprice', 'manualdays' => 'admin:manual',
            // …and the dollar price typed onto an existing product, which is reached FROM that
            // product's card and so has to return to it rather than to the list.
            'manualcfg', 'manualbulk' => ctype_digit((string) $context) ? 'manualp:'.$context : 'admin:manual',
            'customgb', 'customdays', 'customname' => 'menu:buy',
            'tiermingb', 'tierpergb', 'tierperday' => 'admin:tiers',
            'rlvladdname', 'rlvladdprice' => 'rlvls',
            'rlvlsetname', 'rlvlsetprice' => ctype_digit($last) ? 'rlvl:'.$last : 'rlvls',
            'rtrustnum' => (string) $context === 'grace' ? 'rtrust' : 'rtrustw',
            'rtrustmin' => 'rtrustlvls',
            'rautonum' => 'rauto',
            'cslimit' => 'cslimits',
            'catname', 'caticon', 'catdur' => 'admin:cats',
            // Edited from a category's card, so cancelling returns to that card.
            'catsubed', 'catnameed', 'caticoned', 'catdured', 'catdesced', 'catintroed' => ctype_digit((string) $context) ? 'acat:'.$context : 'admin:cats',
            // «🎲 قرعه‌کشی»: the create wizard's first two steps come before the raffle exists, so they
            // return to the list; every later step is about ONE raffle — its id is the payload's first
            // segment — and returns to that raffle's card.
            'raftitle', 'rafdesc' => 'admin:raffles',
            'rafval', 'rafdays', 'raftext', 'rafenddays', 'raftitleed', 'rafdesced' => ctype_digit(explode(':', (string) $context)[0])
                ? 'araf:'.explode(':', (string) $context)[0] : 'admin:raffles',
            'planname', 'plancatname', 'plandur', 'plandurunit', 'plandurh', 'plangb', 'planiplimit', 'planprice' => 'admin:plans',
            'pbvol', 'pbrate' => 'admin:plans',
            'planreset' => 'admin:plans',
            // An info block's add wizard returns to its owner's list («p:12» → ibp:12); an edit to the block.
            'ibtype', 'ibtitle', 'ibbody' => preg_match('/^([pc]):(\d+)$/', (string) $context, $ib) === 1 ? 'ib'.$ib[1].':'.$ib[2] : 'admin:plans',
            'ibedtitle', 'ibedbody' => ctype_digit((string) $context) ? 'ibv:'.$context : 'admin:plans',
            // A pooled («فروش دستی») product's home is «مدیریت محصول», not the panel-plan screen:
            // `aplan:` draws a location picker and a per-node price table for a product that lives
            // on no node, so cancelling «📅 مدت» on one used to strand the seller on a screen with
            // nothing on it that applies. Same split as the success message in PlanScreen::saveField.
            // A field asked from the plan's «⚙️ تنظیمات پیشرفته» returns there, not to the card.
            'pfield' => ctype_digit($last)
                ? (Plan::whereKey($last)->value('is_manual') ? 'manualp:'.$last
                    : (in_array($parts[0], PlanScreen::ADVANCED_FIELDS, true) ? 'planadv:'.$last : 'aplan:'.$last))
                : 'admin:plans',
            'pdtext' => ctype_digit($last) ? 'aplan:'.$last : 'admin:plans',
            'tutbtnurl', 'tutbtnlbl' => 'admin:tutbtn',
            'panelname', 'panelurl', 'paneltoken',
            'paneluser', 'panelpass', 'panelproxy' => 'admin:panels',
            // …and one asked from the server's «💵 فروش و هزینه» page, to that page.
            'paneltplname' => ctype_digit((string) $context) ? 'paneltpl:'.$context : 'admin:panels',
            'pefield' => ctype_digit($last)
                ? (in_array($parts[0], PanelScreen::SALE_FIELDS, true) ? 'panelsale:'.$last : 'apanel:'.$last)
                : 'admin:panels',
            'pdemojiset' => ctype_digit((string) $context) ? 'paneldisp:'.$context : 'admin:panels',
            'ptrvol', 'ptrtime' => ctype_digit((string) $context) ? 'ptrlist:'.$context : 'admin:panels',
            'ptrvoled', 'ptrtimeed' => ctype_digit((string) $context) ? 'ptrview:'.$context : 'admin:panels',
            'locname' => ctype_digit((string) $context) ? 'aloc:'.$context : 'admin:panels',
            'groupname', 'groupdisc', 'ugdisc' => 'admin:groups',
            // «ugprice:{group}:{plan}» — back to that group's price list.
            'ugprice' => ctype_digit((string) ($parts[0] ?? '')) ? 'ugpr:'.$parts[0] : 'admin:groups',
            'aresfield', 'aresdebamt', 'aresdebnote' => ctype_digit($last) ? 'adminres:'.$last : 'admin:resellers',
            'rshnum' => (string) $context === 'nudge' ? 'rnudge' : (in_array((string) $context, ResellerSettingsScreen::APPLICATION_NUMBERS, true) ? 'rappset' : 'rshub'),
            'rshtext', 'rshaddid' => 'rshub',
            'rappans' => 'rapphome',
            'rapprtxt' => ctype_digit((string) $context) ? 'rapp:'.$context : 'rapps',
            'rshrradd', 'rshrred' => 'rshrr',
            'rfqlabel', 'rfqopt' => 'rform',
            'rfqset' => ctype_digit((string) $context) ? 'rfq:'.$context : 'rform',
            'rfqoptput' => ctype_digit((string) $context) ? 'rfqopts:'.$context : 'rform',
            'rsurval' => 'admin:railsurcharge',
            // Every step armed ON a pending invoice goes back to that invoice, not to the top of the
            // shop: the order is made and payable, and the name/discount/gift box was optional.
            'discount', 'buysvcname' => ctype_digit((string) $context) ? 'orderback:'.$context : 'menu:buy',
            // 📝 فرم سفارش. Every step of building a question belongs to the product's form, and
            // every step of editing one belongs to that question's own card.
            'pflabel', 'pfhelp', 'pfoptnew' => ctype_digit($last) ? 'pform:'.$last : 'admin:manual',
            'pfset', 'pfoptput' => ctype_digit($last) ? 'pf:'.$last : 'admin:manual',
            // A customer who gives up mid-purchase goes back to the shelf, not to the main menu:
            // they were shopping, and nothing was charged. A half-answered form is the same thing.
            'sform' => 'menu:buy',
            'reseller_token' => 'reseller:menu',
            'resbotadd' => 'resbots',
            'resbottoken', 'resbotbrand' => ctype_digit((string) $context) ? 'resbot:'.$context : 'resbots',
            'resbrand' => $isAdmin || $isResellerBot ? 'admin:menu' : 'reseller:menu',
            default => $isAdmin ? 'admin:menu' : 'menu:main',
        };
    }

    /**
     * Where a cancel lands when no step is armed — keyed off the wizard PAYLOAD rather than the state.
     *
     * The payload survives a step being cleared and identifies the whole conversation instead of the
     * position within it, so it is the better answer once `awaiting` is gone.
     */
    public function destinationFromMeta(array $meta, string $default): string
    {
        return $this->wizard->cancelDestination($meta, $default);
    }

    /**
     * Destinations that are INSIDE a composed draft, and the draft they need kept.
     *
     * A cancel clears every transient key, and the composed broadcast/post are transient — rightly,
     * when the admin abandons the composer. But «❌ لغو» on the button-label step returns to the
     * button list, and the photo step to the post preview: screens that are drawn FROM the draft. With
     * the draft cleared they could only say «پیامی برای ارسال نیست», and a message the seller had
     * written and previewed was gone because they changed their mind about one button.
     */
    private const DRAFT_TARGETS = [
        'bcbutton' => 'pending_broadcast',
        'bcpreview' => 'pending_broadcast',
        'cpbutton' => 'pending_post',
        'cppreview' => 'pending_post',
        // The post screen's front page is drawn from the draft too: with one composed it offers
        // «👁 بازگشت به پیش‌نمایش پست» instead of «✍️ نوشتن پست». Every typed step that cancels here
        // — «✍️ نوشتن دوباره», «⏱ زمان دلخواه», connecting another channel from «📡 تغییر کانال‌ها» —
        // used to cancel the post along with it.
        'admin:chanpost' => 'pending_post',
    ];

    /** The draft a cancel landing on `$target` must keep, or null when it may be cleared. */
    public function keepsDraft(string $target): ?string
    {
        return self::DRAFT_TARGETS[$target] ?? null;
    }

    /** Has this target migrated to a Screen object? */
    public function handles(string $target): bool
    {
        return isset(self::SCREENS[$target])
            || $this->idScreenFor($target) !== null
            || self::isMultiValueTarget($target);
    }

    /**
     * The targets navigate() draws from a pattern rather than a table row.
     *
     * Listed once and consulted by BOTH halves, because a `handles()` that under-reports is a guard
     * that fails on working code: the integrity test asks this method whether a cancel destination
     * can be rendered, and `orderback:7` — which navigate() has always redirected correctly — was
     * reported as unreachable the moment the test started checking the migrated wizard states too.
     *
     * @var list<string>
     */
    private const MULTI_VALUE_TARGETS = [
        '/^buypc:\d+:\d+$/',
        // The same list on one duration tab — where an invoice opened from a plan now returns.
        '/^buyptab:\d+:\d+:\d+$/',
        '/^plan:\d+$/',
        '/^txtedit:[^:]+:[^:]+$/',
        '/^orderback:\d+$/',
        // The two Iranian gateway screens share one Screen, told apart by the rail.
        '/^admin:(hooshpay|tonpays|variza|cubepay|iranpay|abangateway|cubecrypto)$/',
        // One offline-crypto wallet, by id.
        '/^ocw:\d+$/',
        // One bank card, by its `{index}-{last four}{check}` reference (BankCards::ref).
        '/^cardview:\d{1,4}(-\d{8})?$/',
    ];

    private static function isMultiValueTarget(string $target): bool
    {
        foreach (self::MULTI_VALUE_TARGETS as $pattern) {
            if (preg_match($pattern, $target) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0:class-string,1:string,2:int}|null [screen, method, id]
     */
    private function idScreenFor(string $target): ?array
    {
        if (! str_contains($target, ':')) {
            return null;
        }

        [$prefix, $id] = explode(':', $target, 2);
        if (! ctype_digit($id) || ! isset(self::ID_SCREENS[$prefix])) {
            return null;
        }

        return [self::ID_SCREENS[$prefix][0], self::ID_SCREENS[$prefix][1], (int) $id];
    }

    /**
     * Draw the target if its screen has migrated; report false so the caller can fall through.
     *
     * Returning a bool rather than throwing on an unknown target is the whole point — during the
     * migration most targets are unknown here, and that is not an error.
     */
    public function navigate(BotContext $context, string $target): bool
    {
        if ($screen = self::SCREENS[$target] ?? null) {
            [$class, $method] = $screen;
            app($class)->{$method}($context);

            return true;
        }

        if ($withId = $this->idScreenFor($target)) {
            [$class, $method, $id] = $withId;
            app($class)->{$method}($context, $id);

            return true;
        }

        // Three targets carry more than one value, so they cannot be table rows. Kept explicit
        // rather than bent into a generic «split on colons and splat» — a panel id and a category id
        // are not interchangeable, and a scheme that could not tell them apart would send a customer
        // to the wrong shelf without failing.
        if (preg_match('/^buypc:(\d+):(\d+)$/', $target, $m)) {
            app(BuyScreen::class)->plansOf($context, (int) $m[1], (int) $m[2]);

            return true;
        }

        if (preg_match('/^buyptab:(\d+):(\d+):(\d+)$/', $target, $m)) {
            app(BuyScreen::class)->plansOf($context, (int) $m[1], (int) $m[2], (int) $m[3]);

            return true;
        }

        if (preg_match('/^plan:(\d+)$/', $target, $m)) {
            // A cancel stored before the category-first route was removed: the ready product's invoice, or «خرید سرویس».
            app(BuyScreen::class)->legacyTap($context, (int) $m[1]);

            return true;
        }

        if (preg_match('/^txtedit:([^:]+):([^:]+)$/', $target, $m)) {
            app(BotTextScreen::class)->detail($context, $m[1], $m[2]);

            return true;
        }

        if (preg_match('/^ocw:(\d+)$/', $target, $m)) {
            app(OfflineCryptoScreen::class)->view($context, (int) $m[1]);

            return true;
        }

        if (preg_match('/^admin:(hooshpay|tonpays|variza|cubepay|iranpay|abangateway|cubecrypto)$/', $target, $m)) {
            app(IranGatewayScreen::class)->index($context, $m[1]);

            return true;
        }

        if (preg_match('/^cardview:(\d{1,4}(?:-\d{8})?)$/', $target, $m)) {
            app(PayCardScreen::class)->detail($context, $m[1]);

            return true;
        }

        // `orderback` is a redirect rather than a destination: the invoice remembers which screen it
        // was opened from, so cancelling a discount box returns the customer to their invoice's real
        // parent instead of the top of the shop. Scoped to the asker, because the id is theirs to
        // name only if the order is theirs.
        if (preg_match('/^orderback:(\d+)$/', $target, $m)) {
            $order = Order::where('tenant_id', $context->tenant->id)
                ->where('bot_user_id', $context->user()->id)
                ->find((int) $m[1]);

            return $this->navigate($context, (string) ($order?->meta['payment_back'] ?? 'menu:buy'));
        }

        return false;
    }
}
