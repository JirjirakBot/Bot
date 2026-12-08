<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\GiftCode;
use App\Models\Tenant;
use App\Support\PromoCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The codes a customer types — and the two ways the admin wizards used to destroy one.
 *
 * Both screens wrote with `updateOrCreate(['tenant_id', 'code'])`, which does not create a second
 * code: it overwrites the first. A seller re-using a word they had forgotten about replaced a code
 * that was already in a channel, kept its `used_count`, and was told «✅ ساخته شد».
 *
 * That is money either way round. A gift code credits a wallet, so the old code becomes worth
 * whatever was typed the second time; a discount code keeps the REPLACED code's `min_amount`,
 * `plan_id` and panel scope while taking the new value, so the seller gets half of each.
 */
class PromoCodeIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'promo', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'promobot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
    }

    private function fire(array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $this->tenant->fresh());
        $h = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate(array_merge(['update_id' => random_int(1000, 99999)], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function tap(string $data): string
    {
        return $this->fire(['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(string $text): string
    {
        return $this->fire(['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    // ── gift codes ──────────────────────────────────────────────────────

    /** Re-using a gift code's name must not rewrite what people are already holding. */
    public function test_an_existing_gift_code_is_never_overwritten_by_the_wizard(): void
    {
        $this->tap('giftnew');
        $this->type('WELCOME');
        $this->tap('gifttype:wallet');
        $this->type('50000');
        $this->type('5');

        GiftCode::where('code', 'WELCOME')->update(['used_count' => 3]);

        $this->tap('giftnew');
        $refusal = $this->type('WELCOME');

        $this->assertStringContainsString('از قبل وجود دارد', $refusal);

        $codes = GiftCode::where('tenant_id', $this->tenant->id)->get();
        $this->assertCount(1, $codes);
        $this->assertSame(50000, (int) $codes[0]->amount, 'the live code\'s amount was rewritten');
        $this->assertSame(5, (int) $codes[0]->max_uses);
        $this->assertSame(3, (int) $codes[0]->used_count);
    }

    // ── discount codes ──────────────────────────────────────────────────

    /**
     * The same for discounts, where the leftovers are worse: `updateOrCreate` replaces the value and
     * the caps and leaves the REPLACED code's scope behind.
     */
    public function test_an_existing_discount_code_is_never_overwritten_by_the_wizard(): void
    {
        $this->makeDiscount('SALE', 'percent', '10', '100');
        DiscountCode::where('code', 'SALE')->update(['used_count' => 7, 'min_amount' => 200000]);

        $this->tap('discnew');
        $refusal = $this->type('SALE');

        $this->assertStringContainsString('از قبل وجود دارد', $refusal);

        $codes = DiscountCode::where('tenant_id', $this->tenant->id)->get();
        $this->assertCount(1, $codes);
        $this->assertSame('percent', $codes[0]->type);
        $this->assertSame(10, (int) $codes[0]->value);
        $this->assertSame(100, (int) $codes[0]->max_uses);
    }

    /**
     * A code differing only in case is the SAME code, on both engines.
     *
     * MySQL's collation makes `SALE` and `sale` one string, so there the second create silently
     * overwrote the first; SQLite compares them as different, so the suite saw two rows while
     * production lost one. PromoCode spells the comparison out with UPPER() so the two agree.
     */
    public function test_a_code_that_differs_only_in_case_is_refused(): void
    {
        $this->makeDiscount('NOROUZ', 'percent', '20', '0');

        $this->tap('discnew');
        $refusal = $this->type('noroUZ');

        $this->assertStringContainsString('از قبل وجود دارد', $refusal);
        $this->assertSame(1, DiscountCode::where('tenant_id', $this->tenant->id)->count());
    }

    /**
     * A percentage over 100 is refused, not quietly turned into 100.
     *
     * `min(100, $val)` answered a seller who typed «200» meaning 20 with «✅ کد تخفیف (100٪) ساخته
     * شد» — a shop giving everything away, announced as a confirmation. «🔥 کمپین فروش» has always
     * refused the same value, and the two write to one table.
     */
    public function test_a_percentage_over_one_hundred_is_refused(): void
    {
        $this->tap('discnew');
        $this->type('BIG');
        $this->tap('disctype:percent');
        $out = $this->type('200');

        $this->assertStringContainsString('بین ۱ و ۱۰۰', $out);
        $this->assertSame(0, DiscountCode::where('tenant_id', $this->tenant->id)->count());

        // …and the step is still armed, so the correction goes straight through.
        $this->type('20');
        $this->type('0');
        $this->tap('discpu:1');
        $this->assertSame(20, (int) DiscountCode::where('code', 'BIG')->value('value'));
    }

    /** What is typed is stored in the one shape every machine-minted code already uses. */
    public function test_a_code_is_canonicalised_the_way_campaigns_already_write_them(): void
    {
        $this->assertSame('OFF20', PromoCode::canonical(' off 20 '));
        $this->assertSame('OFF20', PromoCode::canonical('off۲۰'), 'a Persian keyboard must not be refused');
        $this->assertSame('NEW-YEAR_5', PromoCode::canonical('new-year_5'));

        // Nothing usable left, so there is nothing to store.
        $this->assertNull(PromoCode::canonical('٪٪'));
        $this->assertNull(PromoCode::canonical('a'));
        $this->assertNull(PromoCode::canonical('   '));
    }

    private function makeDiscount(string $code, string $type, string $value, string $maxUses): void
    {
        $this->tap('discnew');
        $this->type($code);
        $this->tap("disctype:{$type}");
        $this->type($value);
        $this->type($maxUses);
        $this->tap('discpu:1');
    }
}
