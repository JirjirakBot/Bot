<?php

namespace App\Bot\Kernel;

use App\Models\Tenant;

/**
 * The admin area's table of contents — one place that says what exists, where it lives and what it
 * is for.
 *
 * ── Why a table and not seven hand-written keyboards ────────────────────────────────────────
 *
 * There are about seventy admin destinations. They were spread over seven hub methods that each
 * hand-assembled their own rows, and the drift that produces is not cosmetic:
 *
 *  • A screen guarded by `settings` sat on a hub gated by `marketing` — «🆘 کانفیگ اضطراری» and
 *    «👨‍👩‍👧 تشخیص اشتراک‌گذاری» both did. A marketing admin saw the button, tapped it, and was
 *    refused by the screen behind it. The root menu goes to some trouble to hide hubs an admin
 *    cannot open; the rows inside them were hidden by nobody.
 *  • «🖥 پنل‌ها» lived on a hub gated by `catalog`, so an admin scoped to `panels` — the scope that
 *    exists for exactly that person — could not reach a panel at all.
 *  • Nothing anywhere said what a section was FOR. An operator hunting for «مهلت تمدید» had to open
 *    hubs one at a time and read their buttons, because a button label is all a hub offered.
 *
 * So each row carries its scope and a one-line blurb, the hubs render themselves from this, and the
 * blurbs are also the body text — a hub is an index you can read instead of a wall you must tap
 * through. `SEARCH_ONLY` extends the same table to screens that hang off another screen, so «جستجو»
 * can find them without either promoting them to a hub or leaving them undiscoverable.
 *
 * Kept in Kernel rather than Support because it is bot navigation and nothing outside the bot layer
 * reads it — and because the layer's own integrity tests scan Kernel.
 */
final class AdminMap
{
    /**
     * The hubs under «🔧 مدیریت ربات», in the order they are drawn.
     *
     * `scopes` is «any of», and it is derived from the rows: a hub is worth showing when at least one
     * thing inside it can be opened, and worth hiding entirely when nothing can.
     *
     * ── Grouped by what the shop sells, then by what keeps it running ─────────────────────────
     *
     * The first door is VPN, with its plans, servers and settings; what the shop needs besides — money,
     * people, marketing, settings — follows. `parent` marks a hub that hangs inside another one
     * instead of on the root: «🎨 ظاهر ربات» and «🧰 ابزارها و نگهداری» are found under «⚙️ تنظیمات».
     *
     * @var array<string, array{title:string, blurb:string, lead:string, parent?:string}>
     */
    public const HUBS = [
        'admin:vpn' => [
            'title' => '🖥 سرورها و پلن‌ها',
            'blurb' => 'پلن‌ها، پنل‌ها و لوکیشن‌ها، تست رایگان',
            'lead' => 'هرچه به فروش سرویس VPN مربوط است: پلن، سرور، قیمت و ابزارهای کانفیگ.',
        ],
        'admin:money' => [
            'title' => '💳 پرداخت و مالی',
            'blurb' => 'روش‌های پرداخت، بازپرداخت، آمار',
            'lead' => 'مشتری با چه روشی پول می‌دهد، و فروشگاه با عدد چطور کار می‌کند.',
        ],
        'admin:people' => [
            'title' => '👥 مشتریان و نمایندگان',
            'blurb' => 'مشتریان، تیکت‌ها، نمایندگان و ادمین‌ها',
            'lead' => 'هرچه به آدم‌ها مربوط است: مشتری، نماینده، ادمین و پاسخ‌گویی.',
        ],
        'admin:growth' => [
            'title' => '📣 تبلیغات و هدیه',
            'blurb' => 'تخفیف، هدیه، پیام همگانی، دعوت دوستان و گردونه',
            'lead' => 'ابزارهای جذب مشتری تازه و نگه‌داشتن مشتری فعلی.',
        ],
        'admin:config' => [
            'title' => '⚙️ تنظیمات',
            'blurb' => 'قابلیت‌ها، ربات، ظاهر، امنیت، اعلان‌ها و ابزارها',
            'lead' => 'رفتار و ظاهر ربات؛ یک‌بار تنظیم می‌شود و می‌ماند.',
        ],
        'admin:look' => [
            'title' => '🎨 ظاهر ربات',
            'blurb' => 'چیدمان منو، متن‌ها، ایموجی پریمیوم و ظاهر مینی‌اپ',
            'lead' => 'مشتری ربات را چطور می‌بیند: منو، متن‌ها، ایموجی و رنگ مینی‌اپ.',
            'parent' => 'admin:config',
        ],
        'admin:tools' => [
            'title' => '🧰 ابزارها و نگهداری',
            'blurb' => 'رویدادها، کرون‌ها، تعمیرات، انتقال از ربات قبلی و خروجی کامل',
            'lead' => 'کارهایی که فروشگاه را سرِپا نگه می‌دارند.',
            'parent' => 'admin:config',
        ],
    ];

    /**
     * Hub callbacks from before the regrouping, and the hub each one opens now.
     *
     * Every screen's back button names its hub, and old messages in an admin's chat carry these
     * buttons too. Resolving them here (AdminNav::sectionBack, the wiring) keeps all of those landing
     * somewhere sensible instead of on a hub that no longer exists.
     */
    public const ALIASES = [
        'admin:catalog' => 'admin:vpn',
        'admin:finance' => 'admin:money',
    ];

    /** The hub a callback opens — itself, or what an old hub callback became. */
    public static function resolve(string $hub): string
    {
        return self::ALIASES[$hub] ?? $hub;
    }

    /** Every hub is offered: the free edition is a VPN shop and has no product sides to close. */
    public static function hubOffered(Tenant $tenant, string $hub, ?callable $allows = null): bool
    {
        return true;
    }

    /**
     * What sits on each hub.
     *
     * `scope` is the scope the SCREEN BEHIND the row enforces, not a wish — a row whose scope does not
     * match what its screen checks is the lying button this table exists to prevent, and
     * AdminNavigationTest asserts the two agree.
     *
     * `wide` gives a row to itself. Everything else is paired two-up in order, so the label budget
     * (24 characters in a two-up row) is what decides the layout rather than a hand-placed newline.
     *
     * `keys` is extra vocabulary for the search: the words an operator actually types, which are
     * rarely the words on the button. Somebody looking for «پورسانت» will not type «دعوت دوستان».
     *
     * `cross` marks a row a shop may use whatever its type, which keeps its hub open — offeredIn() then
     * decides whether this shop uses it.
     *
     * @var array<string, list<array{cb:string, label:string, blurb:string, scope:?string, wide?:bool, keys?:string, style?:string, full?:bool, cross?:bool}>>
     */
    public const ITEMS = [
        'admin:vpn' => [
            ['cb' => 'admin:plans', 'label' => '📦 پلن‌ها', 'blurb' => 'حجم، مدت، قیمت، موجودی و ترتیب نمایش', 'scope' => 'catalog', 'keys' => 'پلن سرویس محصول قیمت حجم گیگ مدت روزه اشتراک تاریخچه قیمت قیمت قبلی پیش‌نمایش نمایش به مشتری توقف فروش همه غیرفعال کردن همه فعال کردن همه سود هر فروش حاشیه سود هزینه سرور ساعتی ساعته پلن ساعتی کمتر از یک گیگ نیم گیگ مگابایت مخفی پنهان نمایش پلن فقط نماینده'],
            ['cb' => 'admin:cats', 'label' => '📂 دسته‌بندی‌ها', 'blurb' => 'گروه‌بندی پلن‌ها و محصولات در منوی خرید', 'scope' => 'catalog', 'keys' => 'دسته گروه کتگوری منوی خرید کپی دسته نوع دسته سرویس آماده'],
            ['cb' => 'admin:panels', 'label' => '🖥 پنل‌ها و سرورها', 'blurb' => 'اتصال پنل، لوکیشن‌ها و اینباندها', 'scope' => 'panels', 'wide' => true, 'keys' => 'پنل سرور مرزبان هیدیفای لوکیشن نود اینباند مرزنشین سنایی حجم اضافه زمان اضافه افزودنی فروش حجم اضافه فروش زمان اضافه قیمت هر گیگ سرور قیمت هر روز سرور'],
            ['cb' => 'admin:values', 'label' => '💵 قیمت‌های پایه', 'blurb' => 'قیمت هر گیگ و هر روز، قانون تغییر لوکیشن، سقف‌ها و مهلت تمدید', 'scope' => 'catalog', 'keys' => 'قیمت گیگ روز کاربر تمدید مهلت گریس لوکیشن نرخ حجم دلخواه سرویس دلخواه نرخ هر گیگ تغییر لوکیشن انتقال سرویس جابه‌جایی اختلاف قیمت لوکیشن گران‌تر ارتقا رایگان ویژه vip سقف تغییر لوکیشن سقف تعویض لینک تعویض لینک لینک لو رفته'],
            ['cb' => 'admin:trial', 'label' => '🎁 تست رایگان', 'blurb' => 'حجم، مدت و سقف دریافت سرویس تست', 'scope' => 'marketing', 'keys' => 'تست رایگان آزمایشی ترایال'],
            ['cb' => 'admin:bulk', 'label' => '🏭 ساخت انبوه', 'blurb' => 'ساخت چند سرویس یکجا برای فروش بیرون از ربات', 'scope' => 'catalog', 'keys' => 'انبوه دسته‌ای بالک چندتایی ساخت چند سرویس یکجا کانفیگ زیاد'],
            ['cb' => 'admin:emergency', 'label' => '🆘 کانفیگ اضطراری', 'blurb' => 'کانفیگ کوچک و کوتاه‌مدت برای مشتری‌ای که سرویسش تمام شده تا وصل شود و تمدید کند', 'scope' => 'settings', 'keys' => 'اضطراری کانفیگ بکاپ قطعی جایگزین منقضی تمام شده ارسال خودکار پس از انقضا'],
            ['cb' => 'admin:tiers', 'label' => '🪜 حجم دلخواه و قیمت پلکانی', 'blurb' => 'مشتری خودش حجم و مدت بچیند؛ و تخفیف خودکار روی خرید بزرگ‌تر', 'scope' => 'catalog', 'wide' => true, 'keys' => 'پلکانی تیر تخفیف حجمی عمده سفارشی حجم دلخواه سرویس دلخواه دلخواه انتخاب حجم مشتری خودش بچیند گیگ دلخواه مقدار دلخواه custom محدوده حداقل حجم حداکثر حجم کمترین حجم بیشترین حجم حداقل مدت حداکثر مدت کمترین مدت بیشترین مدت تعداد کاربر کاربر اضافه هنگام خرید دستگاه هم‌زمان سرورهای سرویس دلخواه سرور دلخواه نام سرویس دلخواه تغییر نام دکمه سرویس دلخواه'],
            ['cb' => 'admin:manual', 'label' => '🛍 سرویس‌های آماده', 'blurb' => 'کانفیگ آماده از انبار، یا فروش دستی', 'scope' => 'catalog', 'wide' => true, 'style' => 'primary', 'keys' => 'فروش دستی کانفیگ آماده سرویس‌های آماده نحوه تحویل خودم تحویل می‌دهم ناموجود دستی کانفیگ مخزن اکانت انبار فهرست انبار فایل پیوست ovpn conf گارانتی تعویض فروخته‌شده ارسال دوباره تاریخ انقضا کانفیگ عنوان یادداشت افزودن گروهی txt اکانت آماده تنظیمات فروشگاه تحویل دستی و خودکار مهلت پیش‌فرض تحویل بخش‌ها نام فروشگاه دکمه منوی اصلی تعداد کم ناموجودها تنظیمات بیشتر'],
            ['cb' => 'admin:replacements', 'label' => '🔁 درخواست‌های تعویض', 'blurb' => 'مشتری‌هایی که کانفیگ آماده‌شان کار نمی‌کند', 'scope' => 'catalog', 'wide' => true, 'keys' => 'تعویض گارانتی جایگزین کانفیگ خراب کار نمی‌کند عوض کردن'],
            ['cb' => 'admin:installapps', 'label' => '📲 نصب با یک لمس', 'blurb' => 'دکمهٔ افزودن مستقیم سرویس به برنامه‌ها', 'scope' => 'settings', 'keys' => 'نصب اپ v2ray استریسر هیدیفای هپ happ کلش وان کلیک'],
        ],

        'admin:people' => [
            ['cb' => 'ausearch', 'label' => '🔍 جستجوی مشتری', 'blurb' => 'با آیدی عددی، نام کاربری، شماره، نام یا لینک اشتراک', 'scope' => 'users', 'wide' => true, 'style' => 'primary', 'keys' => 'جستجو پیدا کردن مشتری کاربر یوزر شماره تلفن آیدی عددی کد پیگیری شماره پیگیری سفارش لینک اشتراک ساب سابسکریپشن لینک خراب ۴۰۴ لینک مرده مال کیست'],
            ['cb' => 'admin:users', 'label' => '👤 فهرست مشتریان', 'blurb' => 'مشاهده، شارژ کیف پول، یادداشت و مسدودسازی', 'scope' => 'users', 'keys' => 'کاربر مشتری لیست کیف پول شارژ بن مسدود گزارش خرید سوابق خرید بازه تاریخ فایل اکسل قابل اعتماد'],
            ['cb' => 'admin:groups', 'label' => '🏷 گروه‌های مشتری', 'blurb' => 'تخفیف دائمی برای دسته‌ای از مشتریان', 'scope' => 'users', 'keys' => 'گروه سطح وفاداری تخفیف دائمی وی‌آی‌پی قیمت اختصاصی قیمت ویژه قیمت گروه قیمت پلن برای گروه'],
            ['cb' => 'admin:tickets', 'label' => '🎫 تیکت‌ها', 'blurb' => 'صندوق پیام‌های پشتیبانی', 'scope' => 'tickets', 'keys' => 'تیکت پشتیبانی پیام شکایت بی‌مسئول مال من منتظرترین مهلت پاسخ واگذاری مسئول تیکت آزادسازی بی‌پاسخ آرشیو بایگانی حذف تیکت خلوت کردن'],
            ['cb' => 'admin:supportcfg', 'label' => '🆘 تنظیمات پشتیبانی', 'blurb' => 'انتخاب بین سیستم تیکت و آیدی مستقیم', 'scope' => 'tickets', 'keys' => 'پشتیبانی آیدی ساپورت تماس'],
            ['cb' => 'admin:canned', 'label' => '📋 پاسخ‌های آماده', 'blurb' => 'جواب سؤال‌های تکراری، با یک تپ به‌جای تایپ دوباره', 'scope' => 'tickets', 'wide' => true, 'keys' => 'پاسخ آماده جواب تکراری قالب متن پشتیبانی سریع کوتاه'],
            ['cb' => 'admin:help', 'label' => '📚 راهنما و اپ‌ها', 'blurb' => 'سؤالات متداول و لینک دانلود برنامه‌ها', 'scope' => 'tickets', 'keys' => 'راهنما سوال متداول اپلیکیشن دانلود آموزش'],
            // Customer reviews
            ['cb' => 'admin:resellers', 'label' => '🤝 نمایندگی‌ها', 'blurb' => 'نمایندگان، اعتبارشان و ربات اختصاصی‌شان', 'scope' => 'users', 'keys' => 'نماینده ریسلر همکار اعتبار ربات نماینده چند ربات سقف ربات خاموش کردن ربات غیرفعال کردن ربات'],
            // Guarded by requireFullAdmin(), not by a scope: a scoped admin must not be able to widen
            // their own scope. `full` is how the row says so, and it is why the scope filter alone is
            // not enough to decide who sees a row.
            ['cb' => 'admin:admins', 'label' => '🛡 ادمین‌ها', 'blurb' => 'افزودن ادمین و محدودکردن دسترسی هر کدام', 'scope' => 'users', 'full' => true, 'keys' => 'ادمین دسترسی مدیر اسکوپ محدودیت'],
        ],

        'admin:growth' => [
            ['cb' => 'admin:broadcast', 'label' => '📢 پیام همگانی', 'blurb' => 'ارسال یک پیام، با دکمه‌هایش، به همه یا به یک گروه هدف', 'scope' => 'marketing', 'keys' => 'همگانی برادکست اطلاعیه ارسال گروهی فوروارد چند دکمه دکمه شیشه‌ای ردیف دکمه'],
            ['cb' => 'admin:polls', 'label' => '📊 نظرسنجی', 'blurb' => 'نظرسنجی واقعی تلگرام در کانال و برای مشتری‌ها؛ همهٔ رأی‌ها در یک نتیجه', 'scope' => 'marketing', 'keys' => 'نظرسنجی رای رأی poll نظرخواهی سوال گزینه کانال'],
            ['cb' => 'admin:chanpost', 'label' => '📮 پست در کانال', 'blurb' => 'پست با عکس و دکمه، در کانال‌های فروشگاه', 'scope' => 'marketing', 'wide' => true, 'keys' => 'پست کانال چنل انتشار زمان‌بندی اطلاعیه تبلیغ عکس دکمه چند دکمه ردیف دکمه'],
            ['cb' => 'admin:discounts', 'label' => '🎟 کد تخفیف', 'blurb' => 'کد درصدی یا مبلغی با سقف و تاریخ انقضا', 'scope' => 'marketing', 'keys' => 'تخفیف کد کوپن درصد آف حذف غیرفعال جستجو کد خودکار بایگانی پاک‌سازی'],
            ['cb' => 'audlist', 'label' => '👥 مخاطب‌ها', 'blurb' => 'گروه مشتری با شرط: سرویس فعال ندارد، بیش از ۳ خرید دارد… و ارسال پیام دقیقاً به همان گروه', 'scope' => 'marketing', 'wide' => true, 'keys' => 'مخاطب مخاطبین گروه مشتری قانون شرط فیلتر هدف‌گیری سگمنت ذخیره‌شده پیام همگانی دقیق جمع‌کردن ارسال به گروه مشخص'],
            ['cb' => 'admin:abandoned', 'label' => '🛒 خرید ناتمام', 'blurb' => 'یادآوری به کسی که فاکتور گرفت و نپرداخت، با تخفیف پلکانی', 'scope' => 'marketing', 'keys' => 'خرید ناتمام سبد رهاشده فاکتور پرداخت نکرد یادآوری پیگیری خودکار بازیابی خرید تخفیف پلکانی'],
            ['cb' => 'admin:joingift', 'label' => '🎀 هدیهٔ عضویت', 'blurb' => 'هدیهٔ یک‌بارهٔ کیف پول یا کد تخفیف برای هر عضو تازه', 'scope' => 'marketing', 'keys' => 'هدیه عضویت خوش آمد عضو جدید ثبت نام اعتبار رایگان کیف پول یک بار کد تخفیف عضو تازه'],
            ['cb' => 'admin:gift', 'label' => '🎁 کد هدیه', 'blurb' => 'کدی که کیف پول مشتری را شارژ می‌کند', 'scope' => 'marketing', 'keys' => 'هدیه کد شارژ گیفت کد هدیه کیف پول'],
            ['cb' => 'admin:referral', 'label' => '🫂 دعوت دوستان', 'blurb' => 'پاداش معرف، هدیه ثبت‌نام و باشگاه دعوت', 'scope' => 'marketing', 'keys' => 'دعوت معرفی رفرال پورسانت زیرمجموعه باشگاه'],
            ['cb' => 'admin:lottery', 'label' => '🎰 گردونه شانس', 'blurb' => 'جایزه‌های گردونه و شانس هرکدام', 'scope' => 'marketing', 'keys' => 'گردونه شانس قرعه جایزه لاتاری'],
            ['cb' => 'admin:raffles', 'label' => '🎲 قرعه‌کشی', 'blurb' => 'قرعه‌کشی با ثبت‌نام، نفر اول و دوم و سوم و جایزهٔ هرکدام', 'scope' => 'marketing', 'keys' => 'قرعه کشی قرعه‌کشی جشنواره برنده جایزه نفر اول ثبت نام شرکت مسابقه'],
            ['cb' => 'admin:servicegifts', 'label' => '🎈 هدیهٔ سرویس', 'blurb' => 'یک سرویس کامل را رایگان به یک مشتری هدیه بدهید و هدیه‌های داده‌شده را ببینید یا لغو کنید', 'scope' => 'marketing', 'keys' => 'هدیه سرویس اکانت رایگان کانفیگ رایگان بده مشتری جبران'],
            ['cb' => 'admin:bulkgift', 'label' => '🎊 افزایش گروهی حجم و زمان', 'blurb' => 'هدیهٔ حجم (گیگ) و زمان (روز) به سرویس‌های فعال: همهٔ پنل‌ها یا فقط یک پنل', 'scope' => 'marketing', 'wide' => true, 'keys' => 'هدیه گروهی هدیهٔ گروهی انبوه حجم روز زمان جبران افزایش حجم افزایش زمان افزایش گروهی تمدید گروهی گیگ اضافه روز اضافه'],
        ],

        'admin:money' => [
            // One button for the rails, one for the rules around them. The rails screen used to be a
            // hub of its own with 34 buttons — every rail a toggle AND a ⚙️ — see SettingsScreen.
            ['cb' => 'admin:payments', 'label' => '💳 روش‌های پرداخت', 'blurb' => 'کارت‌به‌کارت، درگاه آنلاین، ارز دیجیتال، استارز و کیف پول — روشن/خاموش و تنظیمات هرکدام', 'scope' => 'finance', 'wide' => true, 'style' => 'primary', 'keys' => 'روش پرداخت درگاه کارت به کارت کریپتو استارز کیف پول روشن خاموش پرداخت'],
            ['cb' => 'admin:payrules', 'label' => '⚙️ قوانین پرداخت', 'blurb' => 'کاربران قابل اعتماد، کش‌بک، کارمزد و ترتیب نمایش', 'scope' => 'finance', 'wide' => true, 'keys' => 'قوانین پرداخت تنظیمات پرداخت درگاه پس از خرید درگاه پس از روز مشتری قدیمی'],
            // Wide, and high: it is a queue of people waiting for an answer about their money, not a
            // report to read when there is time. Wide also keeps the two «📥 خروجی» rows paired below,
            // which is what lets them share an icon.
            ['cb' => 'admin:refreq', 'label' => '📨 درخواست‌های بازگشت وجه', 'blurb' => 'درخواست‌های مشتری برای بازگشت پول، در انتظار تأیید', 'scope' => 'finance', 'wide' => true, 'keys' => 'درخواست بازگشت وجه مشتری ریفاند تایید رد عودت'],
            ['cb' => 'admin:stats', 'label' => '📈 آمار فروش', 'blurb' => 'فروش امروز/دیروز/هفته/ماه و پرفروش‌ترین پلن‌ها', 'scope' => 'stats', 'keys' => 'آمار فروش درآمد گزارش داشبورد'],
            ['cb' => 'admin:refund', 'label' => '♻️ بازپرداخت', 'blurb' => 'برگرداندن پول یک سفارش با کد رهگیری', 'scope' => 'finance', 'keys' => 'بازپرداخت ریفاند عودت برگشت وجه'],
            ['cb' => 'admin:masscredit', 'label' => '💸 افزایش و کاهش گروهی کیف پول', 'blurb' => 'یک مبلغ را به کیف پول گروهی از مشتریان اضافه یا از آن کم کنید، یا همهٔ کیف پول‌ها را صفر کنید', 'scope' => 'finance', 'wide' => true, 'keys' => 'شارژ همگانی افزایش گروهی کاهش گروهی کسر همگانی کم کردن اعتبار کیف پول جبران صفر کردن همگانی صفر کردن کیف پول موجودی همه'],
            ['cb' => 'admin:export:orders', 'label' => '📥 خروجی سفارش‌ها', 'blurb' => 'فایل اکسل سفارش‌ها', 'scope' => 'finance', 'keys' => 'خروجی اکسل csv سفارش گزارش'],
            ['cb' => 'admin:export:payments', 'label' => '📥 خروجی پرداخت‌ها', 'blurb' => 'فایل اکسل پرداخت‌ها', 'scope' => 'finance', 'keys' => 'خروجی اکسل csv پرداخت'],
        ],

        'admin:config' => [
            // Every switch in the shop on one paged screen, each beside a ⚙️ to its own settings. Wide and
            // primary: «چه چیزی الان روشن است؟» is the question a seller opens this hub with.
            ['cb' => 'admin:featurehub', 'label' => '🎛 قابلیت‌ها', 'blurb' => 'روشن/خاموش با یک لمس و ⚙️ تنظیمات هر قابلیت', 'scope' => 'settings', 'wide' => true, 'style' => 'primary', 'keys' => 'قابلیت ها سوییچ سوئیچ کلید روشن خاموش فعال غیرفعال وضعیت قابلیت‌ها امکانات همه تنظیمات فیچر ویژگی گردونه کش بک تست رایگان مینی اپ آموزش مدیریت قابلیت‌ها'],
            ['cb' => 'admin:core', 'label' => '🤖 ربات و فروش', 'blurb' => 'روشن/خاموش‌کردن ربات، فروش و تمدید؛ امکانات و تحویل', 'scope' => 'settings', 'keys' => 'روشن خاموش تعطیل فروش تمدید بستن ربات امکانات تحویل کانفیگ ساب لینک نام اشتراک اعداد لاتین حالت تحویل دکمه کانال آموزش پیام پس از تحویل غیرفعال کردن سرویس صفحه وضعیت افزودن سرویس قبلی'],
            ['cb' => 'admin:look', 'label' => '🎨 ظاهر ربات', 'blurb' => 'چیدمان منو، متن‌ها، ایموجی پریمیوم و ظاهر مینی‌اپ', 'scope' => 'settings', 'keys' => 'ظاهر منو دکمه متن ایموجی رنگ مینی اپ مینی‌اپ تم برند'],
            ['cb' => 'admin:access', 'label' => '🔐 عضویت و امنیت', 'blurb' => 'تأیید شماره، ضد اسپم، ورود با دعوت، کانال‌های اجباری و قوانین', 'scope' => 'settings', 'keys' => 'امنیت شماره تلفن اسپم ایران عضویت دعوت کانال اجباری جوین فورس قوانین قانون شرایط مقررات پذیرش'],
            ['cb' => 'admin:notifications', 'label' => '🔔 اعلان‌ها', 'blurb' => 'هشدارهای مشتری و ادمین، آستانه‌ها و مقصد اعلان‌ها', 'scope' => 'settings', 'keys' => 'اعلان هشدار نوتیف پیام خودکار آستانه ساعات سکوت سکوت شبانه شب اعلان فروش اعلان ورود کانال اعلان گروه تاپیک مقصد لاگ'],
            ['cb' => 'admin:storeconsole', 'label' => '🌐 پنل وب', 'blurb' => 'همین امکانات، روی مرورگر', 'scope' => 'settings', 'keys' => 'وب پنل مرورگر داشبورد لاگین رمز پنل وب فروشگاه'],
            ['cb' => 'admin:tools', 'label' => '🧰 ابزارها و نگهداری', 'blurb' => 'رویدادها، کرون‌ها، تعمیرات، انتقال از ربات قبلی و خروجی کامل', 'scope' => 'settings', 'keys' => 'ابزار نگهداری کرون تعمیرات رویداد انتقال خروجی بکاپ'],
        ],

        // «🎨 ظاهر ربات» — everything about how the customer's side looks.
        'admin:look' => [
            ['cb' => 'admin:menulayout', 'label' => '📐 چیدمان منو', 'blurb' => 'کدام دکمه‌ها در منوی مشتری باشد و با چه نامی', 'scope' => 'settings', 'keys' => 'منو دکمه چیدمان صفحه اصلی کیبورد لینک میان‌بر میانبر دیپ لینک لینک مستقیم لینک دکمه نام دکمه‌های منو دکمه دلخواه سرویس‌های آماده'],
            ['cb' => 'admin:texts', 'label' => '📝 متن‌های ربات', 'blurb' => 'بازنویسی متن خوش‌آمد و پیام‌های ربات', 'scope' => 'settings', 'keys' => 'متن نوشته خوشامد پیام ویرایش عکس خوش آمد بنر'],
            ['cb' => 'admin:emoji', 'label' => '😀 ایموجی پریمیوم', 'blurb' => 'ایموجی پریمیوم داخل متن‌ها و دکمه‌های ربات', 'scope' => 'settings', 'keys' => 'ایموجی پرمیوم پریمیوم استیکر سفارشی'],
            ['cb' => 'admin:palette', 'label' => '🎨 ظاهر مینی‌اپ', 'blurb' => 'رنگ اصلی مینی‌اپ و پس‌زمینه‌اش', 'scope' => 'settings', 'keys' => 'رنگ پالت مینی اپ مینی‌اپ تم ظاهر برند لینک مینی اپ botfather بات فادر دکمه منو پس زمینه'],
        ],

        'admin:tools' => [
            ['cb' => 'admin:audit', 'label' => '📜 رویدادها', 'blurb' => 'چه کسی چه کاری کرد — قیمت، کیف پول، دسترسی، حذف', 'scope' => 'settings', 'full' => true, 'keys' => 'رویداد لاگ تاریخچه سابقه چه کسی کی چه کرد ممیزی حسابرسی audit'],
            ['cb' => 'admin:crons', 'label' => '⏱ کرون‌ها', 'blurb' => 'کارهای زمان‌بندی‌شده: یادآوری انقضا، مانیتور پنل', 'scope' => 'settings', 'keys' => 'کرون زمانبندی خودکار یادآوری انقضا مانیتور پاکسازی حذف منقضی حذف از پنل تمدید نشده چند روز بعد'],
            ['cb' => 'admin:maintenance', 'label' => '🚧 تعمیرات', 'blurb' => 'اعلام بازهٔ قطعی به مشتریان، پیش از آنکه بفهمند', 'scope' => 'settings', 'keys' => 'تعمیر نگهداری قطعی داون اطلاعیه بازه'],
            ['cb' => 'admin:migrate', 'label' => '🚚 انتقال از ربات قبلی', 'blurb' => 'مشتریان، کیف پول و سرویس‌های ویزویز، میرزا، فوکسیما یا ویزاسکای', 'scope' => 'settings', 'wide' => true, 'keys' => 'انتقال مهاجرت ویزویز wizwiz میرزا mirza فوکسیما foxima ویزاسکای wizsky بکاپ پشتیبان ربات قبلی json'],
            // The whole shop as one ZIP. `full`: it is every customer's phone number, so a scoped
            // settings admin does not get it (ShopExportScreen::mayExport asks requireFullAdmin too).
            ['cb' => 'admin:dataexport', 'label' => '📦 خروجی کامل', 'blurb' => 'همهٔ مشتریان، سرویس‌ها، سفارش‌ها، پرداخت‌ها و تنظیمات در یک فایل ZIP', 'scope' => 'settings', 'full' => true, 'wide' => true, 'keys' => 'خروجی بکاپ پشتیبان json اطلاعات دانلود کامل همه داده دیتا فایل zip زیپ csv اکسل انتقال بردن نسخه پشتیبان مشتریان سفارش ها بکاپ خودکار زمان بندی زمان‌بندی اتوماتیک هر چند ساعت کرون cron دوره ای کانال بکاپ خروجی کامل اطلاعات'],
        ],
    ];

    /**
     * Destinations that live INSIDE another screen — findable by search, not promoted to a hub.
     *
     * A screen reachable in two taps from its parent does not need a row on the root menu; it needs
     * to be findable by somebody who does not know which parent it hangs off. That is the whole gap:
     * «تعمیرات» was under «اعلان‌ها», «ایموجی» under «متن‌ها», «باشگاه دعوت» under «دعوت دوستان», and
     * an operator who did not already know that had no way to find out.
     *
     * @var list<array{cb:string, label:string, blurb:string, scope:?string, keys?:string}>
     */
    public const SEARCH_ONLY = [
        // The setup checklist: it nags from the TOP of the root menu while there is something open, and is
        // found here by search once it has been dismissed.
        ['cb' => 'admin:setup', 'label' => '🚀 راه‌اندازی فروشگاه', 'blurb' => 'کارهای نیمه‌تمام و فرصت‌های از دست رفته', 'scope' => 'settings', 'keys' => 'راه اندازی شروع چک لیست نصب'],
        // Inside «🔐 عضویت و امنیت»
        ['cb' => 'admin:channels', 'label' => '🔗 کانال‌های اجباری', 'blurb' => 'عضویت اجباری در کانال پیش از استفاده', 'scope' => 'settings', 'keys' => 'کانال اجباری جوین عضویت فورس'],
        ['cb' => 'admin:rules', 'label' => '📜 قوانین ربات', 'blurb' => 'متن قوانینی که مشتری پیش از استفاده می‌پذیرد', 'scope' => 'settings', 'keys' => 'قوانین قانون شرایط مقررات تایید پذیرش قبول تعهد'],
        // Inside «🔔 اعلان‌ها»
        ['cb' => 'admin:notifychannels', 'label' => '📡 مقصد اعلان‌ها', 'blurb' => 'اعلان‌ها به‌جای پیوی، در کانال یا تاپیک', 'scope' => 'settings', 'keys' => 'کانال اعلان گروه تاپیک مقصد لاگ'],
        // Inside «🤖 ربات و فروش»
        ['cb' => 'admin:features', 'label' => '🧰 امکانات و تحویل', 'blurb' => 'نام‌گذاری اشتراک، شکل تحویل سرویس و دکمه‌های کارت سرویس', 'scope' => 'settings', 'keys' => 'امکانات تحویل کانفیگ ساب لینک نام اشتراک اعداد لاتین پیام پس از تحویل آموزش راهنما دکمه کانال آموزش'],
        ['cb' => 'admin:planform', 'label' => '📝 فرم سفارش', 'blurb' => 'سؤال‌هایی که پیش از پرداخت از مشتری پرسیده می‌شود', 'scope' => 'catalog', 'keys' => 'فرم سفارش سوال پرسش از مشتری بپرس فیلد شناسه بازیکن ایمیل مشتری شماره تماس فرم سفارشی سوالات قبل از پرداخت گزینه ای چند گزینه ای فایل بگیر اطلاعات مشتری'],
        // Payments — inside «💳 روش‌های پرداخت» (one page per rail) and «⚙️ قوانین پرداخت», which
        // draw their own keyboards, so their rows are listed here instead of in ITEMS.
        // Free test — the section is four screens now, and «سقف تست» / «حجم تست سرور» are what a
        // seller types when looking for one of them rather than for the hub.
        ['cb' => 'attvol', 'label' => '📦 حجم تست', 'blurb' => 'حجم پیش‌فرض هر تست رایگان', 'scope' => 'marketing', 'keys' => 'حجم تست گیگ ترافیک تست رایگان مگابایت'],
        ['cb' => 'atttime', 'label' => '⏱ مدت تست', 'blurb' => 'روز و ساعت اعتبار هر تست', 'scope' => 'marketing', 'keys' => 'مدت تست روز ساعت زمان تست رایگان'],
        ['cb' => 'attquota', 'label' => '🎟 سهمیهٔ تست هر کاربر', 'blurb' => 'سقف تعداد تست و بازنشانی دوره‌ای', 'scope' => 'marketing', 'keys' => 'سقف تست تعداد سهمیه بازنشانی ریست دوره'],
        ['cb' => 'attrialsrv', 'label' => '🖥 سرورهای تست', 'blurb' => 'کدام سرور تست بدهد و هرکدام چقدر', 'scope' => 'marketing', 'keys' => 'سرور تست پنل تست سهمیه هر پنل حجم پنل اختصاصی'],
        ['cb' => 'ncrcpt', 'label' => '📍 مقصد رسیدها', 'blurb' => 'رسیدها به کانال، پیوی ادمین‌های مالی، هر دو یا ادمین‌های انتخاب‌شده', 'scope' => 'settings', 'keys' => 'مقصد رسید رسید کجا برود پیوی ادمین کانال سفارش گروه رسید ادمین مالی تأیید رسید فیش'],
        ['cb' => 'admin:requests', 'label' => '📥 رسیدهای در انتظار', 'blurb' => 'رسیدهای کارت‌به‌کارت منتظر تأیید', 'scope' => 'finance', 'keys' => 'رسید فیش تایید کارت انتظار صف'],
        ['cb' => 'admin:paycard', 'label' => '💳 کارت‌به‌کارت', 'blurb' => 'شماره کارت‌ها و نام صاحب حساب', 'scope' => 'finance', 'keys' => 'کارت شبا حساب بانک شماره صاحب'],
        ['cb' => 'admin:gateway', 'label' => '🏦 درگاه آنلاین', 'blurb' => 'زرین‌پال و بقیهٔ درگاه‌های ایرانی', 'scope' => 'finance', 'keys' => 'درگاه زرین پال آیدی پی نکست پی آنلاین'],
        ['cb' => 'admin:gwcred', 'label' => '🔑 اعتبار درگاه', 'blurb' => 'مرچنت‌کد یا کلید API درگاه', 'scope' => 'finance', 'keys' => 'مرچنت کلید api توکن درگاه'],
        ['cb' => 'admin:customgw', 'label' => '🏧 درگاه‌های سفارشی', 'blurb' => 'هر تعداد درگاه دلخواه، با رنگ و ترتیب خودتان', 'scope' => 'finance', 'keys' => 'درگاه سفارشی کاستوم وبهوک لینک رنگ ترتیب پروکسی هدر'],
        ['cb' => 'admin:stars', 'label' => '⭐ استارز تلگرام', 'blurb' => 'فروش با Stars و نرخ تبدیل آن', 'scope' => 'finance', 'keys' => 'استارز stars تلگرام نرخ پریمیوم خودکار موجودی استارز خرید استارز هزینه هر استار میانگین هزینه حالت سایه'],
        ['cb' => 'admin:railorder', 'label' => '↕️ ترتیب روش‌ها', 'blurb' => 'مشتری کدام روش پرداخت را اول ببیند', 'scope' => 'finance', 'keys' => 'ترتیب روش پرداخت اولویت چیدمان'],
        ['cb' => 'admin:paytrust', 'label' => '⭐ کاربران قابل اعتماد', 'blurb' => 'کارت‌به‌کارت و درگاه سفارشی فقط برای مشتری مورد اعتماد', 'scope' => 'finance', 'keys' => 'قابل اعتماد اعتماد مطمئن معتمد کاربر ویژه کارت به کارت فقط برای درگاه شخصی درگاه سفارشی نمایش کارت محدود کردن کارت اعتماد خودکار'],
        ['cb' => 'admin:paymsg', 'label' => '🧹 حذف خودکار پیام‌های پرداخت', 'blurb' => 'شماره کارت و لینک پرداخت پس از چند ساعت از چت مشتری پاک شود', 'scope' => 'finance', 'keys' => 'حذف خودکار پاک کردن پیام پرداخت فاکتور شماره کارت لینک درگاه امنیت کارت حریم خصوصی پاکسازی ساعت'],
        ['cb' => 'admin:railsurcharge', 'label' => '🧾 کارمزد درگاه با مشتری', 'blurb' => 'تمام یا بخشی از کارمزد درگاه آنلاین روی فاکتور مشتری', 'scope' => 'finance', 'keys' => 'کارمزد درگاه مشتری بپردازد نصف کارمزد تقسیم کارمزد سهم مشتری کارمزد روی فاکتور هزینه درگاه'],
        ['cb' => 'admin:xferlim', 'label' => '🔁 انتقال بین کاربران', 'blurb' => 'روشن و خاموش کردن انتقال، سقف انتقال روزانه‌ی هر مشتری و هشدار جمع شدن پول در یک حساب', 'scope' => 'finance', 'keys' => 'انتقال کیف پول به کاربر دیگر خاموش کردن انتقال بستن انتقال سقف انتقال روزانه جمع کردن جایزه حلقه حساب فیک هشدار'],
        ['cb' => 'admin:raillimits', 'label' => '📏 حداقل و حداکثر مبلغ', 'blurb' => 'کمترین و بیشترین مبلغ هر روش پرداخت، برای همه یا هر گروه کاربری', 'scope' => 'finance', 'keys' => 'حداقل حداکثر مبلغ سقف کف محدودیت پرداخت درگاه کارت به کارت گروه کاربری شارژ کیف پول حد مجاز'],
        ['cb' => 'admin:cashback', 'label' => '💰 کش‌بک', 'blurb' => 'هدیه روی شارژ کیف پول یا خرید سرویس', 'scope' => 'finance', 'keys' => 'کش بک cashback شارژ خرید هدیه کیف پول'],
        ['cb' => 'admin:nowpay', 'label' => '🪙 NowPayments', 'blurb' => 'کلید API و نرخ دلار برای پرداخت کریپتو', 'scope' => 'finance', 'keys' => 'کریپتو ارز دیجیتال nowpayments تتر بیت کوین usdt trc20 ipn نرخ دلار سندباکس'],
        ['cb' => 'admin:plisio', 'label' => '🟣 Plisio', 'blurb' => 'کلید مخفی و نرخ دلار برای پرداخت کریپتو', 'scope' => 'finance', 'keys' => 'کریپتو ارز دیجیتال plisio پلیزیو تتر بیت کوین usdt trc20 نرخ دلار کلید مخفی'],
        ['cb' => 'admin:hooshpay', 'label' => '🏦 هوش‌پی', 'blurb' => 'درگاه پرداخت با کارت: کلید API، رمز و نحوهٔ کارمزد', 'scope' => 'finance', 'keys' => 'هوش پی هوشپی hooshpay درگاه کارت بانکی کارمزد وب هوک کلید رمز'],
        ['cb' => 'admin:tonpays', 'label' => '🏦 تون‌پی', 'blurb' => 'درگاه پرداخت با کارت: کلید API', 'scope' => 'finance', 'keys' => 'تون پی تونپی tonpays درگاه کارت بانکی کلید'],
        ['cb' => 'admin:variza', 'label' => '🏦 واریزا', 'blurb' => 'درگاه کارت‌به‌کارت: کلید API و رمز وب‌هوک', 'scope' => 'finance', 'keys' => 'واریزا variza درگاه کارت به کارت وب هوک کلید رمز'],
        ['cb' => 'admin:cubepay', 'label' => '🏦 کیوب‌پی', 'blurb' => 'درگاه کارت‌به‌کارت: توکن API', 'scope' => 'finance', 'keys' => 'کیوب پی کیوبپی cubepay درگاه کارت به کارت توکن'],
        ['cb' => 'admin:iranpay', 'label' => '🏦 ایران‌پی', 'blurb' => 'درگاه پرداخت تتراپی: کلید API و کلید وب‌هوک', 'scope' => 'finance', 'keys' => 'ایران پی ایرانپی iranpay تتراپی تترا پی tetra98 tetrapay درگاه کارت بانکی کلید وب هوک'],
        ['cb' => 'admin:abangateway', 'label' => '🏦 آبان‌گیت‌وی', 'blurb' => 'کارت‌به‌کارت خودکار: توکن و کلید امضای وب‌هوک', 'scope' => 'finance', 'keys' => 'آبان گیت وی آبانگیت abangateway aban درگاه کارت به کارت خودکار پیامک توکن وب هوک'],
        ['cb' => 'admin:cubecrypto', 'label' => '🪙 کیوب‌پی (ارز دیجیتال)', 'blurb' => 'پرداخت کریپتویی کیوب‌پی: توکن API', 'scope' => 'finance', 'keys' => 'کیوب پی کیوبپی cubepay کریپتو ارز دیجیتال تتر usdt ترون تون توکن'],
        ['cb' => 'admin:autoreceipt', 'label' => '⏱ تأیید خودکار با تأخیر', 'blurb' => 'رسید کارت‌به‌کارتی که تا پایان مهلت بی‌تصمیم ماند، خودکار تأیید می‌شود', 'scope' => 'finance', 'keys' => 'تایید خودکار تاخیر مهلت رسید اتومات کارت به کارت دقیقه سقف مبلغ'],
        ['cb' => 'admin:offlinecrypto', 'label' => '💎 ارز دیجیتال (واریز دستی)', 'blurb' => 'کیف پول‌های خودتان؛ مشتری واریز می‌کند و رسید می‌فرستد، شما تأیید می‌کنید', 'scope' => 'finance', 'keys' => 'کریپتو ارز دیجیتال واریز دستی آفلاین offline کیف پول آدرس تتر usdt بیت کوین btc ترون trx تون ton هش تراکنش txid شبکه'],
        ['cb' => 'admin:crypto', 'label' => '💠 Cryptomus', 'blurb' => 'مرچنت و کلید API برای پرداخت کریپتو', 'scope' => 'finance', 'keys' => 'کریپتو ارز دیجیتال cryptomus کریپتوموس تتر usdt مرچنت نرخ تتر'],

        // Inside «🫂 دعوت دوستان»
        ['cb' => 'admin:refreward', 'label' => '🎁 پاداش معرف', 'blurb' => 'مبلغ، درصد، روز یا حجم — پاداش دعوت', 'scope' => 'marketing', 'keys' => 'پاداش معرف دعوت پورسانت درصد'],
        ['cb' => 'admin:refgift', 'label' => '🎁 هدیه کاربر دعوت‌شده', 'blurb' => 'هدیه ثبت‌نام یا تخفیف خرید اولِ دعوت‌شده', 'scope' => 'marketing', 'keys' => 'هدیه دعوت شده مهمان تخفیف خرید اول ثبت نام'],

        // Inside «🔁 پیگیری خودکار»

        // Inside «📦 پلن‌ها»
        ['cb' => 'bulkprice', 'label' => '💱 تغییر گروهی قیمت', 'blurb' => 'همهٔ پلن‌ها یا فقط یک دسته: ± درصد یا ± مبلغ، یا از روی قیمت هر گیگ برای هر مدت، با پیش‌نمایش', 'scope' => 'catalog', 'keys' => 'تغییر گروهی قیمت افزایش قیمت همه پلن ها دسته بندی درصدی مبلغی گران کردن ارزان کردن تورم قیمت هر گیگ گیگی'],
        ['cb' => 'planbatch', 'label' => '🪄 چند پلن با قیمت هر گیگ', 'blurb' => 'چند پلن هم‌مدت با حجم‌های پیشنهادی، قیمت هر کدام = حجم × قیمت هر گیگ', 'scope' => 'catalog', 'keys' => 'ساخت چند پلن پلن پیشنهادی حجم پیشنهادی قیمت هر گیگ گیگی ساخت سریع پلن یکجا'],

        // Inside other settings screens
        ['cb' => 'admin:notifythresholds', 'label' => '🎚 آستانه‌های اعلان', 'blurb' => 'از چه عددی به بعد هشدار داده شود', 'scope' => 'settings', 'keys' => 'آستانه عدد حد نصاب موجودی ظرفیت'],
        ['cb' => 'admin:quiethours', 'label' => '🌙 ساعات سکوت', 'blurb' => 'هشدارهای روزمره در این بازه فرستاده نمی‌شوند؛ سفارش و تیکت همیشه می‌رسند', 'scope' => 'settings', 'keys' => 'ساعات سکوت سکوت شبانه شب نصف شب مزاحم نشو هشدار شبانه خواب'],
        ['cb' => 'welcomeimg', 'label' => '🖼 عکس خوش‌آمد', 'blurb' => 'عکسی که منوی اصلی زیر آن ارسال می‌شود', 'scope' => 'settings', 'keys' => 'عکس تصویر بنر خوش آمد خوشامد استارت منوی اصلی'],
        ['cb' => 'admin:custombtns', 'label' => '🔘 دکمه‌های دلخواه', 'blurb' => 'افزودن دکمهٔ خودتان به منوی مشتری', 'scope' => 'settings', 'keys' => 'دکمه دلخواه سفارشی لینک منو'],
        ['cb' => 'admin:menunames', 'label' => '🔤 نام دکمه‌های منو', 'blurb' => 'تغییر نام دکمه‌هایی که مشتری می‌بیند', 'scope' => 'settings', 'keys' => 'نام دکمه متن دکمه تغییر عنوان منو برچسب ایموجی'],
        // Inside «🤝 نمایندگی‌ها»
        ['cb' => 'rshub', 'label' => '⚙️ تنظیمات نمایندگی', 'blurb' => 'پذیرش درخواست، پیش‌فرض نمایندهٔ تازه، کد تخفیف نماینده‌ها، متن معرفی و افزودن نماینده', 'scope' => 'users', 'keys' => 'تنظیمات نمایندگی نماینده ریسلر پذیرش درخواست درخواست نمایندگی تخفیف پیش فرض سقف بدهی سقف ربات پنل مجاز متن معرفی شرایط نمایندگی افزودن نماینده ایجاد نماینده قیمت عمده کد تخفیف نماینده تخفیف روی تخفیف'],
        ['cb' => 'rapps', 'label' => '📥 درخواست‌های نمایندگی', 'blurb' => 'درخواست‌های در انتظار با پاسخ فرم و سابقهٔ متقاضی؛ تأیید، تأیید آزمایشی یا رد با دلیل', 'scope' => 'users', 'keys' => 'درخواست نمایندگی درخواست های نمایندگی متقاضی تایید نماینده رد نماینده تایید آزمایشی گفتگو با متقاضی'],
        ['cb' => 'rform', 'label' => '📝 فرم درخواست نمایندگی', 'blurb' => 'سؤال‌هایی که متقاضی پیش از ثبت درخواست جواب می‌دهد', 'scope' => 'users', 'keys' => 'فرم درخواست نمایندگی سوال متقاضی پرسشنامه سابقه فروش شماره تماس متقاضی'],
        ['cb' => 'rappset', 'label' => '📥 درخواست‌ها و فرم نمایندگی', 'blurb' => 'شرط درخواست، دورهٔ آزمایشی، یادآوری و دلیل‌های رد آماده', 'scope' => 'users', 'keys' => 'شرط درخواست حداقل خرید حداقل عضویت دوره آزمایشی یادآوری درخواست دلیل رد آماده'],
        ['cb' => 'admin:usernamestyle', 'label' => '🏷 الگوی نام اشتراک', 'blurb' => 'نام اکانت‌ها روی پنل چطور ساخته شود', 'scope' => 'settings', 'keys' => 'نام یوزرنیم الگو اکانت پنل'],

    ];

    /**
     * Every scope that appears on a hub — the «any of these» the root menu filters by.
     *
     * @return list<string>
     */
    public static function scopesOf(string $hub): array
    {
        $scopes = [];
        foreach (self::ITEMS[$hub] ?? [] as $item) {
            if ($item['scope'] !== null) {
                $scopes[$item['scope']] = true;
            }
        }

        return $scopes === []
            ? (self::HUBS[$hub]['scopes'] ?? [])
            : array_keys($scopes);
    }

    /**
     * The rows of one hub, paired two-up except where a row asked for the full width.
     *
     * @param  callable(array<string,mixed>):bool  $allows  may the viewer open this row?
     * @return list<list<array<string,mixed>>>
     */
    /**
     * Is this destination a thing in THIS shop at all — before asking whether the admin may open it?
     *
     * Every destination is offered in every shop; the hook stays so the hubs and the search keep asking
     * one question.
     */
    public static function offeredIn(Tenant $tenant, array $item): bool
    {
        return true;
    }

    /**
     * May THIS admin be sent to a row — the one answer the hubs and the search both ask: a
     * scoped admin is not shown the rows
     * only a full admin may open (`full`).
     *
     * A reseller's own bot has none of these: they are the parent shop's.
     *
     * @return \Closure(array<string,mixed>):bool
     */
    public static function opener(Tenant $tenant, int $telegramId, Guards $guards): \Closure
    {
        return fn (array $item): bool => $tenant->type !== 'reseller'
            && self::offeredIn($tenant, $item)
            && (($item['full'] ?? false)
                ? $guards->isFullAdmin($tenant, $telegramId)
                : $guards->hasScope($tenant, $telegramId, $item['scope'] ?? null));
    }

    public static function rows(string $hub, callable $allows): array
    {
        $rows = [];
        $pending = null;

        foreach (self::ITEMS[$hub] ?? [] as $item) {
            if (! $allows($item)) {
                continue;
            }
            if ($item['wide'] ?? false) {
                // A wide row must not jump the queue past a half-filled pair, or the order the table
                // states is not the order the operator sees.
                if ($pending !== null) {
                    $rows[] = [$pending];
                    $pending = null;
                }
                $rows[] = [$item];

                continue;
            }
            if ($pending === null) {
                $pending = $item;

                continue;
            }
            $rows[] = [$pending, $item];
            $pending = null;
        }

        if ($pending !== null) {
            $rows[] = [$pending];
        }

        return $rows;
    }

    /**
     * Everything an admin can be sent to, hub rows and inner screens alike — the search's corpus.
     *
     * @return list<array{cb:string, label:string, blurb:string, scope:?string, keys?:string, hub:?string}>
     */
    public static function all(): array
    {
        $out = [];
        foreach (self::ITEMS as $hub => $items) {
            foreach ($items as $item) {
                $out[] = $item + ['hub' => $hub];
            }
        }
        foreach (self::SEARCH_ONLY as $item) {
            $out[] = $item + ['hub' => null];
        }

        return $out;
    }

    /**
     * Destinations whose label or vocabulary matches what was typed.
     *
     * Scored rather than filtered, because «کانال» matches both «کانال‌های اجباری» and «مقصد
     * اعلان‌ها» and the operator meant one of them — a label hit outranks a keyword hit, and an exact
     * word outranks a substring. Persian «ی/ك» normalisation is not optional: an operator typing on
     * an Arabic keyboard produces different bytes for the same word, and matching on raw input means
     * half the shop's staff get no results at all.
     *
     * @param  callable(array<string,mixed>):bool  $allows
     * @return list<array<string,mixed>>
     */
    public static function search(string $query, callable $allows, int $limit = 8): array
    {
        $needle = self::fold($query);
        if (mb_strlen($needle) < 2) {
            return [];
        }

        $words = array_values(array_filter(explode(' ', $needle), fn (string $w) => $w !== ''));
        $scored = [];

        foreach (self::all() as $item) {
            if (! $allows($item)) {
                continue;
            }
            $label = self::fold($item['label']);
            $haystack = $label.' '.self::fold($item['blurb']).' '.self::fold($item['keys'] ?? '');
            $hub = $item['hub'] !== null ? self::fold(self::HUBS[$item['hub']]['title']) : '';

            $score = 0;
            foreach ($words as $word) {
                if (str_contains($label, $word)) {
                    $score += mb_strlen($word) >= 3 ? 10 : 6;
                } elseif (str_contains($haystack, $word)) {
                    $score += 4;
                } elseif ($hub !== '' && str_contains($hub, $word)) {
                    $score += 2;
                }
            }

            if ($score > 0) {
                $scored[] = [$score, $item];
            }
        }

        usort($scored, fn (array $a, array $b) => $b[0] <=> $a[0]);

        return array_map(fn (array $r) => $r[1], array_slice($scored, 0, $limit));
    }

    /**
     * One spelling for words Persian writes several ways.
     *
     * Arabic ي/ك for Persian ی/ک, the ZWNJ inside «دسته‌بندی», and the Arabic-Indic digits a phone
     * keyboard produces. Without this, «پنل ها» finds nothing that «پنل‌ها» finds.
     */
    private static function fold(string $value): string
    {
        $value = str_replace(
            ['ي', 'ك', 'ٔ', 'أ', 'إ', 'آ', 'ة', "\u{200C}", "\u{200D}"],
            ['ی', 'ک', '', 'ا', 'ا', 'ا', 'ه', ' ', ''],
            $value,
        );
        $value = preg_replace('/[\x{064B}-\x{0652}]/u', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim(mb_strtolower($value));
    }
}
