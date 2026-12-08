<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Kernel\BotContext;
use App\Bot\Screens\ResellerSelfScreen;
use App\Models\BotUser;
use App\Models\Panel;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\MainMenuLayout;
use App\Support\ResellerApplications;
use App\Support\ResellerProgram;
use App\Support\Switches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «⚙️ تنظیمات نمایندگی» — the programme's settings in one place, and «➕ افزودن نماینده».
 */
class ResellerSettingsHubTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 999;

    private const CUSTOMER = 4242;

    private function tenant(string $plan = 'pro'): Tenant
    {
        $tenant = Tenant::create([
            'type' => 'seller', 'name' => 'Shop', 'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token', 'status' => 'active', 'currency' => 'IRT',
            'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'O']);

        return $tenant;
    }

    /** Every form question off: «📝 ثبت درخواست» files on the tap, as it did before the form existed. */
    private function withoutForm(Tenant $tenant): void
    {
        ResellerApplications::questions($tenant)->each->update(['is_active' => false]);
    }

    private function customer(Tenant $tenant, int $id = self::CUSTOMER): BotUser
    {
        return BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => $id, 'first_name' => 'Cust']);
    }

    /** @param  array<string,mixed>  $payload */
    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        // The global middleware — where a forwarded message is captured — is attached by preflight(),
        // which processUpdate() alone skips.
        (new ReflectionMethod(Nutgram::class, 'preflight'))->invoke($bot);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        return $this->send($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    /** @param  array<string,mixed>  $extra */
    private function say(Tenant $tenant, string $text, array $extra = [], int $from = self::OWNER): string
    {
        return $this->send($tenant, ['message' => array_merge([
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ], $extra)]);
    }

    public function test_the_empty_list_is_no_longer_a_dead_end(): void
    {
        $out = $this->tap($this->tenant(), 'admin:resellers');

        $this->assertStringContainsString('هنوز نماینده‌ای ندارید', $out);
        $this->assertStringContainsString('"callback_data":"rshadd"', $out);
        $this->assertStringContainsString('"callback_data":"rshub"', $out);
    }

    public function test_the_hub_flips_the_applications_switch_the_account_screen_reads(): void
    {
        $tenant = $this->tenant();

        $out = $this->tap($tenant, 'rshub');
        $this->assertStringContainsString('تنظیمات نمایندگی', $out);
        $this->assertStringContainsString('🟢 پذیرش درخواست نمایندگی', $out);

        $this->assertStringContainsString('🔴 پذیرش درخواست نمایندگی', $this->tap($tenant, 'rshapps'));
        $this->assertTrue(ResellerApplications::closed($tenant->fresh()));

        // …which is the state the customer's application screen reads.
        $this->customer($tenant);
        $this->assertStringContainsString('غیرفعال است', $this->tap($tenant->fresh(), 'reseller:menu', self::CUSTOMER));
    }

    public function test_defaults_are_typed_step_by_step_and_rejected_when_out_of_range(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'rshnum:disc');
        $this->assertStringContainsString('فقط یک عدد', $this->say($tenant, '۹۵'));
        $this->say($tenant, '۲۰');
        $this->assertSame(20, ResellerProgram::forTenant($tenant->fresh())['discount_percent']);

        $this->tap($tenant, 'rshnum:bots');
        $this->say($tenant, '3');
        $this->assertSame(3, ResellerProgram::forTenant($tenant->fresh())['max_bots']);
    }

    public function test_an_approved_application_starts_with_the_shops_defaults(): void
    {
        $tenant = $this->tenant();
        $shown = Panel::create(['tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'A', 'base_url' => 'http://a.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $hidden = Panel::create(['tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'B', 'base_url' => 'http://b.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        ResellerProgram::save($tenant, ['tier' => 'advanced', 'discount_percent' => 25, 'credit_ceiling' => 500000, 'max_bots' => 2]);
        $this->tap($tenant->fresh(), "rshpan:{$hidden->id}");

        $customer = $this->customer($tenant);
        $this->withoutForm($tenant);
        $this->tap($tenant->fresh(), 'reseller:request', self::CUSTOMER);
        $reseller = $customer->fresh()->reseller;
        $this->assertSame('pending', $reseller->status);

        $this->tap($tenant->fresh(), "rapprove:{$reseller->id}");
        $reseller->refresh();

        $this->assertSame('active', $reseller->status);
        $this->assertSame('advanced', $reseller->tier);
        $this->assertSame(25.0, (float) $reseller->discount_percent);
        $this->assertSame(500000, $reseller->credit_ceiling);
        $this->assertSame(2, $reseller->max_bots);
        $this->assertSame([$hidden->id], $reseller->limits['hidden_panels']);
        $this->assertNotContains($shown->id, $reseller->limits['hidden_panels']);
        $this->assertSame('reseller', $customer->fresh()->role);
    }

    public function test_an_untouched_shop_approves_exactly_as_before(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $this->withoutForm($tenant);
        $this->tap($tenant->fresh(), 'reseller:request', self::CUSTOMER);
        $this->tap($tenant->fresh(), 'rapprove:'.$customer->fresh()->reseller->id);

        $reseller = $customer->fresh()->reseller;
        $this->assertSame('normal', $reseller->tier);
        $this->assertSame(15.0, (float) $reseller->discount_percent);
    }

    public function test_adding_a_reseller_by_numeric_id_creates_them_with_the_defaults(): void
    {
        $tenant = $this->tenant();
        $other = $this->tenant();
        $customer = $this->customer($tenant);
        $this->customer($other);   // the same person in another shop must stay untouched
        ResellerProgram::save($tenant, ['discount_percent' => 30]);

        $this->tap($tenant->fresh(), 'rshadd');
        $this->assertStringContainsString('در این ربات نیست', $this->say($tenant, '777'));
        $confirm = $this->say($tenant, (string) self::CUSTOMER);
        $this->assertStringContainsString('rshaddok', $confirm);
        $this->assertNull($customer->fresh()->reseller, 'nothing is created before the confirmation');

        $this->tap($tenant, 'rshaddok');

        $reseller = $customer->fresh()->reseller;
        $this->assertNotNull($reseller);
        $this->assertSame('active', $reseller->status);
        $this->assertSame((int) $tenant->id, (int) $reseller->parent_tenant_id);
        $this->assertSame(30.0, (float) $reseller->discount_percent);
        $this->assertSame(1, Reseller::count(), 'another shop got a reseller');
    }

    public function test_a_second_confirm_tap_for_the_same_person_creates_no_second_reseller(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $this->tap($tenant, 'rshadd');
        $this->say($tenant, (string) self::CUSTOMER);
        $bag = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first()->meta['rshadd_wizard'];

        $this->tap($tenant, 'rshaddok');
        // The double tap's second update, read before the first cleared the wizard bag.
        $owner = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first();
        $owner->update(['meta' => array_merge($owner->meta ?? [], ['rshadd_wizard' => $bag])]);
        $out = $this->tap($tenant, 'rshaddok');

        $this->assertStringContainsString('از قبل نماینده است', $out);
        $this->assertSame(1, Reseller::where('bot_user_id', $customer->id)->count());
        [, $again] = ResellerProgram::enroll($customer->fresh(), $tenant->fresh());
        $this->assertFalse($again, 'enrolling an active reseller is a no-op');
        $this->assertSame(1, Reseller::where('bot_user_id', $customer->id)->count());
    }

    public function test_a_double_tapped_application_files_one_request_not_two(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $this->withoutForm($tenant);

        $this->tap($tenant->fresh(), 'reseller:request', self::CUSTOMER);
        $this->assertSame(1, Reseller::where('bot_user_id', $customer->id)->count());

        // The second worker of a double tap: it loaded the customer BEFORE the first one committed,
        // so its `$user->reseller` still reads null and the early check lets it through.
        $bot = Nutgram::fake();
        $bot->onCallbackQueryData('race', function (Nutgram $bot) use ($tenant, $customer) {
            $context = new BotContext($bot, $tenant);
            $stale = BotUser::find($customer->id)->setRelation('reseller', null);
            (new ReflectionProperty(BotContext::class, 'user'))->setValue($context, $stale);
            app(ResellerSelfScreen::class)->apply($context);
        });
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '2', 'chat_instance' => '1', 'data' => 'race',
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Cust'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => self::CUSTOMER, 'type' => 'private']],
        ]], Update::class));

        $this->assertSame(1, Reseller::where('bot_user_id', $customer->id)->count(), 'one person, one application');
    }

    public function test_adding_a_reseller_from_a_forwarded_message(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);

        $this->tap($tenant, 'rshadd');
        $out = $this->say($tenant, 'سلام', ['forward_origin' => [
            'type' => 'user', 'date' => 999,
            'sender_user' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'Cust'],
        ]]);
        $this->assertStringContainsString('rshaddok', $out);

        $this->tap($tenant, 'rshaddok');
        $this->assertSame('active', $customer->fresh()->reseller?->status);
    }

    public function test_a_hidden_forward_is_refused_and_the_step_stays_armed(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);

        $this->tap($tenant, 'rshadd');
        $out = $this->say($tenant, 'hi', ['forward_origin' => ['type' => 'hidden_user', 'date' => 999, 'sender_user_name' => 'X']]);

        $this->assertStringContainsString('مخفی', $out);
        $this->assertSame('rshaddid', BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::OWNER)->first()->meta['awaiting']);
    }

    public function test_the_intro_and_requirements_are_what_an_applicant_reads(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);

        $this->tap($tenant, 'rshtxtset:intro');
        $this->say($tenant, "همکار ما شوید\nبا سود عالی");
        $this->tap($tenant, 'rshtxtset:req');
        $this->say($tenant, 'حداقل ۱۰ فروش در ماه');

        $page = $this->tap($tenant->fresh(), 'reseller:menu', self::CUSTOMER);
        $this->assertStringContainsString('همکار ما شوید\\nبا سود عالی', $page);
        $this->assertStringContainsString('حداقل ۱۰ فروش در ماه', $page);

        $this->tap($tenant->fresh(), 'rshtxtdel:intro');
        $this->assertStringContainsString('برنامه نمایندگی', $this->tap($tenant->fresh(), 'reseller:menu', self::CUSTOMER));
    }

    public function test_the_reseller_alerts_flip_the_shop_switches(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'rshnt:notify_reseller_credit');
        $this->assertFalse(Switches::enabled($tenant->fresh(), 'notify_reseller_credit'));

        $this->tap($tenant, 'rshnt:bot');   // a crafted key is not a reseller alert
        $this->assertTrue(Switches::enabled($tenant->fresh(), 'bot'));
    }

    public function test_a_customer_cannot_open_or_change_the_programme(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);

        $this->tap($tenant, 'rshtier', self::CUSTOMER);

        $this->assertSame('normal', ResellerProgram::forTenant($tenant->fresh())['tier']);
    }
}
