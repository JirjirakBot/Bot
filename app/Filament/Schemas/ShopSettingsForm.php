<?php

namespace App\Filament\Schemas;

use App\Accounting\Money;
use App\Models\Account;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Support\CustomGateways;
use App\Support\ExpiredPurge;
use App\Support\NotificationChannels;
use App\Support\PremiumEmoji;
use App\Support\ReplyMenu;
use App\Support\Stars;
use App\Support\Switches;
use App\Support\TutorialButton;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;

/**
 * The shop's whole configuration, as the one «تنظیمات فروشگاه» screen of the web panel.
 *
 * What this replaces is worth stating, because the shape of the old form is what made it dangerous.
 * It was three stacked sections ending in a collapsed «advanced» drawer holding three raw key/value
 * grids — `switches`, `feature_flags`, `payment_config`. Everything a shop actually runs on was in
 * those grids: whether the bot answers at all, which payment rails are open, which crons fire. They
 * were editable as free text, with no labels, no defaults, and no idea which keys were even real.
 *
 * ── Why tabs, and why the grids are gone ────────────────────────────────────────────────────
 *
 * A tenant has roughly seventy settings. As one scroll they cannot be found; grouped by the question
 * they answer — who is this shop, how does its bot connect, what is it allowed to do, what does it
 * announce — each tab is short enough to read. `persistTabInQueryString` keeps the operator where
 * they were across a save, which for a form this size is the difference between editing one thing
 * and re-finding it four times.
 *
 * The switches are now named toggles generated from Support\Switches, so the form and the bot agree
 * on which keys exist and what each one defaults to. A key that ships ON reads as on before anybody
 * has ever set it, which a raw grid could not express: an empty cell there meant «unset», and unset
 * meant «on» for some keys and «off» for others.
 *
 * ── Read-only where writing would lie ───────────────────────────────────────────────────────
 *
 * Several panes show state without offering to change it: notification channels, the premium-emoji
 * library, Stars pricing. All three are captured through flows that cannot be reproduced in a form —
 * a channel is bound by Telegram telling us the bot was promoted, an emoji id is read off a message
 * somebody sent. Rendering an input for those would invite an operator to type a value that the bot
 * would then have no way to validate. They are shown because an operator debugging a shop needs to
 * SEE them, and edited where they are actually captured.
 *
 * `payment_config` is read-only for a harder reason: it is nested (gateway.merchant_id,
 * nowpay.api_key), and a key/value grid can only express one flat level. Editing it there did not
 * edit the credentials, it flattened them — one save and a shop stopped taking money.
 */
class ShopSettingsForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make()
                ->persistTabInQueryString()
                ->columnSpanFull()
                ->tabs([
                    self::identity(),
                    self::connection(),
                    self::usage(),
                    self::switches(),
                    self::announcements(),
                    self::advanced(),
                ]),
        ]);
    }

    // ── Who this shop is ────────────────────────────────────────────────

    private static function identity(): Tab
    {
        return Tab::make('هویت فروشگاه')
            ->icon('heroicon-o-building-storefront')
            ->schema([
                Section::make('شناسه')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('نام فروشگاه')
                            ->placeholder('مثلاً فروشگاه آریا')
                            ->maxLength(120)
                            ->required(),
                        TextInput::make('slug')
                            ->label('شناسه کوتاه')
                            ->helperText('در آدرس مینی‌اپ و لینک‌های اختصاصی استفاده می‌شود.')
                            ->alphaDash()
                            ->unique(ignoreRecord: true)
                            ->required(),
                        TextInput::make('bot_username')
                            ->label('نام کاربری ربات')
                            ->prefix('@')
                            ->placeholder('my_sales_bot')
                            ->helperText('هنگام اتصال وبهوک از تلگرام خوانده و به‌روز می‌شود.'),
                    ]),

                Section::make('دسترسی مدیریت')
                    ->description('کسانی که داخل تلگرام به پنل مدیریت این ربات دسترسی دارند.')
                    ->icon('heroicon-o-key')
                    ->schema([
                        // The one setting a shop can lose and never get back on its own: admin
                        // rights live in branding['admin_ids'], and the bot's own «ادمین‌ها» screen
                        // is reachable only by somebody who already has them. With the master switch
                        // off as well, there is no route back in from Telegram at all.
                        TagsInput::make('branding.admin_ids')
                            ->label('شناسهٔ عددی ادمین‌های ربات')
                            ->helperText('عدد را بنویسید و Enter بزنید. هر شناسه اینجا یک ادمین کامل ربات است. برای یافتن شناسه، در تلگرام به @userinfobot پیام بدهید.')
                            ->placeholder('123456789')
                            ->separator(',')
                            ->nestedRecursiveRules(['integer'])
                            ->dehydrateStateUsing(fn (?array $state): array => array_values(array_unique(array_map(
                                'intval',
                                array_filter((array) $state, fn ($id): bool => ctype_digit(trim((string) $id))),
                            ))))
                            ->columnSpanFull(),
                        TextEntry::make('scoped_admins')
                            ->label('ادمین‌های محدودشده')
                            ->placeholder('—')
                            ->state(function (?Tenant $record): ?string {
                                $scopes = $record?->branding['admin_scopes'] ?? [];

                                return is_array($scopes) && $scopes !== []
                                    ? implode('، ', array_map(
                                        fn (string $id, $granted): string => $id.' ('.count((array) $granted).' بخش)',
                                        array_keys($scopes),
                                        $scopes,
                                    ))
                                    : null;
                            })
                            ->helperText('دسترسی بخشی از داخل ربات تنظیم می‌شود؛ اینجا فقط نمایش داده می‌شود.'),
                    ]),

                Section::make('ظاهر برای مشتری')
                    ->icon('heroicon-o-swatch')
                    ->columns(2)
                    ->schema([
                        TextInput::make('branding.name')
                            ->label('نام نمایشی برند')
                            ->helperText('در منوی اصلی و مینی‌اپ به مشتری نشان داده می‌شود؛ خالی یعنی همان نام فروشگاه.')
                            ->maxLength(120),
                        ColorPicker::make('branding.miniapp_color')
                            ->label('رنگ اصلی برند')
                            ->helperText('روی صفحه‌های وب اعمال می‌شود؛ مینی‌اپ تلگرام طرح ثابت خودش را دارد. خالی یعنی بنفش پیش‌فرض.'),
                        Textarea::make('branding.welcome_text')
                            ->label('متن خوش‌آمد (اختیاری)')
                            ->helperText('خالی بگذارید تا متن پیش‌فرض یا متنِ ویرایش‌شده در خود ربات استفاده شود.')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    // ── How its bot reaches Telegram ────────────────────────────────────

    private static function connection(): Tab
    {
        return Tab::make('ربات و اتصال')
            ->icon('heroicon-o-signal')
            ->schema([
                Section::make('اعتبارنامه‌ها')
                    ->description('برای حفظ مقدار فعلی، فیلد را خالی بگذارید. تغییر توکن یا کلید، وبهوک را دوباره تنظیم می‌کند.')
                    ->icon('heroicon-o-lock-closed')
                    ->columns(2)
                    ->schema([
                        TextInput::make('bot_token')
                            ->label('توکن ربات')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->helperText('از @BotFather گرفته می‌شود.')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn ($state): bool => filled($state)),
                        TextInput::make('webhook_secret')
                            ->label('کلید امنیتی وبهوک')
                            ->password()
                            ->revealable()
                            ->helperText('تلگرام آن را در هر درخواست برمی‌گرداند و اعتبارسنجی می‌شود.')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn ($state): bool => filled($state)),
                    ]),

                Section::make('وضعیت اتصال')
                    ->icon('heroicon-o-globe-alt')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('token_state')
                            ->label('توکن')
                            ->badge()
                            ->state(fn (?Tenant $record): string => filled($record?->bot_token) ? 'ثبت شده' : 'ثبت نشده')
                            ->color(fn (?Tenant $record): string => filled($record?->bot_token) ? 'success' : 'danger'),
                        TextEntry::make('master_switch')
                            ->label('کلید اصلی ربات')
                            ->badge()
                            ->state(fn (?Tenant $record): string => $record?->switch('bot', true) ? 'روشن' : 'خاموش')
                            ->color(fn (?Tenant $record): string => $record?->switch('bot', true) ? 'success' : 'danger')
                            ->helperText('خاموش یعنی ربات به مشتری پاسخ نمی‌دهد؛ ادمین‌ها همچنان وارد می‌شوند.'),
                        TextEntry::make('webhook_url')
                            ->label('آدرس وبهوک')
                            ->copyable()
                            ->placeholder('— آدرس عمومی سرور (TELEGRAM_WEBHOOK_BASE_URL) تنظیم نشده است')
                            ->state(function (?Tenant $record): ?string {
                                $base = rtrim((string) config('services.telegram.webhook_base_url'), '/');

                                return ($base !== '' && $record?->webhook_secret)
                                    ? $base.'/bot/webhook/'.$record->webhook_secret
                                    : null;
                            })
                            ->columnSpanFull(),
                        TextEntry::make('miniapp_url')
                            ->label('آدرس مینی‌اپ')
                            ->copyable()
                            ->placeholder('—')
                            ->state(function (?Tenant $record): ?string {
                                $base = rtrim((string) config('services.telegram.webhook_base_url'), '/');

                                return ($base !== '' && $record?->slug) ? $base.'/app/'.$record->slug : null;
                            })
                            ->columnSpanFull(),
                        Text::make('برای بررسی زندهٔ اتصال — نام ربات، صف پیام‌های معطل و آخرین خطای تلگرام — از دکمهٔ «🩺 بررسی سلامت ربات» در بالای همین صفحه استفاده کنید.')
                            ->columnSpanFull(),
                    ]),

                Section::make('زبان و واحد پول')
                    ->icon('heroicon-o-language')
                    ->columns(2)
                    ->schema([
                        Select::make('locale')
                            ->label('زبان')
                            ->options(['fa' => 'فارسی', 'en' => 'English'])
                            ->native(false)
                            ->required()
                            ->default('fa'),
                        Select::make('currency')
                            ->label('واحد پول')
                            ->options(['IRT' => 'تومان', 'IRR' => 'ریال'])
                            ->native(false)
                            ->required()
                            ->default('IRT'),
                    ]),
            ]);
    }

    // ── What the shop holds now ─────────────────────────────────────────

    private static function usage(): Tab
    {
        return Tab::make('مصرف')
            ->icon('heroicon-o-chart-bar')
            ->schema([
                Section::make('مصرف فعلی')
                    ->icon('heroicon-o-chart-bar')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('usage_panels')
                            ->label('پنل‌ها')
                            ->state(fn (?Tenant $record): string => number_format((int) $record?->panels()->count())),
                        TextEntry::make('usage_customers')
                            ->label('مشتریان')
                            ->state(fn (?Tenant $record): string => number_format((int) $record?->botUsers()->count())),
                        TextEntry::make('usage_plans')
                            ->label('پلن‌ها')
                            ->state(fn (?Tenant $record): string => number_format((int) $record?->plans()->count())),
                        TextEntry::make('usage_services')
                            ->label('سرویس‌های فعال')
                            ->state(fn (?Tenant $record): string => $record
                                ? number_format(Account::where('tenant_id', $record->id)->where('status', 'active')->count())
                                : '—'),
                        TextEntry::make('usage_orders')
                            ->label('سفارش‌های پرداخت‌شده')
                            ->state(fn (?Tenant $record): string => $record
                                ? number_format(Order::where('tenant_id', $record->id)->where('status', '!=', 'pending')->count())
                                : '—'),
                        TextEntry::make('usage_pending')
                            ->label('رسیدهای در انتظار')
                            ->badge()
                            ->color(fn (?Tenant $record): string => $record && Payment::where('tenant_id', $record->id)->where('status', 'pending')->exists() ? 'warning' : 'gray')
                            ->state(fn (?Tenant $record): string => $record
                                ? number_format(Payment::where('tenant_id', $record->id)->where('status', 'pending')->count())
                                : '—'),
                        // «Confirmed payments, all rails» is neither revenue nor cash: it counts a
                        // wallet top-up AND the purchase that top-up paid for, which is exactly the
                        // double-count the money layer exists to end — and it was sitting on the
                        // page support opens to answer «why did my revenue change».
                        //
                        // Cash-in is the honest figure for this screen: what the shop actually took
                        // from outside, ever. Money::EXTERNAL_RAILS is the list of rails money enters on.
                        TextEntry::make('usage_cash_in')
                            ->label('پول واردشده (کل)')
                            ->tooltip('مجموع پرداخت‌های تأییدشده از بیرون؛ شارژ کیف پول و اعتبار نمایندگی دوباره حساب نمی‌شوند.')
                            ->state(fn (?Tenant $record): string => $record
                                ? number_format((int) Payment::where('tenant_id', $record->id)
                                    ->where('status', 'confirmed')
                                    ->whereIn('rail', Money::EXTERNAL_RAILS)
                                    ->sum('amount')).' ت'
                                : '—'),
                        TextEntry::make('usage_children')
                            ->label('ربات‌های نمایندگان')
                            ->state(fn (?Tenant $record): string => number_format((int) $record?->children()->count())),
                    ]),
            ]);
    }

    // ── What the shop is allowed to do ──────────────────────────────────

    private static function switches(): Tab
    {
        return Tab::make('کلیدها')
            ->icon('heroicon-o-adjustments-horizontal')
            ->schema([
                Text::make('هر کلید، همان کلیدی است که داخل ربات هم قابل تغییر است. حالت پیش‌فرض هر کلید از روی تعریف آن در برنامه خوانده می‌شود، بنابراین کلیدی که هرگز تنظیم نشده هم درست نمایش داده می‌شود.'),

                Fieldset::make('اصلی')
                    ->columns(2)
                    ->schema(self::toggles([
                        'bot' => 'کل ربات',
                        'sales' => 'فروش سرویس',
                        'renew' => 'تمدید سرویس',
                        'trial' => 'تست رایگان',
                    ])),

                Fieldset::make('روش‌های پرداخت')
                    ->columns(2)
                    ->schema(self::toggles([
                        'payment_card' => 'کارت‌به‌کارت',
                        'payment_wallet' => 'کیف پول',
                        'payment_gateway' => 'درگاه آنلاین',
                        'payment_customgw' => 'درگاه سفارشی',
                        'payment_crypto' => 'کریپتو (Cryptomus)',
                        'payment_nowpay' => 'NowPayments',
                        'payment_plisio' => 'Plisio',
                        'payment_hooshpay' => 'هوش‌پی',
                        'payment_tonpays' => 'تون‌پی',
                        'payment_variza' => 'واریزا',
                        'payment_cubepay' => 'کیوب‌پی',
                        'payment_iranpay' => 'ایران‌پی',
                        'payment_abangateway' => 'آبان‌گیت‌وی',
                        'payment_cubecrypto' => 'کیوب‌پی (ارز دیجیتال)',
                        'payment_offlinecrypto' => 'ارز دیجیتال (واریز دستی)',
                        'payment_stars' => 'استارز تلگرام',
                    ])),

                Fieldset::make('عضویت و امنیت')
                    ->columns(2)
                    ->schema(self::toggles([
                        'require_phone' => 'الزام تأیید شماره',
                        'iranian_only' => 'فقط شماره ایران',
                        'antispam' => 'محافظ ضد اسپم',
                    ])),

                Fieldset::make('امکانات فروش')
                    ->columns(2)
                    ->schema(self::toggles([
                        'custom_service' => 'سرویس سفارشی',
                        'import_config' => 'افزودن سرویس قبلی',
                        'sub_links' => 'همهٔ لینک‌های ساب (کارت سرویس)',
                        // The link itself is set in the bot («🧰 امکانات و تحویل» → «📚 دکمهٔ کانال آموزش»).
                        TutorialButton::SWITCH => 'دکمهٔ کانال آموزش زیر سرویس تحویلی',
                        'notify_admin_sales' => 'اعلان فروش به ادمین',
                        'join_notify' => 'اعلان ورود کاربر',
                    ])),

                Fieldset::make('کارهای زمان‌بندی‌شده')
                    ->columns(2)
                    ->schema([
                        ...self::toggles([
                            'cron_expiry' => 'یادآوری انقضا',
                            'cron_monitor' => 'مانیتورینگ پنل',
                            'cron_cleanup' => 'پاکسازی تست',
                            'cron_purge' => 'حذف منقضی‌ها',
                            'cron_traffic' => 'اعلان حجم',
                            'cron_inactive' => 'اعلان عدم اتصال',
                            'cron_autorelocate' => 'انتقال خودکار',
                        ]),
                        // The bot's «🗓 حذف منقضی‌ها پس از». No default: an empty field leaves the
                        // shop on ExpiredPurge::DEFAULT_DAYS instead of freezing today's number in.
                        TextInput::make('branding.'.ExpiredPurge::KEY)
                            ->label('حذف منقضی‌ها پس از (روز)')
                            ->helperText('خالی = پیش‌فرض '.ExpiredPurge::DEFAULT_DAYS.' روز')
                            ->numeric()
                            ->integer()
                            ->minValue(ExpiredPurge::MIN_DAYS)
                            ->maxValue(ExpiredPurge::MAX_DAYS)
                            ->placeholder((string) ExpiredPurge::DEFAULT_DAYS),
                    ]),

                Fieldset::make('اعلان به مشتری')
                    ->columns(2)
                    ->schema(self::toggles(Switches::NOTIFY_USER)),

                Fieldset::make('هشدار به ادمین')
                    ->columns(2)
                    ->schema(self::toggles(Switches::NOTIFY_ADMIN)),
            ]);
    }

    /**
     * Named toggles over the `switches` JSON column.
     *
     * The default matters more than it looks. A switch that ships ON has no row in the column until
     * somebody changes it, so its stored state is null — and a plain Toggle renders null as OFF,
     * which would show every unconfigured shop as having its crons and payments switched off. It
     * would then WRITE that back on the first save. Support\Switches owns the default, and reading
     * it here is what keeps this form from silently disagreeing with the bot.
     *
     * @param  array<string,string>  $keys
     * @return list<Toggle>
     */
    private static function toggles(array $keys): array
    {
        $toggles = [];

        foreach ($keys as $key => $label) {
            $toggles[] = Toggle::make("switches.{$key}")
                ->label($label)
                ->inline(false)
                ->default(Switches::defaultFor($key))
                ->formatStateUsing(fn ($state): bool => $state === null ? Switches::defaultFor($key) : (bool) $state)
                // …and on the EDIT page that was not enough: a key the record does not have reaches
                // the toggle as `false`, not null, so none of this ever saw «unset». The defaults are
                // put in before the form is filled — see ShopSettings::mutateFormDataBeforeFill().
                ->dehydrateStateUsing(fn ($state): bool => $state === null ? Switches::defaultFor($key) : (bool) $state);
        }

        return $toggles;
    }

    // ── What it announces, and where ────────────────────────────────────

    private static function announcements(): Tab
    {
        return Tab::make('اعلان‌ها و کانال‌ها')
            ->icon('heroicon-o-megaphone')
            ->schema([
                Section::make('کانال‌های اطلاع‌رسانی')
                    ->description('هر دسته اعلان به کدام کانال یا تاپیک می‌رود. اتصال از داخل خود ربات انجام می‌شود، چون شناسهٔ چت را تلگرام هنگام ادمین‌شدن ربات اعلام می‌کند.')
                    ->icon('heroicon-o-signal')
                    ->schema([
                        TextEntry::make('notify_channels')
                            ->label('')
                            ->listWithLineBreaks()
                            ->placeholder('هیچ کانالی تنظیم نشده — همهٔ اعلان‌ها به پیوی ادمین‌ها می‌رود.')
                            ->state(function (?Tenant $record): array {
                                if (! $record) {
                                    return [];
                                }
                                $lines = [];
                                foreach (NotificationChannels::all($record) as $stream => $config) {
                                    $where = $config['title'] !== '' ? $config['title'] : (string) $config['chat_id'];
                                    $topic = $config['thread_id']
                                        ? ' › '.($config['topic_name'] ?: '#'.$config['thread_id'])
                                        : ($config['is_forum'] ? ' › تاپیک عمومی' : '');
                                    $lines[] = NotificationChannels::label($stream).' → '.$where.$topic;
                                }

                                return $lines;
                            }),
                    ]),

                Section::make('ظاهر و ورودی مشتری')
                    ->icon('heroicon-o-cursor-arrow-rays')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('reply_menu')
                            ->label('منوی دکمه‌ای پایین')
                            ->badge()
                            ->state(fn (?Tenant $record): string => $record && ReplyMenu::enabled($record) ? 'روشن' : 'خاموش')
                            ->color(fn (?Tenant $record): string => $record && ReplyMenu::enabled($record) ? 'success' : 'gray'),
                        TextEntry::make('premium_emoji')
                            ->label('ایموجی پریمیوم')
                            ->badge()
                            ->state(function (?Tenant $record): string {
                                if (! $record) {
                                    return '—';
                                }
                                $count = count(PremiumEmoji::library($record));

                                return (PremiumEmoji::enabled($record) ? 'روشن' : 'خاموش').' · '.$count.' ایموجی';
                            })
                            ->color(fn (?Tenant $record): string => $record && PremiumEmoji::enabled($record) ? 'success' : 'gray'),
                        TextEntry::make('stars_rate')
                            ->label('نرخ استارز تلگرام')
                            ->state(fn (?Tenant $record): string => $record && Stars::configured($record)
                                ? number_format(Stars::rate($record)).' ت به ازای هر ⭐'
                                : 'تعیین نشده')
                            ->color(fn (?Tenant $record): string => $record && Stars::configured($record) ? 'success' : 'gray'),
                    ]),

                Section::make('قواعد نمایش درگاه')
                    ->description('درگاه‌های آنلاین تا وقتی مشتری این شرط‌ها را نداشته باشد به او نشان داده نمی‌شوند — سدی در برابر حساب‌های یک‌بارمصرف.')
                    ->icon('heroicon-o-shield-check')
                    ->columns(2)
                    ->schema([
                        TextInput::make('branding.gateway_after_n')
                            ->label('پس از N خرید موفق')
                            ->numeric()
                            ->minValue(0)
                            ->default(0),
                        TextInput::make('branding.gateway_after_days')
                            ->label('پس از N روز عضویت')
                            ->numeric()
                            ->minValue(0)
                            ->default(0),
                    ]),
            ]);
    }

    // ── The rest ────────────────────────────────────────────────────────

    private static function advanced(): Tab
    {
        return Tab::make('پیشرفته')
            ->icon('heroicon-o-code-bracket')
            ->schema([
                Section::make('قابلیت‌های آزمایشی')
                    ->description('پرچم‌های آزادِ برنامه. کلیدهای شناخته‌شده در تب «کلیدها» هستند؛ اینجا فقط چیزی است که هنوز نامی ندارد.')
                    ->schema([
                        KeyValue::make('feature_flags')
                            ->label('')
                            ->keyLabel('قابلیت')
                            ->valueLabel('مقدار')
                            ->columnSpanFull(),
                    ]),

                Section::make('تنظیمات پرداخت (فقط نمایش)')
                    ->description('این مقادیر تودرتو هستند و از این صفحه قابل ویرایش نیستند؛ از بخش «پرداخت‌ها» داخل خود ربات تغییرشان دهید.')
                    ->icon('heroicon-o-credit-card')
                    ->collapsed()
                    ->schema([
                        // Shown, never written. payment_config is NESTED — gateway.merchant_id,
                        // nowpay.api_key, customgw.pay_url — and a key/value grid can express one
                        // flat level. Editing it here did not edit the credentials, it flattened
                        // them: one save and a shop stopped taking money.
                        TextEntry::make('payment_rails')
                            ->label('')
                            ->listWithLineBreaks()
                            ->placeholder('هیچ روش پرداخت آنلاینی پیکربندی نشده است.')
                            ->state(function (?Tenant $record): array {
                                if (! $record) {
                                    return [];
                                }
                                $config = $record->payment_config ?? [];
                                $lines = [];
                                // Counted once: all() repairs a legacy shape on read, and calling
                                // it twice per row would write to the tenant from inside a render.
                                $customGateways = count(CustomGateways::all($record));
                                foreach ([
                                    'card' => 'کارت‌به‌کارت',
                                    'gateway' => 'درگاه آنلاین',
                                    'customgw' => 'درگاه سفارشی',
                                    'crypto' => 'کریپتو',
                                    'nowpay' => 'NowPayments',
                                    'plisio' => 'Plisio',
                                    'hooshpay' => 'هوش‌پی',
                                    'tonpays' => 'تون‌پی',
                                    'variza' => 'واریزا',
                                    'cubepay' => 'کیوب‌پی',
                                    'iranpay' => 'ایران‌پی',
                                    'abangateway' => 'آبان‌گیت‌وی',
                                    'cubecrypto' => 'کیوب‌پی (ارز دیجیتال)',
                                    'offlinecrypto' => 'ارز دیجیتال (واریز دستی)',
                                    'stars' => 'استارز تلگرام',
                                ] as $rail => $label) {
                                    // The custom gateways are a LIST now, so the key is present and
                                    // non-empty (`{gateways: [], next_id: 1}`) on a shop that has
                                    // none — which would report an unconfigured rail as configured.
                                    $configured = $rail === 'customgw'
                                        ? $customGateways > 0
                                        : ! empty($config[$rail]);

                                    if ($configured) {
                                        $lines[] = $rail === 'customgw'
                                            ? '✅ '.$label.' — '.$customGateways.' درگاه'
                                            : '✅ '.$label.' — پیکربندی شده';
                                    }
                                }

                                return $lines;
                            }),
                    ]),

                Section::make('کلیدهای دیگرِ ذخیره‌شده')
                    ->description('هرچه در ستون branding هست و این فرم آن را نشان نمی‌دهد. ذخیرهٔ فرم این مقادیر را دست‌نخورده باقی می‌گذارد.')
                    ->icon('heroicon-o-circle-stack')
                    ->collapsed()
                    ->schema([
                        TextEntry::make('other_branding')
                            ->label('')
                            ->listWithLineBreaks()
                            ->placeholder('—')
                            ->state(function (?Tenant $record): array {
                                $shown = ['admin_ids', 'admin_scopes', 'name', 'miniapp_color', 'welcome_text', 'gateway_after_n', 'gateway_after_days'];
                                $lines = [];
                                foreach (array_keys($record?->branding ?? []) as $key) {
                                    if (in_array($key, $shown, true)) {
                                        continue;
                                    }
                                    $value = $record->branding[$key];
                                    $lines[] = $key.' — '.(is_array($value) ? count($value).' مورد' : (string) $value);
                                }

                                return $lines;
                            }),
                    ]),
            ]);
    }
}
