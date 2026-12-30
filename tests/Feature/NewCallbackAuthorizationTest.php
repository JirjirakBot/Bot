<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Category;
use App\Models\DirectMessage;
use App\Models\GiftCode;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Models\Plan;
use App\Models\PlanGroupPrice;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\UserGroup;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Every callback and text step v1.29 added, tapped by somebody who must not be able to use it.
 *
 * The features were each reviewed on their own; this is the cross-cutting pass. One fixture — a shop
 * (A) with two servers and a transfer rule, a customer group with its own plan price, a product gift
 * code, a reseller with a white-label bot (S), and a second, unrelated shop (B) — and for each new
 * admin callback four callers:
 *
 *  (a) a plain customer of A,
 *  (b) the full admin of shop B, in B's own bot, naming A's ids,
 *  (c) an admin of A whose scope does not cover the section,
 *  (d) the reseller, as admin of their own bot S, naming A's ids.
 *
 * Each tap must leave the database as it was (the caller's own row aside, and even that not armed
 * for a step) and must not echo A's data. Customer-owned callbacks (a service's note, a move, a
 * reseller's bot) are tapped by a DIFFERENT customer of the same shop, which is the case the
 * ownership clause exists for — a different tenant would be stopped by the tenant scope first and
 * prove nothing.
 */
class NewCallbackAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 1001;

    private const SCOPED = 1002;   // an admin of A holding only «tickets»

    private const CUSTOMER = 2001;  // owns the service, the report, the trust mark

    private const OTHER = 2002;     // another customer of A

    private const RESELLER = 2003;  // runs bot S

    private const OTHER_RESELLER = 2004;

    private const B_OWNER = 3001;

    /** Strings only A's admin screens may show. */
    private const SECRETS = ['ALPHASECRET', 'BRAVOSECRET', 'CUSTSECRET', 'GROUPSECRET', 'GIFTSECRET', 'PLANSECRET', 'NOTESECRET'];

    /** Strings only the reseller's own screens may show. */
    private const S_SECRETS = ['subsecret_bot', 'SUBBRANDSECRET'];

    private Tenant $a;

    private Tenant $b;

    private Tenant $s;

    /** @var array<string,int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);

        $this->a = Tenant::create([
            'slug' => 'alpha', 'name' => 'Alpha', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:A', 'bot_username' => 'alpha_bot', 'webhook_secret' => 'sa',
            'branding' => [
                'name' => 'Alpha',
                'admin_ids' => [self::OWNER, self::SCOPED],
                'admin_scopes' => [(string) self::SCOPED => ['tickets']],
                'location_change' => ['enabled' => true],
            ],
        ]);
        $this->b = Tenant::create([
            'slug' => 'bravo', 'name' => 'Bravo', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:B', 'bot_username' => 'bravo_bot', 'webhook_secret' => 'sb',
            'branding' => ['name' => 'Bravo', 'admin_ids' => [self::B_OWNER]],
        ]);

        $p1 = $this->panel('ALPHASECRET');
        $p2 = $this->panel('BRAVOSECRET');
        $p3 = $this->panel('Third');
        $n1 = Location::create(['tenant_id' => $this->a->id, 'panel_id' => $p1->id, 'name' => 'n1', 'external_ref' => '1', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $n2 = Location::create(['tenant_id' => $this->a->id, 'panel_id' => $p2->id, 'name' => 'n2', 'external_ref' => '2', 'protocol' => 'vless', 'sale_enabled' => true, 'sync_status' => 'synced']);
        $rule = PanelTransferRule::create([
            'tenant_id' => $this->a->id, 'from_panel_id' => $p1->id, 'to_panel_id' => $p2->id,
            'allowed' => true, 'volume_ratio' => 0.5, 'time_ratio' => null,
        ]);

        $cat = Category::create(['tenant_id' => $this->a->id, 'name' => 'c', 'is_visible' => true]);
        $plan = Plan::create([
            'tenant_id' => $this->a->id, 'category_id' => $cat->id, 'name' => 'PLANSECRET',
            'duration_days' => 30, 'data_limit_gb' => 10, 'protocols' => ['vless'],
            'price_retail' => 100000, 'visibility' => 'public', 'is_active' => true,
        ]);
        $plan->locations()->sync([$n1->id => ['price_delta' => 0], $n2->id => ['price_delta' => 0]]);
        $product = Plan::create([
            'tenant_id' => $this->a->id, 'category_id' => $cat->id, 'name' => 'PLANSECRET product',
            'duration_days' => 30, 'price_retail' => 90000, 'visibility' => 'public', 'is_active' => true, 'is_manual' => true,
        ]);
        $gift = GiftCode::create([
            'tenant_id' => $this->a->id, 'code' => 'GIFTSECRET',
            'amount' => 5000, 'max_uses' => 5, 'is_active' => true,
        ]);
        $group = UserGroup::create(['tenant_id' => $this->a->id, 'name' => 'GROUPSECRET', 'discount_percent' => 0]);
        PlanGroupPrice::create(['tenant_id' => $this->a->id, 'user_group_id' => $group->id, 'plan_id' => $plan->id, 'price' => 80000]);

        foreach ([self::OWNER => 'Owner', self::SCOPED => 'Scoped', self::OTHER => 'Other', self::OTHER_RESELLER => 'Rival'] as $tid => $name) {
            BotUser::create(['tenant_id' => $this->a->id, 'telegram_id' => $tid, 'first_name' => $name]);
        }
        $customer = BotUser::create(['tenant_id' => $this->a->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'CUSTSECRET', 'is_trusted' => true, 'group_id' => $group->id]);
        $order = Order::create([
            'tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 100000, 'currency' => 'IRT',
            'meta' => ['location_id' => $n1->id],
        ]);
        $account = Account::create([
            'tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'panel_id' => $p1->id, 'location_id' => $n1->id,
            'order_id' => $order->id, 'external_id' => 'svc1', 'status' => 'active',
            'expires_at' => now()->addDays(20), 'meta' => ['note' => 'NOTESECRET'],
        ]);

        $resUser = BotUser::create(['tenant_id' => $this->a->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Res', 'role' => 'reseller']);
        $reseller = Reseller::create([
            'parent_tenant_id' => $this->a->id, 'bot_user_id' => $resUser->id,
            'status' => 'active', 'discount_percent' => 10, 'credit' => 100000, 'max_bots' => 3,
        ]);
        $this->s = Tenant::create([
            'slug' => 'sub', 'name' => 'SUBBRANDSECRET', 'type' => 'reseller', 'status' => 'active', 'currency' => 'IRT',
            'parent_tenant_id' => $this->a->id, 'reseller_id' => $reseller->id,
            'bot_token' => '1:S', 'bot_username' => 'subsecret_bot', 'webhook_secret' => 'ss',
            'branding' => ['name' => 'SUBBRANDSECRET', 'admin_ids' => [self::RESELLER]],
        ]);
        $reseller->update(['tenant_id' => $this->s->id]);
        BotUser::create(['tenant_id' => $this->s->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Res']);

        $rivalUser = BotUser::where('tenant_id', $this->a->id)->where('telegram_id', self::OTHER_RESELLER)->first();
        $rivalUser->update(['role' => 'reseller']);
        Reseller::create([
            'parent_tenant_id' => $this->a->id, 'bot_user_id' => $rivalUser->id,
            'status' => 'active', 'discount_percent' => 10, 'credit' => 0, 'max_bots' => 3,
        ]);

        BotUser::create(['tenant_id' => $this->b->id, 'telegram_id' => self::B_OWNER, 'first_name' => 'B']);

        $this->ids = [
            'p1' => $p1->id, 'p2' => $p2->id, 'p3' => $p3->id, 'rule' => $rule->id, 'loc2' => $n2->id,
            'plan' => $plan->id, 'product' => $product->id, 'gift' => $gift->id, 'group' => $group->id,
            'customer' => $customer->id, 'account' => $account->id, 'reseller' => $reseller->id, 'sub' => $this->s->id,
            // An admin's private message to the customer, whose «🎫 پاسخ / تیکت» is theirs alone.
            'dm' => DirectMessage::create(['tenant_id' => $this->a->id, 'bot_user_id' => $customer->id, 'author_id' => self::OWNER, 'body' => 'NOTESECRET dm'])->id,
        ];
    }

    private function panel(string $name): Panel
    {
        return Panel::create([
            'tenant_id' => $this->a->id, 'type' => '3x-ui', 'name' => $name,
            'base_url' => 'http://'.strtolower($name).'.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    // ── the callbacks ────────────────────────────────────────────────────

    /**
     * Every admin callback v1.29 registered, with A's ids filled in, and whether it names one.
     * A callback with no id acts on the caller's OWN shop or draft, so the foreign-admin roles (b)
     * and (d) only take the ones that carry an id — or that are owner-only, which a reseller's bot
     * must refuse outright.
     *
     * @return list<array{0:string,1:string}> [callback, 'id' (names A's row) | 'owner' (owner-only, no id) | 'none']
     */
    private function adminCallbacks(): array
    {
        $i = $this->ids;
        $from = now()->subDays(30)->format('Ymd');
        $to = now()->format('Ymd');

        return [
            // «🔀 قوانین انتقال»
            ["ptrlist:{$i['p1']}", 'id'], ["ptrnew:{$i['p1']}", 'id'], ["ptrpick:{$i['p1']}:{$i['p3']}", 'id'],
            ["ptrallow:{$i['p1']}:{$i['p3']}:0", 'id'], ["ptrallow:{$i['p1']}:{$i['p3']}:1", 'id'],
            ['ptrvskip', 'none'], ['ptrtskip', 'none'],
            ["ptrview:{$i['rule']}", 'id'], ["ptrtog:{$i['rule']}", 'id'], ["ptredv:{$i['rule']}", 'id'], ["ptredt:{$i['rule']}", 'id'],
            ["ptrclrv:{$i['rule']}", 'id'], ["ptrclrt:{$i['rule']}", 'id'], ["ptrdelask:{$i['rule']}", 'id'], ["ptrdel:{$i['rule']}", 'id'],
            ["panelmoveout:{$i['p1']}", 'id'],
            // «🧾 گزارش خرید» for one customer, and «⭐ قابل اعتماد» on them
            ["ausrep:{$i['customer']}", 'id'], ["ausrepp:{$i['customer']}:30d", 'id'], ["ausrepc:{$i['customer']}", 'id'],
            ["ausrept:{$i['customer']}", 'id'], ["ausrepv:{$i['customer']}:{$from}:{$to}:0", 'id'], ["ausrepd:{$i['customer']}:{$from}:{$to}", 'id'],
            ["austrust:{$i['customer']}", 'id'], ["ausjoinex:{$i['customer']}", 'id'],
            ["ausbonus:{$i['customer']}", 'id'], ["ausbonusadd:{$i['customer']}:2", 'id'], ["ausbonusadd:{$i['customer']}:0", 'id'],
            // «⭐ کاربران قابل اعتماد» and «🧹 حذف خودکار پیام‌های پرداخت» — owner-only
            ['admin:paytrust', 'owner'], ['paytrustrail:card', 'owner'], ['paytrustn', 'owner'], ['paytrustlist', 'owner'], ['paytrustlistp:0', 'owner'],
            ["paytrustrmask:{$i['customer']}", 'id'], ["paytrustrmok:{$i['customer']}", 'id'],
            ['admin:paymsg', 'owner'], ['paymsgtoggle', 'owner'], ['paymsghours', 'owner'],
            // «🔗 لینک‌های میان‌بر»
            ['mlshortcuts', 'none'],
            // A reseller's bots, from the parent admin's side
            ["aresbots:{$i['reseller']}", 'id'], ["aresbot:{$i['sub']}", 'id'], ["aresbotoff:{$i['sub']}", 'id'],
            ["aresbotoffok:{$i['sub']}", 'id'], ["aresboton:{$i['sub']}", 'id'], ["aresmaxbots:{$i['reseller']}", 'id'],
            // «🎟 کد تخفیف …» on one reseller, and the programme defaults on «⚙️ تنظیمات نمایندگی»
            ["arescode:{$i['reseller']}:own", 'id'], ["arescode:{$i['reseller']}:sub", 'id'],
            ['rshcode:own', 'owner'], ['rshcode:sub', 'owner'],
            // «💰 قیمت اختصاصی پلن‌ها»
            ["ugpr:{$i['group']}", 'id'], ["ugpradd:{$i['group']}", 'id'], ["ugprpick:{$i['group']}:a:0", 'id'],
            ["ugprset:{$i['group']}:{$i['plan']}", 'id'], ["ugprdelask:{$i['group']}:{$i['plan']}", 'id'], ["ugprdel:{$i['group']}:{$i['plan']}", 'id'],
            // «📏 محدودهٔ سرویس دلخواه» — owner-only
            ['cslimits', 'owner'], ['cslimset:max_gb', 'owner'], ['cslimreset:max_gb', 'owner'], ['cslimresetall', 'owner'],
            // hourly plans
            ["planfair:{$i['plan']}", 'id'],
            // «🔢 گزینه‌های افزایش حجم / زمان» — owner-only
            ['tpgb', 'owner'], ['tpgbadd', 'owner'], ['tpgbdel:10', 'owner'], ['tpgbdef', 'owner'],
            ['tpdays', 'owner'], ['tpdaysadd', 'owner'], ['tpdaysdel:30', 'owner'], ['tpdaysdef', 'owner'],
            ['planunit:h', 'none'], ["pdurunit:h:{$i['plan']}", 'id'],
            // broadcast / channel-post button lists (the caller's own draft)
            ['bcbtnadd', 'none'], ['bcbtnrm:0', 'none'], ['bcbtnrow:0', 'none'], ['bcbtnclr:0', 'none'], ['bcbtnplace:new', 'none'],
            // «👥 تغییر گیرندگان» on the broadcast confirm panel, and its precise-audience picker
            ['bcaud', 'none'], ['bcaudseg:all', 'none'], ['bcaudback', 'none'], ['aud:bcaud', 'none'],
            ["audp:bcaud:group:{$i['group']}", 'id'], ['audk:bcaud:plan', 'none'],
            ['cpbtnadd', 'none'], ['cpbtnrm:0', 'none'], ['cpbtnrow:0', 'none'], ['cpbtnclr:0', 'none'], ['cpbtnplace:new', 'none'],
            // «📎 پیام پس از تحویل» — a plan's own (catalog) and the shop default (settings), its button list
            ["dfu:{$i['plan']}", 'id'], ["dfutxt:{$i['plan']}", 'id'], ["dfubtns:{$i['plan']}", 'id'], ["dfutest:{$i['plan']}", 'id'],
            ["dfunone:{$i['plan']}", 'id'], ["dfudelask:{$i['plan']}", 'id'], ["dfudelok:{$i['plan']}", 'id'],
            ['dfu:0', 'none'], ['dfutxt:0', 'none'], ['dfubtns:0', 'none'], ['dfutest:0', 'none'], ['dfudelask:0', 'none'], ['dfudelok:0', 'none'],
            ['dfurenew', 'none'], ['dfutrial', 'none'], ['dfupreview', 'none'], ['dfubutton', 'none'],
            ['dfubtnadd', 'none'], ['dfubtnurl', 'none'], ['dfubtn:services', 'none'], ['dfubtnrm:b00000', 'none'], ['dfubtnrow:b00000', 'none'],
            ['dfubtnclr:b00000', 'none'], ['dfubtnplace:new', 'none'], ['dfubtnnone', 'none'], ['dfubtnnoneok:0', 'none'],
            // «👁 نمایش» on the plan card
            ["planvis:{$i['plan']}", 'id'],
            // «سرویس دلخواه» per server, and «👥 تعداد کاربر» — owner/catalogue, panels, users
            ['cspanels', 'owner'], ["cspanel:{$i['p1']}", 'id'], ["panelcustom:{$i['p1']}", 'id'], ["peset:cgb:{$i['p1']}", 'id'],
            ['admin:usercount', 'owner'], ['ucntcustom', 'owner'], ['ucntbuy', 'owner'], ['ucntplans:0', 'owner'],
            ['ucntafter', 'owner'], ['ucntafter:off', 'owner'], ['ucntap:0', 'owner'], ['ucntac:0', 'owner'], ["ucntapt:{$i['plan']}:0", 'id'],
            ["ucntplan:{$i['plan']}:0", 'id'], ["planusers:{$i['plan']}", 'id'], ["asvcusers:{$i['account']}", 'id'],
        ];
    }

    public function test_a_plain_customer_can_use_none_of_the_new_admin_callbacks(): void
    {
        foreach ($this->adminCallbacks() as [$data]) {
            $this->assertRefused($this->a, $data, self::OTHER, armable: false);
        }
    }

    public function test_an_admin_of_another_shop_cannot_reach_this_shops_rows_by_id(): void
    {
        foreach ($this->adminCallbacks() as [$data, $kind]) {
            if ($kind === 'id') {
                $this->assertRefused($this->b, $data, self::B_OWNER, armable: true);
            }
        }
    }

    public function test_an_admin_without_the_sections_scope_can_use_none_of_them(): void
    {
        foreach ($this->adminCallbacks() as [$data]) {
            $this->assertRefused($this->a, $data, self::SCOPED, armable: false);
        }
    }

    public function test_a_reseller_in_their_own_bot_cannot_reach_the_parent_shops_rows_or_owner_sections(): void
    {
        foreach ($this->adminCallbacks() as [$data, $kind]) {
            if ($kind !== 'none') {
                $this->assertRefused($this->s, $data, self::RESELLER, armable: true, allowOwn: self::S_SECRETS);
            }
        }
    }

    public function test_another_customer_cannot_touch_a_customers_service_note_or_move(): void
    {
        $i = $this->ids;
        foreach ([
            "svcnote:{$i['account']}", "svcnotedelask:{$i['account']}", "svcnotedelok:{$i['account']}",
            "svcmigrateok:{$i['account']}:{$i['loc2']}",
            // «🔗 همهٔ لینک‌های ساب» / «📋 کپی همه»: reading another customer's configs by id.
            "svcsub:{$i['account']}:0", "svcsubp:{$i['account']}:1", "svcsubc:{$i['account']}:0",
            "svcsubcp:{$i['account']}", "svccopy:{$i['account']}",
            "dmreply:{$i['dm']}",
        ] as $data) {
            $this->assertRefused($this->a, $data, self::OTHER, armable: false);
        }
        $this->assertSame('NOTESECRET', Account::find($i['account'])->meta['note']);
    }

    public function test_nobody_but_the_reseller_can_manage_their_bot(): void
    {
        $sub = $this->ids['sub'];
        $callbacks = ["resbot:{$sub}", "resbottok:{$sub}", "resbotbrand:{$sub}", "resbotpause:{$sub}", "resbotdelask:{$sub}", "resbotdelok:{$sub}"];

        foreach ($callbacks as $data) {
            // A plain customer, another reseller of the same shop, the shop's own admin (their lever
            // is aresbot…, not the reseller's buttons), and the reseller from INSIDE their bot.
            $this->assertRefused($this->a, $data, self::OTHER, armable: false, secrets: self::S_SECRETS);
            $this->assertRefused($this->a, $data, self::OTHER_RESELLER, armable: false, secrets: self::S_SECRETS);
            $this->assertRefused($this->a, $data, self::OWNER, armable: false, secrets: self::S_SECRETS);
        }

        $this->assertNull($this->s->fresh()->removed_at);
        $this->assertNull($this->s->fresh()->reseller_paused_at);
    }

    // ── text steps armed, then the role or scope went away ───────────────

    /**
     * Each new admin step, armed while the admin could, answered after they no longer can: removed
     * from the shop's admins, or narrowed to a scope that does not cover the section. The step was
     * the right to act at the time of the tap; the answer must be judged at the time of the answer.
     *
     * @return list<array{0:string,1:string,2?:array<string,mixed>}> [awaiting, a valid answer, the wizard bag]
     */
    private function adminSteps(): array
    {
        $i = $this->ids;

        return [
            ["ptrvoled:{$i['rule']}", '2'],
            ["ptrtimeed:{$i['rule']}", '2'],
            ["ugprice:{$i['group']}:{$i['plan']}", '12345'],
            ['paytrustn', '3'],
            ['paymsghours', '5'],
            ["ausrepfrom:{$i['customer']}", '1405/01/01'],
            ["ausrepto:{$i['customer']}", '1405/07/01'],
            ['cslimit:max_gb', '50'],
            ['cslimit:max_users', '5'],
            ["asvcusers:{$i['account']}", '3'],
            ["aresfield:maxbots:{$i['reseller']}", '0'],
            ["pfield:durh:{$i['plan']}", '5'],
            // «🎁 تغییر محصول» on an existing code: the quantity step writes the code itself.
            ['giftqty', '7', ['gift_wizard' => ['plan_id' => $i['product'], 'edit_id' => $i['gift']]]],
            ["dfutxt:{$i['plan']}", 'Hijack'],
            ['dfutxt:0', 'Hijack'],
        ];
    }

    public function test_a_step_armed_by_an_admin_is_refused_once_they_are_no_longer_one(): void
    {
        foreach ($this->adminSteps() as $step) {
            $this->refreshApplicationState();
            $this->a->update(['branding' => array_merge($this->a->branding, ['admin_ids' => [self::SCOPED]])]);
            $failed[] = $this->stepFailure($step);
        }
        $this->assertSame([], array_values(array_filter($failed ?? [])), 'these steps still answered');
    }

    public function test_a_step_armed_by_an_admin_is_refused_once_their_scope_no_longer_covers_it(): void
    {
        foreach ($this->adminSteps() as $step) {
            $this->refreshApplicationState();
            // OWNER keeps being an admin — of support tickets only.
            $branding = $this->a->branding;
            $branding['admin_scopes'][(string) self::OWNER] = ['tickets'];
            $this->a->update(['branding' => $branding]);
            $failed[] = $this->stepFailure($step);
        }
        $this->assertSame([], array_values(array_filter($failed ?? [])), 'these steps still answered');
    }

    public function test_a_reseller_step_is_refused_once_the_reseller_is_suspended(): void
    {
        $sub = $this->ids['sub'];
        Reseller::find($this->ids['reseller'])->update(['status' => 'suspended']);

        foreach ([["resbotbrand:{$sub}", 'Hijack'], ['resbrand', 'Hijack']] as [$awaiting, $answer]) {
            $this->assertStepRefused($awaiting, $answer, self::RESELLER);
        }
        $this->assertSame('SUBBRANDSECRET', $this->s->fresh()->name);
    }

    public function test_a_customer_cannot_write_a_note_on_another_customers_service_through_the_step(): void
    {
        $this->assertStepRefused("svcnote:{$this->ids['account']}", 'mine now', self::OTHER);
        $this->assertSame('NOTESECRET', Account::find($this->ids['account'])->meta['note']);
    }

    /** The reference cases: the same taps and steps DO work for the right person. */
    public function test_the_owner_can_still_use_them(): void
    {
        $out = $this->tap($this->a, "ptrview:{$this->ids['rule']}", self::OWNER);
        $this->assertStringContainsString('ALPHASECRET', $out);

        $out = $this->tap($this->a, "ausrep:{$this->ids['customer']}", self::OWNER);
        $this->assertStringContainsString('CUSTSECRET', $out);

        $this->arm(self::OWNER, "ptrvoled:{$this->ids['rule']}");
        $this->type($this->a, '2', self::OWNER);
        $this->assertEquals(2.0, (float) PanelTransferRule::find($this->ids['rule'])->volume_ratio);

        $this->arm(self::OWNER, 'paymsghours');
        $this->type($this->a, '5', self::OWNER);
        $this->assertSame(5, (int) $this->a->fresh()->branding['paymsg_hours']);

        $this->arm(self::RESELLER, "resbotbrand:{$this->ids['sub']}");
        $this->type($this->a, 'Renamed', self::RESELLER);
        $this->assertSame('Renamed', $this->s->fresh()->name);

        $this->arm(self::OWNER, "ugprice:{$this->ids['group']}:{$this->ids['plan']}");
        $this->type($this->a, '12345', self::OWNER);
        $this->assertSame(12345, (int) PlanGroupPrice::first()->price);

        // The discount-code switches move for the shop's own owner.
        $this->tap($this->a, "arescode:{$this->ids['reseller']}:own", self::OWNER);
        $this->assertSame('on', Reseller::find($this->ids['reseller'])->limits['codes_own'] ?? null);
        $this->tap($this->a, 'rshcode:sub', self::OWNER);
        $this->assertFalse($this->a->fresh()->branding['reseller_program']['codes_sub']);

        $this->arm(self::CUSTOMER, "svcnote:{$this->ids['account']}");
        $this->type($this->a, 'my own', self::CUSTOMER);
        $this->assertSame('my own', Account::find($this->ids['account'])->meta['note']);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** Put the fixture back between the iterations of a loop that changes it. */
    private function refreshApplicationState(): void
    {
        $this->a->refresh();
        $branding = $this->a->branding;
        $branding['admin_ids'] = [self::OWNER, self::SCOPED];
        $branding['admin_scopes'] = [(string) self::SCOPED => ['tickets']];
        $this->a->update(['branding' => $branding]);
    }

    private function arm(int $tid, string $awaiting, array $extra = []): void
    {
        $user = BotUser::where('tenant_id', $this->a->id)->where('telegram_id', $tid)->first();
        $user->update(['meta' => array_merge($user->meta ?? [], $extra, ['awaiting' => $awaiting, 'awaiting_at' => now()->toIso8601String()])]);
    }

    /** Every step is tried, and the ones that got through are named together. */
    private function stepFailure(array $step): ?string
    {
        try {
            $this->assertStepRefused($step[0], $step[1], self::OWNER, $step[2] ?? []);

            return null;
        } catch (AssertionFailedError $e) {
            return $step[0].': '.mb_substr($e->getMessage(), 0, 200);
        }
    }

    private function assertStepRefused(string $awaiting, string $answer, int $from, array $extra = []): void
    {
        $this->arm($from, $awaiting, $extra);
        $before = $this->snapshot($from);
        $out = $this->type($this->a, $answer, $from);

        $this->assertUnchanged($before, $this->snapshot($from), "«{$awaiting}» answered by {$from}");
        foreach (array_merge(self::SECRETS, self::S_SECRETS) as $secret) {
            $this->assertStringNotContainsString($secret, $out, "«{$awaiting}» answered by {$from} showed {$secret}");
        }
    }

    /**
     * @param  list<string>  $allowOwn  secrets that belong to the caller and may appear
     * @param  list<string>|null  $secrets  what must not appear (A's by default)
     */
    private function assertRefused(Tenant $tenant, string $data, int $from, bool $armable, array $allowOwn = [], ?array $secrets = null): void
    {
        $before = $this->snapshot($from, $tenant);
        $awaitingBefore = $this->awaiting($tenant, $from);

        $out = $this->tap($tenant, $data, $from);

        $this->assertUnchanged($before, $this->snapshot($from, $tenant), "«{$data}» tapped by {$from} in {$tenant->slug}");
        if (! $armable) {
            $this->assertSame($awaitingBefore, $this->awaiting($tenant, $from), "«{$data}» tapped by {$from} armed a step");
        }
        foreach (array_diff($secrets ?? array_merge(self::SECRETS, self::S_SECRETS), $allowOwn) as $secret) {
            $this->assertStringNotContainsString($secret, $out, "«{$data}» tapped by {$from} in {$tenant->slug} showed {$secret}");
        }
    }

    /** Name the tables that changed rather than dumping the whole database. */
    private function assertUnchanged(array $before, array $after, string $what): void
    {
        $changed = [];
        foreach ($after as $table => $rows) {
            if (($before[$table] ?? []) !== $rows) {
                $changed[$table] = ['before' => $before[$table] ?? [], 'after' => $rows];
            }
        }
        $this->assertSame([], array_keys($changed), $what.' changed '.json_encode($changed, JSON_UNESCAPED_UNICODE));
    }

    private function awaiting(Tenant $tenant, int $tid): ?string
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $tid)->first()?->meta['awaiting'] ?? null;
    }

    /**
     * Every table, minus the caller's own bot_users row (their screen trail and armed step are
     * theirs to change) and columns that only record that something was looked at.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function snapshot(int $callerTid, ?Tenant $callerTenant = null): array
    {
        $callerTenant ??= $this->a;
        $skip = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'telescope_entries', 'rate_limits'];
        $volatile = ['updated_at', 'last_seen_at', 'last_active_at', 'last_interaction_at', 'seen_at'];

        $out = [];
        // Through the schema builder rather than sqlite_master, so the same snapshot runs on MySQL.
        $tables = Schema::getTableListing(schemaQualified: false);
        sort($tables);

        foreach ($tables as $table) {
            if (in_array($table, $skip, true) || str_starts_with($table, 'sqlite_')) {
                continue;
            }
            $rows = DB::table($table)->get()->map(fn ($r) => (array) $r)
                ->reject(fn (array $r) => $table === 'bot_users'
                    && (int) $r['telegram_id'] === $callerTid && (int) $r['tenant_id'] === (int) $callerTenant->id)
                ->map(fn (array $r) => array_diff_key($r, array_flip($volatile)))
                ->values()->all();
            $out[$table] = $rows;
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        return $this->send($tenant, [
            'callback_query' => [
                'id' => (string) random_int(1, 99999), 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                'message' => [
                    'message_id' => random_int(1, 99999), 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                ],
            ],
        ]);
    }

    private function type(Tenant $tenant, string $text, int $from): string
    {
        return $this->send($tenant, [
            'message' => [
                'message_id' => random_int(1, 99999), 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'X'],
                'text' => $text,
            ],
        ]);
    }

    private function send(Tenant $tenant, array $update): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(Update::class, ['update_id' => random_int(1000, 999999)] + $update));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $body = TelegramRequests::raw($r['request']);
                $json = json_decode($body, true);
                $out .= ($json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE) : urldecode($body))."\n";
            }
        }

        return $out;
    }
}
