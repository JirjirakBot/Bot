<?php

namespace App\Services\ShopExport;

/**
 * What a shop export CONTAINS — the allow-list, field by field.
 *
 * ── Why the shape is declared here and not read off the tables ─────────────────────────────
 *
 * The export is the one document a seller carries out of this install, and it goes wherever they
 * send it: a spreadsheet on a laptop, a friend who «knows computers», the next bot they try. Two
 * things must therefore never be in it, whatever the database grows next month:
 *
 *   • a SECRET — a panel password, a gateway merchant key, a supplier API key, a bot token; and
 *   • the DATA MODEL — our row ids and column names, which are nobody's business and change.
 *
 * A serializer that dumps a model's attributes gets both wrong on the day somebody adds a column:
 * the new column is exported by default, silently, to every seller who taps the button. So every
 * section here names its fields, with what each one means, and SectionWriter refuses a row whose
 * keys are not EXACTLY these — a field added to a builder without being added here throws in the
 * test suite rather than leaking in production. The descriptions double as the manifest's
 * documentation, so the list a reviewer reads is the list the file obeys.
 *
 * Which TABLE and COLUMN each field comes from — and why every column that is not exported is left
 * out — is ExportCoverage. The two are kept apart on purpose: this is the promise to the seller,
 * that is the audit of the database, and a test holds each against the schema.
 *
 * ── Cross-references ────────────────────────────────────────────────────────────────────────
 *
 * Records point at each other by what a person can see: a customer by Telegram id, an order by its
 * tracking code, a service by its username. Plans, categories, tickets, raffles and the other rows
 * with no public handle get a `ref` — an opaque per-shop hash that is stable from one export to the
 * next (so two exports can be compared) and cannot be turned back into a row id. See ExportValues.
 */
final class ExportSchema
{
    public const FORMAT = 'jirjirak-shop-export';

    public const VERSION = 1;

    /**
     * Streamed sections, in file order: section => [title, fields]. `csv` marks the tabular ones that
     * also get an Excel copy; `parent_only` the ones a reseller's own bot has nothing in.
     *
     * @var array<string, array{title:string, csv?:bool, parent_only?:bool, fields:array<string,string>}>
     */
    public const SECTIONS = [
        'customers' => [
            'title' => 'مشتریان',
            'csv' => true,
            'fields' => [
                'telegram_id' => 'آیدی عددی تلگرام',
                'first_name' => 'نام',
                'username' => 'نام کاربری تلگرام (بدون @)',
                'phone' => 'شماره تلفن، اگر گرفته شده',
                'language' => 'زبان',
                'role' => 'نقش: customer / reseller / agent',
                'joined_at' => 'زمان عضویت',
                'wallet_balance' => 'موجودی کیف پول',
                'group' => 'نام گروه مشتری',
                'is_banned' => 'مسدود است',
                'is_trusted' => 'مشتری قابل اعتماد',
                'admin_note' => 'یادداشت ادمین',
                'inviter_telegram_id' => 'آیدی تلگرام معرف',
                'rules_accepted_at' => 'زمان پذیرش قوانین',
                'rules_accepted_version' => 'نسخهٔ قوانینی که پذیرفت',
                'attributed_at' => 'زمان نسبت‌دادن به لینک ردیابی',
                'blocked_bot_at' => 'زمانی که ربات را بلاک کرد (خالی = در دسترس)',
                'last_lottery_spin_at' => 'آخرین چرخش گردونهٔ شانس',
            ],
        ],
        'services' => [
            'title' => 'سرویس‌ها',
            'csv' => true,
            'fields' => [
                'username' => 'نام کاربری سرویس روی پنل',
                'name' => 'نام سرویس، همان‌طور که مشتری می‌بیند',
                'customer_telegram_id' => 'آیدی تلگرام صاحب سرویس',
                'order_tracking_code' => 'کد پیگیری سفارشی که سرویس را ساخت',
                'plan' => 'نام پلن',
                'plan_ref' => 'شناسهٔ پلن در همین خروجی (catalog.json)',
                'server' => 'نام نمایشی سرور',
                'location' => 'لوکیشن',
                'status' => 'وضعیت: active / limited / expired / disabled',
                'volume_gb' => 'سقف حجم به گیگ (۰ یعنی نامحدود؛ اعشار مجاز)',
                'used_gb' => 'حجم مصرف‌شده به گیگ',
                'ip_limit' => 'سقف کاربر همزمان',
                'expires_at' => 'زمان انقضا',
                'created_at' => 'زمان ساخت',
                'delivered_at' => 'زمان تحویل به مشتری',
                'subscription_link' => 'لینک اشتراک مشتری',
                'personal_note' => 'یادداشتی که مشتری روی سرویسش گذاشته',
                'auto_renew' => 'تمدید خودکار روشن است',
                'paused_at' => 'زمان توقف موقت سرویس',
                'is_trial' => 'سرویس تست',
                'starts_on_first_use' => 'مدت از اولین اتصال شروع می‌شود',
                'hold_days' => 'روزهای نگه‌داشته تا اولین اتصال',
                'last_connected_at' => 'آخرین اتصال دیده‌شده',
                'last_synced_at' => 'آخرین هم‌گام‌سازی با پنل',
                'metered_billed_gb' => 'سرویس مصرفی: حجم حساب‌شده (گیگ)',
                'metered_spent' => 'سرویس مصرفی: مبلغ کسرشده از کیف پول',
                'metered_ceiling_gb' => 'سرویس مصرفی: سقف حجم (گیگ)',
                'metered_suspended' => 'سرویس مصرفی: به‌خاطر موجودی متوقف شده',
            ],
        ],
        'orders' => [
            'title' => 'سفارش‌ها',
            'csv' => true,
            'fields' => [
                'tracking_code' => 'کد پیگیری سفارش',
                'customer_telegram_id' => 'آیدی تلگرام خریدار',
                'kind' => 'نوع: buy / renew / topup / migrate / gift / trial / wallet_topup / reseller_stock',
                'plan' => 'نام محصول',
                'plan_ref' => 'شناسهٔ پلن در همین خروجی',
                'amount' => 'مبلغ پرداختی',
                'currency' => 'واحد پول',
                'base_amount' => 'مبلغ پیش از تخفیف',
                'discount_code' => 'کد تخفیف استفاده‌شده',
                'vat_percent' => 'درصد مالیات',
                'vat_amount' => 'مالیات',
                'cashback_amount' => 'کش‌بک برگشتی به کیف پول',
                'status' => 'وضعیت: pending / paid / provisioning / active / failed / canceled / refunded',
                'source' => 'از کجا ثبت شد',
                'cost' => 'در ربات نمایندگی: مبلغی که از اعتبار نماینده کسر شد',
                'reseller_telegram_id' => 'اگر نماینده با اعتبارش خریده: آیدی تلگرام او',
                'service_username' => 'سرویسی که تمدید، افزایش یا جابه‌جا شد',
                'location' => 'لوکیشن انتخاب‌شده',
                'quantity' => 'تعداد (محصولات تعدادی)',
                'extra_gb' => 'حجم افزوده یا دلخواه (گیگ)',
                'extra_days' => 'روز افزوده یا دلخواه',
                'extra_users' => 'کاربر همزمان افزوده',
                'bonus_gb' => 'حجم هدیه روی سفارش (گیگ)',
                'bonus_days' => 'روز هدیه روی سفارش',
                'recipient' => 'گیرندهٔ محصول مجازی: mode (self/other)، username، telegram_id',
                'form_answers' => 'پاسخ‌های مشتری به فرم سفارش (key، label، type، value، file_name)',
                'imported' => 'از سامانهٔ قبلی وارد شده',
                'created_at' => 'زمان ثبت',
                'updated_at' => 'آخرین تغییر',
                'refunded_at' => 'زمان بازپرداخت',
            ],
        ],
        'payments' => [
            'title' => 'پرداخت‌ها',
            'csv' => true,
            'fields' => [
                'tracking_code' => 'کد پیگیری پرداخت',
                'order_tracking_code' => 'کد پیگیری سفارش',
                'customer_telegram_id' => 'آیدی تلگرام پرداخت‌کننده',
                'method' => 'روش پرداخت',
                'provider' => 'درگاه یا ارائه‌دهنده',
                'amount' => 'مبلغ',
                'currency' => 'واحد پول',
                'expected_amount' => 'مبلغی که انتظار می‌رفت (کارت‌به‌کارت با رقم یکتا)',
                'surcharge' => 'کارمزدی که مشتری روی مبلغ داد',
                'fee' => 'کارمزدی که روش پرداخت برداشت',
                'net_amount' => 'مبلغ خالص پس از کارمزد',
                'foreign_amount' => 'مبلغ ارزی، اگر به ارز قیمت خورده',
                'foreign_currency' => 'ارز',
                'fx_rate' => 'نرخ تبدیل ارز',
                'status' => 'وضعیت: pending / confirmed / failed / expired / refunded',
                'gateway_reference' => 'شمارهٔ مرجع درگاه',
                'txid' => 'هش تراکنش تتر (واریز مستقیم به کیف پول)',
                'has_receipt' => 'رسید تصویری دارد (خود تصویر در خروجی نیست)',
                'auto_decision' => 'تصمیم تأیید خودکار',
                'auto_score' => 'امتیاز تأیید خودکار',
                'auto_decided_at' => 'زمان تصمیم خودکار',
                'created_at' => 'زمان ایجاد',
                'confirmed_at' => 'زمان تأیید',
            ],
        ],
        'wallet_transactions' => [
            'title' => 'تراکنش‌های کیف پول',
            'csv' => true,
            'fields' => [
                'tracking_code' => 'کد پیگیری تراکنش',
                'customer_telegram_id' => 'آیدی تلگرام مشتری',
                'type' => 'نوع تراکنش',
                'amount' => 'مبلغ (منفی یعنی برداشت)',
                'balance_after' => 'موجودی پس از تراکنش',
                'description' => 'شرح',
                'order_tracking_code' => 'سفارش مرتبط',
                'payment_tracking_code' => 'پرداخت مرتبط',
                'details' => 'جزئیات بیشتر',
                'created_at' => 'زمان',
            ],
        ],
        'manual_configs' => [
            'title' => 'انبار کانفیگ‌ها و محصولات آماده (حساس)',
            'csv' => true,
            'fields' => [
                'ref' => 'شناسهٔ این قلم در همین خروجی',
                'plan' => 'محصول',
                'plan_ref' => 'شناسهٔ محصول',
                'title' => 'عنوان',
                'content' => 'متن کانفیگ یا محصول — حساس: هر کس داشته باشد می‌تواند از آن استفاده کند',
                'file_name' => 'نام فایل پیوست (خود فایل در خروجی نیست)',
                'note' => 'یادداشت',
                'expires_on' => 'تاریخ انقضای خود این قلم',
                'sold' => 'فروخته شده',
                'order_tracking_code' => 'سفارشی که آن را گرفت',
                'sold_at' => 'زمان فروش',
                'replaced_at' => 'زمانی که با قلم دیگری تعویض شد',
                'created_at' => 'زمان افزودن به انبار',
            ],
        ],
        'refund_requests' => [
            'title' => 'درخواست‌های بازپرداخت',
            'csv' => true,
            'fields' => [
                'customer_telegram_id' => 'درخواست‌کننده',
                'order_tracking_code' => 'سفارش',
                'service_username' => 'سرویس',
                'status' => 'وضعیت',
                'reason' => 'دلیل مشتری',
                'amount' => 'مبلغ بازپرداخت',
                'partial' => 'بازپرداخت جزئی',
                'note' => 'یادداشت ادمین',
                'decided_by_telegram_id' => 'ادمینی که رسیدگی کرد',
                'decided_at' => 'زمان رسیدگی',
                'created_at' => 'زمان درخواست',
            ],
        ],
        'replacement_requests' => [
            'title' => 'درخواست‌های تعویض (گارانتی)',
            'fields' => [
                'customer_telegram_id' => 'درخواست‌کننده',
                'service_username' => 'سرویس',
                'item_ref' => 'قلم انباری که باید تعویض شود (manual_configs)',
                'status' => 'وضعیت',
                'reason' => 'دلیل مشتری',
                'note' => 'یادداشت ادمین',
                'decided_by_telegram_id' => 'ادمینی که رسیدگی کرد',
                'decided_at' => 'زمان رسیدگی',
                'created_at' => 'زمان درخواست',
            ],
        ],
        'discount_codes' => [
            'title' => 'کدهای تخفیف',
            'fields' => [
                'code' => 'کد',
                'type' => 'percent / fixed',
                'value' => 'درصد یا مبلغ',
                'max_discount' => 'سقف تخفیف',
                'min_amount' => 'حداقل مبلغ خرید',
                'max_uses' => 'سقف کل استفاده',
                'used_count' => 'تعداد استفاده',
                'per_user_limit' => 'سقف استفادهٔ هر مشتری',
                'first_purchase_only' => 'فقط خرید اول',
                'applies_to' => 'روی چه چیزی اعمال می‌شود',
                'product_kind' => 'فقط برای این بخش فروشگاه (vpn / product)',
                'plan' => 'فقط برای این پلن',
                'plan_ref' => 'شناسهٔ همان پلن',
                'group' => 'فقط برای این گروه مشتری',
                'owner_telegram_id' => 'فقط برای این مشتری (شناسهٔ تلگرام)',
                'servers' => 'فقط برای این سرورها',
                'campaign_name' => 'نام کمپین',
                'campaign_message' => 'پیام کمپین',
                'announced_at' => 'زمان اعلام کمپین',
                'repeat_days' => 'تکرار هر چند روز',
                'repeat_of' => 'کدی که این کد تکرار آن است',
                'starts_at' => 'شروع',
                'expires_at' => 'انقضا',
                'is_active' => 'فعال',
                'auto_source' => 'ساختهٔ خودکار ربات (منبع؛ خالی = ساختهٔ خود فروشگاه)',
                'archived_at' => 'زمان بایگانی',
                'created_at' => 'زمان ساخت',
            ],
        ],
        'discount_redemptions' => [
            'title' => 'استفاده از کدهای تخفیف',
            'fields' => [
                'code' => 'کد تخفیف',
                'customer_telegram_id' => 'مشتری',
                'order_tracking_code' => 'سفارش',
                'created_at' => 'زمان',
            ],
        ],
        'gift_codes' => [
            'title' => 'کدهای هدیه',
            'fields' => [
                'code' => 'کد',
                'kind' => 'نوع هدیه',
                'amount' => 'مبلغ شارژ کیف پول',
                'plan' => 'محصول هدیه',
                'plan_ref' => 'شناسهٔ همان پلن',
                'quantity' => 'تعداد',
                'max_uses' => 'سقف استفاده',
                'used_count' => 'تعداد استفاده',
                'expires_at' => 'انقضا',
                'is_active' => 'فعال',
                'created_at' => 'زمان ساخت',
            ],
        ],
        'gift_redemptions' => [
            'title' => 'استفاده از کدهای هدیه',
            'fields' => [
                'code' => 'کد هدیه',
                'customer_telegram_id' => 'مشتری',
                'created_at' => 'زمان',
            ],
        ],
        'cashback_rules' => [
            'title' => 'قانون‌های کش‌بک پرداخت',
            'fields' => [
                'ref' => 'شناسهٔ قانون در همین خروجی',
                'name' => 'نام',
                'rail' => 'روش پرداختی که شامل می‌شود',
                'applies_to' => 'روی چه خریدهایی',
                'min_amount' => 'حداقل مبلغ',
                'reward_type' => 'percent / fixed',
                'reward_value' => 'درصد یا مبلغ',
                'max_reward' => 'سقف پاداش',
                'starts_at' => 'شروع',
                'ends_at' => 'پایان',
                'is_active' => 'فعال',
                'created_at' => 'زمان ساخت',
            ],
        ],
        'cashback_rewards' => [
            'title' => 'کش‌بک‌های پرداخت‌شده',
            'fields' => [
                'rule_ref' => 'قانون',
                'customer_telegram_id' => 'مشتری',
                'order_tracking_code' => 'سفارش',
                'payment_tracking_code' => 'پرداخت',
                'amount' => 'مبلغ کش‌بک',
                'created_at' => 'زمان',
            ],
        ],
        'tickets' => [
            'title' => 'تیکت‌ها و پیام‌ها',
            'fields' => [
                'ref' => 'شناسهٔ تیکت در همین خروجی',
                'customer_telegram_id' => 'آیدی تلگرام مشتری',
                'subject' => 'موضوع',
                'category' => 'دسته',
                'status' => 'وضعیت: open / pending / closed',
                'assigned_to_telegram_id' => 'ادمین مسئول',
                'assigned_at' => 'زمان واگذاری',
                'service_username' => 'سرویس مرتبط',
                'created_at' => 'زمان باز شدن',
                'last_message_at' => 'آخرین پیام',
                'archived_at' => 'زمان آرشیو شدن؛ خالی یعنی در صف',
                'messages' => 'پیام‌ها به ترتیب؛ visibility = internal یعنی یادداشت داخلی ادمین‌ها که مشتری هرگز ندیده',
            ],
        ],
        'feedback' => [
            'title' => 'نظرسنجی‌ها و امتیازها',
            'fields' => [
                'customer_telegram_id' => 'مشتری',
                'order_tracking_code' => 'سفارش',
                'service_username' => 'سرویس',
                'kind' => 'نوع نظرسنجی',
                'score' => 'امتیاز',
                'created_at' => 'زمان',
            ],
        ],
        'referrals' => [
            'title' => 'دعوت‌ها',
            'fields' => [
                'customer_telegram_id' => 'مشتری دعوت‌شده',
                'inviter_telegram_id' => 'معرف',
                'joined_at' => 'زمان عضویت',
            ],
        ],
        'referral_rewards' => [
            'title' => 'پاداش‌های دعوت و همکاری',
            'fields' => [
                'customer_telegram_id' => 'دریافت‌کنندهٔ پاداش',
                'amount' => 'مبلغ',
                'description' => 'شرح',
                'order_tracking_code' => 'سفارش مرتبط',
                'created_at' => 'زمان',
            ],
        ],
        'raffles' => [
            'title' => 'قرعه‌کشی‌ها',
            'fields' => [
                'ref' => 'شناسهٔ قرعه‌کشی در همین خروجی',
                'title' => 'عنوان',
                'description' => 'توضیح',
                'status' => 'وضعیت',
                'prizes' => 'جایزه‌ها به ترتیب رتبه',
                'conditions' => 'شرط‌های شرکت',
                'repeat' => 'تکرار',
                'repeat_weekday' => 'روز هفتهٔ تکرار',
                'repeat_minute' => 'ساعت تکرار (دقیقه از نیمه‌شب)',
                'series_ref' => 'سری قرعه‌کشی‌های تکراری',
                'round' => 'دور',
                'next_round_ref' => 'دور بعدی',
                'entries' => 'تعداد شرکت‌کنندگان',
                'winners' => 'برندگان',
                'created_by_telegram_id' => 'ادمین سازنده',
                'drawn_by_telegram_id' => 'ادمینی که قرعه را کشید',
                'ends_at' => 'پایان ثبت‌نام',
                'opened_at' => 'شروع',
                'drawn_at' => 'زمان قرعه',
                'created_at' => 'زمان ساخت',
            ],
        ],
        'raffle_entries' => [
            'title' => 'شرکت‌کنندگان قرعه‌کشی',
            'fields' => [
                'raffle_ref' => 'قرعه‌کشی',
                'customer_telegram_id' => 'شرکت‌کننده',
                'joined_at' => 'زمان ثبت‌نام',
            ],
        ],
        'scheduled_broadcasts' => [
            'title' => 'پیام‌های همگانی زمان‌بندی‌شده',
            'fields' => [
                'segment' => 'گیرندگان',
                'message' => 'متن',
                'has_photo' => 'عکس داشت (خود عکس در خروجی نیست)',
                'media_type' => 'نوع فایل (عکس، ویدیو، گیف یا ویدیو مسیج)',
                'parse_mode' => 'قالب متن',
                'no_preview' => 'بدون پیش‌نمایش لینک',
                'button' => 'دکمهٔ زیر پیام',
                'channels' => 'کانال‌هایی که در آن‌ها هم منتشر شد',
                'pin' => 'سنجاق شود',
                'send_at' => 'زمان ارسال',
                'sent_at' => 'زمانی که ارسال شد',
                'created_by_telegram_id' => 'ادمین سازنده',
                'created_at' => 'زمان ساخت',
            ],
        ],
        'admins' => [
            'title' => 'ادمین‌ها و دسترسی‌ها',
            'fields' => [
                'telegram_id' => 'آیدی تلگرام ادمین',
                'name' => 'نام',
                'username' => 'نام کاربری تلگرام',
                'access' => 'full (همهٔ بخش‌ها) / scoped (فقط بخش‌های scopes)',
                'scopes' => 'بخش‌هایی که به آن‌ها دسترسی دارد',
                'exemptions' => 'استثناهای این ادمین',
                'is_bot_admin' => 'در فهرست ادمین‌های ربات است',
                'web_login' => 'نام کاربری پنل وب',
                'web_name' => 'نام در پنل وب',
                'web_password_set_at' => 'زمان تعیین رمز پنل وب (خود رمز در خروجی نیست)',
                'web_last_login_at' => 'آخرین ورود به پنل وب',
                'web_created_at' => 'زمان ساخت دسترسی پنل وب',
            ],
        ],
        'resellers' => [
            'title' => 'نمایندگان',
            'parent_only' => true,
            'fields' => [
                'telegram_id' => 'آیدی تلگرام نماینده',
                'name' => 'نام',
                'username' => 'نام کاربری تلگرام',
                'email' => 'ایمیل ورود به پنل نماینده',
                'tier' => 'سطح',
                'discount_percent' => 'درصد تخفیف عمده',
                'credit' => 'اعتبار (منفی یعنی بدهی)',
                'debt' => 'بدهی',
                'credit_ceiling' => 'سقف بدهی',
                'monthly_min' => 'حداقل خرید ماهانه',
                'status' => 'وضعیت',
                'expires_at' => 'انقضای نمایندگی',
                'max_bots' => 'سقف تعداد ربات',
                'allow_sub_resellers' => 'اجازهٔ زیرنماینده',
                'api_enabled' => 'دسترسی API روشن است',
                'hidden_servers' => 'سرورهایی که از این نماینده پنهان‌اند',
                'limits' => 'محدودیت‌های دیگر',
                'retail_prices' => 'قیمت‌های خرده‌فروشی ثبت‌شده',
                'exemptions' => 'استثناها',
                'bots' => 'ربات‌های نماینده',
                'created_at' => 'زمان ثبت',
            ],
        ],
        'reseller_transactions' => [
            'title' => 'گردش اعتبار نمایندگان',
            'parent_only' => true,
            'fields' => [
                'reseller_telegram_id' => 'نماینده',
                'amount' => 'مبلغ (منفی یعنی برداشت)',
                'type' => 'نوع',
                'balance_after' => 'اعتبار پس از تراکنش',
                'description' => 'شرح',
                'order_tracking_code' => 'سفارش مرتبط',
                'created_at' => 'زمان',
            ],
        ],
        'activity_log' => [
            'title' => 'گزارش فعالیت ادمین‌ها (۱۲ ماه اخیر)',
            'fields' => [
                'action' => 'کار انجام‌شده',
                'actor' => 'telegram (یک ادمین) / web (پنل وب) / system (خودکار)',
                'actor_telegram_id' => 'ادمین',
                'subject' => 'نوع رکوردی که تغییر کرد',
                'changes' => 'جزئیات تغییر',
                'created_at' => 'زمان',
            ],
        ],
    ];

    /** How far back the activity log goes. Older rows are the install's retention, not the shop's story. */
    public const ACTIVITY_MONTHS = 12;

    /**
     * The document that is one object of lists rather than a stream of records: part => fields.
     *
     * @var array<string, array<string,string>>
     */
    public const CATALOG = [
        'categories' => [
            'ref' => 'شناسهٔ دسته در همین خروجی',
            'name' => 'نام',
            'icon' => 'آیکن',
            'parent_ref' => 'دستهٔ بالاتر',
            'kind' => 'نوع دسته',
            'subtitle' => 'زیرعنوان',
            'intro' => 'متن بالای لیست محصولات',
            'sort_order' => 'ترتیب',
            'is_visible' => 'نمایش به مشتری',
            'default_duration_days' => 'مدت پیش‌فرض',
            'button_style' => 'رنگ دکمه',
        ],
        'plans' => [
            'ref' => 'شناسهٔ پلن در همین خروجی',
            'name' => 'نام',
            'category_ref' => 'دسته',
            'category' => 'نام دسته',
            'kind' => 'نوع محصول',
            'duration_days' => 'مدت (روز)',
            'duration_hours' => 'ساعت اضافه روی مدت',
            'volume_gb' => 'حجم (گیگ؛ ۰ = نامحدود؛ اعشار مجاز)',
            'ip_limit' => 'سقف کاربر همزمان',
            'protocols' => 'پروتکل‌ها',
            'data_reset' => 'روش ریست حجم',
            'start_on_first_use' => 'مدت از اولین اتصال شروع می‌شود',
            'price' => 'قیمت فروش به مشتری',
            'reseller_price' => 'قیمت پایهٔ نمایندگان (فقط در خروجی فروشگاه اصلی)',
            'wholesale_cost' => 'در ربات نمایندگی: قیمتی که از اعتبار شما کسر می‌شود',
            'billing' => 'نوع صورتحساب',
            'price_per_gb' => 'قیمت هر گیگ (پلن حجمی/مصرفی)',
            'price_currency' => 'ارزی که قیمت با آن تعیین شده',
            'price_foreign' => 'قیمت به همان ارز',
            'visibility' => 'public / hidden / reseller_only',
            'is_active' => 'فعال',
            'is_manual' => 'فروش از انبار کانفیگ آماده',
            'stock' => 'موجودی',
            'daily_cap' => 'سقف فروش روزانه',
            'recipient_mode' => 'برای خود خریدار یا شخص دیگر',
            'unit_label' => 'واحد (محصولات تعدادی)',
            'unit_price' => 'قیمت هر واحد',
            'unit_min' => 'حداقل تعداد',
            'unit_max' => 'حداکثر تعداد',
            'unit_step' => 'گام تعداد',
            'quantity_presets' => 'تعدادهای پیشنهادی',
            'allow_custom_quantity' => 'مشتری تعداد دلخواه بنویسد',
            'description' => 'توضیح',
            'delivery_note' => 'توضیح تحویل',
            'activation_text' => 'متن تحویل اختصاصی پلن',
            'warranty_days' => 'روزهای گارانتی',
            'badges' => 'برچسب‌ها',
            'button_style' => 'رنگ دکمه',
            'fair_use' => 'نمایش «نامحدود (مصرف منصفانه)» به مشتری',
            'servers' => 'لوکیشن‌هایی که این پلن روی آن‌ها فروخته می‌شود',
            'server_prices' => 'اختلاف قیمت هر لوکیشن',
            'group_prices' => 'قیمت ویژهٔ گروه‌های مشتری',
            'sort_order' => 'ترتیب',
        ],
        'order_form_fields' => [
            'plan_ref' => 'محصولی که این پرسش را دارد',
            'key' => 'کلید پاسخ',
            'label' => 'پرسش',
            'type' => 'نوع پاسخ',
            'options' => 'گزینه‌ها (برای انتخابی)',
            'is_required' => 'اجباری',
            'help' => 'راهنما',
            'min_value' => 'حداقل',
            'max_value' => 'حداکثر',
            'sort_order' => 'ترتیب',
        ],
        'info_blocks' => [
            'plan_ref' => 'پلن (اگر مخصوص یک پلن است)',
            'category_ref' => 'دسته (اگر مخصوص یک دسته است)',
            'type' => 'نوع',
            'title' => 'عنوان',
            'body' => 'متن',
            'sort_order' => 'ترتیب',
        ],
        'price_tiers' => [
            'group' => 'گروه مشتری (خالی = همه)',
            'panel_type' => 'نوع پنل',
            'min_gb' => 'از چند گیگ',
            'price_per_gb' => 'قیمت هر گیگ',
            'price_per_day' => 'قیمت هر روز',
        ],
        'servers' => [
            'name' => 'نام سرور',
            'display' => 'نامی که مشتری روی دکمه می‌بیند',
            'type' => 'نوع پنل',
            'status' => 'وضعیت',
            'audience' => 'برای چه کسانی',
            'subscription_host' => 'نشانی عمومی لینک‌های اشتراک',
            'button_color' => 'رنگ دکمه',
            'button_emoji' => 'ایموجی دکمه',
            'price_per_gb' => 'قیمت هر گیگ روی این سرور',
            'price_per_day' => 'قیمت هر روز روی این سرور',
            'monthly_cost' => 'هزینهٔ ماهانهٔ سرور برای شما',
            'cost_per_gb' => 'هزینهٔ هر گیگ مصرف مشتری‌ها برای شما (تومان)',
            'sale_quota_gb' => 'سقف فروش (گیگ)',
            'sold_gb' => 'فروخته‌شده (گیگ)',
            'position' => 'جایگاه در فهرست سرورها',
            'locations' => 'لوکیشن‌ها',
        ],
        'server_transfers' => [
            'from_server' => 'از سرور',
            'to_server' => 'به سرور',
            'allowed' => 'مجاز است',
            'volume_ratio' => 'ضریب حجم',
            'time_ratio' => 'ضریب زمان',
        ],
    ];

    /**
     * Settings that are CONTENT: what the shop says and how its menu is laid out. Everything a key
     * could unlock — tokens, gateway keys, panel logins — lives elsewhere and is not reachable from
     * here, and ExportValues::scrub strips anything that looks like one out of the nested values.
     *
     * @var array<string,string>
     */
    public const SETTINGS = [
        'shop_name' => 'نام فروشگاه',
        'bot_username' => 'نام کاربری ربات',
        'shop_created_at' => 'زمان ساخت فروشگاه',
        'status' => 'وضعیت فروشگاه',
        'currency' => 'واحد پول',
        'locale' => 'زبان',
        'switches' => 'کلیدهای روشن/خاموش قابلیت‌ها',
        'texts' => 'متن‌های بازنویسی‌شدهٔ ربات',
        'miniapp_texts' => 'متن‌های مینی‌اپ',
        'welcome_text' => 'متن خوش‌آمد',
        'faq' => 'سؤالات متداول',
        'faq_categories' => 'دسته‌های سؤالات متداول',
        'apps' => 'برنامه‌ها و لینک دانلود',
        'install_apps' => 'برنامه‌های «نصب با یک لمس»',
        'rules' => 'قوانین ربات',
        'main_menu_layout' => 'چیدمان منوی اصلی',
        'menu_labels' => 'نام دکمه‌های منو',
        'custom_menu_buttons' => 'دکمه‌های دلخواه منو',
        'reply_menu' => 'منوی پایین صفحه',
        'support' => 'آیدی پشتیبانی',
        'forced_channels' => 'کانال‌های عضویت اجباری',
        'trial' => 'تنظیمات تست رایگان',
        'referral' => 'تنظیمات دعوت دوستان',
        'lottery' => 'گردونهٔ شانس',
        'pricing' => 'قیمت‌های پایه',
        'delivery_mode' => 'شکل تحویل سرویس',
        'canned_replies' => 'پاسخ‌های آمادهٔ پشتیبانی',
        'card_to_card' => 'کارت‌های مقصد کارت‌به‌کارت',
        'customer_groups' => 'گروه‌های مشتری',
        'other' => 'بقیهٔ تنظیمات ربات (اعلان‌ها، قیمت کف و …) به همان شکلی که ذخیره شده‌اند',
    ];

    /**
     * Branding keys the settings document leaves out, and why. Every other key is exported: the
     * named ones above in their own place, the rest under `other` (scrubbed like everything else).
     *
     * @var array<string,string>
     */
    public const BRANDING_EXCLUDED = [
        'admin_ids' => 'exported as the admins section',
        'admin_scopes' => 'exported as the admins section',
        'admin_exemptions' => 'exported as the admins section',
        'owner_admin_id' => 'exported as the admins section',
        'business' => 'a legacy Telegram Business connection handle left by older installs — a credential, never exported',
        'welcome_photo' => 'a Telegram file handle only this bot can download',
        'miniapp_bg' => 'a picture file on this server\'s disk, not data',
        'referral_banner_photo' => 'a Telegram file handle only this bot can download',
        'custom_menu_seq' => 'internal counter for new custom-button ids',
        'setup_dismissed' => 'onboarding checklist UI state',
    ];

    /** @return array<string,string> */
    public static function fields(string $section): array
    {
        return self::SECTIONS[$section]['fields'] ?? throw new \InvalidArgumentException("Unknown export section [{$section}].");
    }

    public static function hasCsv(string $section): bool
    {
        return (bool) (self::SECTIONS[$section]['csv'] ?? false);
    }

    /** Resellers are a parent shop's to export; a reseller's own bot has none. */
    public static function sectionsFor(bool $resellerBot): array
    {
        $sections = array_keys(self::SECTIONS);

        return $resellerBot
            ? array_values(array_filter($sections, fn (string $s) => ! (self::SECTIONS[$s]['parent_only'] ?? false)))
            : $sections;
    }
}
