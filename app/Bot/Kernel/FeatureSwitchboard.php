<?php

namespace App\Bot\Kernel;

use App\Bot\Screens\BuyScreen;
use App\Bot\Screens\InvoiceScreen;
use App\Bot\Screens\MyServicesScreen;
use App\Bot\Screens\ServiceScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\DiscountCode;
use App\Models\Tenant;
use App\Support\AbandonedCheckoutSettings;
use App\Support\BotSubscription;
use App\Support\EmergencyConfig;
use App\Support\JoinGift;
use App\Support\LatinDigits;
use App\Support\LocationChange;
use App\Support\MainMenuLayout;
use App\Support\RefundRequests;
use App\Support\ShopRules;
use App\Support\SubscriptionLinks;
use App\Support\Switches;
use App\Support\TutorialButton;

/**
 * Every on/off a shop has, in one table — what «🎛 مدیریت قابلیت‌ها» draws.
 *
 * ── Why a table, when every switch already has a screen ─────────────────────────────────────
 *
 * The switches are spread over some twenty screens, each beside the settings it governs, and that is
 * the right home for them. What it cannot answer is the question a seller actually arrives with:
 * «what is ON in my shop right now?» So this lists the feature switches once, grouped by what they
 * are about, with the ⚙️ beside each going to the screen that owns it.
 *
 * ── The state is NOT copied — each row names where it already lives ─────────────────────────
 *
 * A switch here is one of these kinds, and each reads and writes the storage its own screen does:
 *
 *  • `switch`  — a key in `tenant.switches`, through Support\Switches and SettingsScreen::applyToggle.
 *  • `menu`    — a customer menu button's visibility (MainMenuLayout), because for the mini-app and
 *                reseller applications the button IS the feature being offered.
 *  • `setting` — an `enabled`-style flag inside a feature's own settings class (Cashback, Referral, …).
 *  • `lottery` — the wheel's `branding.lottery.enabled`, which has no settings class of its own.
 *  • `enabler` — a feature whose class owns its own switch-on rule: read `{read}()['enabled']`,
 *                refused while `cannotEnable()` names a reason (rules with no text, a gift with no
 *                amount), written through `setEnabled()` — the same three calls its own screen makes.
 *  • `link`    — a feature with no single switch (cashback is a set of rules, each on or off), shown
 *                so it is findable here, with no toggle to pretend otherwise.
 *
 * A row's `scope` is the scope its own screen enforces for the toggle; the hub hides a row the admin
 * could not flip there, so this page never widens what an admin can reach.
 *
 * FeatureSwitchboardTest asserts that every key Switches::toggleable() knows is on this board: a
 * switch added tomorrow without a row here is the drift this page exists to end.
 */
final class FeatureSwitchboard
{
    /** The themes, in the order the pages go. */
    public const GROUPS = [
        'sales' => '🛒 فروش و تحویل',
        'growth' => '📣 بازاریابی و منوی مشتری',
        'access' => '🔐 عضویت و پشتیبانی',
    ];

    /**
     * Rows per page. A group longer than this spills onto a second page of the same group.
     *
     * Three pages in all: the payment rails, the notifications and the scheduled jobs are NOT here —
     * each has a screen of its own with the same switches («💳 روش‌های پرداخت», «🔔 اعلان‌ها»,
     * «⏱ کرون‌ها»), and listing them twice made a twelve-page board nobody read. FeatureSwitchboardTest
     * renders those screens to prove every switch is still reachable from somewhere.
     */
    public const PER_PAGE = 12;

    /**
     * Every row, in display order.
     *
     * @return list<array{id:string, group:string, label:string, kind:string, scope:string, settings?:string, settings_scope?:string, key?:string, button?:string, class?:class-string, field?:string, read?:string}>
     */
    public static function entries(): array
    {
        $switch = fn (string $group, string $key, string $label, ?string $settings, ?string $scope = null): array => [
            'id' => $key, 'group' => $group, 'label' => $label, 'kind' => 'switch', 'key' => $key,
            'scope' => $scope ?? 'settings', 'settings' => $settings,
        ];
        $setting = fn (string $group, string $id, string $label, string $class, string $settings, string $scope, string $field = 'enabled', string $read = 'forTenant'): array => [
            'id' => $id, 'group' => $group, 'label' => $label, 'kind' => 'setting', 'class' => $class,
            'field' => $field, 'read' => $read, 'scope' => $scope, 'settings' => $settings,
        ];
        $menu = fn (string $group, string $button, string $label, ?string $settings, ?string $settingsScope): array => [
            'id' => 'm_'.$button, 'group' => $group, 'label' => $label, 'kind' => 'menu', 'button' => $button,
            'scope' => 'settings', 'settings' => $settings, 'settings_scope' => $settingsScope,
        ];

        $rows = [
            // ── Selling and delivery ───────────────────────────────────────────────────────
            $switch('sales', 'bot', 'کل ربات', 'admin:core'),
            $switch('sales', 'sales', 'فروش سرویس', 'admin:core'),
            $switch('sales', 'renew', 'تمدید سرویس', 'admin:core'),
            $switch('growth', DiscountCode::ENTRY_SWITCH, 'ورود کد تخفیف توسط مشتری', 'admin:discounts', 'marketing'),
            $switch('sales', ProvisionAccountJob::CAPACITY_REFUND_SWITCH, 'بازپرداخت خودکار هنگام پر بودن ظرفیت', 'admin:core'),
            $switch('sales', 'custom_service', 'حجم دلخواه', 'admin:tiers', 'catalog'),
            $switch('sales', LocationChange::SWITCH, 'تغییر لوکیشن', 'admin:values', 'catalog'),
            // «⏸ غیرفعال» in the customer's «⚙️ مدیریت سرویس».
            $switch('sales', ServiceScreen::PAUSE_SWITCH, 'دکمهٔ «غیرفعال کردن سرویس» برای مشتری', 'admin:features'),
            $switch('sales', 'import_config', 'افزودن سرویس قبلی', 'admin:features'),
            $switch('sales', InvoiceScreen::OTHER_PLAN_SWITCH, 'تمدید با پلن دیگر', 'admin:features'),
            $switch('sales', 'service_name', 'انتخاب نام اشتراک توسط کاربر', 'admin:usernamestyle'),
            // «🔗 همهٔ لینک‌های ساب» on the customer's service card (SubscriptionLinks).
            $switch('sales', SubscriptionLinks::SWITCH, 'دکمهٔ «همهٔ لینک‌های ساب» برای مشتری', 'admin:features'),
            // The link handed out is served by the bot, with the usage headers clients read.
            $switch('sales', BotSubscription::SWITCH, 'لینک اشتراک از طریق ربات (نوار مصرف در برنامه)', 'admin:features'),
            // A link button under every delivered service; its ⚙️ is where the link is set.
            $switch('sales', TutorialButton::SWITCH, 'دکمهٔ کانال آموزش زیر سرویس', 'admin:tutbtn'),

            // ── Marketing ──────────────────────────────────────────────────────
            // One trial switch, on the trial screen (TrialScreen); this row only leads there.
            ['id' => 'trial', 'group' => 'growth', 'label' => '🎁 تست رایگان', 'kind' => 'link', 'scope' => 'marketing', 'settings' => 'admin:trial'],
            $setting('growth', 'abandoned', 'یادآوری خرید ناتمام', AbandonedCheckoutSettings::class, 'admin:abandoned', 'marketing'),
            ['id' => 'joingift', 'group' => 'growth', 'label' => 'هدیهٔ عضویت', 'kind' => 'enabler', 'class' => JoinGift::class, 'read' => 'config', 'scope' => 'marketing', 'settings' => 'admin:joingift'],
            ['id' => 'lottery', 'group' => 'growth', 'label' => 'گردونه شانس', 'kind' => 'lottery', 'scope' => 'marketing', 'settings' => 'admin:lottery'],
            ['id' => 'cashback', 'group' => 'growth', 'label' => '💰 کش‌بک شارژ و خرید', 'kind' => 'link', 'scope' => 'finance', 'settings' => 'admin:cashback'],

            // ── Who gets in ────────────────────────────────────────────────────────────────
            $switch('access', 'require_phone', 'الزام تأیید شماره', 'admin:access'),
            $switch('access', 'iranian_only', 'فقط شماره ایران', 'admin:access'),
            $switch('access', 'antispam', 'محافظ ضد اسپم', 'admin:access'),
            $switch('access', 'invite_only', 'ورود فقط با لینک دعوت', 'admin:access'),
            // The rules the shop's OWN screen edits (own(), not the parent's inherited text).
            ['id' => 'rules', 'group' => 'access', 'label' => 'پذیرش قوانین', 'kind' => 'enabler', 'class' => ShopRules::class, 'read' => 'own', 'scope' => 'settings', 'settings' => 'admin:rules'],

            // ── Support and help ───────────────────────────────────────────────────────────
            // The tutorials the customer reads live here too: «📚 راهنما» is a menu button whose
            // content is the help admin, so the toggle is the button and the ⚙️ is the content.
            $menu('access', 'help', 'راهنما و آموزش', 'admin:help', 'tickets'),
            // «📡 وضعیت سرویس‌ها» — which servers answer — and «🐞 گزارش مشکل» beside it on the support screen.
            $switch('access', 'service_status', 'صفحهٔ وضعیت سرویس‌ها', 'admin:features'),
            // «🆘 کانفیگ اضطراری» — a small short-lived config for a customer whose service just lapsed.
            $setting('access', 'emergency', 'کانفیگ اضطراری', EmergencyConfig::class, 'admin:emergency', 'settings'),
            $switch('access', 'support_tickets', 'سیستم تیکت', 'admin:supportcfg', 'tickets'),
            $switch('access', 'support_direct', 'پشتیبانی مستقیم (نمایش آیدی)', 'admin:supportcfg', 'tickets'),
            $switch('access', RefundRequests::SWITCH, 'درخواست بازگشت وجه توسط مشتری', 'admin:refreq', 'finance'),

            // ── What the customer's menu offers ────────────────────────────────────────────
            $switch('growth', LatinDigits::SWITCH, 'اعداد لاتین (0-9) در کل ربات', 'admin:features'),
            $menu('growth', 'miniapp', 'مینی‌اپ', 'admin:palette', 'settings'),
            $menu('growth', 'invite', 'دکمهٔ دعوت دوستان', 'admin:referral', 'marketing'),
            $menu('growth', 'account', 'دکمهٔ حساب کاربری', null, null),
            $switch('growth', MyServicesScreen::TWO_PER_ROW, 'دکمه‌های «سرویس‌های من» دوتایی', 'admin:menulayout'),
            $switch('growth', BuyScreen::AUTO_SKIP_SWITCH, 'رد شدن خودکار گزینهٔ تکی در خرید', 'admin:panels', 'panels'),
        ];

        return $rows;
    }

    /** Is this row something this shop can use? */
    public static function offeredIn(Tenant $tenant, array $entry): bool
    {
        // A reseller's sub-bot reads the code switch from the owner shop (OfferCode::source), so a value
        // set here would never be read.
        return ! (($entry['key'] ?? null) === DiscountCode::ENTRY_SWITCH && $tenant->isReseller());
    }

    /** One row by its id, or null for an id from an old message. */
    public static function find(string $id): ?array
    {
        foreach (self::entries() as $entry) {
            if ($entry['id'] === $id) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Is this row on for this shop? Null for a row that has no single on/off (a `link`).
     *
     * Read from each feature's own storage with its own default — a lottery nobody configured is off,
     * a menu button nobody hid is on — so the dot here is the dot on the feature's own screen.
     */
    public static function state(Tenant $tenant, array $entry): ?bool
    {
        return match ($entry['kind']) {
            'switch' => Switches::enabled($tenant, $entry['key']),
            'menu' => MainMenuLayout::isVisible(MainMenuLayout::forTenant($tenant), $entry['button']),
            'setting' => (bool) ($entry['class']::{$entry['read']}($tenant)[$entry['field']] ?? false),
            'lottery' => (bool) (($tenant->branding['lottery'] ?? [])['enabled'] ?? false),
            'enabler' => (bool) ($entry['class']::{$entry['read']}($tenant)['enabled'] ?? false),
            default => null,
        };
    }

    /**
     * The pages: each group in order, a long group split into PER_PAGE slices.
     *
     * @param  list<array<string,mixed>>  $entries  already filtered to what this admin may see
     * @return list<array{group:string, part:int, parts:int, rows:list<array<string,mixed>>}>
     */
    public static function pages(array $entries): array
    {
        $pages = [];
        foreach (array_keys(self::GROUPS) as $group) {
            $rows = array_values(array_filter($entries, fn (array $e): bool => $e['group'] === $group));
            if ($rows === []) {
                continue;
            }
            $chunks = array_chunk($rows, self::PER_PAGE);
            foreach ($chunks as $i => $chunk) {
                $pages[] = ['group' => $group, 'part' => $i + 1, 'parts' => count($chunks), 'rows' => $chunk];
            }
        }

        return $pages;
    }

    /** «👛 اطلاع خودکار تغییرات کیف پول» → «اطلاع خودکار تغییرات کیف پول»: the row's dot already leads the button. */
    private static function bare(string $label): string
    {
        return preg_replace('/^\S+\s+/u', '', $label) ?? $label;
    }
}
