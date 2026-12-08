<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\AdminHubScreen;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\ResellerInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Reseller tiers (N/N2): what each allows and how it is surfaced in the bot — and that the free
 * edition has no seller tiers left.
 */
class TierLimitsTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\WalksBot;

    private Nutgram $fakeBot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBot = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fakeBot);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function seller(array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'slug' => 'acme', 'name' => 'Acme', 'type' => 'seller', 'currency' => 'IRT',
            'bot_token' => 'tok', 'status' => 'active',
            'branding' => ['admin_ids' => [777]],
        ], $attrs));
    }

    // ── the free edition has no tiers ───────────────────────────────────

    public function test_there_is_no_tier_gating_left_on_the_tenant(): void
    {
        foreach (['tierLimits', 'tierLimit', 'tierAllows', 'resellerBlockReason', 'withinPanelLimit'] as $method) {
            $this->assertFalse(method_exists(Tenant::class, $method), $method);
        }
    }

    public function test_a_basic_seller_can_add_a_second_panel(): void
    {
        $t = $this->seller();
        Panel::create(['tenant_id' => $t->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://x', 'token' => 't', 'status' => 'active', 'audience' => 'all']);

        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 777]);

        $this->tap($t, 'panelnew', 777);

        $this->assertStringNotContainsString('ارتقا', $this->everything());
        $this->assertStringContainsString('نوع پنل', $this->screenText());
    }

    public function test_the_tier_screen_callback_is_gone(): void
    {
        $this->assertStringNotContainsString("'admin:plan'", file_get_contents(base_path('app/Bot/BotHandlers.php')));
        $this->assertFalse(method_exists(AdminHubScreen::class, 'plan'));
    }

    // ── the reseller-facing screen ──────────────────────────────────────

    public function test_reseller_screen_shows_the_n_tier_with_no_debt_headroom(): void
    {
        $t = $this->seller();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 42, 'first_name' => 'R']);
        $r = Reseller::create([
            'parent_tenant_id' => $t->id, 'bot_user_id' => $u->id, 'status' => 'active',
            'tier' => 'normal', 'credit' => 500000, 'discount_percent' => 15,
        ]);

        $text = ResellerInfo::resellerText($r);

        $this->assertStringContainsString('عادی (N)', $text);
        $this->assertStringContainsString('💳 اعتبار فعلی: 500,000', $text);
        $this->assertStringContainsString('🟢 قابل استفاده تا سقف: 500,000', $text, 'floor is 0 for N');
        $this->assertStringContainsString('فقط در سطح پیشرفته', $text, 'names what N2 would add');
        $this->assertStringContainsString('15٪', $text);
    }

    public function test_reseller_screen_shows_n2_debt_ceiling_in_the_spendable_figure(): void
    {
        $t = $this->seller();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 43, 'first_name' => 'R2']);
        $r = Reseller::create([
            'parent_tenant_id' => $t->id, 'bot_user_id' => $u->id, 'status' => 'active',
            'tier' => 'advanced', 'credit' => -100000, 'credit_ceiling' => 300000,
            'monthly_min' => 1000000, 'discount_percent' => 20, 'expires_at' => now()->addDays(30),
        ]);

        $text = ResellerInfo::resellerText($r);

        $this->assertStringContainsString('پیشرفته (N2)', $text);
        // Already 100k in debt against a 300k ceiling → 200k left to spend.
        $this->assertStringContainsString('🟢 قابل استفاده تا سقف: 200,000', $text);
        $this->assertStringContainsString('🧾 سقف بدهی مجاز: 300,000', $text);
        $this->assertStringContainsString('🎯 کف خرید ماهانه: 1,000,000', $text);
    }

    public function test_reseller_screen_warns_when_no_credit_is_left_to_spend(): void
    {
        $t = $this->seller();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 44]);
        $r = Reseller::create([
            'parent_tenant_id' => $t->id, 'bot_user_id' => $u->id, 'status' => 'active',
            'tier' => 'normal', 'credit' => 0, 'discount_percent' => 10,
        ]);

        $this->assertStringContainsString('اعتبار قابل استفاده شما تمام شده', ResellerInfo::resellerText($r));
    }
}
