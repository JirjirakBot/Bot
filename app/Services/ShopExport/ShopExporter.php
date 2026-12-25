<?php

namespace App\Services\ShopExport;

use App\Bot\Kernel\Guards;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DiscountCode;
use App\Models\Feedback;
use App\Models\GiftCode;
use App\Models\InfoBlock;
use App\Models\Location;
use App\Models\ManualConfig;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\Payment;
use App\Models\PaymentCashbackRedemption;
use App\Models\PaymentCashbackRule;
use App\Models\Plan;
use App\Models\PlanField;
use App\Models\PlanGroupPrice;
use App\Models\PriceTier;
use App\Models\Raffle;
use App\Models\RaffleEntry;
use App\Models\RefundRequest;
use App\Models\ReplacementRequest;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\ScheduledBroadcast;
use App\Models\Tenant;
use App\Models\TenantAdmin;
use App\Models\Ticket;
use App\Models\UserGroup;
use App\Models\WalletTransaction;
use App\Services\PricingService;
use App\Support\BankCards;
use App\Support\BroadcastDelivery;
use App\Support\OfferCode;
use App\Support\PanelDisplay;
use App\Support\RafflePrize;
use App\Support\ShopRules;
use App\Support\TenantContext;
use Hekmatinasser\Verta\Verta;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Everything one shop owns, written to a directory as documented JSON and CSV.
 *
 * ── Whose rows ──────────────────────────────────────────────────────────────────────────────
 *
 * Every read below names the shop: `where('tenant_id', …)` on each query, and the whole run inside
 * TenantContext::for() so the BelongsToTenant scope agrees. Two kinds of read cross that line on
 * purpose, and each says so with acrossTenants():
 *
 *   • the catalogue of a reseller's bot, which IS its parent's (OfferCode::source) — and there only
 *     what the reseller's own customers can see: the plans they are sold, at the price the reseller
 *     pays, the questions its customers are asked. Never the parent's supplier costs, pricing rules,
 *     other resellers or customers;
 *   • a parent's supplier-fulfilled sales made in its resellers' bots, which are the parent's cost
 *     ledger (the parent paid the supplier) — at the wholesale the parent charged, without the
 *     reseller's customer.
 *
 * A scoped model read inside the context with a DIFFERENT tenant_id comes back empty, silently —
 * which is why those two reads name acrossTenants() rather than relying on where().
 *
 * ── How much at a time ──────────────────────────────────────────────────────────────────────
 *
 * The record sections are paged with chunkById and streamed through SectionWriter, with the lookups
 * each page needs (whose Telegram id is bot user 812, which tracking code is order 4410) fetched per
 * page. What is held for the whole run is bounded by what a seller configures by hand — plans,
 * servers, locations, groups, suppliers — never by how many customers or orders they have.
 */
class ShopExporter
{
    private const PAGE = 500;

    private Tenant $tenant;

    private Tenant $source;

    private int $tid;

    private bool $resellerBot;

    private string $dir;

    private int $fileBytes;

    /** @var array<string, array{files:list<string>, records:int}> */
    private array $sections = [];

    /** @var array<string,int> */
    private array $documentCounts = [];

    /** @var array<int,string> plan id => name, for the plans this shop's rows can point at */
    private array $planNames = [];

    /** @var array<int,string> location id => «🇩🇪 Frankfurt» */
    private array $locationNames = [];

    /** @var array<string,string> «panel id|external ref» => «🇩🇪 Frankfurt», for multi-location services */
    private array $locationByRef = [];

    /** @var array<int,string> panel id => the label customers see */
    private array $serverNames = [];

    public function __construct(private readonly PricingService $pricing) {}

    /**
     * Write every section into `$dir`.
     *
     * @return array{files:list<string>, sections:array<string, array{files:list<string>, records:int}>, documents:array<string,int>}
     */
    public function build(Tenant $tenant, string $dir, int $fileBytes): array
    {
        $this->tenant = $tenant;
        $this->source = OfferCode::source($tenant);
        $this->tid = (int) $tenant->id;
        $this->resellerBot = $tenant->isReseller();
        $this->dir = rtrim($dir, '/');
        $this->fileBytes = max(1024, $fileBytes);
        $this->sections = [];
        $this->documentCounts = [];

        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            throw new RuntimeException('Could not create the export directory.');
        }

        return TenantContext::for($tenant, function (): array {
            $this->loadLookups();

            foreach (ExportSchema::sectionsFor($this->resellerBot) as $section) {
                $writer = new SectionWriter($this->dir, $section, $this->fileBytes);
                $this->{'export'.str_replace('_', '', ucwords($section, '_'))}($writer);
                $this->sections[$section] = $writer->finish();
            }

            $this->writeDocument('catalog', $this->catalog());
            $this->writeDocument('settings', $this->settings());

            $files = [];
            foreach ($this->sections as $section) {
                array_push($files, ...$section['files']);
            }
            $files[] = 'catalog.json';
            $files[] = 'settings.json';

            return ['files' => $files, 'sections' => $this->sections, 'documents' => $this->documentCounts];
        });
    }

    /**
     * The manifest one part of the export carries.
     *
     * @param  array{files:list<string>, sections:array, documents:array<string,int>}  $built
     * @param  list<string>  $partFiles
     */
    public static function manifest(Tenant $tenant, array $built, Carbon $at, int $part, int $of, array $partFiles, bool $encrypted): string
    {
        $sections = [];
        foreach ($built['sections'] as $name => $section) {
            $sections[$name] = [
                'title' => ExportSchema::SECTIONS[$name]['title'],
                'records' => $section['records'],
                'files' => $section['files'],
                'fields' => ExportSchema::fields($name),
            ];
        }
        $sections['catalog'] = [
            'title' => 'کاتالوگ',
            'records' => array_sum(array_intersect_key($built['documents'], ExportSchema::CATALOG)),
            'counts' => array_intersect_key($built['documents'], ExportSchema::CATALOG),
            'files' => ['catalog.json'],
            'fields' => ExportSchema::CATALOG,
        ];
        $sections['settings'] = [
            'title' => 'تنظیمات و متن‌ها',
            'records' => 1,
            'files' => ['settings.json'],
            'fields' => ExportSchema::SETTINGS,
        ];

        $local = $at->copy()->setTimezone('Asia/Tehran');

        return json_encode([
            'format' => ExportSchema::FORMAT,
            'version' => ExportSchema::VERSION,
            'shop' => [
                'name' => $tenant->brandName(),
                'bot_username' => $tenant->bot_username,
                'kind' => $tenant->isReseller() ? 'reseller_bot' : 'shop',
            ],
            'currency' => [
                'code' => (string) ($tenant->currency ?: 'IRT'),
                'name' => 'تومان',
                'note' => 'همهٔ مبلغ‌ها به تومان و عدد صحیح‌اند، مگر ستونی که ارز خودش را کنارش دارد.',
            ],
            'generated_at' => $local->toIso8601String(),
            'generated_at_jalali' => Verta::instance($local)->format('Y/m/d H:i'),
            'timezone' => 'Asia/Tehran',
            'part' => ['number' => $part, 'of' => $of, 'files' => $partFiles],
            'encrypted' => $encrypted,
            'sections' => $sections,
            'sensitive' => [
                'manual_configs.json' => 'متن کامل کانفیگ‌ها و محصولات آمادهٔ انبار — هر کس داشته باشد می‌تواند از آن‌ها استفاده کند.',
                'customers.json' => 'شماره تلفن و اطلاعات مشتریان.',
            ],
            'not_included' => [
                'توکن ربات و کلیدهای وب‌هوک',
                'نام کاربری، رمز، توکن و آدرس مدیریتی پنل‌ها',
                'کلید درگاه‌های پرداخت، تأمین‌کننده‌ها و کلید اتصال',
                'رمزهای ورود و نشست‌ها',
                'عکس رسیدها، فاکتورها و فایل‌های پیوست',
                'کانفیگ سرویس‌های روی پنل (لینک اشتراک هر سرویس هست)',
                'متن خام پیامک‌های بانک',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /** The Persian guide that travels in every part. */
    public static function readme(Tenant $tenant, int $part, int $of): string
    {
        $lines = [
            'خروجی کامل اطلاعات فروشگاه «'.$tenant->brandName().'»',
            '==============================================',
            '',
        ];
        if ($of > 1) {
            $lines[] = "این فایل بخش {$part} از {$of} است. هر بخش جداگانه باز می‌شود؛ برای داشتن همهٔ اطلاعات، همهٔ بخش‌ها را نگه دارید.";
            $lines[] = '';
        }

        $lines[] = 'manifest.json   مشخصات خروجی: نام فروشگاه، زمان ساخت، تعداد رکورد هر بخش و معنی هر ستون.';
        foreach (ExportSchema::sectionsFor($tenant->isReseller()) as $section) {
            $csv = ExportSchema::hasCsv($section) ? ' (+ نسخهٔ CSV برای اکسل)' : '';
            $lines[] = str_pad($section.'.json', 28).ExportSchema::SECTIONS[$section]['title'].$csv;
        }
        $lines[] = str_pad('catalog.json', 28).'دسته‌ها، پلن‌ها و قیمت‌ها، فرم سفارش، بلوک‌های توضیح، سرورها';
        $lines[] = str_pad('settings.json', 28).'متن‌ها، سؤالات متداول، برنامه‌ها، قوانین، چیدمان منو و کلیدها';
        $lines[] = '';
        $lines[] = 'نکته‌ها:';
        $lines[] = '• مبلغ‌ها به تومان‌اند. زمان‌ها به وقت تهران و با قالب ISO 8601.';
        $lines[] = '• اگر بخشی بزرگ باشد، در چند فایل می‌آید: customers.json، customers-2.json و …';
        $lines[] = '• فایل‌های CSV را مستقیم با اکسل باز کنید؛ فارسی درست نمایش داده می‌شود.';
        $lines[] = '• رکوردها با شناسه‌های قابل‌دیدن به هم وصل‌اند: آیدی تلگرام مشتری، کد پیگیری سفارش، نام کاربری سرویس.';
        $lines[] = '  پلن، دسته، تیکت، قرعه‌کشی و … یک ref دارند (مثل P-3f9a1c7e2b) که در همهٔ خروجی‌ها ثابت می‌ماند.';
        $lines[] = '• در tickets.json، پیامی که visibility آن internal است یادداشت داخلی ادمین‌هاست و مشتری آن را ندیده.';
        $lines[] = '• activity_log.json فقط '.ExportSchema::ACTIVITY_MONTHS.' ماه اخیر را دارد.';
        $lines[] = '';
        $lines[] = '⚠️ manual_configs.json متن کامل کانفیگ‌ها و محصولات آمادهٔ انبار شماست (فروخته‌شده و نفروخته).';
        $lines[] = '   هر کس این فایل را داشته باشد می‌تواند از آن‌ها استفاده کند؛ مثل پول نقد از آن نگه‌داری کنید.';
        $lines[] = '';
        $lines[] = 'در این فایل نیست: توکن ربات، رمز و توکن پنل‌ها، کلید درگاه‌ها و تأمین‌کننده‌ها، عکس رسیدها و پیوست‌ها،';
        $lines[] = 'کانفیگ سرویس‌های روی پنل (لینک اشتراک هر سرویس هست) و متن خام پیامک‌های بانک.';
        $lines[] = '';
        $lines[] = 'این فایل شمارهٔ تلفن و اطلاعات مشتریان شما را دارد. آن را جای امن نگه دارید و برای کسی نفرستید.';

        return implode("\n", $lines)."\n";
    }

    // ── customers and what they bought ─────────────────────────────────

    private function exportCustomers(SectionWriter $w): void
    {
        $groups = $this->groupNames();

        BotUser::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $users) use ($w, $groups) {
            $inviters = $this->telegramIds($users->pluck('referrer_id')->all());

            foreach ($users as $u) {
                $meta = (array) ($u->meta ?? []);
                $w->write([
                    'telegram_id' => (int) $u->telegram_id,
                    'first_name' => $u->first_name,
                    'username' => $u->username,
                    'phone' => $u->phone,
                    'language' => $u->language,
                    'role' => $u->role,
                    'joined_at' => ExportValues::date($u->created_at),
                    'wallet_balance' => (int) $u->wallet_balance,
                    'group' => $groups[(int) $u->group_id] ?? null,
                    'is_banned' => (bool) $u->is_banned,
                    'is_trusted' => (bool) $u->is_trusted,
                    'admin_note' => $meta['admin_note'] ?? null,
                    'inviter_telegram_id' => $inviters[(int) $u->referrer_id] ?? null,
                    'rules_accepted_at' => ExportValues::date($u->rules_accepted_at),
                    'rules_accepted_version' => $u->rules_accepted_version,
                    'attributed_at' => ExportValues::date($u->attributed_at),
                    'blocked_bot_at' => ExportValues::date($u->blocked_bot_at),
                    'last_lottery_spin_at' => ExportValues::date($u->last_lottery_spin_at),
                ]);
            }
        });
    }

    private function exportServices(SectionWriter $w): void
    {
        Account::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $accounts) use ($w) {
            $owners = $this->telegramIds($accounts->pluck('bot_user_id')->all());
            $orders = Order::query()->where('tenant_id', $this->tid)
                ->whereIn('id', $accounts->pluck('order_id')->filter()->all())
                ->get(['id', 'tracking_number', 'plan_id'])->keyBy('id');

            foreach ($accounts as $a) {
                $order = $orders->get((int) $a->order_id);
                $planId = (int) ($order?->plan_id ?? 0);
                $plan = $this->planNames[$planId] ?? null;
                $username = self::serviceUsername($a->panel_id, $a->external_id);
                $meta = (array) ($a->meta ?? []);
                $label = trim((string) ($meta['label'] ?? ''));
                $note = trim((string) ($meta['note'] ?? ''));

                $w->write([
                    'username' => $username,
                    'name' => $label !== '' ? $label : ($a->panel_id ? $username : $plan),
                    'customer_telegram_id' => $owners[(int) $a->bot_user_id] ?? null,
                    'order_tracking_code' => $order?->tracking_number,
                    'plan' => $plan,
                    'plan_ref' => $this->planRef($planId),
                    'server' => $this->serverNames[(int) $a->panel_id] ?? null,
                    'location' => $this->serviceLocation($a),
                    'status' => $a->status,
                    'volume_gb' => round((float) ($a->data_limit_gb ?? 0), 3),
                    'used_gb' => ExportValues::gb($a->used_traffic_bytes),
                    'ip_limit' => ExportValues::int($a->ip_limit),
                    'expires_at' => ExportValues::date($a->expires_at),
                    'created_at' => ExportValues::date($a->created_at),
                    'delivered_at' => ExportValues::date($a->delivered_at),
                    'subscription_link' => ExportValues::publicLink($a->subscription_url),
                    'personal_note' => $note !== '' ? $note : null,
                    'auto_renew' => (bool) ($meta['auto_renew'] ?? false),
                    'paused_at' => ExportValues::date($meta['paused_at'] ?? null),
                    'is_trial' => (bool) ($meta['trial'] ?? false),
                    'starts_on_first_use' => (bool) $a->starts_on_first_use,
                    'hold_days' => ExportValues::int($a->hold_days),
                    'last_connected_at' => ExportValues::date($a->last_connect_at),
                    'last_synced_at' => ExportValues::date($a->last_sync_at),
                    'metered_billed_gb' => $a->metered_billed_bytes !== null ? ExportValues::gb($a->metered_billed_bytes) : null,
                    'metered_spent' => ExportValues::int($a->metered_spent),
                    'metered_ceiling_gb' => $a->metered_ceiling_bytes !== null ? ExportValues::gb($a->metered_ceiling_bytes) : null,
                    'metered_suspended' => (bool) $a->metered_suspended,
                ]);
            }
        });
    }

    private function exportOrders(SectionWriter $w): void
    {
        $resellers = $this->resellerBot ? [] : $this->resellerTelegramIds();

        Order::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $orders) use ($w, $resellers) {
            $metas = $orders->mapWithKeys(fn (Order $o) => [(int) $o->id => (array) ($o->meta ?? [])]);
            $people = $this->telegramIds($orders->pluck('bot_user_id')->all());
            $services = $this->serviceUsernames($metas->pluck('account_id')->all());

            foreach ($orders as $o) {
                $meta = $metas[(int) $o->id];
                $planId = (int) $o->plan_id;

                $w->write([
                    'tracking_code' => $o->tracking_number,
                    'customer_telegram_id' => $people[(int) $o->bot_user_id] ?? null,
                    'kind' => self::orderKind((string) $o->type, $meta),
                    'plan' => $this->planNames[$planId] ?? (($meta['custom_name'] ?? null) ?: null),
                    'plan_ref' => $this->planRef($planId),
                    'amount' => (int) $o->amount,
                    'currency' => $o->currency ?: null,
                    'base_amount' => ExportValues::int($meta['base_amount'] ?? null),
                    'discount_code' => $o->discount_code ?: null,
                    'vat_percent' => ExportValues::num($o->vat_percent, 2),
                    'vat_amount' => ExportValues::int($o->vat_amount),
                    'cashback_amount' => ExportValues::int($meta['cashback_amount'] ?? null),
                    'status' => $o->status,
                    'source' => $o->source,
                    // A reseller's bot sees its own cost of the sale: the wholesale its credit paid.
                    // The parent's supplier cost behind that number is the parent's, and never here.
                    'cost' => $this->resellerBot && ($meta['reseller_charged'] ?? false) ? (int) ($meta['reseller_cost'] ?? 0) : null,
                    'reseller_telegram_id' => $o->reseller_id ? ($resellers[(int) $o->reseller_id] ?? null) : null,
                    'service_username' => $services[(int) ($meta['account_id'] ?? 0)] ?? null,
                    'location' => $this->locationNames[(int) ($meta['location_id'] ?? 0)] ?? null,
                    'quantity' => ExportValues::int($meta['quantity'] ?? null),
                    'extra_gb' => ExportValues::num($meta['add_gb'] ?? $meta['custom_gb'] ?? null, 3),
                    'extra_days' => ExportValues::int($meta['add_days'] ?? $meta['custom_days'] ?? null),
                    'extra_users' => ExportValues::int($meta['add_users'] ?? null),
                    'bonus_gb' => ExportValues::num($meta['bonus_gb'] ?? null, 3),
                    'bonus_days' => ExportValues::int($meta['bonus_days'] ?? null),
                    'recipient' => self::recipient($meta['recipient'] ?? null),
                    'form_answers' => self::answers($meta['answers'] ?? null),
                    'imported' => (bool) ($meta['imported'] ?? false),
                    'created_at' => ExportValues::date($o->created_at),
                    'updated_at' => ExportValues::date($o->updated_at),
                    'refunded_at' => ExportValues::date($o->refunded_at),
                ]);
            }
        });
    }

    private function exportPayments(SectionWriter $w): void
    {
        Payment::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $payments) use ($w) {
            $orders = Order::query()->where('tenant_id', $this->tid)
                ->whereIn('id', $payments->pluck('order_id')->filter()->all())
                ->get(['id', 'tracking_number', 'bot_user_id'])->keyBy('id');
            $payers = $this->telegramIds($orders->pluck('bot_user_id')->all());

            foreach ($payments as $p) {
                $order = $orders->get((int) $p->order_id);

                $w->write([
                    'tracking_code' => $p->tracking_number,
                    'order_tracking_code' => $order?->tracking_number,
                    'customer_telegram_id' => $order ? ($payers[(int) $order->bot_user_id] ?? null) : null,
                    'method' => Payment::railLabel($p->rail, (string) $p->rail),
                    'provider' => $p->provider ?: null,
                    'amount' => (int) $p->amount,
                    'currency' => $p->currency ?: null,
                    'expected_amount' => ExportValues::int($p->expected_amount),
                    'surcharge' => (int) ($p->surcharge_amount ?? 0),
                    'fee' => ExportValues::int($p->fee_amount),
                    'net_amount' => ExportValues::int($p->net_amount),
                    'foreign_amount' => ExportValues::num($p->foreign_amount),
                    'foreign_currency' => $p->foreign_currency ?: null,
                    'fx_rate' => ExportValues::num($p->fx_rate),
                    'status' => $p->status,
                    // On a card payment this column is the receipt's Telegram file handle, not a reference.
                    'gateway_reference' => $p->rail === 'card' ? null : ($p->external_ref ?: null),
                    'txid' => $p->txid ?: null,
                    'has_receipt' => trim((string) $p->receipt_path) !== '',
                    'auto_decision' => $p->auto_decision ?: null,
                    'auto_score' => ExportValues::num($p->auto_score, 3),
                    'auto_decided_at' => ExportValues::date($p->auto_decided_at),
                    'created_at' => ExportValues::date($p->created_at),
                    'confirmed_at' => ExportValues::date($p->confirmed_at),
                ]);
            }
        });
    }

    private function exportWalletTransactions(SectionWriter $w): void
    {
        WalletTransaction::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $owners = $this->telegramIds($rows->pluck('bot_user_id')->all());
            [$orderCodes, $paymentCodes] = $this->referenceCodes($rows);

            foreach ($rows as $t) {
                $details = ExportValues::scrub((array) ($t->meta ?? []));
                $w->write([
                    'tracking_code' => $t->tracking_number,
                    'customer_telegram_id' => $owners[(int) $t->bot_user_id] ?? null,
                    'type' => $t->type,
                    'amount' => (int) $t->amount,
                    'balance_after' => (int) $t->balance_after,
                    'description' => $t->description,
                    'order_tracking_code' => $t->reference_type === (new Order)->getMorphClass() ? ($orderCodes[(int) $t->reference_id] ?? null) : null,
                    'payment_tracking_code' => $t->reference_type === (new Payment)->getMorphClass() ? ($paymentCodes[(int) $t->reference_id] ?? null) : null,
                    'details' => $details === [] ? null : $details,
                    'created_at' => ExportValues::date($t->created_at),
                ]);
            }
        });
    }

    /** The shop's own stock of ready configs and products — its inventory, contents included. */
    private function exportManualConfigs(SectionWriter $w): void
    {
        ManualConfig::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $orders = $this->orderCodes($rows->pluck('order_id')->all());

            foreach ($rows as $c) {
                $planId = (int) $c->plan_id;
                $w->write([
                    'ref' => ExportValues::ref('M', $this->tid, 'manual_config', $c->id),
                    'plan' => $this->planNames[$planId] ?? null,
                    'plan_ref' => $this->planRef($planId),
                    'title' => $c->title ?: null,
                    'content' => (string) $c->config,
                    'file_name' => $c->file_name ?: null,
                    'note' => $c->note ?: null,
                    'expires_on' => $c->expires_on?->format('Y-m-d'),
                    'sold' => $c->sold_at !== null || $c->order_id !== null,
                    'order_tracking_code' => $orders[(int) $c->order_id] ?? null,
                    'sold_at' => ExportValues::date($c->sold_at),
                    'replaced_at' => ExportValues::date($c->replaced_at),
                    'created_at' => ExportValues::date($c->created_at),
                ]);
            }
        });
    }

    private function exportRefundRequests(SectionWriter $w): void
    {
        RefundRequest::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $people = $this->telegramIds($rows->pluck('bot_user_id')->all());
            $orders = $this->orderCodes($rows->pluck('order_id')->all());
            $services = $this->serviceUsernames($rows->pluck('account_id')->all());

            foreach ($rows as $r) {
                $w->write([
                    'customer_telegram_id' => $people[(int) $r->bot_user_id] ?? null,
                    'order_tracking_code' => $orders[(int) $r->order_id] ?? null,
                    'service_username' => $services[(int) $r->account_id] ?? null,
                    'status' => $r->status,
                    'reason' => $r->reason,
                    'amount' => ExportValues::int($r->amount),
                    'partial' => (bool) $r->partial,
                    'note' => $r->note,
                    'decided_by_telegram_id' => ExportValues::int($r->decided_by),
                    'decided_at' => ExportValues::date($r->decided_at),
                    'created_at' => ExportValues::date($r->created_at),
                ]);
            }
        });
    }

    private function exportReplacementRequests(SectionWriter $w): void
    {
        ReplacementRequest::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $people = $this->telegramIds($rows->pluck('bot_user_id')->all());
            $services = $this->serviceUsernames($rows->pluck('account_id')->all());

            foreach ($rows as $r) {
                $w->write([
                    'customer_telegram_id' => $people[(int) $r->bot_user_id] ?? null,
                    'service_username' => $services[(int) $r->account_id] ?? null,
                    'item_ref' => ExportValues::ref('M', $this->tid, 'manual_config', $r->manual_config_id),
                    'status' => $r->status,
                    'reason' => $r->reason,
                    'note' => $r->note,
                    'decided_by_telegram_id' => ExportValues::int($r->decided_by),
                    'decided_at' => ExportValues::date($r->decided_at),
                    'created_at' => ExportValues::date($r->created_at),
                ]);
            }
        });
    }

    // ── codes, gifts and promotions ────────────────────────────────────

    private function exportDiscountCodes(SectionWriter $w): void
    {
        $groups = $this->groupNames();

        DiscountCode::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $codes) use ($w, $groups) {
            $parents = $this->discountCodes($codes->pluck('repeat_parent_id')->all());

            foreach ($codes as $c) {
                $servers = [];
                foreach ((array) ($c->panel_ids ?? []) as $panelId) {
                    if (isset($this->serverNames[(int) $panelId])) {
                        $servers[] = $this->serverNames[(int) $panelId];
                    }
                }

                $w->write([
                    'code' => $c->code,
                    'type' => $c->type,
                    'value' => (int) $c->value,
                    'max_discount' => ExportValues::int($c->max_discount),
                    'min_amount' => ExportValues::int($c->min_amount),
                    'max_uses' => ExportValues::int($c->max_uses),
                    'used_count' => (int) $c->used_count,
                    'per_user_limit' => ExportValues::int($c->per_user_limit),
                    'first_purchase_only' => (bool) $c->first_purchase_only,
                    'applies_to' => $c->applies_to,
                    'product_kind' => $c->product_kind,
                    'plan' => $this->planNames[(int) $c->plan_id] ?? null,
                    'plan_ref' => $this->planRef((int) $c->plan_id),
                    'group' => $groups[(int) $c->group_id] ?? null,
                    'owner_telegram_id' => ExportValues::int($c->owner_telegram_id),
                    'servers' => $servers,
                    'campaign_name' => $c->campaign_name,
                    'campaign_message' => $c->campaign_message,
                    'announced_at' => ExportValues::date($c->announced_at),
                    'repeat_days' => ExportValues::int($c->repeat_days),
                    'repeat_of' => $parents[(int) $c->repeat_parent_id] ?? null,
                    'starts_at' => ExportValues::date($c->starts_at),
                    'expires_at' => ExportValues::date($c->expires_at),
                    'is_active' => (bool) $c->is_active,
                    'auto_source' => $c->auto_source,
                    'archived_at' => ExportValues::date($c->archived_at),
                    'created_at' => ExportValues::date($c->created_at),
                ]);
            }
        });
    }

    /**
     * Redemptions BY this shop's customers — the redemption tables carry no tenant, the customer does.
     * In a reseller's bot the code redeemed is often its parent's (codes resolve against source()),
     * which is why the code is looked up across both.
     */
    private function exportDiscountRedemptions(SectionWriter $w): void
    {
        $this->customerRows('discount_code_redemptions')->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $codes = $this->discountCodes($rows->pluck('discount_code_id')->all(), $this->catalogTenants());
            $people = $this->telegramIds($rows->pluck('bot_user_id')->all());
            $orders = $this->orderCodes($rows->pluck('order_id')->all());

            foreach ($rows as $r) {
                $w->write([
                    'code' => $codes[(int) $r->discount_code_id] ?? null,
                    'customer_telegram_id' => $people[(int) $r->bot_user_id] ?? null,
                    'order_tracking_code' => $orders[(int) $r->order_id] ?? null,
                    'created_at' => ExportValues::date($r->created_at),
                ]);
            }
        });
    }

    private function exportGiftCodes(SectionWriter $w): void
    {
        GiftCode::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $codes) use ($w) {
            foreach ($codes as $c) {
                $w->write([
                    'code' => $c->code,
                    'kind' => $c->kind,
                    'amount' => ExportValues::int($c->amount),
                    'plan' => $this->planNames[(int) $c->plan_id] ?? null,
                    'plan_ref' => $this->planRef((int) $c->plan_id),
                    'quantity' => ExportValues::int($c->quantity),
                    'max_uses' => ExportValues::int($c->max_uses),
                    'used_count' => (int) $c->used_count,
                    'expires_at' => ExportValues::date($c->expires_at),
                    'is_active' => (bool) $c->is_active,
                    'created_at' => ExportValues::date($c->created_at),
                ]);
            }
        });
    }

    private function exportGiftRedemptions(SectionWriter $w): void
    {
        $this->customerRows('gift_code_redemptions')->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $rows->pluck('gift_code_id')->all()))));
            $codes = $ids === [] ? [] : GiftCode::query()->whereIn('tenant_id', $this->catalogTenants())->whereIn('id', $ids)->pluck('code', 'id')->all();
            $people = $this->telegramIds($rows->pluck('bot_user_id')->all());

            foreach ($rows as $r) {
                $w->write([
                    'code' => $codes[(int) $r->gift_code_id] ?? null,
                    'customer_telegram_id' => $people[(int) $r->bot_user_id] ?? null,
                    'created_at' => ExportValues::date($r->created_at),
                ]);
            }
        });
    }

    private function exportCashbackRules(SectionWriter $w): void
    {
        PaymentCashbackRule::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            foreach ($rows as $r) {
                $w->write([
                    'ref' => ExportValues::ref('CB', $this->tid, 'cashback_rule', $r->id),
                    'name' => $r->name,
                    'rail' => $r->rail,
                    'applies_to' => $r->applies_to,
                    'min_amount' => ExportValues::int($r->min_amount),
                    'reward_type' => $r->reward_type,
                    'reward_value' => ExportValues::num($r->reward_value, 2),
                    'max_reward' => ExportValues::int($r->max_reward),
                    'starts_at' => ExportValues::date($r->starts_at),
                    'ends_at' => ExportValues::date($r->ends_at),
                    'is_active' => (bool) $r->is_active,
                    'created_at' => ExportValues::date($r->created_at),
                ]);
            }
        });
    }

    private function exportCashbackRewards(SectionWriter $w): void
    {
        PaymentCashbackRedemption::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $people = $this->telegramIds($rows->pluck('bot_user_id')->all());
            $orders = $this->orderCodes($rows->pluck('order_id')->all());
            $payments = $this->paymentCodes($rows->pluck('payment_id')->all());

            foreach ($rows as $r) {
                $w->write([
                    'rule_ref' => ExportValues::ref('CB', $this->tid, 'cashback_rule', $r->rule_id),
                    'customer_telegram_id' => $people[(int) $r->bot_user_id] ?? null,
                    'order_tracking_code' => $orders[(int) $r->order_id] ?? null,
                    'payment_tracking_code' => $payments[(int) $r->payment_id] ?? null,
                    'amount' => (int) $r->reward_amount,
                    'created_at' => ExportValues::date($r->created_at),
                ]);
            }
        });
    }

    // ── support ────────────────────────────────────────────────────────

    /**
     * Every thread, internal notes included — this is the owner's own record of their support, and
     * a note is part of it. Each one says so in `visibility`, so nobody reading the file later can
     * mistake a note about a customer for something the customer was told.
     */
    private function exportTickets(SectionWriter $w): void
    {
        Ticket::query()->where('tenant_id', $this->tid)->with(['messages' => fn ($q) => $q->orderBy('id')])
            ->chunkById(100, function (Collection $tickets) use ($w) {
                $customers = $this->telegramIds($tickets->pluck('bot_user_id')->all());
                $services = $this->serviceUsernames($tickets->pluck('account_id')->all());

                foreach ($tickets as $t) {
                    $messages = [];
                    foreach ($t->messages as $m) {
                        $staff = $m->sender !== 'user';
                        $messages[] = [
                            'from' => $staff ? 'staff' : 'customer',
                            'visibility' => $m->is_internal ? 'internal' : 'shared',
                            'author_telegram_id' => $staff && $m->author_id ? (int) $m->author_id : null,
                            'body' => $m->body,
                            'reaction' => $m->reaction,
                            'staff_reaction' => $m->staff_reaction,
                            'attachment' => $m->attachment_type ? [
                                'type' => $m->attachment_type,
                                'name' => $m->attachment_name,
                                'mime' => $m->attachment_mime,
                                'size' => $m->attachment_size,
                            ] : null,
                            'sent_at' => ExportValues::date($m->created_at),
                            'edited_at' => ExportValues::date($m->edited_at),
                            'read_at' => ExportValues::date($m->read_at),
                        ];
                    }

                    $w->write([
                        'ref' => ExportValues::ref('T', $this->tid, 'ticket', $t->id),
                        'customer_telegram_id' => $customers[(int) $t->bot_user_id] ?? null,
                        'subject' => $t->subject,
                        'category' => $t->category,
                        'status' => $t->status,
                        'assigned_to_telegram_id' => $t->assigned_to ? (int) $t->assigned_to : null,
                        'assigned_at' => ExportValues::date(((array) ($t->meta ?? []))['assigned_at'] ?? null),
                        'service_username' => $services[(int) $t->account_id] ?? null,
                        'created_at' => ExportValues::date($t->created_at),
                        'last_message_at' => ExportValues::date($t->last_message_at),
                        'archived_at' => ExportValues::date($t->archived_at),
                        'messages' => $messages,
                    ]);
                }
            });
    }

    private function exportFeedback(SectionWriter $w): void
    {
        Feedback::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $people = $this->telegramIds($rows->pluck('bot_user_id')->all());
            $orders = $this->orderCodes($rows->pluck('order_id')->all());

            foreach ($rows as $f) {
                $ref = (string) $f->account_ref;
                $w->write([
                    'customer_telegram_id' => $people[(int) $f->bot_user_id] ?? null,
                    'order_tracking_code' => $orders[(int) $f->order_id] ?? null,
                    'service_username' => ($ref === '' || str_starts_with($ref, 'manual-')) ? null : $ref,
                    'kind' => $f->kind,
                    'score' => ExportValues::int($f->score),
                    'created_at' => ExportValues::date($f->created_at),
                ]);
            }
        });
    }

    // ── referral and marketing ────────────────────────────────

    private function exportReferrals(SectionWriter $w): void
    {
        BotUser::query()->where('tenant_id', $this->tid)->whereNotNull('referrer_id')
            ->chunkById(self::PAGE, function (Collection $users) use ($w) {
                $inviters = $this->telegramIds($users->pluck('referrer_id')->all());

                foreach ($users as $u) {
                    $w->write([
                        'customer_telegram_id' => (int) $u->telegram_id,
                        'inviter_telegram_id' => $inviters[(int) $u->referrer_id] ?? null,
                        'joined_at' => ExportValues::date($u->created_at),
                    ]);
                }
            });
    }

    private function exportReferralRewards(SectionWriter $w): void
    {
        WalletTransaction::query()->where('tenant_id', $this->tid)->where('type', 'commission')
            ->chunkById(self::PAGE, function (Collection $rows) use ($w) {
                $owners = $this->telegramIds($rows->pluck('bot_user_id')->all());
                [$orderCodes] = $this->referenceCodes($rows);

                foreach ($rows as $t) {
                    $w->write([
                        'customer_telegram_id' => $owners[(int) $t->bot_user_id] ?? null,
                        'amount' => (int) $t->amount,
                        'description' => $t->description,
                        'order_tracking_code' => $t->reference_type === (new Order)->getMorphClass() ? ($orderCodes[(int) $t->reference_id] ?? null) : null,
                        'created_at' => ExportValues::date($t->created_at),
                    ]);
                }
            });
    }

    private function exportRaffles(SectionWriter $w): void
    {
        Raffle::query()->where('tenant_id', $this->tid)->withCount('entries')->with('winners')
            ->chunkById(100, function (Collection $raffles) use ($w) {
                $winners = $this->telegramIds($raffles->flatMap(fn (Raffle $r) => $r->winners->pluck('bot_user_id'))->all());

                foreach ($raffles as $r) {
                    $prizes = [];
                    foreach ($r->rankedPrizes() as $prize) {
                        $planId = (int) ($prize['plan_id'] ?? 0);
                        $prizes[] = [
                            'rank' => (int) ($prize['rank'] ?? 0),
                            'kind' => $prize['kind'] ?? null,
                            'label' => RafflePrize::label($prize),
                            'value' => isset($prize['value']) ? (int) $prize['value'] : null,
                            'days' => isset($prize['days']) ? (int) $prize['days'] : null,
                            'text' => $prize['text'] ?? null,
                            'plan' => $planId ? ($this->planNames[$planId] ?? null) : null,
                        ];
                    }

                    $w->write([
                        'ref' => ExportValues::ref('R', $this->tid, 'raffle', $r->id),
                        'title' => $r->title,
                        'description' => $r->description,
                        'status' => $r->status,
                        'prizes' => $prizes,
                        'conditions' => $r->conditionKeys(),
                        'repeat' => $r->repeat,
                        'repeat_weekday' => ExportValues::int($r->repeat_weekday),
                        'repeat_minute' => ExportValues::int($r->repeat_minute),
                        'series_ref' => ExportValues::ref('R', $this->tid, 'raffle', $r->series_id),
                        'round' => ExportValues::int($r->round),
                        'next_round_ref' => ExportValues::ref('R', $this->tid, 'raffle', $r->next_round_id),
                        'entries' => (int) $r->entries_count,
                        'winners' => $r->winners->sortBy('rank')->values()->map(function ($winner) use ($winners) {
                            $delivery = (array) ($winner->delivery ?? []);

                            return [
                                'rank' => (int) $winner->rank,
                                'customer_telegram_id' => $winners[(int) $winner->bot_user_id] ?? null,
                                'status' => $winner->status,
                                'won_at' => ExportValues::date($winner->created_at),
                                'prize_given_at' => ExportValues::date($delivery['given_at'] ?? null),
                                'prize_delivery' => ExportValues::scrub(array_diff_key($delivery, ['given_at' => 1])) ?: null,
                                'replaced_at' => ExportValues::date($winner->replaced_at),
                            ];
                        })->all(),
                        'created_by_telegram_id' => ExportValues::int($r->created_by),
                        'drawn_by_telegram_id' => ExportValues::int($r->drawn_by),
                        'ends_at' => ExportValues::date($r->ends_at),
                        'opened_at' => ExportValues::date($r->opened_at),
                        'drawn_at' => ExportValues::date($r->drawn_at),
                        'created_at' => ExportValues::date($r->created_at),
                    ]);
                }
            });
    }

    private function exportRaffleEntries(SectionWriter $w): void
    {
        RaffleEntry::query()->whereIn('raffle_id', Raffle::query()->where('tenant_id', $this->tid)->select('id'))
            ->chunkById(self::PAGE, function (Collection $rows) use ($w) {
                $people = $this->telegramIds($rows->pluck('bot_user_id')->all());

                foreach ($rows as $e) {
                    $w->write([
                        'raffle_ref' => ExportValues::ref('R', $this->tid, 'raffle', $e->raffle_id),
                        'customer_telegram_id' => $people[(int) $e->bot_user_id] ?? null,
                        'joined_at' => ExportValues::date($e->created_at),
                    ]);
                }
            });
    }

    private function exportScheduledBroadcasts(SectionWriter $w): void
    {
        ScheduledBroadcast::query()->where('tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            foreach ($rows as $b) {
                $w->write([
                    'segment' => $b->segment,
                    'message' => $b->message,
                    'has_photo' => trim((string) $b->photo) !== '',
                    'media_type' => trim((string) $b->photo) !== '' ? BroadcastDelivery::mediaType($b->media_type) : null,
                    'parse_mode' => $b->parse_mode ?: null,
                    'no_preview' => (bool) $b->no_preview,
                    'button' => $b->button ? ExportValues::scrub((array) $b->button) : null,
                    'channels' => $b->channels ? ExportValues::scrub((array) $b->channels) : [],
                    'pin' => (bool) $b->pin,
                    'send_at' => ExportValues::date($b->send_at),
                    'sent_at' => ExportValues::date($b->sent_at),
                    'created_by_telegram_id' => ExportValues::int($b->admin_chat_id),
                    'created_at' => ExportValues::date($b->created_at),
                ]);
            }
        });
    }

    // ── money out: suppliers ───────────────────────────

    /** The bank's deposit notices, parsed — never the raw SMS they were read from. */
    // ── people who run the shop ────────────────────────────────────────

    /** Who may run this shop, and how far: the bot's admin list and the web console logins, merged. */
    private function exportAdmins(SectionWriter $w): void
    {
        $guards = app(Guards::class);
        $branding = (array) ($this->tenant->branding ?? []);
        $botAdmins = array_values(array_unique(array_filter(array_map('intval', (array) ($branding['admin_ids'] ?? [])))));
        $logins = TenantAdmin::query()->where('tenant_id', $this->tid)->orderBy('id')->get()->keyBy(fn (TenantAdmin $a) => (int) $a->telegram_id);
        $ids = array_values(array_unique(array_merge($botAdmins, $logins->keys()->all())));
        if ($ids === []) {
            return;
        }

        $people = BotUser::query()->where('tenant_id', $this->tid)->whereIn('telegram_id', $ids)
            ->get(['telegram_id', 'first_name', 'username'])->keyBy(fn (BotUser $u) => (int) $u->telegram_id);
        $exemptions = (array) ($branding['admin_exemptions'] ?? []);

        foreach ($ids as $id) {
            $person = $people->get($id);
            $login = $logins->get($id);
            $isAdmin = in_array($id, $botAdmins, true);
            $full = $isAdmin && $guards->isFullAdmin($this->tenant, $id);
            $own = $exemptions[(string) $id] ?? null;

            $w->write([
                'telegram_id' => $id,
                'name' => $person?->first_name ?: ($login?->name ?: null),
                'username' => $person?->username,
                'access' => $isAdmin ? ($full ? 'full' : 'scoped') : null,
                'scopes' => $isAdmin ? $guards->scopesFor($this->tenant, $id) : [],
                'exemptions' => is_array($own) ? ExportValues::scrub($own) : null,
                'is_bot_admin' => $isAdmin,
                'web_login' => $login?->username,
                'web_name' => $login?->name,
                'web_password_set_at' => ExportValues::date($login?->password_set_at),
                'web_last_login_at' => ExportValues::date($login?->last_login_at),
                'web_created_at' => ExportValues::date($login?->created_at),
            ]);
        }
    }

    /** A parent shop's resellers — never reached for a reseller's own bot (ExportSchema::sectionsFor). */
    private function exportResellers(SectionWriter $w): void
    {
        $this->assertParent();

        Reseller::query()->where('parent_tenant_id', $this->tid)->chunkById(self::PAGE, function (Collection $rows) use ($w) {
            $people = BotUser::query()->where('tenant_id', $this->tid)
                ->whereIn('id', $rows->pluck('bot_user_id')->all())
                ->get(['id', 'telegram_id', 'first_name', 'username'])->keyBy('id');
            $bots = Tenant::query()->where('parent_tenant_id', $this->tid)
                ->where(fn ($q) => $q->whereIn('reseller_id', $rows->pluck('id')->all())->orWhereIn('id', $rows->pluck('tenant_id')->filter()->all()))
                ->get();

            foreach ($rows as $r) {
                $person = $people->get((int) $r->bot_user_id);
                $own = $bots->filter(fn (Tenant $t) => (int) $t->reseller_id === (int) $r->id || (int) $t->id === (int) $r->tenant_id);
                $primary = $r->tenant_id ? $own->firstWhere('id', (int) $r->tenant_id) : null;
                $name = trim((string) ($primary?->brandName() ?? '')) ?: ($person?->first_name ?: null);
                $limits = (array) ($r->limits ?? []);
                $hidden = [];
                foreach ((array) ($limits['hidden_panels'] ?? []) as $panelId) {
                    if (isset($this->serverNames[(int) $panelId])) {
                        $hidden[] = $this->serverNames[(int) $panelId];
                    }
                }
                $otherLimits = ExportValues::scrub(array_diff_key($limits, ['hidden_panels' => 1]));

                $w->write([
                    'telegram_id' => $person ? (int) $person->telegram_id : null,
                    'name' => $name,
                    'username' => $person?->username,
                    'email' => $r->email ?: null,
                    'tier' => $r->tierLabel(),
                    'discount_percent' => (float) $r->discount_percent,
                    'credit' => (int) $r->credit,
                    'debt' => max(0, -1 * (int) $r->credit),
                    'credit_ceiling' => (int) ($r->credit_ceiling ?? 0),
                    'monthly_min' => ExportValues::int($r->monthly_min),
                    'status' => $r->status,
                    'expires_at' => ExportValues::date($r->expires_at),
                    'max_bots' => $r->maxBots(),
                    'allow_sub_resellers' => (bool) $r->allow_sub_resellers,
                    'api_enabled' => (bool) $r->api_enabled,
                    'hidden_servers' => $hidden,
                    'limits' => $otherLimits === [] ? null : $otherLimits,
                    'retail_prices' => $r->retail_prices ? (ExportValues::scrub((array) $r->retail_prices) ?: null) : null,
                    'exemptions' => $r->exemptions ? (ExportValues::scrub((array) $r->exemptions) ?: null) : null,
                    'bots' => $own->values()->map(fn (Tenant $t) => [
                        'username' => $t->bot_username,
                        'state' => $t->resellerBotState($r),
                    ])->all(),
                    'created_at' => ExportValues::date($r->created_at),
                ]);
            }
        });
    }

    private function exportResellerTransactions(SectionWriter $w): void
    {
        $this->assertParent();
        $resellers = $this->resellerTelegramIds();
        if ($resellers === [] && ! Reseller::query()->where('parent_tenant_id', $this->tid)->exists()) {
            return;
        }

        // Orders a reseller's credit paid for sit in this shop or in one of its resellers' bots.
        $shops = array_merge([$this->tid], Tenant::query()->where('parent_tenant_id', $this->tid)->pluck('id')->map(fn ($id) => (int) $id)->all());
        $orderClass = (new Order)->getMorphClass();

        ResellerTransaction::query()
            ->whereIn('reseller_id', Reseller::query()->where('parent_tenant_id', $this->tid)->select('id'))
            ->chunkById(self::PAGE, function (Collection $rows) use ($w, $resellers, $shops, $orderClass) {
                $orderIds = $rows->where('reference_type', $orderClass)->pluck('reference_id')->all();
                $orders = $orderIds === [] ? [] : Order::acrossTenants()->whereIn('tenant_id', $shops)
                    ->whereIn('id', $orderIds)->pluck('tracking_number', 'id')->all();

                foreach ($rows as $t) {
                    $w->write([
                        'reseller_telegram_id' => $resellers[(int) $t->reseller_id] ?? null,
                        'amount' => (int) $t->amount,
                        'type' => $t->type,
                        'balance_after' => (int) $t->balance_after,
                        'description' => $t->description,
                        'order_tracking_code' => $t->reference_type === $orderClass ? ($orders[(int) $t->reference_id] ?? null) : null,
                        'created_at' => ExportValues::date($t->created_at),
                    ]);
                }
            });
    }

    /**
     * What the shop's admins did, for the last ACTIVITY_MONTHS months.
     *
     * The changes are scrubbed like every other stored blob. In a reseller's bot they are scrubbed
     * of cost figures too: a supplier-fulfilled sale is written to the SUB-BOT's log with the cost the
     * parent's supplier charged, which is the parent's margin and not the reseller's to read.
     */
    private function exportActivityLog(SectionWriter $w): void
    {
        AuditLog::query()->where('tenant_id', $this->tid)->where('created_at', '>=', now()->subMonths(ExportSchema::ACTIVITY_MONTHS))
            ->chunkById(self::PAGE, function (Collection $rows) use ($w) {
                foreach ($rows as $l) {
                    $changes = ExportValues::scrub((array) ($l->changes ?? []));
                    if ($this->resellerBot) {
                        $changes = self::withoutCosts($changes);
                    }
                    $human = $l->actor_type === 'telegram' && $l->actor_id;

                    $w->write([
                        'action' => $l->action,
                        'actor' => $human ? 'telegram' : ($l->actor_type ? 'web' : 'system'),
                        'actor_telegram_id' => $human ? (int) $l->actor_id : null,
                        'subject' => $l->subject_type ? Str::snake(class_basename((string) $l->subject_type)) : null,
                        'changes' => $changes === [] ? null : $changes,
                        'created_at' => ExportValues::date($l->created_at),
                    ]);
                }
            });
    }

    // ── the two documents ──────────────────────────────────────────────

    /** @return array<string, list<array<string,mixed>>> */
    private function catalog(): array
    {
        $catalogShop = (int) $this->source->id;
        $reseller = $this->resellerBot ? Reseller::owning($this->tenant) : null;
        $parentSide = ! $this->resellerBot;

        $categories = Category::query()->where('tenant_id', $catalogShop)->orderBy('sort_order')->orderBy('id')->get();
        $categoryNames = $categories->pluck('name', 'id');

        $plans = Plan::query()->where('tenant_id', $catalogShop)->with('locations')->orderBy('sort_order')->orderBy('id');
        if ($this->resellerBot) {
            // What this bot's customers can be sold, and nothing the parent keeps to itself.
            $plans->where('is_active', true)->where('visibility', '!=', 'hidden');
        }
        $plans = $plans->get();
        $planIds = $plans->pluck('id')->map(fn ($id) => (int) $id)->all();

        $groupPrices = $this->resellerBot ? collect() : PlanGroupPrice::query()->where('tenant_id', $this->tid)->get()->groupBy('plan_id');
        $groups = $this->groupNames();

        $out = ['categories' => [], 'plans' => [], 'order_form_fields' => [], 'info_blocks' => [], 'price_tiers' => [], 'servers' => [], 'server_transfers' => []];

        foreach ($categories as $c) {
            $out['categories'][] = $this->shape('categories', [
                'ref' => ExportValues::ref('C', $this->tid, 'category', $c->id),
                'name' => $c->name,
                'icon' => $c->icon,
                'parent_ref' => ExportValues::ref('C', $this->tid, 'category', $c->parent_id),
                'kind' => $c->kind,
                'subtitle' => $c->subtitle,
                'intro' => $c->intro,
                'sort_order' => (int) $c->sort_order,
                'is_visible' => (bool) $c->is_visible,
                'default_duration_days' => ExportValues::int($c->default_duration_days),
                'button_style' => $c->button_style ?: null,
            ]);
        }

        foreach ($plans as $p) {
            $out['plans'][] = $this->shape('plans', [
                'ref' => $this->planRef((int) $p->id),
                'name' => $p->name,
                'category_ref' => ExportValues::ref('C', $this->tid, 'category', $p->category_id),
                'category' => $categoryNames[$p->category_id] ?? null,
                'kind' => $p->kind,
                'duration_days' => (int) $p->duration_days,
                'duration_hours' => (int) ($p->duration_hours ?? 0),
                'volume_gb' => round((float) ($p->data_limit_gb ?? 0), 3),
                'ip_limit' => ExportValues::int($p->ip_limit),
                'protocols' => array_values((array) ($p->protocols ?? [])),
                'data_reset' => $p->data_reset ?: null,
                'start_on_first_use' => (bool) $p->start_on_first_use,
                'price' => (int) $p->price_retail,
                'reseller_price' => $this->resellerBot ? null : ExportValues::int($p->price_reseller),
                'wholesale_cost' => $reseller ? $this->wholesale($p, $reseller) : null,
                'billing' => $p->billing ?: null,
                'price_per_gb' => ExportValues::int($p->price_per_gb),
                'price_currency' => $p->price_currency ?: null,
                'price_foreign' => ExportValues::num($p->price_foreign),
                'visibility' => $p->visibility,
                'is_active' => (bool) $p->is_active,
                'is_manual' => (bool) $p->is_manual,
                'stock' => ExportValues::int($p->stock),
                'daily_cap' => ExportValues::int($p->daily_cap),
                'recipient_mode' => $p->recipient_mode ?: null,
                'unit_label' => $p->unit_label ?: null,
                'unit_price' => ExportValues::int($p->unit_price),
                'unit_min' => ExportValues::int($p->unit_min),
                'unit_max' => ExportValues::int($p->unit_max),
                'unit_step' => ExportValues::int($p->unit_step),
                'quantity_presets' => array_values((array) ($p->quantity_presets ?? [])),
                'allow_custom_quantity' => (bool) $p->allow_custom_quantity,
                'description' => $p->description,
                'delivery_note' => $p->delivery_note,
                'activation_text' => $p->activation_text,
                'warranty_days' => ExportValues::int($p->warranty_days),
                'badges' => array_values((array) ($p->badges ?? [])),
                'button_style' => $p->button_style ?: null,
                'fair_use' => (bool) $p->fair_use,
                'servers' => $p->locations->map(fn (Location $l) => trim(($l->flag ? $l->flag.' ' : '').$l->name))->values()->all(),
                'server_prices' => $p->locations->map(fn (Location $l) => [
                    'server' => trim(($l->flag ? $l->flag.' ' : '').$l->name),
                    'price_delta' => ExportValues::int($l->pivot?->price_delta) ?? 0,
                ])->values()->all(),
                'group_prices' => ($groupPrices[$p->id] ?? collect())->map(fn ($g) => [
                    'group' => $groups[(int) $g->user_group_id] ?? null,
                    'price' => (int) $g->price,
                ])->values()->all(),
                'sort_order' => (int) $p->sort_order,
            ]);
        }

        // The questions a product asks at checkout. A reseller's customers are asked the parent's,
        // and PlanField is tenant-scoped — inside the reseller bot's context a plain query for the
        // parent's rows answers nothing, so the read names the parent explicitly.
        if ($planIds !== []) {
            PlanField::acrossTenants()->where('tenant_id', $catalogShop)->whereIn('plan_id', $planIds)
                ->orderBy('plan_id')->orderBy('sort_order')->orderBy('id')->get()
                ->each(function (PlanField $f) use (&$out) {
                    $out['order_form_fields'][] = $this->shape('order_form_fields', [
                        'plan_ref' => $this->planRef((int) $f->plan_id),
                        'key' => $f->key,
                        'label' => $f->label,
                        'type' => $f->type,
                        'options' => array_values((array) ($f->options ?? [])),
                        'is_required' => (bool) $f->is_required,
                        'help' => $f->help,
                        'min_value' => ExportValues::int($f->min_value),
                        'max_value' => ExportValues::int($f->max_value),
                        'sort_order' => (int) $f->sort_order,
                    ]);
                });
        }

        // The texts shown beside a plan or a category. A reseller's customers read the parent's, so
        // those are the ones that bot's export carries.
        foreach (InfoBlock::query()->where('tenant_id', $catalogShop)->orderBy('sort_order')->orderBy('id')->get() as $b) {
            if ($this->resellerBot && $b->plan_id && ! in_array((int) $b->plan_id, $planIds, true)) {
                continue;
            }
            $out['info_blocks'][] = $this->shape('info_blocks', [
                'plan_ref' => $this->planRef((int) $b->plan_id),
                'category_ref' => ExportValues::ref('C', $this->tid, 'category', $b->category_id),
                'type' => $b->type,
                'title' => $b->title,
                'body' => $b->body,
                'sort_order' => (int) $b->sort_order,
            ]);
        }

        foreach (PriceTier::query()->where('tenant_id', $this->tid)->orderBy('panel_type')->orderBy('min_gb')->orderBy('id')->get() as $t) {
            $out['price_tiers'][] = $this->shape('price_tiers', [
                'group' => $groups[(int) $t->group_id] ?? null,
                'panel_type' => $t->panel_type,
                'min_gb' => (int) $t->min_gb,
                'price_per_gb' => ExportValues::int($t->price_per_gb),
                'price_per_day' => ExportValues::int($t->price_per_day),
            ]);
        }

        // Servers by the name customers see — never the address, the login or the token. A reseller's
        // bot runs on its parent's servers, which are not its to list.
        if ($parentSide) {
            $locations = Location::query()->where('tenant_id', $this->tid)->orderBy('sort_order')->orderBy('id')->get()->groupBy('panel_id');

            // In the order customers see them (PanelOrder), with the position spelled out, so the
            // arrangement the seller made survives into the file.
            foreach (Panel::query()->where('tenant_id', $this->tid)->orderBy('sort_order')->orderBy('id')->get()->values() as $position => $panel) {
                $meta = (array) ($panel->meta ?? []);
                $out['servers'][] = $this->shape('servers', [
                    'name' => $panel->name,
                    'display' => $this->serverNames[(int) $panel->id] ?? PanelDisplay::label($panel, 60),
                    'type' => $panel->type,
                    'status' => $panel->status,
                    'audience' => $panel->audience ?: null,
                    'subscription_host' => ExportValues::publicLink($panel->sub_url_base),
                    'button_color' => ($meta['display_color'] ?? '') ?: null,
                    'button_emoji' => PanelDisplay::hidesEmoji($panel) ? PanelDisplay::NO_EMOJI : PanelDisplay::emoji($panel),
                    'price_per_gb' => ExportValues::int($panel->price_per_gb),
                    'price_per_day' => ExportValues::int($panel->price_per_day),
                    'monthly_cost' => ExportValues::int($panel->monthly_cost),
                    'cost_per_gb' => ExportValues::num($panel->cost_per_gb, 2),
                    'sale_quota_gb' => ExportValues::num($panel->sale_quota_gb, 3),
                    'sold_gb' => ExportValues::num($panel->sold_gb, 3),
                    'position' => $position + 1,
                    'locations' => ($locations[$panel->id] ?? collect())->map(fn (Location $l) => [
                        'name' => $l->name,
                        'flag' => $l->flag,
                        'for_sale' => (bool) $l->sale_enabled,
                        'capacity' => ExportValues::int($l->capacity),
                        'sort_order' => (int) $l->sort_order,
                        'protocol' => $l->protocol ?: null,
                        'port' => ExportValues::int($l->port),
                        'remote_name' => $l->remote_name ?: null,
                        'remote_kind' => $l->remote_kind ?: null,
                        'remote_enabled' => $l->remote_enabled === null ? null : (bool) $l->remote_enabled,
                        'sync_status' => $l->sync_status ?: null,
                        'is_manual' => (bool) $l->is_manual,
                        'vision' => $l->vision ?: null,
                    ])->values()->all(),
                ]);
            }

            foreach (PanelTransferRule::query()->where('tenant_id', $this->tid)->orderBy('id')->get() as $r) {
                $out['server_transfers'][] = $this->shape('server_transfers', [
                    'from_server' => $this->serverNames[(int) $r->from_panel_id] ?? null,
                    'to_server' => $this->serverNames[(int) $r->to_panel_id] ?? null,
                    'allowed' => (bool) $r->allowed,
                    'volume_ratio' => ExportValues::num($r->volume_ratio, 4),
                    'time_ratio' => ExportValues::num($r->time_ratio, 4),
                ]);
            }
        }

        foreach ($out as $part => $rows) {
            $this->documentCounts[$part] = count($rows);
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function settings(): array
    {
        $b = (array) ($this->tenant->branding ?? []);
        $referral = ['referral_percent', 'referral_reward', 'referral_reward_mode', 'referral_reward_days',
            'referral_reward_gb', 'referral_min_purchase', 'referral_banner'];
        $pricing = ['price_per_gb', 'price_per_day', 'price_per_user', 'grace_days',
            'cashback_percent', 'topup_gb_presets', 'topup_days_presets', 'location_change_price', 'location_change_mode', 'max_location_changes', 'renew_threshold_days'];
        $pick = fn (array $keys): array => array_intersect_key($b, array_flip($keys));

        // Keys given their own place below; everything else that is not excluded goes under `other`.
        $placed = array_merge($referral, $pricing, ['name', 'texts', 'miniapp_texts', 'welcome_text', 'faqs', 'faq_categories',
            'apps', 'install_apps', ShopRules::KEY, 'main_menu_layout', 'menu_labels', 'custom_menu_buttons', 'reply_menu',
            'support', 'channels', 'trial', 'lottery', 'delivery_mode',
            'canned_replies']);
        $other = array_diff_key($b, array_flip($placed), ExportSchema::BRANDING_EXCLUDED);
        ksort($other);

        $settings = [
            'shop_name' => $this->tenant->brandName(),
            'bot_username' => $this->tenant->bot_username,
            'shop_created_at' => ExportValues::date($this->tenant->created_at),
            'status' => $this->tenant->status,
            'currency' => (string) ($this->tenant->currency ?: 'IRT'),
            'locale' => $this->tenant->locale,
            'switches' => (array) ($this->tenant->switches ?? []),
            'texts' => $b['texts'] ?? [],
            'miniapp_texts' => $b['miniapp_texts'] ?? [],
            'welcome_text' => $b['welcome_text'] ?? null,
            'faq' => $b['faqs'] ?? [],
            'faq_categories' => $b['faq_categories'] ?? [],
            'apps' => $b['apps'] ?? [],
            'install_apps' => $b['install_apps'] ?? [],
            'rules' => ShopRules::own($this->tenant),
            'main_menu_layout' => $b['main_menu_layout'] ?? [],
            'menu_labels' => $b['menu_labels'] ?? [],
            'custom_menu_buttons' => $b['custom_menu_buttons'] ?? [],
            'reply_menu' => $b['reply_menu'] ?? [],
            'support' => $b['support'] ?? null,
            'forced_channels' => $b['channels'] ?? [],
            'trial' => $b['trial'] ?? [],
            'referral' => $pick($referral),
            'lottery' => $b['lottery'] ?? [],
            'pricing' => $pick($pricing),
            'delivery_mode' => $b['delivery_mode'] ?? null,
            'canned_replies' => $b['canned_replies'] ?? [],
            'card_to_card' => $this->cards(),
            'customer_groups' => UserGroup::query()->where('tenant_id', $this->tid)->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (UserGroup $g) => [
                    'name' => $g->name,
                    'discount_percent' => (int) $g->discount_percent,
                    'min_spend' => ExportValues::int($g->min_spend),
                    'is_default' => (bool) $g->is_default,
                    'sort_order' => (int) $g->sort_order,
                ])->all(),
            'other' => $other,
        ];

        if (array_keys($settings) !== array_keys(ExportSchema::SETTINGS)) {
            throw new LogicException('Export settings drifted from ExportSchema::SETTINGS.');
        }

        // The cards are built field by field above; everything else is a stored blob, scrubbed.
        $cards = $settings['card_to_card'];
        $settings = ExportValues::scrub($settings);
        $settings['card_to_card'] = $cards;

        return $settings;
    }

    /**
     * The shop's own card-to-card destinations: the number and the holder a customer is shown on
     * every invoice, and the group a card is reserved for. Nothing else in payment_config — that is
     * where the gateway merchant keys live.
     *
     * @return list<array{number:string, holder:?string, group:?string, section:?string, active:bool}>
     */
    private function cards(): array
    {
        $card = (array) (($this->tenant->payment_config ?? [])['card'] ?? []);
        $list = array_values((array) ($card['cards'] ?? []));
        if ($list === [] && ! empty($card['number'])) {
            $list = [['number' => $card['number'], 'holder' => $card['holder'] ?? null]];
        }
        $groups = $this->groupNames();

        $out = [];
        foreach ($list as $c) {
            if (! is_array($c) || empty($c['number'])) {
                continue;
            }
            $out[] = [
                'number' => (string) $c['number'],
                'holder' => isset($c['holder']) ? (string) $c['holder'] : null,
                'group' => ! empty($c['group_id']) ? ($groups[(int) $c['group_id']] ?? null) : null,
                // «🏪 بخش» — vpn, product (both comma-separated), or null for every section.
                'section' => implode(',', BankCards::sections($c)) ?: null,
                // Paused by the seller («⏸») — kept, but not offered to customers.
                'active' => BankCards::isActive($c),
            ];
        }

        return $out;
    }

    // ── helpers ────────────────────────────────────────────────────────

    /** The small, hand-configured tables every section points into, read once. */
    private function loadLookups(): void
    {
        $this->planNames = Plan::query()->whereIn('tenant_id', $this->catalogTenants())->pluck('name', 'id')->all();

        $this->locationNames = [];
        $this->locationByRef = [];
        foreach (Location::query()->whereIn('tenant_id', $this->catalogTenants())->get(['id', 'panel_id', 'name', 'flag', 'external_ref']) as $l) {
            $name = trim(($l->flag ? $l->flag.' ' : '').$l->name);
            $this->locationNames[(int) $l->id] = $name;
            if ((string) $l->external_ref !== '') {
                $this->locationByRef[(int) $l->panel_id.'|'.$l->external_ref] = $name;
            }
        }

        $this->serverNames = [];
        foreach (Panel::query()->whereIn('tenant_id', $this->catalogTenants())->get() as $panel) {
            $this->serverNames[(int) $panel->id] = PanelDisplay::label($panel, 60);
        }
    }

    /**
     * A service's location(s), from the lookup rather than a query per service.
     *
     * Same answer as Account::locationNames(), which asks the database once per call — 100 000 queries
     * for a shop with 100 000 services.
     */
    private function serviceLocation(Account $account): ?string
    {
        $refs = array_values(array_filter(array_map(fn ($r) => trim((string) $r), (array) ($account->location_refs ?? [])), fn (string $r) => $r !== ''));

        if ($refs === []) {
            return $this->locationNames[(int) $account->location_id] ?? null;
        }

        return implode('، ', array_map(
            fn (string $ref) => $this->locationByRef[(int) $account->panel_id.'|'.$ref] ?? $ref.' (در پنل نیست)',
            $refs,
        ));
    }

    /** A hand-delivered service's `external_id` is «manual-<row id>» — our row number, not a name. */
    private static function serviceUsername(mixed $panelId, mixed $externalId): ?string
    {
        $externalId = (string) $externalId;

        return ($panelId && $externalId !== '' && ! str_starts_with($externalId, 'manual-')) ? $externalId : null;
    }

    /**
     * @param  array<int,mixed>  $accountIds
     * @return array<int,string> account id => service username
     */
    private function serviceUsernames(array $accountIds): array
    {
        $ids = self::ids($accountIds);
        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (Account::query()->where('tenant_id', $this->tid)->whereIn('id', $ids)->get(['id', 'panel_id', 'external_id']) as $a) {
            if (($name = self::serviceUsername($a->panel_id, $a->external_id)) !== null) {
                $out[(int) $a->id] = $name;
            }
        }

        return $out;
    }

    /** The redemption rows of this shop's own customers, for a table that has no tenant column. */
    private function customerRows(string $table): Builder
    {
        return DB::table($table)->whereIn('bot_user_id', fn ($q) => $q->select('id')->from('bot_users')->where('tenant_id', $this->tid));
    }

    /**
     * @param  array<int,mixed>  $ids
     * @param  list<int>|null  $tenants
     * @return array<int,string> discount code id => code
     */
    private function discountCodes(array $ids, ?array $tenants = null): array
    {
        $ids = self::ids($ids);

        return $ids === [] ? [] : DiscountCode::query()->whereIn('tenant_id', $tenants ?? [$this->tid])
            ->whereIn('id', $ids)->pluck('code', 'id')->all();
    }

    /** @return array{mode:?string, username:?string, telegram_id:?int}|null */
    private static function recipient(mixed $recipient): ?array
    {
        if (! is_array($recipient) || $recipient === []) {
            return null;
        }
        $telegramId = (int) ($recipient['user_id'] ?? 0);
        $username = trim((string) ($recipient['username'] ?? ''));

        return [
            'mode' => isset($recipient['mode']) ? (string) $recipient['mode'] : null,
            'username' => $username !== '' ? $username : null,
            'telegram_id' => $telegramId > 0 ? $telegramId : null,
        ];
    }

    /**
     * The customer's answers to a product's form. A file answer's value is a Telegram file handle
     * only this bot can use, so it goes as its file name.
     *
     * @return list<array{key:?string, label:?string, type:?string, value:?string, file_name:?string}>|null
     */
    private static function answers(mixed $answers): ?array
    {
        if (! is_array($answers)) {
            return null;
        }

        $out = [];
        foreach ($answers as $a) {
            if (! is_array($a)) {
                continue;
            }
            $type = isset($a['type']) ? (string) $a['type'] : null;
            $out[] = [
                'key' => isset($a['key']) ? (string) $a['key'] : null,
                'label' => isset($a['label']) ? (string) $a['label'] : null,
                'type' => $type,
                // A secret never leaves in an export, sealed or not: the file outlives the delivery.
                'value' => $type === PlanField::FILE || $type === PlanField::SECRET || ! isset($a['value']) || is_array($a['value']) ? null : (string) $a['value'],
                'file_name' => isset($a['file_name']) ? (string) $a['file_name'] : null,
            ];
        }

        return $out === [] ? null : $out;
    }

    /** A scrubbed blob with every cost-shaped figure removed — see exportActivityLog. */
    private static function withoutCosts(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('/(cost|supplier|margin|profit|exchange_rate|quote)/i', $key)) {
                continue;
            }
            $out[$key] = is_array($item) ? self::withoutCosts($item) : $item;
        }

        return array_is_list($value) ? array_values($out) : $out;
    }

    /** @param array<string,mixed> $payload */
    private function writeDocument(string $name, array $payload): void
    {
        $json = json_encode(
            ['format' => ExportSchema::FORMAT, 'version' => ExportSchema::VERSION, 'section' => $name, $name => $payload],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );

        if (@file_put_contents($this->dir.'/'.$name.'.json', $json."\n") === false) {
            throw new RuntimeException('Writing the export failed (disk full?).');
        }
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function shape(string $part, array $row): array
    {
        if (array_keys($row) !== array_keys(ExportSchema::CATALOG[$part])) {
            throw new LogicException("Export catalog [{$part}] drifted from ExportSchema::CATALOG.");
        }

        return $row;
    }

    /** The shops whose catalogue rows this shop's records can point at: itself, and its parent. */
    private function catalogTenants(): array
    {
        return array_values(array_unique([$this->tid, (int) $this->source->id]));
    }

    private function planRef(int $planId): ?string
    {
        return $planId > 0 ? ExportValues::ref('P', $this->tid, 'plan', $planId) : null;
    }

    /** What this reseller pays for a plan — their own wholesale, never the parent's supplier cost. */
    private function wholesale(Plan $plan, Reseller $reseller): ?int
    {
        try {
            return $this->pricing->planPrice($plan, null, $reseller, null, false);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  array<int,mixed>  $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * @param  array<int,mixed>  $botUserIds
     * @return array<int,int> bot user id => telegram id, within this shop only
     */
    private function telegramIds(array $botUserIds): array
    {
        $ids = self::ids($botUserIds);
        if ($ids === []) {
            return [];
        }

        return BotUser::query()->where('tenant_id', $this->tid)->whereIn('id', $ids)
            ->pluck('telegram_id', 'id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * @param  array<int,mixed>  $orderIds
     * @return array<int,string>
     */
    private function orderCodes(array $orderIds): array
    {
        $ids = self::ids($orderIds);
        if ($ids === []) {
            return [];
        }

        return Order::query()->where('tenant_id', $this->tid)->whereIn('id', $ids)->pluck('tracking_number', 'id')->all();
    }

    /**
     * @param  array<int,mixed>  $paymentIds
     * @return array<int,string>
     */
    private function paymentCodes(array $paymentIds): array
    {
        $ids = self::ids($paymentIds);
        if ($ids === []) {
            return [];
        }

        return Payment::query()->where('tenant_id', $this->tid)->whereIn('id', $ids)->pluck('tracking_number', 'id')->all();
    }

    /** @return array{0:array<int,string>, 1:array<int,string>} order codes, payment codes */
    private function referenceCodes(Collection $rows): array
    {
        $orderClass = (new Order)->getMorphClass();
        $paymentClass = (new Payment)->getMorphClass();

        return [
            $this->orderCodes($rows->where('reference_type', $orderClass)->pluck('reference_id')->all()),
            $this->paymentCodes($rows->where('reference_type', $paymentClass)->pluck('reference_id')->all()),
        ];
    }

    /** @return array<int,string> */
    private function groupNames(): array
    {
        return UserGroup::query()->whereIn('tenant_id', $this->catalogTenants())->pluck('name', 'id')->all();
    }

    /** @return array<int,int> reseller id => telegram id */
    private function resellerTelegramIds(): array
    {
        $rows = Reseller::query()->where('parent_tenant_id', $this->tid)->get(['id', 'bot_user_id']);
        $people = $this->telegramIds($rows->pluck('bot_user_id')->all());

        return $rows->mapWithKeys(fn (Reseller $r) => [(int) $r->id => $people[(int) $r->bot_user_id] ?? null])->filter()->all();
    }

    private function assertParent(): void
    {
        if ($this->resellerBot) {
            throw new LogicException('A reseller bot has no resellers to export.');
        }
    }

    /** What an order WAS, in one word — the type column alone calls a gift code's product and a wallet top-up «new»/«topup». */
    public static function orderKind(string $type, array $meta): string
    {
        return match (true) {
            (bool) ($meta['wallet_topup'] ?? false) => 'wallet_topup',
            (bool) ($meta['reseller_buy'] ?? false) => 'reseller_stock',
            (bool) ($meta['trial'] ?? false) => 'trial',
            ! empty($meta['gift_code_id']) => 'gift',
            $type === 'new' => 'buy',
            default => $type,
        };
    }
}
