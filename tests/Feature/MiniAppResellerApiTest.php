<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\ResellerApplicationQuestion;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\MainMenuLayout;
use App\Support\ResellerApplications;
use App\Support\ResellerProgram;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The mini app's reseller pages and panel seats.
 *
 * What these tests pin is that the web door is the bot's door: the same eligibility, the same form
 * rules, the same filing, the same conversation, the same seat order — and that nothing here debits a
 * wallet or confirms a payment on its own.
 */
class MiniAppResellerApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:RESELLER_V2';

    private const OWNER = 999;

    private const CUSTOMER = 4242;

    private const OTHER = 4343;

    private Nutgram $outbox;

    private Tenant $tenant;

    private BotUser $user;

    private BotUser $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = Nutgram::fake();
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => $this->outbox);

        $this->tenant = Tenant::create([
            'type' => 'seller', 'name' => 'Shop', 'slug' => 'rs', 'bot_token' => self::TOKEN, 'bot_username' => 'rsbot',
            'status' => 'active', 'currency' => 'IRT',
            'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        $this->user = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust']);
        $this->other = BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OTHER, 'first_name' => 'Other']);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function initData(int $telegramId = self::CUSTOMER): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AArs',
            'user' => json_encode(['id' => $telegramId, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function api(string $path, array $body = [], int $as = self::CUSTOMER)
    {
        return $this->postJson("/app/{$this->tenant->slug}/api/{$path}", ['initData' => $this->initData($as)] + $body);
    }

    private function outboxText(): string
    {
        $out = '';
        foreach ($this->outbox->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function questionId(string $key): int
    {
        return (int) ResellerApplications::questions($this->tenant)->firstWhere('key', $key)->id;
    }

    /** The default form answered as somebody who already sells. */
    private function answers(): array
    {
        return [
            $this->questionId('experience') => 2,
            $this->questionId('daily') => 1,
            $this->questionId('channel') => 0,
            $this->questionId('skill') => 'کامل',
            $this->questionId('link') => 't.me/mychannel',
        ];
    }

    private function apply(array $answers = []): TestResponse
    {
        return $this->api('resellerApply', ['answers' => $answers ?: $this->answers()]);
    }

    // ── the standing ────────────────────────────────────────────────────

    public function test_a_shop_taking_applications_offers_the_form_and_the_intro(): void
    {
        $state = $this->api('reseller')->assertOk()->json();

        $this->assertSame('can_apply', $state['state']);
        $this->assertTrue($state['offered']);
        $this->assertTrue($state['canApply']);
        $this->assertNull($state['blocker']);
        $this->assertSame(['experience', 'daily', 'channel', 'skill', 'link', 'note'], array_column($state['questions'], 'key'), 'the switched-off phone question is not on the form');
        $this->assertSame(['🆕 نه، اولین بارمه', '🔁 قبلاً فروخته‌ام', '🟢 الان دارم می‌فروشم'], $state['questions'][0]['options']);
        $this->assertTrue($state['questions'][0]['required']);
        $this->assertFalse($state['needsPhone']);
        $this->assertSame('https://t.me/rsbot?start=menu_reseller', $state['botLink']);
    }

    public function test_the_section_is_not_offered_when_the_shop_hides_it_is_a_sub_bot_or_has_no_resellers_tier(): void
    {
        ResellerApplications::setClosed($this->tenant, true);
        $this->assertSame('not_offered', $this->api('reseller')->assertOk()->json('state'));
        $this->api('resellerApply', ['answers' => $this->answers()])->assertStatus(403)->assertJson(['code' => 'off', 'error' => 'این بخش در حال حاضر غیرفعال است.']);
        $this->assertSame(0, ResellerApplication::count());
    }

    public function test_an_unmet_gate_and_a_standing_refusal_are_told_and_enforced(): void
    {
        ResellerProgram::save($this->tenant, ['gate_orders' => 1]);

        $state = $this->api('reseller')->assertOk()->json();
        $this->assertFalse($state['canApply']);
        $this->assertSame('ineligible', $state['blocker']['code']);
        $this->assertStringContainsString('حداقل ۱ خرید', $state['blocker']['text']);
        $this->apply()->assertStatus(422)->assertJson(['code' => 'ineligible', 'error' => 'هنوز شرایط ثبت درخواست را ندارید.']);
        $this->assertSame(0, ResellerApplication::count(), 'nothing is filed');

        ResellerProgram::save($this->tenant, ['gate_orders' => 0]);
        ResellerApplication::create([
            'tenant_id' => $this->tenant->id, 'bot_user_id' => $this->user->id, 'status' => ResellerApplication::REJECTED,
            'reject_reason' => 'فعلاً نیاز نداریم', 'reapply_after' => now()->addDays(5),
        ]);
        $blocked = $this->api('reseller')->assertOk()->json();
        $this->assertSame('blocked', $blocked['blocker']['code']);
        $this->assertStringContainsString('فعلاً نیاز نداریم', $blocked['blocker']['text']);
        $this->apply()->assertStatus(422)->assertJson(['code' => 'blocked', 'error' => 'فعلاً امکان ثبت درخواست دوباره ندارید.']);
    }

    // ── applying ────────────────────────────────────────────────────────

    public function test_applying_files_the_application_opens_the_conversation_and_tells_the_owner(): void
    {
        $response = $this->apply()->assertOk()->json();

        $app = ResellerApplication::firstOrFail();
        $reseller = $this->user->fresh()->reseller;
        $this->assertSame('pending', $reseller->status);
        $this->assertSame((int) $reseller->id, (int) $app->reseller_id);
        $answers = collect($app->answerList())->pluck('a', 'key');
        $this->assertSame('🟢 الان دارم می‌فروشم', $answers['experience']);
        $this->assertSame('۵ تا ۲۰', $answers['daily']);
        $this->assertSame('کامل', $answers['skill'], 'a choice may be answered by its text as well as its index');
        $this->assertSame('t.me/mychannel', $answers['link']);
        $this->assertNull($answers['note'], 'an optional question left alone is skipped');

        $ticket = Ticket::findOrFail($app->ticket_id);
        $this->assertStringContainsString('t.me/mychannel', (string) $ticket->messages()->first()->body);
        $this->assertSame('pending', $response['state']);
        $this->assertSame((int) $ticket->id, $response['chat']['ticketId']);
        $this->assertStringContainsString('درخواست نمایندگی جدید', $this->outboxText(), 'the admins get the application card');
    }

    public function test_daily_sales_are_not_asked_of_somebody_selling_for_the_first_time(): void
    {
        $answers = $this->answers();
        $answers[$this->questionId('experience')] = 0;
        unset($answers[$this->questionId('daily')]);

        $this->apply($answers)->assertOk();

        $this->assertNotContains('daily', array_column(ResellerApplication::firstOrFail()->answerList(), 'key'));
    }

    public function test_a_required_question_a_wrong_option_and_a_list_where_text_belongs_are_refused_and_file_nothing(): void
    {
        $answers = $this->answers();
        unset($answers[$this->questionId('skill')]);
        $this->apply($answers)->assertStatus(422)->assertJson([
            'code' => 'required', 'error' => 'جواب این سؤال لازم است.', 'question' => $this->questionId('skill'),
        ]);

        $answers = $this->answers();
        $answers[$this->questionId('channel')] = 9;
        $this->apply($answers)->assertStatus(422)->assertJson(['code' => 'bad_option', 'error' => 'این گزینه دیگر وجود ندارد.']);

        $answers = $this->answers();
        $answers[$this->questionId('skill')] = ['کامل'];
        $this->apply($answers)->assertStatus(422)->assertJson(['code' => 'bad_option']);

        $this->api('resellerApply', ['answers' => 'nope'])->assertStatus(422)->assertJson(['code' => 'required']);
        $this->assertSame(0, ResellerApplication::count());
        $this->assertSame(0, Reseller::count());
    }

    public function test_a_typed_answer_is_cleaned_and_clipped_as_the_bot_does(): void
    {
        $answers = $this->answers();
        $answers[$this->questionId('note')] = str_repeat('ب', 900);

        $this->apply($answers)->assertOk();

        $note = collect(ResellerApplication::firstOrFail()->answerList())->firstWhere('key', 'note')['a'];
        $this->assertSame(ResellerApplications::ANSWER_MAX, mb_strlen($note));
    }

    public function test_a_double_tap_files_once_and_the_second_answers_with_where_things_stand(): void
    {
        $this->apply()->assertOk();

        $second = $this->apply()->assertStatus(409)->assertJson(['code' => 'exists', 'error' => 'شما قبلاً درخواست داده‌اید.']);

        $this->assertSame('pending', $second->json('state'));
        $this->assertSame(1, ResellerApplication::count());
        $this->assertSame(1, Reseller::count());
    }

    public function test_a_busy_lock_answers_429_and_files_nothing(): void
    {
        $lock = Cache::lock('miniapp:reseller:'.$this->user->id, 15);
        $this->assertTrue($lock->get());

        $this->apply()->assertStatus(429)->assertJson(['error' => 'درخواست قبلی شما در حال انجام است.']);
        $this->assertSame(0, ResellerApplication::count());
        $lock->release();
    }

    public function test_a_required_phone_question_is_answered_from_the_number_on_file_or_sends_them_to_the_bot(): void
    {
        $this->questionId('phone');   // the form is seeded the first time anybody looks
        ResellerApplicationQuestion::where('tenant_id', $this->tenant->id)->where('key', 'phone')
            ->update(['is_active' => true, 'is_required' => true]);

        $state = $this->api('reseller')->assertOk()->json();
        $this->assertTrue($state['needsPhone']);
        $this->assertFalse($state['phoneOnFile']);
        $this->assertNull($state['phoneNumber'], 'no number on file, none shown');

        $answers = $this->answers();
        $this->apply($answers)->assertStatus(422)->assertJson([
            'code' => 'needs_phone', 'question' => $this->questionId('phone'), 'botLink' => 'https://t.me/rsbot?start=menu_reseller',
        ]);
        $this->assertSame(0, ResellerApplication::count());

        $this->user->update(['phone' => '+989121234567']);
        $this->apply($answers)->assertOk();
        $this->assertSame('+989121234567', collect(ResellerApplication::firstOrFail()->answerList())->firstWhere('key', 'phone')['a']);
    }

    public function test_the_shops_number_gate_for_applications_is_enforced(): void
    {
        $this->tenant->update([
            'switches' => ['require_phone' => true],
            'branding' => array_merge($this->tenant->branding, ['phone_gate' => ['reseller']]),
        ]);

        $refused = $this->apply()->assertStatus(403)->assertJson(['code' => 'phone']);

        $this->assertNotEmpty($refused->json('phone'));
        $this->assertSame(0, ResellerApplication::count());
    }

    // ── withdrawing and talking to the owner ────────────────────────────

    public function test_withdrawing_takes_it_back_closes_the_file_tells_the_owner_and_frees_them_to_apply_again(): void
    {
        $this->apply()->assertOk();

        $done = $this->api('resellerWithdraw')->assertOk()->json();

        $app = ResellerApplication::firstOrFail();
        $this->assertSame(ResellerApplication::WITHDRAWN, $app->status);
        $this->assertNull($this->user->fresh()->reseller);
        $this->assertSame('closed', Ticket::findOrFail($app->ticket_id)->status);
        $this->assertSame('can_apply', $done['state']);
        $this->assertStringContainsString('پس گرفت', $this->outboxText());

        $this->apply()->assertOk();
        $this->assertSame(2, ResellerApplication::count());
    }

    public function test_withdrawing_with_nothing_pending_is_a_409_and_never_touches_someone_elses_application(): void
    {
        $this->api('resellerWithdraw')->assertStatus(409)->assertJson(['code' => 'none_pending', 'error' => 'درخواست در انتظاری ندارید.']);

        $this->apply()->assertOk();
        $this->api('resellerWithdraw', ['id' => ResellerApplication::first()->id], self::OTHER)->assertStatus(409);

        $this->assertSame(ResellerApplication::PENDING, ResellerApplication::firstOrFail()->status, 'another customer cannot withdraw it');
        $this->assertSame('pending', $this->user->fresh()->reseller->status);
    }

    public function test_a_message_to_the_owner_lands_in_the_application_ticket_even_with_the_ticket_queue_off(): void
    {
        $this->tenant->update(['switches' => ['support_tickets' => false]]);
        $this->apply()->assertOk();
        $app = ResellerApplication::firstOrFail();

        $sent = $this->api('resellerMessage', ['text' => '  من دو سال سابقهٔ فروش دارم  '])->assertOk()->json();

        $this->assertSame((int) $app->ticket_id, $sent['ticketId']);
        $message = Ticket::findOrFail($app->ticket_id)->messages()->get()->firstWhere('body', 'من دو سال سابقهٔ فروش دارم');
        $this->assertNotNull($message, 'the trimmed text is in the thread');
        $this->assertSame('user', $message->sender);
        $this->assertStringContainsString('من دو سال سابقهٔ فروش دارم', $this->outboxText(), 'the admins are told');
        // The ordinary ticket endpoint still reads the thread.
        $this->api('ticket', ['id' => $app->ticket_id])->assertOk();
    }

    public function test_a_message_needs_text_a_pending_application_and_the_applicants_own(): void
    {
        $this->api('resellerMessage', ['text' => 'سلام'])->assertStatus(409)->assertJson(['code' => 'none_pending']);

        $this->apply()->assertOk();
        $this->api('resellerMessage', ['text' => '   '])->assertStatus(422)->assertJson(['code' => 'empty']);
        $this->api('resellerMessage', ['text' => str_repeat('x', 2001)])->assertStatus(422)->assertJson(['code' => 'too_long']);
        $this->api('resellerMessage', ['text' => 'سلام'], self::OTHER)->assertStatus(409);

        $app = ResellerApplication::firstOrFail();
        $this->assertSame(1, Ticket::findOrFail($app->ticket_id)->messages()->count(), 'only the application answers are in it');
    }

    public function test_a_decided_application_has_no_conversation_to_write_in(): void
    {
        $this->apply()->assertOk();
        ResellerApplications::withdraw(ResellerApplication::firstOrFail());

        $this->api('resellerMessage', ['text' => 'سلام'])->assertStatus(409)->assertJson(['code' => 'none_pending']);
    }

    // ── an approved reseller ────────────────────────────────────────────

    private function approve(array $attrs = []): Reseller
    {
        $reseller = Reseller::create(array_merge([
            'bot_user_id' => $this->user->id, 'parent_tenant_id' => $this->tenant->id,
            'tier' => 'advanced', 'status' => 'active', 'credit' => 300000, 'credit_ceiling' => 1000000,
            'discount_percent' => 12.5, 'max_bots' => 2, 'monthly_min' => 500000, 'expires_at' => now()->addDays(20),
        ], $attrs));

        return $reseller->fresh();
    }

    public function test_an_approved_reseller_sees_credit_level_limits_discount_and_sub_bots(): void
    {
        $reseller = $this->approve();
        Tenant::create([
            'slug' => 'kid', 'name' => 'Kid', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id, 'reseller_id' => $reseller->id,
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => '9:KID', 'bot_username' => 'kidbot', 'branding' => [],
        ]);

        $state = $this->api('reseller')->assertOk()->json();

        $this->assertSame('approved', $state['state']);
        $this->assertSame(300000, $state['credit']);
        $this->assertSame(1300000, $state['spendable'], 'credit down to the N2 debt ceiling is spendable');
        $this->assertSame('advanced', $state['tier']['code']);
        $this->assertSame(1000000, $state['creditCeiling']);
        $this->assertSame('12.5٪', $state['discount']['label']);
        $this->assertTrue($state['trading']);
        $this->assertFalse($state['expired']);
        $this->assertSame(500000, $state['monthlyMin']);
        $this->assertTrue($state['subBots']['offered']);
        $this->assertSame(1, $state['subBots']['count']);
        $this->assertSame(2, $state['subBots']['max']);
        $this->assertTrue($state['subBots']['canAdd']);
        $this->assertSame('kidbot', $state['subBots']['bots'][0]['username']);
        $this->assertTrue($state['canTopUp']);
        $this->assertNotEmpty($state['capabilities']);
        $this->assertSame(50000, $state['creditMin']);
    }

    public function test_a_lapsed_reseller_is_told_they_are_not_trading_and_a_switched_off_one_is_inactive(): void
    {
        $this->approve(['expires_at' => now()->subDay()]);
        $lapsed = $this->api('reseller')->assertOk()->json();
        $this->assertTrue($lapsed['expired']);
        $this->assertFalse($lapsed['trading']);
        $this->assertNull($lapsed['priceLevel']);

        Reseller::query()->update(['status' => 'suspended']);
        $off = $this->api('reseller')->assertOk()->json();
        $this->assertSame('inactive', $off['state']);
        $this->assertSame('نمایندگی شما غیرفعال است.', $off['text']);
    }

    public function test_a_pending_applicant_sees_the_conversation_and_whether_the_owner_answered(): void
    {
        $this->apply()->assertOk();
        $pending = $this->api('reseller')->assertOk()->json();
        $this->assertSame('pending', $pending['state']);
        $this->assertFalse($pending['chat']['adminReplied']);

        Ticket::firstOrFail()->post('admin', 'سؤال دارم');
        $this->assertTrue($this->api('reseller')->assertOk()->json('chat.adminReplied'));
    }

    public function test_reseller_credit_is_handed_to_the_bot_and_no_order_or_payment_is_made(): void
    {
        $this->approve();
        app(WalletService::class)->credit($this->user, 900000, 'topup', 'seed');
        $before = WalletTransaction::count();

        $handoff = $this->api('resellerCreditOrder', ['amount' => '۲۰۰۰۰۰'])->assertOk()->json();

        $this->assertTrue($handoff['handoff']);
        $this->assertSame(200000, $handoff['amount']);
        $this->assertSame('https://t.me/rsbot?start=menu_reseller', $handoff['botLink']);
        $this->assertSame(0, Order::count(), 'the wallet cannot pay reseller credit (BuyScreen::pay), so no order is minted');
        $this->assertSame(0, Payment::count());
        $this->assertSame(900000, (int) $this->user->fresh()->wallet_balance);
        $this->assertSame($before, WalletTransaction::count());
        $this->assertSame(300000, (int) Reseller::firstOrFail()->credit);
    }

    public function test_reseller_credit_refuses_a_bad_amount_a_non_reseller_and_a_pending_applicant(): void
    {
        $this->api('resellerCreditOrder', ['amount' => 200000])->assertStatus(404)->assertJson(['code' => 'no_reseller', 'error' => 'نمایندگی فعالی برای شما پیدا نشد.']);

        $this->apply()->assertOk();
        $this->api('resellerCreditOrder', ['amount' => 200000])->assertStatus(404)->assertJson(['code' => 'no_reseller']);

        Reseller::query()->update(['status' => 'active']);
        foreach ([49999, 1000000001, 'abc', -5, null, [1]] as $bad) {
            $this->api('resellerCreditOrder', ['amount' => $bad])->assertStatus(422)->assertJson(['code' => 'amount', 'creditMin' => 50000]);
        }
        $this->api('resellerCreditOrder', ['amount' => 50000])->assertOk();
        $this->assertSame(0, Order::count());
    }

    public function test_a_resellers_sub_bot_has_no_credit_top_up(): void
    {
        $reseller = $this->approve();
        $kid = Tenant::create([
            'slug' => 'kid2', 'name' => 'Kid', 'type' => 'reseller', 'parent_tenant_id' => $this->tenant->id, 'reseller_id' => $reseller->id,
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => '9:KID2', 'bot_username' => 'kid2bot', 'branding' => [],
        ]);
        $kidUser = BotUser::create(['tenant_id' => $kid->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'S']);
        $params = ['auth_date' => (string) time(), 'query_id' => 'AAk', 'user' => json_encode(['id' => self::CUSTOMER, 'first_name' => 'T'])];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), hash_hmac('sha256', '9:KID2', 'WebAppData', true));
        $initData = http_build_query($params);

        $this->assertNotNull($kidUser);
        $this->postJson('/app/kid2/api/resellerCreditOrder', ['initData' => $initData, 'amount' => 200000])->assertStatus(404);
        $this->assertSame('not_offered', $this->postJson('/app/kid2/api/reseller', ['initData' => $initData])->assertOk()->json('state'));
    }

                                                                    }
