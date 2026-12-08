<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\DiscountCode;
use App\Models\Tenant;
use App\Support\OfferCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «چطور کد تخفیف رو غیرفعال یا حذف کنم؟ خیلی شلوغه … کدهای پیش‌فرض ربات رو نمی‌خواد تو لیست نشون بدی،
 * فقط اونایی که خودمون می‌سازیم» (a seller's report): pages of COMEBACK-/WINBACK-/CHURN- codes the
 * bot minted for single customers buried the seller's own codes, and «غیرفعال» / «حذف» sat at the bottom
 * of a card of fourteen settings.
 */
class DiscountCodesTidyTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4343;

    public function test_the_list_shows_only_the_shops_own_codes_and_points_to_the_bots(): void
    {
        $tenant = $this->shop();
        $this->code($tenant, 'OFF20', 20);
        $auto = OfferCode::issuePercent($tenant, 'WIN', 10, 7);

        $this->assertSame('lottery', $auto->auto_source, 'the bot stamps what made the code');
        $body = $this->tap($tenant, 'admin:discounts');
        $this->assertStringContainsString('OFF20', $body);
        $this->assertStringNotContainsString('WIN-', $body);
        $this->assertStringContainsString('discauto', $body);
        $this->assertStringContainsString('discfind', $body);
    }

    public function test_an_empty_list_says_how_to_make_a_code(): void
    {
        $tenant = $this->shop();
        OfferCode::issuePercent($tenant, 'RAF', 10, 7);

        $body = $this->tap($tenant, 'admin:discounts');
        $this->assertStringContainsString('هنوز کدی نساخته‌اید', $body);
        $this->assertStringNotContainsString('discf:', $body, 'no filters on an empty list');
    }

    public function test_the_filters_split_on_off_and_spent(): void
    {
        $tenant = $this->shop();
        $this->code($tenant, 'LIVE10', 10);
        $this->code($tenant, 'PAUSED', 15, ['is_active' => false]);
        $this->code($tenant, 'OLDONE', 5, ['expires_at' => now()->subDay()]);
        $this->code($tenant, 'FULLUP', 5, ['max_uses' => 2, 'used_count' => 2]);

        $off = $this->tap($tenant, 'discf:off:0');
        $this->assertStringContainsString('PAUSED', $off);
        $this->assertStringNotContainsString('LIVE10', $off);

        $spent = $this->tap($tenant, 'discf:spent:0');
        $this->assertStringContainsString('OLDONE', $spent);
        $this->assertStringContainsString('FULLUP', $spent);
        $this->assertStringNotContainsString('LIVE10', $spent);

        $on = $this->tap($tenant, 'discf:on:0');
        $this->assertStringContainsString('LIVE10', $on);
        $this->assertStringNotContainsString('PAUSED', $on);
        $this->assertStringNotContainsString('OLDONE', $on);
    }

    public function test_a_code_that_has_not_started_yet_is_not_counted_as_usable(): void
    {
        $tenant = $this->shop();
        $this->code($tenant, 'LIVE10', 10);
        $this->code($tenant, 'LATER5', 5, ['starts_at' => now()->addDay()]);

        $this->assertSame(['LIVE10'], DiscountCode::where('tenant_id', $tenant->id)->usable()->pluck('code')->all());
        $this->assertStringNotContainsString('LATER5', $this->tap($tenant, 'discf:on:0'));
    }

    public function test_search_finds_a_part_of_the_code_in_any_case_and_a_value_alone(): void
    {
        $tenant = $this->shop();
        $this->code($tenant, 'SUMMER-OFF', 20);
        $this->code($tenant, 'SPRING', 20);
        $this->code($tenant, 'NOMATCH', 5);
        $auto = OfferCode::issuePercent($tenant, 'WIN', 20, 7);

        $this->tap($tenant, 'discfind');
        $byPart = $this->say($tenant, 'mmer');
        $this->assertStringContainsString('SUMMER-OFF', $byPart);
        $this->assertStringNotContainsString('NOMATCH', $byPart);

        $this->tap($tenant, 'discfind');
        $byValue = $this->say($tenant, '۲۰');
        $this->assertStringContainsString('SUMMER-OFF', $byValue);
        $this->assertStringContainsString('SPRING', $byValue);
        $this->assertStringContainsString($auto->code, $byValue, 'the bot\'s codes are found too, marked');
        $this->assertStringNotContainsString('NOMATCH', $byValue);
    }

    public function test_the_card_leads_with_switch_off_and_delete(): void
    {
        $tenant = $this->shop();
        $d = $this->code($tenant, 'OFF20', 20);

        $body = $this->tap($tenant, 'disc:'.$d->id);
        $this->assertLessThan(strpos($body, 'dset:max_uses'), strpos($body, 'disctoggle:'.$d->id), 'switch off comes before the settings');
        $this->assertStringContainsString('⏸ غیرفعال کردن', $body);

        $this->tap($tenant, 'disctoggle:'.$d->id);
        $this->assertFalse($d->fresh()->is_active);
        $this->assertStringContainsString('▶️ فعال کردن', $this->tap($tenant, 'disc:'.$d->id));
    }

    public function test_an_unused_code_is_deleted_and_a_used_one_is_never(): void
    {
        $tenant = $this->shop();
        $fresh = $this->code($tenant, 'NEVERUSED', 10);
        $used = $this->code($tenant, 'SOLDSOME', 10, ['used_count' => 3]);

        $this->tap($tenant, 'discdel:'.$fresh->id);
        $this->assertNull($fresh->fresh(), 'a code nobody used goes for good');

        $ask = $this->tap($tenant, 'discdelask:'.$used->id);
        $this->assertStringContainsString('discarch:'.$used->id, $ask);
        $this->assertStringContainsString('discoff:'.$used->id, $ask);
        $this->assertStringNotContainsString('discdel:'.$used->id, $ask);

        $this->tap($tenant, 'discdel:'.$used->id); // a replayed or hand-made delete
        $this->assertNotNull($used->fresh(), 'a used code is never deleted');

        $this->tap($tenant, 'discarch:'.$used->id);
        $archived = $used->fresh();
        $this->assertNotNull($archived->archived_at);
        $this->assertFalse($archived->is_active);
        $this->assertStringNotContainsString('SOLDSOME', $this->tap($tenant, 'admin:discounts'));
    }

    public function test_the_bots_codes_are_grouped_and_the_dead_ones_cleaned_up(): void
    {
        $tenant = $this->shop();
        $mine = $this->code($tenant, 'MINE', 10, ['expires_at' => now()->subDay()]);
        $live = OfferCode::issuePercent($tenant, 'WIN', 10, 7);
        $expired = OfferCode::issuePercent($tenant, 'WIN', 10, 7);
        $expired->update(['expires_at' => now()->subDay()]);
        $spent = OfferCode::issuePercent($tenant, 'RAF', 10, 7);
        $spent->update(['used_count' => 1]);

        $overview = $this->tap($tenant, 'discauto');
        $this->assertStringContainsString('گردونه شانس', $overview);
        $this->assertStringContainsString('disccleanask', $overview);

        $list = $this->tap($tenant, 'discautol:lottery:0');
        $this->assertStringContainsString($live->code, $list);
        $this->assertStringNotContainsString($expired->code, $list, 'only the codes a customer can still use');

        $this->tap($tenant, 'discclean');
        $this->assertNull($expired->fresh(), 'an unused dead code goes');
        $this->assertNotNull($spent->fresh()?->archived_at, 'a used one is archived, its history kept');
        $this->assertNull($live->fresh()->archived_at, 'a live one stays');
        $this->assertNotNull($mine->fresh(), 'the shop\'s own codes are never cleaned');
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'tidy-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    private function code(Tenant $tenant, string $code, int $value, array $extra = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'tenant_id' => $tenant->id, 'code' => $code, 'type' => 'percent', 'value' => $value,
            'is_active' => true, 'used_count' => 0,
        ], $extra));
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => random_int(2, 9999), 'date' => 1000, 'text' => $text,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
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
}
