<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\PanelAdapterFactory;
use App\Support\PremiumEmoji;
use App\Support\ServicePersonalNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\FakePanelAdapterFactory;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «📝 یادداشت» — the owner's own free-text note on a service, kept in accounts.meta.note.
 *
 * Separate from the rename (meta.label): written, edited and removed only by the account's owner,
 * shown on their card, and visible read-only on the operator's.
 */
class ServicePersonalNoteTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 1;

    private const CUSTOMER = 6101;

    private const STRANGER = 6102;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PanelAdapterFactory::class, new FakePanelAdapterFactory);
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'note'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:SN', 'bot_username' => 'notebot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'Ali']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::STRANGER, 'first_name' => 'Sara']);

        return $tenant;
    }

    private function service(Tenant $tenant, array $meta = []): Account
    {
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'DE',
            'base_url' => 'http://p-'.random_int(1, 99999).'.test',
            'username' => 'u', 'password' => 'p', 'status' => 'active', 'audience' => 'all',
        ]);
        $customer = $this->user($tenant, self::CUSTOMER);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'type' => 'new',
            'status' => 'active', 'amount' => 100000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $customer->id, 'order_id' => $order->id,
            'panel_id' => $panel->id, 'external_id' => 'ali_6788755', 'sub_token' => 'tok'.$order->id,
            'subscription_url' => 'https://sub.test/old', 'configs' => ['vless://old@host:443'],
            'status' => 'active', 'used_traffic_bytes' => 0, 'data_limit_gb' => 50,
            'expires_at' => now()->addMonth(), 'ip_limit' => 2, 'meta' => $meta,
        ]);
    }

    private function user(Tenant $tenant, int $telegramId): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', $telegramId)->firstOrFail();
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $this->leaves(TelegramRequests::decode($r['request']))."\n";
            }
        }

        return $out;
    }

    private function leaves(mixed $value): string
    {
        if (is_string($value)) {
            $inner = json_decode($value, true);

            return is_array($inner) ? $this->leaves($inner) : $value;
        }
        if (is_array($value)) {
            return implode("\n", array_map(fn ($v) => $this->leaves($v), $value));
        }

        return (string) $value;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::CUSTOMER): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    // ── writing, showing, editing, removing ─────────────────────────────

    public function test_the_card_offers_a_note_and_the_prompt_arms_one_step(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $card = $this->tap($tenant, "svcmore:{$account->id}");
        $this->assertStringContainsString("svcnote:{$account->id}", $card);
        $this->assertStringNotContainsString('svcnotedelask', $card, 'nothing to delete yet');

        $prompt = $this->tap($tenant, "svcnote:{$account->id}");
        $this->assertStringContainsString('متن یادداشت را بفرستید', $prompt);
        $this->assertStringContainsString('❌', $prompt, 'the step is cancelable');
        $this->assertSame("svcnote:{$account->id}", $this->user($tenant, self::CUSTOMER)->meta['awaiting'] ?? null);
    }

    public function test_the_typed_note_is_stored_on_the_account_and_shown_on_the_card(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['label' => 'گوشی']);

        $this->tap($tenant, "svcnote:{$account->id}");
        $saved = $this->type($tenant, "گوشی مامان\nتا آخر ماه تمدید نکن");

        $this->assertSame("گوشی مامان\nتا آخر ماه تمدید نکن", $account->fresh()->meta['note']);
        $this->assertSame('گوشی', $account->fresh()->meta['label'], 'the name is a separate thing and untouched');
        $this->assertStringContainsString('یادداشت ذخیره شد', $saved);
        $this->assertStringContainsString("svc:{$account->id}", $saved, 'with the way back');

        $card = $this->tap($tenant, "svc:{$account->id}");
        $this->assertStringContainsString('📝 یادداشت شما', $card);
        $this->assertStringContainsString('تا آخر ماه تمدید نکن', $card);
        $more = $this->tap($tenant, "svcmore:{$account->id}");
        $this->assertStringContainsString("svcnotedelask:{$account->id}", $more, 'and now it can be removed, from «⚙️ مدیریت سرویس»');
        $this->assertStringContainsString('ویرایش یادداشت', $more);
    }

    public function test_editing_replaces_the_note(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['note' => 'قدیمی']);

        $prompt = $this->tap($tenant, "svcnote:{$account->id}");
        $this->assertStringContainsString('قدیمی', $prompt, 'the current note is shown while editing');
        $this->type($tenant, 'جدید');

        $this->assertSame('جدید', $account->fresh()->meta['note']);
    }

    public function test_a_blank_note_is_refused_and_the_step_stays_open(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcnote:{$account->id}");
        $body = $this->type($tenant, '   ');

        $this->assertStringContainsString('خالی', $body);
        $this->assertArrayNotHasKey('note', $account->fresh()->meta ?? []);
        $this->assertSame("svcnote:{$account->id}", $this->user($tenant, self::CUSTOMER)->meta['awaiting'] ?? null);
    }

    public function test_a_long_note_is_clamped_and_the_owner_is_told(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcnote:{$account->id}");
        $body = $this->type($tenant, str_repeat('ی', 500));

        $this->assertSame(ServicePersonalNote::MAX, mb_strlen((string) $account->fresh()->meta['note']));
        $this->assertStringContainsString('کوتاه شد', $body);
    }

    public function test_markup_in_a_note_is_stored_as_typed_and_never_turns_the_card_into_html(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcnote:{$account->id}");
        $this->type($tenant, '<b>مهم</b> & <tg-emoji emoji-id="5368324170671202286">👍</tg-emoji>');

        $this->assertSame('<b>مهم</b> & <tg-emoji emoji-id="5368324170671202286">👍</tg-emoji>', $account->fresh()->meta['note']);

        $card = $this->tap($tenant, "svc:{$account->id}");
        $this->assertStringContainsString('<b>مهم</b> & 👍', $card, 'shown literally, the tag reduced to its glyph');
        $this->assertStringNotContainsString('tg-emoji', $card);
    }

    public function test_deleting_asks_first_then_removes_only_the_note(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['note' => 'یادداشت', 'label' => 'خانه']);

        $ask = $this->tap($tenant, "svcnotedelask:{$account->id}");
        $this->assertStringContainsString("svcnotedelok:{$account->id}", $ask);
        $this->assertStringContainsString("svcmore:{$account->id}", $ask, 'with a way out, back to the management menu');
        $this->assertSame('یادداشت', $account->fresh()->meta['note'], 'the ask alone changes nothing');

        $this->tap($tenant, "svcnotedelok:{$account->id}");
        $meta = $account->fresh()->meta ?? [];
        $this->assertArrayNotHasKey('note', $meta);
        $this->assertSame('خانه', $meta['label']);
    }

    public function test_cancel_returns_to_the_service(): void
    {
        $method = new ReflectionMethod(BotHandlers::class, 'cancelDestination');

        $this->assertSame('svc:42', $method->invoke(null, 'svcnote:42', false, false));
    }

    // ── only the owner ──────────────────────────────────────────────────

    public function test_another_customer_of_the_same_shop_cannot_open_the_note_step(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['note' => 'خصوصی']);

        $body = $this->tap($tenant, "svcnote:{$account->id}", from: self::STRANGER);

        $this->assertStringContainsString('سرویس یافت نشد', $body);
        $this->assertStringNotContainsString('خصوصی', $body, 'nor read the note');
        $this->assertNull($this->user($tenant, self::STRANGER)->meta['awaiting'] ?? null);
    }

    public function test_a_note_step_armed_against_somebody_elses_service_writes_nothing(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['note' => 'مال علی']);

        // `awaiting` carries a bare id; the typed answer must re-check ownership on its own.
        $this->user($tenant, self::STRANGER)->update(['meta' => ['awaiting' => "svcnote:{$account->id}"]]);
        $body = $this->type($tenant, 'مال من', from: self::STRANGER);

        $this->assertSame('مال علی', $account->fresh()->meta['note']);
        $this->assertStringContainsString('سرویس یافت نشد', $body);
    }

    public function test_another_customer_cannot_delete_the_note(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['note' => 'مال علی']);

        $this->tap($tenant, "svcnotedelask:{$account->id}", from: self::STRANGER);
        $this->tap($tenant, "svcnotedelok:{$account->id}", from: self::STRANGER);

        $this->assertSame('مال علی', $account->fresh()->meta['note']);
    }

    public function test_the_operator_sees_the_note_read_only(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['note' => 'گوشی مامان']);

        $body = $this->tap($tenant, "asvc:{$account->id}", from: self::ADMIN);

        $this->assertStringContainsString('یادداشت مشتری', $body);
        $this->assertStringContainsString('گوشی مامان', $body);
        $this->assertStringNotContainsString('svcnote:', $body, 'no edit control for the operator');
    }

    // ── stale taps and answers ──────────────────────────────────────────

    public function test_a_note_button_on_a_deleted_service_writes_and_shows_nothing(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant, ['note' => 'قدیمی']);
        $id = $account->id;

        $this->tap($tenant, "svcnote:{$id}");
        $account->delete();

        // The step armed before the delete, answered after it.
        $body = $this->type($tenant, 'جدید');
        $this->assertStringContainsString('سرویس یافت نشد', $body);
        $this->assertStringNotContainsString('ذخیره شد', $body);

        // And the old card's buttons.
        foreach (["svcnote:{$id}", "svcnotedelask:{$id}", "svcnotedelok:{$id}"] as $stale) {
            $this->assertStringNotContainsString('قدیمی', $this->tap($tenant, $stale), $stale);
        }
        $this->assertNull($this->user($tenant, self::CUSTOMER)->meta['awaiting'] ?? null);
    }

    public function test_the_clamp_counts_characters_not_bytes_so_persian_and_emoji_fit_the_whole_limit(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);

        $this->tap($tenant, "svcnote:{$account->id}");
        $exact = str_repeat('ی', ServicePersonalNote::MAX - 2).'👍🏼';
        $body = $this->type($tenant, $exact);

        $this->assertSame($exact, $account->fresh()->meta['note'], 'exactly the limit is kept whole');
        $this->assertStringNotContainsString('کوتاه شد', $body);
        $this->assertTrue(mb_check_encoding((string) $account->fresh()->meta['note'], 'UTF-8'));
    }

    /**
     * Control characters and blank-line runs are tidied away before the limit is applied, so they
     * must not count towards it: a note of exactly the limit was reported «کوتاه شد» with nothing cut.
     */
    public function test_a_note_that_only_loses_invisible_characters_is_not_reported_as_cut(): void
    {
        $tenant = $this->shop();
        $account = $this->service($tenant);
        $visible = str_repeat('ی', ServicePersonalNote::MAX);

        $this->tap($tenant, "svcnote:{$account->id}");
        $body = $this->type($tenant, "\u{0007}".$visible."\u{200E}\u{200E}\u{200E}");

        $this->assertSame($visible, $account->fresh()->meta['note']);
        $this->assertStringNotContainsString('کوتاه شد', $body);
    }

    /** The clamp never splits an emoji built from several code points. */
    public function test_the_clamp_never_cuts_through_a_combined_emoji(): void
    {
        if (! function_exists('grapheme_substr')) {
            $this->markTestSkipped('intl is not installed; the clamp falls back to code points');
        }
        $tenant = $this->shop();
        $account = $this->service($tenant);
        $family = "👨\u{200D}👩\u{200D}👧";

        $this->tap($tenant, "svcnote:{$account->id}");
        $body = $this->type($tenant, str_repeat('ی', ServicePersonalNote::MAX - 1).$family.'اضافه');

        $this->assertSame(str_repeat('ی', ServicePersonalNote::MAX - 1).$family, $account->fresh()->meta['note']);
        $this->assertStringContainsString('کوتاه شد', $body, 'and a real cut is still reported');
    }

    // ── the helper ──────────────────────────────────────────────────────

    public function test_clean_keeps_line_breaks_and_drops_control_characters(): void
    {
        $this->assertSame("a\nb\n\nc", ServicePersonalNote::clean("  a\r\nb\n\n\n\nc\x07  "));
        $this->assertSame('', ServicePersonalNote::clean("\t \n "));
        $this->assertSame(ServicePersonalNote::MAX, mb_strlen(ServicePersonalNote::clean(str_repeat('x', 999))));
    }

    public function test_html_escapes_and_plain_neutralises_markup(): void
    {
        $account = new Account(['meta' => ['note' => '<b>x</b> & <tg-emoji emoji-id="1">👍</tg-emoji>']]);

        $this->assertSame('&lt;b&gt;x&lt;/b&gt; &amp; 👍', ServicePersonalNote::html($account));
        // The outgoing normalizer un-escapes `&lt;tg-emoji…` back into a live tag; nothing of one may
        // survive for it to find.
        $this->assertStringNotContainsString('tg-emoji', PremiumEmoji::unescape((string) ServicePersonalNote::html($account)));
        $this->assertSame('<b>x</b> & 👍', ServicePersonalNote::plain($account));
        $this->assertNull(ServicePersonalNote::of(new Account(['meta' => ['note' => '  ']])));
    }
}
