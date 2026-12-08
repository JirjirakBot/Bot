<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Bot\BotHandlers;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\ResellerApplication;
use App\Models\ResellerApplicationQuestion;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Support\ResellerApplications;
use App\Support\ResellerProgram;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A reseller application as a file: the shop's form, a conversation with the applicant, and a
 * decision with a reason and a way back («طرف درخواست میفرسته… هیچ کجا امکان تعامل باهاش رو ندارم»).
 */
class ResellerApplicationTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 999;

    private const CUSTOMER = 4242;

    /** Where AdminNotifier's alerts go: the shop's admins, through TelegramSender. */
    private Nutgram $outbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = Nutgram::fake();
        TelegramSender::flushBots();
        BotFactory::fakeUsing(fn () => $this->outbox);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function tenant(): Tenant
    {
        $tenant = Tenant::create([
            'type' => 'seller', 'name' => 'Shop', 'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token', 'status' => 'active', 'currency' => 'IRT',
            'branding' => ['admin_ids' => [self::OWNER]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'O']);

        return $tenant;
    }

    private function customer(Tenant $tenant, array $attrs = []): BotUser
    {
        return BotUser::create(array_merge(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Cust'], $attrs));
    }

    /** @param  array<string,mixed>  $payload */
    private function send(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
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
        return $this->send($tenant->fresh(), ['callback_query' => [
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
    private function say(Tenant $tenant, string $text, int $from = self::OWNER, array $extra = []): string
    {
        return $this->send($tenant->fresh(), ['message' => array_merge([
            'message_id' => 2, 'date' => 1000, 'text' => $text,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
        ], $extra)]);
    }

    private function shareContact(Tenant $tenant, string $phone): string
    {
        return $this->send($tenant->fresh(), ['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'A'],
            'contact' => ['phone_number' => $phone, 'first_name' => 'A', 'user_id' => self::CUSTOMER],
        ]]);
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

    private function question(Tenant $tenant, string $key): ResellerApplicationQuestion
    {
        return ResellerApplications::questions($tenant)->firstWhere('key', $key);
    }

    /** Walks the default form as somebody who already sells, and files it. */
    private function apply(Tenant $tenant): ResellerApplication
    {
        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->tap($tenant, 'rappopt:0:2', self::CUSTOMER);   // الان دارم می‌فروشم
        $this->tap($tenant, 'rappopt:1:1', self::CUSTOMER);   // ۵ تا ۲۰
        $this->tap($tenant, 'rappopt:2:0', self::CUSTOMER);   // کانال تلگرام
        $this->tap($tenant, 'rappopt:3:2', self::CUSTOMER);   // کامل
        $this->say($tenant, 't.me/mychannel', self::CUSTOMER);
        $this->tap($tenant, 'rappskip:5', self::CUSTOMER);    // positions count the questions that are on — phone is off, so the note is 5
        $this->tap($tenant, 'rappsend', self::CUSTOMER);

        return ResellerApplication::latest('id')->firstOrFail();
    }

    // ── the form ────────────────────────────────────────────────────────

    public function test_a_shop_starts_with_the_built_in_form_and_the_phone_question_off(): void
    {
        $tenant = $this->tenant();
        $questions = ResellerApplications::questions($tenant);

        $this->assertSame(['experience', 'daily', 'channel', 'skill', 'link', 'phone', 'note'], $questions->pluck('key')->all());
        $this->assertFalse($questions->firstWhere('key', 'phone')->is_active, 'the owner decided: the phone question is off until a shop turns it on');
        $this->assertTrue(ResellerProgram::forTenant($tenant->fresh())['form_seeded']);

        // Deleting every question leaves an empty form — the defaults do not come back.
        ResellerApplicationQuestion::where('tenant_id', $tenant->id)->delete();
        $this->assertCount(0, ResellerApplications::questions($tenant->fresh()));
    }

    public function test_the_form_is_asked_one_question_at_a_time_and_files_an_application_with_a_ticket(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);

        $first = $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->assertStringContainsString('سابقهٔ فروش', $first);
        $this->assertStringContainsString('rappopt:0:0', $first);
        $this->assertNull($customer->fresh()->reseller, 'nothing is filed before the form is sent');

        $app = $this->apply($tenant);

        $reseller = $customer->fresh()->reseller;
        $this->assertSame('pending', $reseller->status);
        $this->assertSame((int) $reseller->id, (int) $app->reseller_id);
        $this->assertSame(ResellerApplication::PENDING, $app->status);
        $answers = collect($app->answerList())->pluck('a', 'key');
        $this->assertSame('🟢 الان دارم می‌فروشم', $answers['experience']);
        $this->assertSame('۵ تا ۲۰', $answers['daily']);
        $this->assertSame('t.me/mychannel', $answers['link']);
        $this->assertNull($answers['note'], 'skipped');
        $this->assertArrayNotHasKey('phone', $answers->all(), 'a switched-off question is not asked');

        $ticket = Ticket::findOrFail($app->ticket_id);
        $this->assertSame((int) $app->id, (int) $ticket->meta[ResellerApplications::TICKET_KEY]);
        $this->assertStringContainsString('t.me/mychannel', (string) $ticket->messages()->first()->body);

        // The owner's alert carries the answers, who they are in the shop, and the four ways forward.
        $alert = $this->outboxText();
        $this->assertStringContainsString('درخواست نمایندگی جدید', $alert);
        $this->assertStringContainsString('الان دارم می‌فروشم', $alert);
        $this->assertStringContainsString('هنوز خریدی نداشته', $alert);
        $this->assertStringContainsString("rappok:{$app->id}", $alert);
        $this->assertStringContainsString("rapprej:{$app->id}", $alert);
        $this->assertStringContainsString("rapptr:{$app->id}", $alert);
        $this->assertStringContainsString("aticket:{$ticket->id}", $alert);
    }

    public function test_daily_sales_are_not_asked_of_somebody_selling_for_the_first_time(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);

        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $next = $this->tap($tenant, 'rappopt:0:0', self::CUSTOMER);   // اولین بارمه

        $this->assertStringNotContainsString('روزی چند فروش', $next);
        $this->assertStringContainsString('کجا می‌فروشید', $next);
        $this->assertStringContainsString('rappopt:2:0', $next, 'position 1 (daily) was passed over');
    }

    public function test_a_button_question_refuses_a_typed_answer_and_stays_on_the_question(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);

        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $out = $this->say($tenant, 'بله', self::CUSTOMER);

        $this->assertStringContainsString('یکی از دکمه‌های', $out);
        $this->assertSame(0, $customer->fresh()->meta['resapp_wizard']['q_pos']);
    }

    public function test_a_stale_button_from_an_earlier_question_does_not_answer_the_current_one(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);

        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->tap($tenant, 'rappopt:0:2', self::CUSTOMER);
        $this->tap($tenant, 'rappopt:0:1', self::CUSTOMER);   // the first question's button, again

        $wizard = $customer->fresh()->meta['resapp_wizard'];
        $this->assertSame(1, $wizard['q_pos']);
        $this->assertSame(2, $wizard['answers'][(string) $this->question($tenant, 'experience')->id]['o']);
    }

    public function test_going_back_a_question_lets_it_be_answered_again(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);

        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->tap($tenant, 'rappopt:0:2', self::CUSTOMER);
        $back = $this->tap($tenant, 'rappprev', self::CUSTOMER);

        $this->assertStringContainsString('سابقهٔ فروش', $back);
        $this->assertSame(0, $customer->fresh()->meta['resapp_wizard']['q_pos']);
    }

    public function test_the_phone_question_takes_the_contact_button_and_is_skipped_when_the_shop_has_the_number(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        ResellerApplications::questions($tenant)->each(fn ($q) => $q->update(['is_active' => $q->key === 'phone', 'is_required' => true]));

        $ask = $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->assertStringContainsString('request_contact', $ask);

        $this->shareContact($tenant, '+989121234567');
        $this->assertSame('+989121234567', $customer->fresh()->phone);
        $review = $this->tap($tenant, 'rappsend', self::CUSTOMER);
        $this->assertStringNotContainsString('request_contact', $review);
        $this->assertSame('+989121234567', collect(ResellerApplication::firstOrFail()->answerList())->firstWhere('key', 'phone')['a']);

        // Somebody the shop already has a number for is not asked at all.
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5151, 'first_name' => 'B', 'phone' => '09120000000']);
        $out = $this->tap($tenant, 'reseller:request', 5151);
        $this->assertStringNotContainsString('request_contact', $out);
        $this->assertStringContainsString('rappsend', $out, 'straight to the review');
        $this->assertSame('09120000000', $other->fresh()->meta['resapp_wizard']['answers'][(string) $this->question($tenant, 'phone')->id]['a']);
    }

    public function test_a_shop_with_no_questions_files_on_the_tap_as_before(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        ResellerApplications::questions($tenant)->each->update(['is_active' => false]);

        $this->tap($tenant, 'reseller:request', self::CUSTOMER);

        $this->assertSame('pending', $customer->fresh()->reseller->status);
        $this->assertSame(1, ResellerApplication::count());
    }

    public function test_cancelling_the_form_files_nothing_and_clears_it(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);

        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->tap($tenant, 'cancel', self::CUSTOMER);

        $this->assertArrayNotHasKey('resapp_wizard', $customer->fresh()->meta ?? []);
        $this->assertNull($customer->fresh()->reseller);
    }

    // ── who may apply ───────────────────────────────────────────────────

    public function test_the_shops_gate_is_told_up_front_and_enforced_on_the_tap(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        ResellerProgram::save($tenant, ['gate_orders' => 1]);

        $intro = $this->tap($tenant, 'reseller:menu', self::CUSTOMER);
        $this->assertStringContainsString('حداقل ۱ خرید', $intro);
        $this->assertStringNotContainsString('reseller:request', $intro);

        $refused = $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->assertStringContainsString('شرایط ثبت درخواست', $refused);
        $this->assertArrayNotHasKey('resapp_wizard', $customer->fresh()->meta ?? []);

        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'amount' => 100000, 'currency' => 'IRT', 'status' => 'active']);
        $this->assertStringContainsString('reseller:request', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));
    }

    // ── deciding ────────────────────────────────────────────────────────

    public function test_approving_activates_closes_the_conversation_and_tells_the_applicant(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $app = $this->apply($tenant);

        $out = $this->tap($tenant, "rappok:{$app->id}");

        $this->assertSame('active', $customer->fresh()->reseller->status);
        $this->assertSame(ResellerApplication::APPROVED, $app->fresh()->status);
        $this->assertSame(self::OWNER, $app->fresh()->decided_by);
        $this->assertSame('closed', Ticket::find($app->ticket_id)->status);
        $this->assertStringContainsString('درخواست نمایندگی شما تأیید شد', $out);
        $this->assertTrue(AuditLog::where('action', 'reseller.approved')->exists());
    }

    public function test_a_trial_approval_starts_an_n2_reseller_on_the_shops_trial_days(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        ResellerProgram::save($tenant, ['trial_days' => 10]);
        $app = $this->apply($tenant);

        $out = $this->tap($tenant, "rapptr:{$app->id}");

        $reseller = $customer->fresh()->reseller;
        $this->assertSame('active', $reseller->status);
        $this->assertSame('advanced', $reseller->tier);
        $this->assertTrue($reseller->expires_at->between(now()->addDays(10)->subMinute(), now()->addDays(10)->addMinute()));
        $this->assertSame(10, $app->fresh()->trial_days);
        $this->assertStringContainsString('آزمایشی', $out);
    }

    public function test_rejecting_asks_why_and_when_and_frees_them_to_apply_again_after_the_cooldown(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        ResellerProgram::save($tenant, ['reject_reasons' => ['فعلاً نماینده در شهر شما داریم']]);
        $app = $this->apply($tenant);

        $reasons = $this->tap($tenant, "rapprej:{$app->id}");
        $this->assertStringContainsString("rapprr:{$app->id}:0", $reasons);
        $this->assertStringContainsString("rapprt:{$app->id}", $reasons);
        $this->tap($tenant, "rapprr:{$app->id}:0");
        $told = $this->tap($tenant, "rapprd:{$app->id}:7");

        $app->refresh();
        $this->assertSame(ResellerApplication::REJECTED, $app->status);
        $this->assertSame('فعلاً نماینده در شهر شما داریم', $app->reject_reason);
        $this->assertTrue($app->reapply_after->isFuture());
        $this->assertNull($customer->fresh()->reseller, 'the applicant is no longer a «reseller who was suspended»');
        $this->assertTrue(Reseller::withTrashed()->find($app->reseller_id)->trashed());
        $this->assertStringContainsString('فعلاً نماینده در شهر شما داریم', $told, 'the reason reaches the applicant');

        // Their own screen says why and when — not «نمایندگی شما غیرفعال است».
        $intro = $this->tap($tenant, 'reseller:menu', self::CUSTOMER);
        $this->assertStringContainsString('فعلاً نماینده در شهر شما داریم', $intro);
        $this->assertStringNotContainsString('reseller:request', $intro);
        $this->assertStringNotContainsString('غیرفعال', $intro);
        $this->assertStringContainsString('امکان ثبت درخواست دوباره', $this->tap($tenant, 'reseller:request', self::CUSTOMER));

        $this->travel(8)->days();
        $this->assertStringContainsString('reseller:request', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));
        $this->apply($tenant);
        $this->assertSame(2, ResellerApplication::where('bot_user_id', $customer->id)->count(), 'the earlier attempt stays in the history');
        $this->assertSame('pending', $customer->fresh()->reseller->status);
    }

    public function test_a_typed_reason_and_a_permanent_refusal_and_the_owner_lifting_it(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);

        $this->tap($tenant, "rapprt:{$app->id}");
        $picker = $this->say($tenant, 'سابقهٔ فروش کافی ندارید');
        $this->assertStringContainsString("rapprp:{$app->id}", $picker);
        $this->tap($tenant, "rapprp:{$app->id}");

        $app->refresh();
        $this->assertTrue($app->permanent);
        $this->assertSame('سابقهٔ فروش کافی ندارید', $app->reject_reason);
        $this->assertTrue($app->blocksReapply());

        $this->tap($tenant, "rapprel:{$app->id}");
        $this->assertFalse($app->fresh()->blocksReapply());
        $this->assertStringContainsString('reseller:request', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));
    }

    public function test_a_refusal_without_a_chosen_reason_is_not_filed(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);

        // The cooldown button straight from an old message, no reason held for this application.
        $this->tap($tenant, "rapprd:{$app->id}:0");

        $this->assertSame(ResellerApplication::PENDING, $app->fresh()->status);
    }

    public function test_the_old_alert_buttons_still_work_on_an_application_filed_before_the_file_existed(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $reseller = Reseller::create(['bot_user_id' => $customer->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'bronze', 'status' => 'pending', 'credit' => 0, 'discount_percent' => 0]);

        $this->tap($tenant, "rreject:{$reseller->id}");
        $app = ResellerApplication::where('reseller_id', $reseller->id)->firstOrFail();
        $this->tap($tenant, "rapprn:{$app->id}");
        $this->tap($tenant, "rapprd:{$app->id}:0");

        $this->assertSame(ResellerApplication::REJECTED, $app->fresh()->status);
        $this->assertNull($app->fresh()->reject_reason);
        $this->assertFalse($app->fresh()->blocksReapply());
    }

    public function test_a_customer_cannot_decide_their_own_application(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $app = $this->apply($tenant);

        $this->tap($tenant, "rappok:{$app->id}", self::CUSTOMER);
        $this->tap($tenant, "rapptr:{$app->id}", self::CUSTOMER);

        $this->assertSame('pending', $customer->fresh()->reseller->status);
        $this->assertSame(ResellerApplication::PENDING, $app->fresh()->status);
    }

    // ── the conversation ────────────────────────────────────────────────

    public function test_the_applicant_can_talk_to_the_owner_even_with_the_ticket_queue_switched_off(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $tenant->update(['switches' => array_merge($tenant->switches ?? [], ['support_tickets' => false])]);
        $app = $this->apply($tenant);

        $status = $this->tap($tenant, 'reseller:menu', self::CUSTOMER);
        $this->assertStringContainsString('rappmsg', $status);
        $this->assertStringContainsString('rappwd', $status);

        $thread = $this->tap($tenant, 'rappmsg', self::CUSTOMER);
        $this->assertStringContainsString("utreply:{$app->ticket_id}", $thread);
        $this->assertStringContainsString('rapphome', $thread);
        $this->tap($tenant, "utreply:{$app->ticket_id}", self::CUSTOMER);
        $this->say($tenant, 'روزی ۳۰ فروش دارم', self::CUSTOMER);

        $this->assertSame(2, Ticket::find($app->ticket_id)->messages()->where('sender', 'user')->count());
        $this->assertStringContainsString("rapp:{$app->id}", $this->outboxText(), 'the message alert links the application file');

        // The owner's ticket screen links the application file too.
        $this->assertStringContainsString("rapp:{$app->id}", $this->tap($tenant, "aticket:{$app->ticket_id}"));
    }

    public function test_the_applicant_can_take_the_application_back(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $app = $this->apply($tenant);

        $this->tap($tenant, 'rappwd', self::CUSTOMER);
        $this->tap($tenant, 'rappwdok', self::CUSTOMER);

        $this->assertSame(ResellerApplication::WITHDRAWN, $app->fresh()->status);
        $this->assertNull($customer->fresh()->reseller);
        $this->assertStringContainsString('reseller:request', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));
    }

    // ── the owner's screens ─────────────────────────────────────────────

    public function test_the_file_shows_answers_and_shop_history_and_the_lists_split_pending_from_decided(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new', 'amount' => 250000, 'currency' => 'IRT', 'status' => 'active']);
        $app = $this->apply($tenant);

        $card = $this->tap($tenant, "rapp:{$app->id}");
        $this->assertStringContainsString('t.me/mychannel', $card);
        $this->assertStringContainsString('۱ خرید', $card);
        $this->assertStringContainsString("adminres:{$app->reseller_id}", $card, '⚙️ set terms before approving');

        $this->assertStringContainsString("rapp:{$app->id}", $this->tap($tenant, 'rapps'));
        $this->assertStringContainsString('rapps', $this->tap($tenant, 'admin:resellers'), 'the reseller list points at the waiting applications');

        $this->tap($tenant, "rappok:{$app->id}");
        $this->assertStringNotContainsString("rapp:{$app->id}", $this->tap($tenant, 'rapps'));
        $this->assertStringContainsString("rapp:{$app->id}", $this->tap($tenant, 'rappsh:0'));
    }

    public function test_a_decided_file_is_deleted_only_after_confirming(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);
        $this->tap($tenant, "rapprn:{$app->id}");
        $this->tap($tenant, "rapprd:{$app->id}:0");

        $this->assertStringContainsString("rappdelok:{$app->id}", $this->tap($tenant, "rappdelask:{$app->id}"));
        $this->assertNotNull($app->fresh());
        $this->tap($tenant, "rappdelok:{$app->id}");
        $this->assertNull(ResellerApplication::find($app->id));
    }

    public function test_the_owner_builds_a_choice_question_one_option_per_message(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'rfqnew');
        $this->say($tenant, 'چند مشتری ثابت دارید؟');
        $this->tap($tenant, 'rfqtype:choice');
        $this->tap($tenant, 'rfqwoptadd');
        $this->say($tenant, 'کمتر از ۱۰');
        $this->tap($tenant, 'rfqwoptadd');
        $this->say($tenant, 'بیشتر از ۱۰');
        $this->tap($tenant, 'rfqwoptdone');
        $this->tap($tenant, 'rfqwreq:1');

        $q = ResellerApplicationQuestion::where('label', 'چند مشتری ثابت دارید؟')->firstOrFail();
        $this->assertSame(['کمتر از ۱۰', 'بیشتر از ۱۰'], $q->choices());
        $this->assertTrue($q->is_required);
        $this->assertNull($q->key);
        $this->assertSame(8, ResellerApplications::questions($tenant)->count());

        // Edit, toggle, and delete — the delete asks first.
        $this->tap($tenant, "rfqedit:{$q->id}");
        $this->say($tenant, 'چند مشتری دائمی دارید؟');
        $this->tap($tenant, "rfqon:{$q->id}");
        $this->assertSame('چند مشتری دائمی دارید؟', $q->fresh()->label);
        $this->assertFalse($q->fresh()->is_active);
        $this->assertStringContainsString("rfqdelok:{$q->id}", $this->tap($tenant, "rfqdelask:{$q->id}"));
        $this->tap($tenant, "rfqdelok:{$q->id}");
        $this->assertNull(ResellerApplicationQuestion::find($q->id));
    }

    public function test_the_owners_saved_reasons_are_a_list_with_add_edit_and_delete(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'rshrrnew');
        $this->say($tenant, 'حداقل ۱۰ خرید لازم است');
        $this->tap($tenant, 'rshrred:0');
        $this->say($tenant, 'حداقل ۲۰ خرید لازم است');
        $this->assertSame(['حداقل ۲۰ خرید لازم است'], ResellerProgram::forTenant($tenant->fresh())['reject_reasons']);

        $this->tap($tenant, 'rshrrdel:0');
        $this->assertSame([], ResellerProgram::forTenant($tenant->fresh())['reject_reasons']);
    }

    public function test_application_settings_are_typed_and_return_to_their_own_screen(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'rshnum:trial');
        $this->assertStringContainsString('❌', $this->say($tenant, '0'), 'a trial of zero days is refused');
        $saved = $this->say($tenant, '14');

        $this->assertSame(14, ResellerProgram::forTenant($tenant->fresh())['trial_days']);
        $this->assertStringContainsString('rappset', $saved);
        // A later save of another programme setting keeps it (save() keeps only forTenant()'s keys).
        ResellerProgram::save($tenant->fresh(), ['discount_percent' => 20]);
        $this->assertSame(14, ResellerProgram::forTenant($tenant->fresh())['trial_days']);
    }

    // ── the reminder ────────────────────────────────────────────────────

    public function test_an_application_left_waiting_is_raised_once_per_reminder_window(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);

        Artisan::call('bot:reseller-application-reminders');
        $this->assertNull($app->fresh()->reminded_at, 'not yet a day old');

        $this->travel(25)->hours();
        Artisan::call('bot:reseller-application-reminders');
        $this->assertNotNull($first = $app->fresh()->reminded_at);
        $this->assertStringContainsString('درخواست نمایندگی بی‌جواب', $this->outboxText());

        $this->travel(2)->hours();
        Artisan::call('bot:reseller-application-reminders');
        $this->assertTrue($app->fresh()->reminded_at->equalTo($first), 'not again within the window');

        ResellerProgram::save($tenant->fresh(), ['remind_hours' => 0]);
        $this->travel(30)->hours();
        Artisan::call('bot:reseller-application-reminders');
        $this->assertTrue($app->fresh()->reminded_at->equalTo($first), 'switched off');
    }

    // ── the people turned down before ───────────────────────────────────

    // ── what the first pass did not cover ───────────────────────────────

    public function test_two_decisions_racing_on_one_application_only_the_first_counts(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $app = $this->apply($tenant);
        // The ❌ worker read the application while it was still pending…
        $stale = ResellerApplication::findOrFail($app->id);

        // …and the ✅ landed first.
        $this->tap($tenant, "rappok:{$app->id}");
        $refusal = ResellerApplications::reject(Nutgram::fake(), $stale, self::OWNER, 'دیر رسید', null, false);

        $this->assertNotNull($refusal);
        $this->assertSame(ResellerApplication::APPROVED, $app->fresh()->status);
        $this->assertNull($app->fresh()->reject_reason);
        $this->assertSame('active', $customer->fresh()->reseller->status, 'the approved reseller was not deleted by the late refusal');

        // A double-tapped ✅ approves once: one audit line, one notice.
        $this->assertSame(1, AuditLog::where('action', 'reseller.approved')->count());
        $this->tap($tenant, "rappok:{$app->id}");
        $this->assertSame(1, AuditLog::where('action', 'reseller.approved')->count());
    }

    public function test_approving_from_the_reseller_card_closes_the_file(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $app = $this->apply($tenant);

        $this->assertStringContainsString("rapp:{$app->id}", $this->tap($tenant, "adminres:{$app->reseller_id}"), 'the pending card links its file');
        $this->tap($tenant, "rapprove:{$app->reseller_id}");

        $this->assertSame('active', $customer->fresh()->reseller->status);
        $this->assertSame(ResellerApplication::APPROVED, $app->fresh()->status);
        $this->assertSame('closed', Ticket::find($app->ticket_id)->status);
    }

    public function test_adding_a_pending_applicant_by_hand_closes_their_file(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $app = $this->apply($tenant);

        ResellerProgram::enroll($customer->fresh(), $tenant->fresh());

        $this->assertSame(ResellerApplication::APPROVED, $app->fresh()->status);
        $this->assertSame('closed', Ticket::find($app->ticket_id)->status);
    }

    public function test_deleting_a_pending_reseller_closes_the_file_and_takes_it_off_the_waiting_list(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);

        $this->tap($tenant, "aresdelok:{$app->reseller_id}");

        $this->assertSame(ResellerApplication::WITHDRAWN, $app->fresh()->status);
        $this->assertStringNotContainsString("rapp:{$app->id}", $this->tap($tenant, 'rapps'));
        $this->assertStringContainsString('reseller:request', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));
    }

    public function test_deleting_a_decided_file_from_the_history_lifts_its_block(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);
        $this->tap($tenant, "rapprn:{$app->id}");
        $this->tap($tenant, "rapprp:{$app->id}");
        $this->assertStringNotContainsString('reseller:request', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));

        $this->tap($tenant, "rappdelask:{$app->id}");
        $this->tap($tenant, "rappdelok:{$app->id}");

        $this->assertStringContainsString('reseller:request', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));
    }

    public function test_a_pending_file_cannot_be_deleted_from_the_history(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);

        $this->tap($tenant, "rappdelok:{$app->id}");

        $this->assertNotNull(ResellerApplication::find($app->id));
    }

    public function test_the_phone_questions_typed_skip_and_quit(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        ResellerApplications::questions($tenant)->each(fn ($q) => $q->update(['is_active' => in_array($q->key, ['phone', 'note'], true), 'is_required' => false]));

        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $next = $this->say($tenant, '⏭ رد شدن', self::CUSTOMER);
        $this->assertStringContainsString('remove_keyboard', $next);
        $this->assertStringContainsString('توضیح دیگری', $next, 'on to the next question');
        $this->assertNull($customer->fresh()->meta['resapp_wizard']['answers'][(string) $this->question($tenant, 'phone')->id]['a']);

        // A required phone question cannot be skipped by typing the word.
        $this->question($tenant, 'phone')->update(['is_required' => true]);
        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->assertStringContainsString('با دکمهٔ', $this->say($tenant, '⏭ رد شدن', self::CUSTOMER));

        $quit = $this->say($tenant, '❌ انصراف', self::CUSTOMER);
        $this->assertStringContainsString('remove_keyboard', $quit);
        $this->assertArrayNotHasKey('resapp_wizard', $customer->fresh()->meta ?? []);
        $this->assertNull($customer->fresh()->reseller);
    }

    public function test_a_contact_shared_outside_the_form_is_not_taken_as_an_answer(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);

        $out = $this->shareContact($tenant, '+989121234567');

        $this->assertSame('+989121234567', $customer->fresh()->phone);
        $this->assertStringContainsString('شماره شما ثبت شد', $out, 'the ordinary phone flow, unchanged');
        $this->assertSame(0, ResellerApplication::count());
    }

    public function test_a_question_switched_off_mid_form_is_passed_over(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);

        $this->tap($tenant, 'reseller:request', self::CUSTOMER);
        $this->question($tenant, 'daily')->update(['is_active' => false]);
        $next = $this->tap($tenant, 'rappopt:0:2', self::CUSTOMER);

        $this->assertStringNotContainsString('روزی چند فروش', $next);
        $this->assertStringContainsString('کجا می‌فروشید', $next);
    }

    public function test_a_typed_answer_after_the_form_is_gone_files_nothing(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $customer->update(['meta' => ['awaiting' => 'rappans']]);

        $out = $this->say($tenant, 't.me/x', self::CUSTOMER);

        $this->assertStringContainsString('منقضی', $out);
        $this->assertSame(0, ResellerApplication::count());
        $this->assertArrayNotHasKey('awaiting', $customer->fresh()->meta ?? []);
    }

    public function test_a_double_tapped_send_files_once_and_lands_on_the_pending_screen(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $this->apply($tenant);

        $again = $this->tap($tenant, 'rappsend', self::CUSTOMER);

        $this->assertSame(1, ResellerApplication::count());
        $this->assertSame(1, Reseller::where('bot_user_id', $customer->id)->count());
        $this->assertStringContainsString('rappmsg', $again);
        $this->assertStringNotContainsString('reseller:request', $again, 'no second «ثبت درخواست» for somebody already waiting');
    }

    public function test_the_membership_days_gate(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        ResellerProgram::save($tenant, ['gate_days' => 30]);

        $this->assertStringContainsString('حداقل ۳۰ روز عضویت', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));

        $this->travel(31)->days();
        $this->assertStringContainsString('reseller:request', $this->tap($tenant, 'reseller:menu', self::CUSTOMER));
        $this->assertNotNull($customer);
    }

    public function test_approving_needs_no_upgrade_because_the_free_edition_has_no_tiers(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $app = $this->apply($tenant);

        $out = $this->tap($tenant, "rappok:{$app->id}");

        $this->assertStringNotContainsString('ارتقا', $out);
        $this->assertNotSame(ResellerApplication::PENDING, $app->fresh()->status);
        $this->assertSame('active', $customer->fresh()->reseller->status);
    }

    public function test_a_pending_row_from_before_the_file_is_on_the_waiting_list_and_reminded(): void
    {
        $tenant = $this->tenant();
        $customer = $this->customer($tenant);
        $legacy = Reseller::create(['bot_user_id' => $customer->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'bronze', 'status' => 'pending', 'credit' => 0, 'discount_percent' => 0]);

        $list = $this->tap($tenant, 'rapps');
        $app = ResellerApplication::where('reseller_id', $legacy->id)->firstOrFail();
        $this->assertStringContainsString("rapp:{$app->id}", $list);

        // Its card says there was no form, and the conversation opens on first need.
        $this->assertStringContainsString('بدون فرم', $this->tap($tenant, "rapp:{$app->id}"));
        $this->tap($tenant, 'rappmsg', self::CUSTOMER);
        $this->assertNotNull($app->fresh()->ticket_id);

        // Adopted by the reminder too, without anybody opening the list.
        $other = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6161, 'first_name' => 'L']);
        $legacy2 = Reseller::create(['bot_user_id' => $other->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'bronze', 'status' => 'pending', 'credit' => 0, 'discount_percent' => 0]);
        $this->travel(25)->hours();
        Artisan::call('bot:reseller-application-reminders');
        $this->assertNotNull(ResellerApplication::where('reseller_id', $legacy2->id)->value('id'));
    }

    public function test_a_suspended_shop_is_not_reminded(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);
        $tenant->update(['status' => 'suspended']);

        $this->travel(25)->hours();
        Artisan::call('bot:reseller-application-reminders');

        $this->assertNull($app->fresh()->reminded_at);
    }

    public function test_strangers_cannot_read_or_answer_somebody_elses_application(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 7070, 'first_name' => 'X']);

        $card = $this->tap($tenant, "rapp:{$app->id}", 7070);
        $this->assertStringNotContainsString('t.me/mychannel', $card, 'a customer is not shown the file');
        $this->tap($tenant, "rapprn:{$app->id}", 7070);
        $this->tap($tenant, "rapprd:{$app->id}:0", 7070);
        $this->assertSame(ResellerApplication::PENDING, $app->fresh()->status);

        $this->tap($tenant, "utreply:{$app->ticket_id}", 7070);
        $this->say($tenant, 'من هم هستم', 7070);
        $this->assertSame(0, Ticket::find($app->ticket_id)->messages()->where('body', 'من هم هستم')->count());
        $this->assertSame(0, ResellerApplication::where('bot_user_id', BotUser::where('telegram_id', 7070)->value('id'))->count());
    }

    public function test_an_admin_without_the_users_scope_cannot_decide(): void
    {
        $tenant = $this->tenant();
        $tenant->update(['branding' => array_merge($tenant->branding, [
            'admin_ids' => [self::OWNER, 8080],
            'admin_scopes' => ['8080' => ['tickets']],
        ])]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8080, 'first_name' => 'Agent']);
        $customer = $this->customer($tenant);
        $app = $this->apply($tenant);

        $this->tap($tenant, "rappok:{$app->id}", 8080);
        $this->tap($tenant, "rapptr:{$app->id}", 8080);

        $this->assertSame(ResellerApplication::PENDING, $app->fresh()->status);
        $this->assertSame('pending', $customer->fresh()->reseller->status);
    }

    public function test_only_an_applications_own_ticket_is_read_as_one(): void
    {
        $tenant = $this->tenant();
        $this->customer($tenant);
        $app = $this->apply($tenant);
        $ticket = Ticket::findOrFail($app->ticket_id);

        $this->assertSame($app->id, ResellerApplications::ofTicket($ticket)?->id);
        $this->assertNull(ResellerApplications::ofTicket(Ticket::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $app->bot_user_id, 'subject' => 'x', 'status' => 'open', 'last_message_at' => now(),
        ])), 'an ordinary ticket is not an application');
    }

    public function test_the_applications_door_is_on_the_reseller_list_even_with_nothing_pending(): void
    {
        $tenant = $this->tenant();

        // No resellers at all: the empty list still offers it.
        $this->assertStringContainsString('"callback_data":"rapps"', $this->tap($tenant, 'admin:resellers'));

        // A reseller, no pending application: still there, with no count.
        $customer = $this->customer($tenant);
        Reseller::create(['bot_user_id' => $customer->id, 'parent_tenant_id' => $tenant->id, 'tier' => 'bronze', 'status' => 'active', 'credit' => 0, 'discount_percent' => 0]);
        $out = $this->tap($tenant, 'admin:resellers');
        $this->assertStringContainsString('"callback_data":"rapps"', $out);
        $this->assertStringContainsString('درخواست‌های نمایندگی', $out);
    }
}
