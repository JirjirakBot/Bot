<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\Screens\ServiceFormScreen;
use App\Jobs\ProvisionAccountJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanField;
use App\Models\Tenant;
use App\Services\Provisioning\ProvisioningService;
use App\Support\FormAnswers;
use App\Support\FormSecrets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;
use App\Models\Category;

/**
 * «🔒 اطلاعات محرمانه»: never at rest in plain text, shown only on the delivery card, gone once the
 * order is delivered or rejected — and an old plain-text password is counted, never printed.
 */
class FormSecretsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 7100;

    private const BUYER = 7200;

    protected function setUp(): void
    {
        parent::setUp();
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

        private function paidOrder(Tenant $tenant, Plan $plan, array $answers): Order
    {
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => BotUser::where('telegram_id', self::BUYER)->value('id'), 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'paid', 'amount' => 500000, 'currency' => 'IRT', 'meta' => ['manual' => true, 'answers' => $answers],
        ]);
        (new ProvisionAccountJob($order->id))->handle(app(ProvisioningService::class));

        return $order->fresh();
    }

    public function test_a_secret_answer_is_sealed_where_it_is_stored_and_withheld_everywhere_but_the_delivery_card(): void
    {
        [, , $email, $code] = $this->shop();
        $screen = app(ServiceFormScreen::class);
        $answers = [$screen->answerRow($email, 'a@b.co'), $screen->answerRow($code, 'Xy 9!42')];

        $this->assertStringNotContainsString('Xy 9!42', json_encode($answers));
        $this->assertSame('Xy 9!42', FormSecrets::open($answers[1]));

        $everywhere = implode("\n", FormAnswers::lines($answers));
        $this->assertStringContainsString('a@b.co', $everywhere);
        $this->assertStringNotContainsString('Xy 9!42', $everywhere);
        $this->assertStringContainsString('فقط روی کارت تحویل', $everywhere);

        $this->assertStringContainsString('Xy 9!42', implode("\n", FormAnswers::lines($answers, reveal: true)));
    }

    public function test_a_secret_keeps_exactly_what_was_typed_within_its_bound(): void
    {
        [, , , $code] = $this->shop();

        // Inner spaces and symbols are part of a password; only the edges are trimmed.
        $this->assertSame(['a b!#<x>', null], $code->validate('  a b!#<x>  '));
        $this->assertNotNull($code->validate(str_repeat('x', 121))[1]);
    }

            public function test_password_shaped_questions_are_recognised_and_the_email_password_is_called_out(): void
    {
        $this->assertTrue(PlanField::asksForEmailPassword('رمز ایمیل'));
        $this->assertTrue(PlanField::asksForEmailPassword('Gmail password'));
        $this->assertFalse(PlanField::asksForEmailPassword('ایمیل حساب ChatGPT'));
        $this->assertTrue(PlanField::soundsSecret('رمز حساب'));
        $this->assertFalse(PlanField::soundsSecret('نام کاربری تلگرام'));
    }

    public function test_the_legacy_audit_counts_plain_passwords_without_printing_them(): void
    {
        [$tenant, $plan] = $this->shop();
        Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => BotUser::where('telegram_id', self::BUYER)->value('id'), 'plan_id' => $plan->id,
            'type' => 'new', 'status' => 'active', 'amount' => 500000, 'currency' => 'IRT',
            'meta' => ['answers' => [
                ['key' => 'e', 'label' => 'ایمیل حساب', 'type' => 'email', 'value' => 'old@x.co'],
                ['key' => 'p', 'label' => 'رمز ایمیل', 'type' => 'text', 'value' => 'PlainOldPass1'],
            ]],
        ]);

        Artisan::call('bot:form-secrets-audit');
        $out = Artisan::output();

        $this->assertStringContainsString('رمز ایمیل', $out);
        $this->assertStringNotContainsString('PlainOldPass1', $out);
        $this->assertStringNotContainsString('old@x.co', $out);
        // Read-only: still there.
        $this->assertSame('PlainOldPass1', Order::first()->meta['answers'][1]['value']);
    }

    /** @return array{0:Tenant, 1:Plan, 2:PlanField, 3:PlanField} */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'fs'.random_int(1, 99999), 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:FS', 'bot_username' => 'fsbot', 'branding' => ['name' => 'S', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Ali']);
        $category = Category::create(['tenant_id' => $tenant->id, 'name' => 'AI', 'is_visible' => true, 'kind' => 'product']);
        $plan = Plan::create([
            'tenant_id' => $tenant->id, 'category_id' => $category->id, 'name' => 'Plus', 'duration_days' => 30,
            'price_retail' => 500000, 'is_active' => true, 'is_manual' => true, 'visibility' => 'public', 'kind' => 'product',
        ]);
        $email = PlanField::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'key' => 'email', 'label' => 'ایمیل حساب', 'type' => PlanField::EMAIL, 'is_required' => true, 'sort_order' => 1]);
        $code = PlanField::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'key' => 'code', 'label' => 'کد ورود یک‌بارمصرف', 'type' => PlanField::SECRET, 'is_required' => true, 'sort_order' => 2]);

        return [$tenant, $plan, $email, $code];
    }}
