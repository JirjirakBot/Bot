<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\AdminNav;
use App\Support\LocationChange;
use App\Support\Num;
use App\Support\Switches;
use App\Support\TopUpPresets;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The shop's numbers: what a gigabyte costs, what a day costs, and the rules around renewing.
 *
 * Everything here is one value with a meaning, which is why they share a screen and why each is
 * asked for on its own step rather than in a form. They are also the values most likely to be typed
 * on a Persian keyboard, so every one goes through Num — a field that rejects ۵۰۰۰۰ is a field
 * that is broken for the people using it.
 *
 * ── It is a price list, so it lives with the catalogue ──────────────────────────────────────
 *
 * It used to be «💰 مقادیر و قیمت‌ها» under «تنظیمات», which is where a seller looks last: the price
 * of a gigabyte is not a setting, it is the thing being sold. «🗂 کاتالوگ و قیمت» is where the plans
 * are, and this is what the plans are priced from.
 *
 * ── One writer, several owners ──────────────────────────────────────────────────────────────
 *
 * `setval:{key}` is the bot's one validated «type a number» step, so keys belonging to other
 * sections are asked through it too — the referral numbers, the gateway-visibility rules, the support
 * id. Which means the SCOPE cannot be a property of this screen: asking an admin for
 * `referral_percent` must check `marketing`, not `settings`, or a marketing admin taps a button on
 * their own referral hub and is refused by a screen they never see. SCOPES below is that mapping.
 *
 * VALUE_INT_KEYS is what separates a number from a string here. A key in it that arrives unparseable
 * is refused rather than read as zero, because zero is a real setting for most of these: a referral
 * bonus of 0 is «no bonus», not «invalid input», and the two must never be confused.
 */
class ShopValuesScreen extends BotScreen
{
    public function index(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }
        $b = $context->tenant->branding ?? [];
        $renewWin = (int) ($b['renew_threshold_days'] ?? 0);
        $maxMig = (int) ($b['max_location_changes'] ?? 0);
        $graceDays = (int) ($b['grace_days'] ?? 0);
        $maxRevokes = (int) ($b['max_revokes_month'] ?? 0);
        $locPolicy = LocationChange::policyFor($context->tenant);
        $locOn = $locPolicy['enabled'];
        $locMode = $locPolicy['mode'];

        // Gateway-visibility knobs live under «💳 پرداخت‌ها»; welcome and the rest of the copy under
        // «📝 متن‌های ربات»; the support id under «🎧 تنظیمات پشتیبانی». What is left here is money.
        $text = Ui::screen('💵 قیمت‌های پایه',
            'نرخ‌هایی که سرویس سفارشی و افزودنی‌ها با آن حساب می‌شوند، و قوانین تمدید.',
            '',
            Ui::field('➕', 'هر گیگ', Ui::toman((int) ($b['price_per_gb'] ?? 5000))),
            Ui::field('📅', 'هر روز', Ui::toman((int) ($b['price_per_day'] ?? 1000))),
            Ui::field('👤', 'هر کاربر اضافه', Ui::toman((int) ($b['price_per_user'] ?? 0))),
            Ui::field('🔢', 'گزینه‌های حجم', implode('، ', array_map(fn (int $n) => Num::persian((string) $n), TopUpPresets::get($context->tenant, TopUpPresets::GB))).' گیگ'),
            Ui::field('🔢', 'گزینه‌های زمان', implode('، ', array_map(fn (int $n) => Num::persian((string) $n), TopUpPresets::get($context->tenant, TopUpPresets::DAYS))).' روز'),
            Ui::field('🧩', 'تغییر لوکیشن', $locOn
                ? Ui::toman((int) ($b['location_change_price'] ?? 0))
                    .' · '.($maxMig > 0 ? 'حداکثر '.$maxMig.' بار' : 'بدون سقف')
                : 'خاموش'),
            Ui::field('⚖️', 'لوکیشن گران‌تر', LocationChange::modeLabel($locMode)),
            Ui::field('🔄', 'سقف تعویض لینک', $maxRevokes > 0
                ? 'حداکثر '.Num::persian((string) $maxRevokes).' بار در ۳۰ روز'
                : 'بدون سقف'),
            '',
            Ui::field('🔄', 'آستانه تمدید', $renewWin > 0 ? 'از '.$renewWin.' روز مانده به انقضا' : 'همیشه مجاز'),
            Ui::field('⏳', 'مهلت پس از انقضا', $graceDays > 0 ? $graceDays.' روز' : 'غیرفعال'),
            '',
            'ℹ️ این نرخ‌ها فقط جایی به کار می‌روند که قیمت از پلن نمی‌آید — سرویس سفارشی، افزودن حجم و تمدید دستی.',
            '',
            '⚖️ '.LocationChange::MODE_NOTES[$locMode],
        );

        // Referrals used to own the first three rows of this screen — the reward type, the flat bonus,
        // the percentage, the signup gift, the minimum purchase and the banner, in among the price of
        // a gigabyte. They are a programme, not a price list, and they now have «🫂 دعوت دوستان» of
        // their own under فروش و بازاریابی; this is the one door to it that stays here, because a
        // seller who came looking for «پاداش دعوت» among the numbers should not find nothing.
        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('➕ قیمت هر گیگ', callback_data: 'setval:price_per_gb'),
                InlineKeyboardButton::make('📅 قیمت هر روز', callback_data: 'setval:price_per_day'),
            )
            ->addRow(InlineKeyboardButton::make('👤 قیمت هر کاربر اضافه', callback_data: 'setval:price_per_user'))
            ->addRow(InlineKeyboardButton::make('🪜 قیمت پلکانی افزایش حجم و زمان', callback_data: 'admin:tptiers'))
            // The quick-pick buttons on the customer's «افزایش حجم / زمان» screens, beside the rates they multiply.
            ->addRow(
                InlineKeyboardButton::make('🔢 گزینه‌های افزایش حجم', callback_data: 'tpgb'),
                InlineKeyboardButton::make('🔢 گزینه‌های افزایش زمان', callback_data: 'tpdays'),
            )
            ->addRow(
                InlineKeyboardButton::make('🧩 هزینه تغییر لوکیشن', callback_data: 'setval:location_change_price'),
                InlineKeyboardButton::make('🔁 سقف تغییر لوکیشن', callback_data: 'setval:max_location_changes'),
            )
            // The switch and the rule it governs, on one row: «تغییر لوکیشن» off makes the mode
            // beside it moot, and a seller deciding whether to allow the feature at all is deciding
            // both. See LocationChange for why the mode exists.
            ->addRow(
                Switches::button($context->tenant, LocationChange::SWITCH, 'تغییر لوکیشن'),
                InlineKeyboardButton::make('⚖️ '.LocationChange::modeLabel($locMode), callback_data: 'admin:locmode'),
            )
            ->addRow(
                InlineKeyboardButton::make('🔄 آستانه تمدید (روز)', callback_data: 'setval:renew_threshold_days'),
                InlineKeyboardButton::make('⏳ مهلت پس از انقضا', callback_data: 'setval:grace_days'),
            )
            ->addRow(InlineKeyboardButton::make('🔄 سقف تعویض لینک', callback_data: 'setval:max_revokes_month'))
            ->addRow(InlineKeyboardButton::make('🫂 پاداش دعوت دوستان', callback_data: 'admin:referral'))
            ->addRow(AdminNav::sectionBack($context->tenant, 'admin:vpn'));

        $context->bot->editMessageText(text: $text, reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    /**
     * «⚖️ …» — what happens when a customer moves onto a node worth more than the one they paid for,
     * cycled in place: bill the difference → don't offer it → shrink the volume instead.
     *
     * A cycling button rather than a screen of its own because there are exactly three answers and
     * the body above already spells the current one out in a sentence. Owner-only, and written to
     * this tenant's own branding: a reseller inherits the seller's rule (LocationChange reads the
     * source shop), so there is nothing here for a sub-tenant to set.
     */
    public function cycleUpgradeMode(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'catalog')) {
            return;
        }

        $tenant = $context->tenant;
        $next = LocationChange::nextMode(LocationChange::policyFor($tenant)['mode']);
        $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['location_change_mode' => $next])]);
        $tenant->refresh();

        $this->index($context);
    }

    /**
     * The old two-way toggle, kept only as a door to the screen that replaced it.
     *
     * `refmode` is in inline keyboards sitting in admins' chats from before there were four reward
     * modes. Deleting the callback would make those buttons dead; cycling on it would be worse — with
     * four modes a tap that used to mean «switch to days» now means «whatever comes next», and the
     * shop pays out in it until somebody notices.
     */
    public function toggleReferralMode(BotContext $context): void
    {
        app(ReferralRewardScreen::class)->index($context);
    }

    /** @var list<string> */
    protected const VALUE_KEYS = ['referral_reward', 'referral_join_reward', 'referral_percent', 'referral_signup_gift', 'referral_invitee_percent', 'referral_invitee_amount', 'referral_invitee_days', 'referral_min_purchase', 'referral_banner', 'referral_reward_days', 'referral_reward_gb', 'refund_request_days', 'price_per_gb', 'price_per_day', 'price_per_user', 'renew_threshold_days', 'gateway_after_n', 'gateway_after_days', 'location_change_price', 'max_location_changes', 'max_revokes_month', 'grace_days', 'support', 'welcome_text'];

    /** @var list<string> */
    protected const VALUE_INT_KEYS = ['referral_reward', 'referral_join_reward', 'referral_percent', 'referral_signup_gift', 'referral_invitee_percent', 'referral_invitee_amount', 'referral_invitee_days', 'referral_min_purchase', 'referral_reward_days', 'referral_reward_gb', 'refund_request_days', 'price_per_gb', 'price_per_day', 'price_per_user', 'renew_threshold_days', 'gateway_after_n', 'gateway_after_days', 'location_change_price', 'max_location_changes', 'max_revokes_month', 'grace_days'];

    /**
     * The upper bound for keys whose prompt states one.
     *
     * `max(0, …)` alone floors these and nothing caps them, so a prompt that says «۰ تا ۱۰۰» was a
     * suggestion. `referral_percent` is the one that costs money: OrderService pays a referrer
     * `base × percent / 100` with no clamp of its own, so a seller who typed 1500 meaning 15 credited
     * fifteen times the order value on every first purchase.
     *
     * @var array<string,int>
     */
    protected const VALUE_MAX = [
        'referral_percent' => 100,
        // Paid per account that merely joins, so the one most worth farming with throwaway accounts.
        'referral_join_reward' => 1_000_000,
        'referral_invitee_percent' => 100,
        'referral_invitee_days' => 365,
        // A rate beyond this is a typo, not a price; the markup is bounded like every other percent.
    ];

    /**
     * Which scope each key belongs to — the section the button that asks for it sits in.
     *
     * Anything unlisted falls back to `catalog`, which is what the rest of this screen is.
     *
     * @var array<string,string>
     */
    protected const SCOPES = [
        'referral_reward' => 'marketing',
        'referral_join_reward' => 'marketing',
        'referral_percent' => 'marketing',
        'referral_signup_gift' => 'marketing',
        'referral_invitee_percent' => 'marketing',
        'referral_invitee_amount' => 'marketing',
        'referral_invitee_days' => 'marketing',
        'referral_min_purchase' => 'marketing',
        'referral_banner' => 'marketing',
        'referral_reward_days' => 'marketing',
        'referral_reward_gb' => 'marketing',
        'refund_request_days' => 'finance',
        'gateway_after_n' => 'finance',
        'gateway_after_days' => 'finance',
        'support' => 'tickets',
        'welcome_text' => 'settings',
    ];

    /**
     * What each value is CALLED, and the sentence that explains it — two fields, not one string.
     *
     * They used to be one: «مقدار جدید «درصد پاداش دعوت از خرید اول (۰ تا ۱۰۰، ۰ = غیرفعال)» را
     * بفرستید:» is a name, a range and a special case folded into a single quoted phrase, on a screen
     * with no title and no sign of what the value is at the moment. Split, the name can be the
     * heading and the rest can be a line under it — and the current value can sit between them.
     *
     * @var array<string,array{0:string,1:string}> key => [label, hint]
     */
    protected const PROMPTS = [
        'referral_reward' => ['پاداش دعوت ثابت', 'به تومان. مبلغی که بابت هر دعوت موفق به معرف داده می‌شود.'],
        'referral_join_reward' => ['پاداش معرف به ازای هر عضویت', 'به تومان. وقتی دوستی با لینک دعوت عضو ربات شود و از قوانین و کانال‌های اجباری بگذرد، این مبلغ به کیف پول معرف واریز می‌شود؛ هر نفر فقط یک بار (۰ = خاموش).'],
        'referral_percent' => ['درصد پاداش دعوت', 'عدد بین ۰ تا ۱۰۰ (۰ = غیرفعال). زمان پرداخت را در بخش دعوت دوستان تنظیم کنید.'],
        'referral_signup_gift' => ['هدیه ثبت‌نام', 'به تومان. به کاربری که با لینک دعوت وارد می‌شود داده می‌شود.'],
        'referral_invitee_percent' => ['درصد تخفیف کد دعوت', 'کد تخفیفی که به کاربر دعوت‌شده داده می‌شود، این درصد را از خرید اولش کم می‌کند. عددی بین ۱ تا ۱۰۰.'],
        'referral_invitee_amount' => ['مبلغ تخفیف کد دعوت', 'به تومان. کد تخفیف کاربر دعوت‌شده این مبلغ را از خرید اولش کم می‌کند.'],
        'referral_invitee_days' => ['اعتبار کد دعوت', 'کد تخفیف کاربر دعوت‌شده چند روز معتبر باشد (۰ = پیش‌فرض ۳۰ روز).'],
        'referral_min_purchase' => ['حداقل خرید برای پورسانت', 'به تومان. زیر این مبلغ، پورسانت دعوت پرداخت نمی‌شود (۰ = بدون حداقل).'],
        'referral_banner' => ['متن بنر دعوت', 'در صفحهٔ «دعوت دوستان» بالای لینک نمایش داده می‌شود. «-» برای حذف.'],
        'referral_reward_days' => ['روز هدیهٔ دعوت', 'وقتی حالت پاداش «روز رایگان» است، این تعداد روز به معرف و دعوت‌شده اضافه می‌شود.'],
        'referral_reward_gb' => ['حجم هدیهٔ دعوت', 'به گیگ. وقتی حالت پاداش «حجم هدیه» است، به سرویس فعال معرف اضافه می‌شود.'],
        'refund_request_days' => ['مهلت درخواست بازگشت وجه', 'چند روز پس از خرید، مشتری هنوز می‌تواند درخواست بدهد (۰ = بدون محدودیت).'],
        'grace_days' => ['مهلت تمدید پس از انقضا', 'به روز. سرویس منقضی تا این مدت هنوز تمدیدشدنی است (۰ = غیرفعال).'],
        'price_per_gb' => ['قیمت هر گیگ', 'به تومان. مبنای قیمت سرویس دلخواه و فروش حجم اضافه.'],
        'price_per_day' => ['قیمت هر روز', 'به تومان. مبنای قیمت سرویس دلخواه و فروش زمان اضافه.'],
        'price_per_user' => ['قیمت هر کاربر اضافه', 'به تومان، برای هر اتصال هم‌زمانِ بیشتر.'],
        'renew_threshold_days' => ['آستانهٔ تمدید', 'چند روز مانده به انقضا، دکمهٔ تمدید فعال شود (۰ = همیشه فعال).'],
        'gateway_after_n' => ['درگاه پس از N خرید', 'درگاه‌های آنلاین فقط به مشتری‌ای که این تعداد پرداخت موفق دارد نشان داده می‌شود (۰ = همیشه).'],
        'gateway_after_days' => ['درگاه پس از N روز', 'درگاه‌های آنلاین فقط به مشتری‌ای که این تعداد روز از عضویتش گذشته نشان داده می‌شود (۰ = همیشه).'],
        'location_change_price' => ['هزینهٔ تغییر لوکیشن', 'به تومان (۰ = رایگان).'],
        'max_location_changes' => ['سقف تغییر لوکیشن', 'حداکثر دفعاتی که هر سرویس می‌تواند جابه‌جا شود (۰ = نامحدود).'],
        'max_revokes_month' => ['سقف تعویض لینک', 'حداکثر دفعاتی که مشتری در ۳۰ روز می‌تواند لینک یک سرویس را عوض کند (۰ = نامحدود).'],
        'support' => ['آیدی پشتیبانی', 'با @ بفرستید؛ مثلاً @myshop_support. «-» برای حذف.'],
        'welcome_text' => ['متن خوش‌آمد منوی اصلی', 'از {name} برای نام برند استفاده کنید. «-» برای بازگردانی پیش‌فرض.'],
    ];

    /** This setting as it stands right now, in the shape it is read in. */
    protected function currentLabel(BotContext $context, string $key): string
    {
        $value = trim((string) ($context->tenant->branding[$key] ?? ''));

        if ($value === '') {
            return 'تنظیم نشده';
        }

        return match (true) {
            in_array($key, ['price_per_gb', 'price_per_day', 'price_per_user', 'location_change_price',
                'referral_reward', 'referral_join_reward', 'referral_signup_gift', 'referral_invitee_amount', 'referral_min_purchase'], true) => Ui::toman((int) $value),
            in_array($key, ['referral_percent', 'referral_invitee_percent'], true) => Num::persian((int) $value).'٪',
            in_array($key, self::VALUE_INT_KEYS, true) => Num::persian((int) $value),
            default => Ui::label($value, 60),
        };
    }

    public function askValue(BotContext $context, string $key): void
    {
        if (! $this->requireAdmin($context, self::SCOPES[$key] ?? 'catalog')) {
            return;
        }
        if (! in_array($key, self::VALUE_KEYS, true)) {
            $context->bot->answerCallbackQuery();

            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['awaiting' => "setval:{$key}"])]);

        [$label, $hint] = self::PROMPTS[$key] ?? [$key, ''];

        // The value as it stands NOW, above the question. «مقدار جدید را بفرستید» on its own asks an
        // admin to change a number without showing them the number — so the only way to check what a
        // setting was before changing it was to cancel, read the list and come back.
        $lines = [Ui::field('📌', 'مقدار فعلی', $this->currentLabel($context, $key))];
        if ($hint !== '') {
            $lines[] = '';
            $lines[] = 'ℹ️ '.$hint;
        }
        $lines[] = '';
        $lines[] = 'مقدار جدید را بفرستید:';

        $context->bot->editMessageText(
            text: Ui::screen('✏️ '.$label, ...$lines),
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * Write one value as saveValue() does — refusals and clearing with «-» — without a chat. The error is the sentence the admin would have read.
     *
     * @return array{ok: bool, error: string|null}
     */
    public static function applyValue(Tenant $tenant, string $key, string $value): array
    {
        if (! in_array($key, self::VALUE_KEYS, true)) {
            return ['ok' => false, 'error' => '❌ این مقدار قابل تنظیم نیست.'];
        }
        $branding = $tenant->branding ?? [];
        $trimmed = trim($value);
        if (in_array($key, self::VALUE_INT_KEYS, true)) {
            // Four of these keys are prices — price_per_gb, price_per_day, price_per_user,
            // location_change_price — and they are the fallback rates every custom service is billed
            // at. A non-number silently became 0, which prices custom services at nothing. Refuse it;
            // a deliberate 0 still goes through, because 0 has digits in it.
            $number = Num::intOrNull($value);
            if ($number === null) {
                return ['ok' => false, 'error' => '❌ این یک عدد نیست. فقط رقم بفرستید:'];
            }
            $max = self::VALUE_MAX[$key] ?? null;
            if ($max !== null && $number > $max) {
                return ['ok' => false, 'error' => '❌ عدد باید بین ۰ و '.Num::persian(number_format($max)).' باشد. دوباره بفرستید:'];
            }
            $branding[$key] = max(0, $number);
        } else {
            $branding[$key] = $trimmed === '-' ? '' : $trimmed; // '-' clears free-text values
        }
        $tenant->update(['branding' => $branding]);

        return ['ok' => true, 'error' => null];
    }

    public function saveValue(BotContext $context, BotUser $admin, string $key, string $value): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        if (! in_array($key, self::VALUE_KEYS, true)) {
            return;
        }
        $result = self::applyValue($context->tenant, $key, $value);
        if (! $result['ok']) {
            $this->wizard->arm($admin, "setval:{$key}");
            $context->bot->sendMessage(text: $result['error'], reply_markup: $this->stepKeyboard($admin));

            return;
        }
        // Resellers reach only `support` here (from their panel) — send them back to it.
        // Gateway-visibility knobs live under «⚙️ قوانین پرداخت»; everything else under «قیمت‌های پایه».
        $back = match (true) {
            $context->tenant->type === 'reseller' => InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:menu'),
            str_starts_with($key, 'gateway_') => InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:payrules'),
            // Asked from the reward screen, so that is where saving returns to.
            in_array($key, ['referral_reward', 'referral_join_reward', 'referral_reward_days', 'referral_reward_gb'], true) => InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:refreward'),
            // The invitee's gift has its own picker, and both of its values are asked from there.
            in_array($key, ['referral_invitee_percent', 'referral_invitee_amount', 'referral_invitee_days', 'referral_signup_gift'], true) => InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:refgift'),
            // The numbers around the reward belong to the referral hub now, not to the price list.
            str_starts_with($key, 'referral_') => InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:referral'),
            // The support id is edited from «تنظیمات پشتیبانی», where it sits beside the switch that
            // decides whether it is shown at all — so that is where saving it returns to. It is still
            // listed and editable under «قیمت‌های پایه» like every other value.
            $key === 'support' => InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:supportcfg'),
            $key === 'welcome_text' => InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:texts'),
            default => InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:values'),
        };
        // Read back, not merely acknowledged. «✅ ذخیره شد» is an assertion the admin has to take on
        // trust, and these fields normalise what was typed — a Persian «۵۰۰۰۰» is stored as 50000, a
        // «-» clears the value, a bare handle grows an @. Showing the result is how they find that out
        // now rather than from a customer later.
        $context->tenant->refresh();
        $context->bot->sendMessage(
            text: Ui::screen('✅ ذخیره شد',
                Ui::field('✏️', self::PROMPTS[$key][0] ?? $key, $this->currentLabel($context, $key)),
            ),
            reply_markup: InlineKeyboardMarkup::make()->addRow($back),
        );
    }
}
