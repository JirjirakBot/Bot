<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A reseller's sub-bot shows its customers the PARENT's wheel and the PARENT's help (both read
 * OfferCode::source). So the sub-bot's own «🎰 گردونه شانس» and «📚 راهنما» admin screens saved
 * settings nothing ever read. They are the parent's to edit: a reseller tapping any of them — a
 * screen, a button inside it, or a typed wizard step already armed — is sent to their own menu, and
 * the sub-bot's branding is untouched.
 */
class ResellerWheelAndHelpAreParentsTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 8100;

    private const RESELLER = 8200;

    private Tenant $parent;

    private Tenant $sub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parent = Tenant::create([
            'slug' => 'rwparent', 'name' => 'Parent', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:RWP', 'bot_username' => 'rwpbot',
            'branding' => ['name' => 'Parent', 'admin_ids' => [self::OWNER],
                'lottery' => ['enabled' => true, 'prizes' => [10000]],
                'faqs' => [['id' => 'hq0001', 'q' => 'سؤال والد', 'a' => 'پاسخ والد']]],
        ]);
        BotUser::create(['tenant_id' => $this->parent->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);

        $this->sub = Tenant::create([
            'slug' => 'rwsub', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'parent_tenant_id' => $this->parent->id,
            'currency' => 'IRT', 'bot_token' => '2:RWS', 'bot_username' => 'rwsbot',
            'branding' => ['name' => 'نمایندگی', 'admin_ids' => [self::RESELLER]],
        ]);
        BotUser::create(['tenant_id' => $this->sub->id, 'telegram_id' => self::RESELLER, 'first_name' => 'Res']);
    }

    public function test_the_resellers_bot_cannot_edit_the_wheel_it_never_shows(): void
    {
        $before = $this->sub->fresh()->branding;

        foreach (['admin:lottery', 'lotterytoggle', 'lotterymode', 'lotteryprizes', 'lprizeadd', 'lprizekind:cash', 'lprizekind:config', 'lprizeplp:0'] as $data) {
            $out = $this->tap($data);
            $this->assertStringNotContainsString('تنظیم گردونه شانس', $out, $data);
            $this->assertStringNotContainsString('lprizekind:', $out, $data);
        }

        // A typed step armed before this change still lands nowhere.
        $this->arm('lprizeamt', ['lprize_wizard' => ['kind' => 'cash']]);
        $this->type('50000');
        $this->arm('lprizepct:w0000000aa', []);
        $this->type('30');

        $this->assertSame($before, $this->sub->fresh()->branding);
        $this->assertSameIgnoringKeyOrder(['enabled' => true, 'prizes' => [10000]], $this->parent->fresh()->branding['lottery'], 'and nothing reaches the parent either');
    }

    public function test_the_resellers_bot_cannot_edit_the_help_it_never_shows(): void
    {
        $before = $this->sub->fresh()->branding;

        foreach (['admin:help', 'hfaqadd', 'happadd', 'hcats', 'hcatadd', 'hcatlist:0', 'hcat:none', 'faqnewcat:none'] as $data) {
            $out = $this->tap($data);
            $this->assertStringNotContainsString('مدیریت راهنما', $out, $data);
            $this->assertStringNotContainsString('hcatadd', $out, $data);
        }

        $this->arm('faqa', ['help_wizard' => ['q' => 'سؤال نماینده']]);
        $this->type('پاسخ نماینده');
        $this->arm('appurl', ['help_wizard' => ['name' => 'App']]);
        $this->type('https://app.test');
        $this->arm('hcatemoji', ['helpcat_wizard' => ['name' => 'دسته']]);
        $this->type('🔌');
        $this->tap('hcatnewcol:none');

        $this->assertSame($before, $this->sub->fresh()->branding);
        $this->assertCount(1, $this->parent->fresh()->branding['faqs']);
    }

    public function test_the_parent_owner_still_edits_both(): void
    {
        $this->assertStringContainsString('تنظیم گردونه شانس', $this->tap('admin:lottery', $this->parent, self::OWNER));
        $this->assertStringContainsString('مدیریت راهنما', $this->tap('admin:help', $this->parent, self::OWNER));
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function arm(string $awaiting, array $extra): void
    {
        $admin = BotUser::where('tenant_id', $this->sub->id)->where('telegram_id', self::RESELLER)->first();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => $awaiting], $extra)]);
    }

    private function tap(string $data, ?Tenant $tenant = null, int $from = self::RESELLER): string
    {
        return $this->dispatch($tenant ?? $this->sub, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text): string
    {
        return $this->dispatch($this->sub, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::RESELLER, 'type' => 'private'],
            'from' => ['id' => self::RESELLER, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => random_int(1000, 999999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= json_encode(TelegramRequests::decode($r['request']), JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        return $out;
    }
}
