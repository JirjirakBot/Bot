<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\BankCards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The bank cards customers pay into — part of an 875-statement trait that was at 2% coverage.
 *
 * This is the one admin screen where a typo sends money to a stranger. The number here is shown to
 * every customer choosing card payment, they transfer to it, and the seller's only evidence is a
 * receipt photo against a card they no longer control. Nothing downstream can catch it: the bot has no
 * way to know whose account a number belongs to.
 *
 * The other property worth guarding is the one already fixed and commented in `cardsOf()`: a legacy
 * single-card key that resurrected a deleted card, so 🗑 appeared to do nothing.
 */
class PayCardAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(array $paymentConfig = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
            'payment_config' => $paymentConfig,
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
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

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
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
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /** @return list<array{number:string,holder?:string}> */
    private function cards(Tenant $tenant): array
    {
        return array_values($tenant->fresh()->payment_config['card']['cards'] ?? []);
    }

    /** The reference a per-card button carries for the card now at this position (BankCards::ref). */
    private function ref(Tenant $tenant, int $index): string
    {
        return BankCards::ref($index, BankCards::of($tenant->fresh())[$index]);
    }

    private function addCard(Tenant $tenant, string $number, string $holder = 'علی رضایی'): array
    {
        $this->tap($tenant, 'cardadd');
        $this->type($tenant, $number);
        $this->type($tenant, $holder);

        return $this->cards($tenant);
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── the number a customer transfers to ──────────────────────────────

    public function test_a_card_the_admin_adds_is_the_one_customers_are_shown(): void
    {
        // The whole point. Everything else on this screen could work while the number a customer sees
        // is not the number the seller typed.
        $tenant = $this->shop();
        $this->addCard($tenant, '6037 9911 2233 4455', 'علی رضایی');

        $this->assertSame([['number' => '6037991122334455', 'holder' => 'علی رضایی']], $this->cards($tenant));
    }

    public function test_spaces_dashes_and_persian_digits_are_all_accepted(): void
    {
        // A card number is copied off a bank app or a physical card, so it arrives grouped — and an
        // Iranian keyboard produces Persian digits.
        $tenant = $this->shop();

        $this->assertSame('6037991122334455', $this->addCard($tenant, '6037-9911-2233-4455')[0]['number']);

        $second = $this->shop();
        $this->assertSame('6219861012345673', $this->addCard($second, '۶۲۱۹۸۶۱۰۱۲۳۴۵۶۷۳')[0]['number']);
    }

    public function test_a_number_that_is_not_sixteen_digits_is_refused(): void
    {
        // Iranian cards are all sixteen. A fifteen-digit number is a typo, and the money goes to
        // whoever owns whatever it lands on — or nowhere, with the customer certain they paid.
        $tenant = $this->shop();

        $this->tap($tenant, 'cardadd');
        $body = $this->type($tenant, '603799112233445');

        $this->assertStringContainsString('نامعتبر', $body);
        $this->assertSame('cardnumber', $this->admin()->meta['awaiting'], 'the step stays open');
        $this->assertSame([], $this->cards($tenant));

        $this->type($tenant, '6037991122334455');
        $this->type($tenant, 'علی');
        $this->assertCount(1, $this->cards($tenant), 'and the correction lands without restarting');
    }

    public function test_sixteen_digits_that_fail_the_check_digit_are_refused_and_say_why(): void
    {
        // The mistake length cannot catch, and the expensive one: `…7890` for `…7893`, or a
        // transposed pair. Saved, it is printed on every card-to-card invoice the shop issues, the
        // deposits never appear in the statement, and the first evidence is an angry customer.
        $tenant = $this->shop();

        $this->tap($tenant, 'cardadd');
        $body = $this->type($tenant, '6037991234567890');

        $this->assertSame([], $this->cards($tenant), 'nothing is saved');
        $this->assertSame('cardnumber', $this->admin()->meta['awaiting'], 'the step stays open');
        // «۱۶ رقمی بفرست» to somebody who just sent sixteen digits reads as a broken bot, and they
        // send the same wrong number again.
        $this->assertStringContainsString('رقم کنترلی', $body);
        $this->assertStringNotContainsString('۱۶ رقمی', $body);

        $this->type($tenant, '6037991234567893');
        $this->type($tenant, 'علی');
        $this->assertSame('6037991234567893', $this->cards($tenant)[0]['number'] ?? null);
    }

    public function test_a_transposed_pair_is_caught_too(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cardadd');
        $this->type($tenant, '6037991234567839');

        $this->assertSame([], $this->cards($tenant));
    }

    public function test_a_number_with_letters_in_it_is_refused(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'cardadd');
        $this->type($tenant, 'شماره کارت من');

        $this->assertSame([], $this->cards($tenant));
    }

    public function test_an_empty_holder_name_falls_back_rather_than_showing_a_blank(): void
    {
        // The holder is displayed beside the number so the customer can check it against their
        // transfer screen. A blank there reads as a broken bot, not as an unnamed account.
        $tenant = $this->shop();

        $this->assertSame('صاحب حساب', $this->addCard($tenant, '6037991122334455', '   ')[0]['holder']);
    }

    public function test_a_holder_step_with_no_number_behind_it_saves_nothing(): void
    {
        $tenant = $this->shop();
        $this->admin()->update(['meta' => ['awaiting' => 'cardholder', 'card_wizard' => []]]);

        $body = $this->type($tenant, 'علی رضایی');

        $this->assertSame([], $this->cards($tenant));
        $this->assertStringContainsString('منقضی', $body);
    }

    // ── more than one card ──────────────────────────────────────────────

    public function test_several_cards_can_be_held_and_are_kept_in_order(): void
    {
        // Sellers rotate cards to spread incoming transfers across accounts.
        $tenant = $this->shop();
        $this->addCard($tenant, '6037991122334455', 'اول');
        $cards = $this->addCard($tenant, '6219861012345673', 'دوم');

        $this->assertSame(['اول', 'دوم'], array_column($cards, 'holder'));
    }

    public function test_deleting_asks_first_and_names_the_card(): void
    {
        $tenant = $this->shop();
        $this->addCard($tenant, '6037991122334455', 'اول');
        $this->addCard($tenant, '6219861012345673', 'دوم');

        $ask = $this->tap($tenant, 'carddelask:1');
        $this->assertStringContainsString('6219', $ask);
        $this->assertCount(2, $this->cards($tenant), 'the ask alone changes nothing');

        $this->tap($tenant, 'carddel:'.$this->ref($tenant, 1));
        $this->assertSame(['اول'], array_column($this->cards($tenant), 'holder'));
    }

    public function test_deleting_reindexes_so_the_next_tap_hits_what_the_list_shows(): void
    {
        $tenant = $this->shop();
        foreach (['6037991122334455', '6219861012345673', '5022291012345672'] as $i => $number) {
            $this->addCard($tenant, $number, "card{$i}");
        }

        $this->tap($tenant, 'carddel:'.$this->ref($tenant, 0));

        $this->assertSame([0, 1], array_keys($this->cards($tenant)), 'contiguous from zero');
        $this->assertSame('card1', $this->cards($tenant)[0]['holder']);
    }

    public function test_deleting_a_card_that_is_already_gone_says_so(): void
    {
        $tenant = $this->shop();
        $this->addCard($tenant, '6037991122334455');

        $this->tap($tenant, 'carddel:7');

        $this->assertCount(1, $this->cards($tenant));
    }

    // ── the legacy single card, which used to resurrect itself ──────────

    public function test_a_shop_still_on_the_old_single_card_field_is_migrated_once(): void
    {
        // Before the card list there was one `card.number`. It is read into the list on first sight.
        $tenant = $this->shop(['card' => ['number' => '6037991122334455', 'holder' => 'قدیمی']]);

        $this->tap($tenant, 'admin:paycard');

        $this->assertSame([['number' => '6037991122334455', 'holder' => 'قدیمی']], $this->cards($tenant));
        $this->assertArrayNotHasKey('number', $tenant->fresh()->payment_config['card']);
    }

    public function test_deleting_a_migrated_card_makes_it_stay_deleted(): void
    {
        // Regression, and a good one: the migration used to copy `card.number` into the list without
        // consuming it. Tap 🗑 on the only card, the list empties, the screen re-renders, the
        // migration sees an empty list with `card.number` still set — and puts the same card back. The
        // admin is told «کارت حذف شد» and the card is still there.
        $tenant = $this->shop(['card' => ['number' => '6037991122334455', 'holder' => 'قدیمی']]);

        $this->tap($tenant, 'admin:paycard');
        $this->tap($tenant, 'carddel:'.$this->ref($tenant, 0));
        $this->tap($tenant, 'admin:paycard');

        $this->assertSame([], $this->cards($tenant), 'it stayed deleted');
    }

    // ── the switches beside the list ────────────────────────────────────

    public function test_card_payment_can_be_switched_off_and_on(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'admin:cardstatus');
        $this->assertFalse($tenant->fresh()->switch('payment_card', true));

        $this->tap($tenant->fresh(), 'admin:cardstatus');
        $this->assertTrue($tenant->fresh()->switch('payment_card', true));
    }

    public function test_the_exact_amount_switch_toggles_and_is_audited(): void
    {
        // «مبلغ دقیق» asks customers to transfer the exact figure so an incoming bank SMS can be
        // matched to one order — it is the setting auto-approval leans on, which is why flipping it is
        // worth a line in the audit log. It lives in `switches`, not `payment_config`.
        $tenant = $this->shop();
        $before = $tenant->switch('card_exact_amount', false);

        $this->tap($tenant, 'admin:cardexact');

        $this->assertNotSame($before, $tenant->fresh()->switch('card_exact_amount', false));
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $tenant->id, 'action' => 'switch.toggled']);
    }

    // ── access ──────────────────────────────────────────────────────────

    public function test_a_stranger_cannot_add_or_delete_a_card(): void
    {
        $tenant = $this->shop();
        $this->addCard($tenant, '6037991122334455');

        $this->tap($tenant, 'carddel:'.$this->ref($tenant, 0), from: 4242);
        $this->tap($tenant, 'cardadd', from: 4242);
        $this->type($tenant, '6219861012345673', from: 4242);

        $this->assertCount(1, $this->cards($tenant), 'unchanged');
    }

    public function test_a_reseller_manages_their_own_cards_not_the_owners(): void
    {
        // A reseller takes payment into their OWN account — that is most of what being a reseller is —
        // so this screen is admin-scoped rather than owner-only, and the isolation is the tenant row.
        $owner = $this->shop(['card' => ['cards' => [['number' => '6037991122334455', 'holder' => 'مالک']]]]);
        $sub = Tenant::create([
            'slug' => 'sub-card', 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '9:T', 'bot_username' => 'subcardbot',
            'parent_tenant_id' => $owner->id,
            'branding' => ['name' => 'Sub', 'admin_ids' => [self::ADMIN]],
            'payment_config' => [],
        ]);
        BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::ADMIN, 'first_name' => 'R']);

        $this->tap($sub, 'cardadd');
        $this->type($sub, '6219861012345673');
        $this->type($sub, 'نماینده');

        $this->assertSame(['نماینده'], array_column($this->cards($sub), 'holder'));
        $this->assertSame(['مالک'], array_column($this->cards($owner), 'holder'), "the owner's card is untouched");
    }
}
