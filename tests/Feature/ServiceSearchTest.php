<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\MyServicesScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\Pager;
use App\Support\Switches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Finding one service in a list of forty.
 *
 * A service is named for its panel account, and that name is unique per PANEL rather than per person
 * — so a customer's list is a column of near-identical strings, told apart only by a node name the
 * bot appends when it notices the collision. Paging through that is not a list, it is a haystack, and
 * the customer already knows the needle: the name they gave it, the country they bought it for, or
 * «the expired one».
 *
 * So all of those are searched, and the list only offers the search once it stops fitting on a
 * screen: a customer with three services can already see all three.
 */
class ServiceSearchTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 8200;

    private static int $updateId = 700;

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'find', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:FIND', 'bot_username' => 'findbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function customer(Tenant $tenant): BotUser
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::CUSTOMER)->firstOrFail();
    }

    private function service(Tenant $tenant, string $externalId, array $attrs = [], ?Location $location = null): Account
    {
        $user = $this->customer($tenant);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);

        return Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'order_id' => $order->id,
            'panel_id' => $location?->panel_id ?? $this->panel($tenant)->id,
            'location_id' => $location?->id,
            'external_id' => $externalId, 'sub_token' => 't'.$order->id,
            'status' => 'active', 'used_traffic_bytes' => 0,
        ], $attrs));
    }

    private function panel(Tenant $tenant, string $name = 'DE'): Panel
    {
        return Panel::firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => $name],
            ['type' => '3x-ui', 'base_url' => 'http://'.$name.'.test', 'token' => 't', 'status' => 'active', 'audience' => 'all'],
        );
    }

    private function location(Tenant $tenant, string $panelName, string $name): Location
    {
        $panel = $this->panel($tenant, $panelName);

        return Location::create([
            'tenant_id' => $tenant->id, 'panel_id' => $panel->id, 'name' => $name,
            'external_ref' => '1', 'sale_enabled' => true, 'sort_order' => 0,
        ]);
    }

    private function feed(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(array_merge(['update_id' => self::$updateId++], $payload), Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function tap(Tenant $tenant, string $data): string
    {
        return $this->feed($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
                'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            ],
        ]]);
    }

    private function say(Tenant $tenant, string $text): string
    {
        return $this->feed($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::CUSTOMER, 'type' => 'private'],
            'from' => ['id' => self::CUSTOMER, 'is_bot' => false, 'first_name' => 'C'],
            'text' => $text,
        ]]);
    }

    private function fill(Tenant $tenant, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->service($tenant, 'filler_'.$i);
        }
    }

    // ── when it is offered ─────────────────────────────────────────────

    /** A list that fits on a screen needs no search; a list that does not, does. */
    public function test_the_search_appears_only_once_the_list_stops_fitting(): void
    {
        $tenant = $this->shop();
        $this->fill($tenant, Pager::PER_PAGE);

        $this->assertStringNotContainsString('svcfind', $this->tap($tenant, 'menu:services'));

        $this->service($tenant, 'one_more');

        $this->assertStringContainsString('svcfind', $this->tap($tenant, 'menu:services'));
    }

    // ── what it matches ────────────────────────────────────────────────

    public function test_a_service_is_found_by_the_name_the_customer_gave_it(): void
    {
        $tenant = $this->shop();
        $this->fill($tenant, 12);
        $wanted = $this->service($tenant, 'x_99', ['meta' => ['label' => 'ali-office']]);

        $this->tap($tenant, 'svcfind');
        $out = $this->say($tenant, 'office');

        $this->assertStringContainsString("svc:{$wanted->id}", $out);
        $this->assertStringNotContainsString('svc:1"', $out, 'the fillers are not results');
        $this->assertSame('office', $this->customer($tenant)->meta['svc_search']);
    }

    public function test_a_service_is_found_by_its_panel_username(): void
    {
        $tenant = $this->shop();
        $this->fill($tenant, 12);
        $wanted = $this->service($tenant, 'hakimham_552');

        $this->tap($tenant, 'svcfind');
        $out = $this->say($tenant, 'hakimham');

        $this->assertStringContainsString("svc:{$wanted->id}", $out);
    }

    /** «the German one» is how customers think of a service, so the node is searched too. */
    public function test_a_service_is_found_by_its_location(): void
    {
        $tenant = $this->shop();
        $this->fill($tenant, 12);
        $germany = $this->location($tenant, 'EU', 'آلمان');
        $wanted = $this->service($tenant, 'de_1', [], $germany);

        $this->tap($tenant, 'svcfind');
        $out = $this->say($tenant, 'آلمان');

        $this->assertStringContainsString("svc:{$wanted->id}", $out);
    }

    /** The column says `expired`; the customer types «منقضی». Only one of those is a real word. */
    public function test_a_status_word_finds_the_services_in_that_state(): void
    {
        $tenant = $this->shop();
        $this->fill($tenant, 12);
        $expired = $this->service($tenant, 'old_1', ['status' => 'expired']);

        $this->tap($tenant, 'svcfind');
        $out = $this->say($tenant, 'منقضی');

        $this->assertStringContainsString("svc:{$expired->id}", $out);
    }

    // ── the edges ──────────────────────────────────────────────────────

    public function test_one_letter_is_refused_rather_than_matching_everything(): void
    {
        $tenant = $this->shop();
        $this->fill($tenant, 12);

        $this->tap($tenant, 'svcfind');
        $out = $this->say($tenant, 'a');

        $this->assertStringContainsString('۲ حرف', $out);
        $this->assertSame('svcfind', $this->customer($tenant)->meta['awaiting'], 're-armed so they can retry');
    }

    public function test_nothing_found_says_so_and_offers_the_way_back(): void
    {
        $tenant = $this->shop();
        $this->fill($tenant, 12);

        $this->tap($tenant, 'svcfind');
        $out = $this->say($tenant, 'zzzzz');

        $this->assertStringContainsString('پیدا نشد', $out);
        $this->assertStringContainsString('menu:services', $out);
    }

    /** A search must never be a way to read somebody else's list. */
    public function test_the_search_only_ever_sees_the_customers_own_services(): void
    {
        $tenant = $this->shop();
        $this->fill($tenant, 12);

        $stranger = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8999, 'first_name' => 'S']);
        $order = Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $stranger->id, 'type' => 'new',
            'status' => 'active', 'amount' => 1000, 'currency' => 'IRT', 'meta' => [],
        ]);
        $theirs = Account::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $stranger->id, 'order_id' => $order->id,
            'panel_id' => $this->panel($tenant)->id, 'external_id' => 'secret_service',
            'sub_token' => 'zz', 'status' => 'active', 'used_traffic_bytes' => 0,
        ]);

        $this->tap($tenant, 'svcfind');
        $out = $this->say($tenant, 'secret');

        $this->assertStringNotContainsString("svc:{$theirs->id}", $out);
        $this->assertStringContainsString('پیدا نشد', $out);
    }

    /** The results page like any other list — the words live on the user, not in callback data. */
    public function test_results_are_paged_without_carrying_the_words_in_the_callback(): void
    {
        $tenant = $this->shop();
        for ($i = 0; $i < Pager::PER_PAGE + 3; $i++) {
            $this->service($tenant, 'match_'.$i, ['meta' => ['label' => 'office-'.$i]]);
        }

        $this->tap($tenant, 'svcfind');
        $first = $this->say($tenant, 'office');

        $this->assertStringContainsString('svcfindpage:1', $first);

        $second = $this->tap($tenant, 'svcfindpage:1');
        $this->assertStringContainsString('office', $second, 'the search survives the page turn');
    }

    // ── two to a row ────────────────────────────────────────────────────

    /** The list is two buttons to a row; a label too long for half a row keeps one, and the order holds. */
    public function test_short_labels_share_a_row_and_a_long_one_keeps_its_own(): void
    {
        $tenant = $this->shop();
        $five = $this->service($tenant, 'five');
        $four = $this->service($tenant, 'four');
        $long = $this->service($tenant, 'a_label_much_longer_than_half_a_row');
        $two = $this->service($tenant, 'two');
        $one = $this->service($tenant, 'one');

        $rows = $this->serviceRows($this->tap($tenant, 'menu:services'));

        // Newest first: one, two | the long one | four, five.
        $this->assertSame([
            ["svc:{$one->id}", "svc:{$two->id}"],
            ["svc:{$long->id}"],
            ["svc:{$four->id}", "svc:{$five->id}"],
        ], $rows);
    }

    public function test_search_results_are_paired_the_same_way(): void
    {
        $tenant = $this->shop();
        $a = $this->service($tenant, 'office-a');
        $b = $this->service($tenant, 'office-b');
        $c = $this->service($tenant, 'office-c');

        $this->tap($tenant, 'svcfind');
        $rows = $this->serviceRows($this->say($tenant, 'office'));

        $this->assertSame([["svc:{$c->id}", "svc:{$b->id}"], ["svc:{$a->id}"]], $rows, 'an odd one out sits alone at the end');
    }

    /** «📐 چیدمان منو» carries the switch, and switched off every service gets its own row again. */
    public function test_the_shop_can_switch_back_to_one_per_row(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['admin_ids' => [self::CUSTOMER]])]);
        $a = $this->service($tenant, 'a');
        $b = $this->service($tenant, 'b');

        $this->assertStringContainsString('admin:toggle:'.MyServicesScreen::TWO_PER_ROW, $this->tap($tenant, 'admin:menulayout'));
        $this->tap($tenant, 'admin:toggle:'.MyServicesScreen::TWO_PER_ROW);
        $this->assertFalse(Switches::enabled($tenant->fresh(), MyServicesScreen::TWO_PER_ROW));

        $this->assertSame([["svc:{$b->id}"], ["svc:{$a->id}"]], $this->serviceRows($this->tap($tenant, 'menu:services')));
    }

    /** @return list<list<string>> the service buttons' callbacks, row by row */
    private function serviceRows(string $sent): array
    {
        preg_match_all('/"inline_keyboard":(\[.*?\]\])\}/s', $sent, $m);
        $keyboard = json_decode((string) end($m[1]), true) ?? [];
        $rows = [];
        foreach ($keyboard as $row) {
            $calls = array_values(array_filter(array_map(fn ($b) => $b['callback_data'] ?? '', $row), fn ($c) => preg_match('/^svc:\d+$/', $c)));
            if ($calls !== []) {
                $rows[] = $calls;
            }
        }

        return $rows;
    }
}
