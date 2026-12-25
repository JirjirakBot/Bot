<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Jobs\DeliverReceiptForReviewJob;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Payments\Exceptions\InvoiceRefused;
use App\Payments\PaymentManager;
use App\Services\PaymentReviewService;
use App\Support\CardInvoiceMessage;
use App\Support\OfflineCrypto;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
use App\Support\ReceiptNotice;
use App\Support\TelegramSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * «💎 ارز دیجیتال (واریز دستی)» — the shop's own wallets, paid by hand, approved by a person. No chain and no external
 * service: the only moving parts are the wallet list, the rate, the customer's proof and the reviewer's tap.
 */
class OfflineCryptoTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const OWNER = 900;

    private const BUYER = 555;

    private const TRON = 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE';

    private const TXID = 'a3f1c9e2b7d4058613fe2a9c0d7b6e5f4a3b2c1d0e9f8a7b6c5d4e3f2a1b0c9d';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        BotFactory::fakeUsing(fn () => Nutgram::fake());
        PlatformSetting::put('usd_irt_rate', '100000');
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());

        $this->tenant = Tenant::create([
            'slug' => 'oc'.random_int(1, 99999), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:OC', 'bot_username' => 'ocbot', 'branding' => ['name' => 'Shop', 'admin_ids' => [self::OWNER]],
            'switches' => ['payment_offlinecrypto' => true],
        ]);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);
        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => self::BUYER, 'first_name' => 'Buyer', 'wallet_balance' => 0]);
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        parent::tearDown();
    }

    private function wallet(array $over = []): int
    {
        return OfflineCrypto::add($this->tenant, $over + ['coin' => 'USDT', 'network' => 'TRC20', 'address' => self::TRON, 'rate' => 0]);
    }

    /** @return array{Order, BotUser} a pending 250,000-Toman wallet top-up */
    private function order(): array
    {
        $user = BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::BUYER)->firstOrFail();

        return [Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]), $user];
    }

    private function admin(): BotUser
    {
        return BotUser::where('tenant_id', $this->tenant->id)->where('telegram_id', self::OWNER)->firstOrFail();
    }

    private function photo(string $fileId = 'F1', string $unique = 'U1'): array
    {
        return $this->dispatchUpdate($this->tenant, ['message' => [
            'message_id' => random_int(2, 999999), 'date' => time(),
            'chat' => ['id' => self::BUYER, 'type' => 'private'], 'from' => ['id' => self::BUYER, 'is_bot' => false, 'first_name' => 'U'],
            'photo' => [['file_id' => $fileId, 'file_unique_id' => $unique, 'width' => 800, 'height' => 600]],
        ]]);
    }

    // ── the pure parts ──────────────────────────────────────────────────

    public function test_the_coin_amount_rounds_up_so_a_customer_is_never_asked_for_less_than_the_price(): void
    {
        $this->assertSame('2.64', OfflineCrypto::amount(250000, 95000, 'USDT'));     // 2.6315… up to the cent
        $this->assertSame('2.5', OfflineCrypto::amount(250000, 100000, 'USDT'));     // exact, trailing zero trimmed
        $this->assertSame('0.000527', OfflineCrypto::amount(250000, 475000000, 'BTC'));   // 0.00052631… up at 6 decimals
        $this->assertSame('0.01', OfflineCrypto::amount(1, 100000, 'USDT'), 'never zero');
        $this->assertSame('0', OfflineCrypto::amount(250000, 0, 'USDT'), 'no rate, no amount');
    }

    public function test_a_transaction_hash_is_one_plausible_token_or_an_explorer_link(): void
    {
        $this->assertSame(self::TXID, OfflineCrypto::parseTxid('  '.self::TXID.' '));
        $this->assertSame(self::TXID, OfflineCrypto::parseTxid('https://tronscan.org/#/transaction/'.self::TXID));
        $this->assertSame(self::TXID, OfflineCrypto::parseTxid('https://explorer.example/tx/'.self::TXID.'?from=app'));
        $this->assertSame(self::TXID, OfflineCrypto::parseTxid('0x'.self::TXID), 'one transfer, with or without 0x');
        $this->assertSame(self::TXID, OfflineCrypto::parseTxid('0X'.strtoupper(self::TXID)), 'and in any letter case');
        $this->assertSame(self::TXID, OfflineCrypto::parseTxid('https://bscscan.com/tx/0x'.strtoupper(self::TXID)));
        $this->assertSame('5KtPn1LGuxhFiwjxErkxTb4XHbpqEYcRhzfDLPz1sKU3', OfflineCrypto::parseTxid('5KtPn1LGuxhFiwjxErkxTb4XHbpqEYcRhzfDLPz1sKU3'), 'a base58 id is case-sensitive and stays as typed');
        $this->assertNull(OfflineCrypto::parseTxid('I paid please check'));
        $this->assertNull(OfflineCrypto::parseTxid('abc'));
        $this->assertNull(OfflineCrypto::parseTxid(str_repeat('a', 200)));
        $this->assertNull(OfflineCrypto::parseTxid(str_repeat('a', 101)), 'payments.txid is 100 wide — longer is refused, not a database error');
        $this->assertNotNull(OfflineCrypto::parseTxid(str_repeat('a', 100)));
    }

    public function test_addresses_are_checked_where_the_bot_has_a_validator(): void
    {
        $this->assertTrue(OfflineCrypto::validAddress(self::TRON, 'TRC20'));
        $this->assertFalse(OfflineCrypto::validAddress('0x742d35Cc6634C0532925a3b844Bc454e4438f44e', 'TRC20'));
        $this->assertTrue(OfflineCrypto::validAddress('0x742d35Cc6634C0532925a3b844Bc454e4438f44e', 'BEP20'));
        $this->assertFalse(OfflineCrypto::validAddress(self::TRON, 'BEP20'));
        $this->assertTrue(OfflineCrypto::validAddress('D8vFz4p1L37jdg47HXKt5kyhpUNsCDwRFd', 'Dogecoin'), 'a network the bot has never heard of is only sanity-checked');
        $this->assertFalse(OfflineCrypto::validAddress('short', 'Dogecoin'));
        $this->assertFalse(OfflineCrypto::validAddress('has a space inside it 12345', 'Dogecoin'));
    }

    /** The network is typed freely: its everyday spellings are checked too. */
    public function test_a_mistyped_address_is_caught_under_any_spelling_of_the_network(): void
    {
        foreach (['TRC20', 'trc-20', 'Tron', 'TRX', 'TRC 20'] as $network) {
            $this->assertTrue(OfflineCrypto::validAddress(self::TRON, $network), $network);
            $this->assertFalse(OfflineCrypto::validAddress(substr(self::TRON, 0, 33).'F', $network), $network);
        }
        $this->assertFalse(OfflineCrypto::validAddress(self::TRON, 'BSC'));
    }

    public function test_a_wallet_is_ready_only_when_on_and_there_is_a_rate_to_price_it_by(): void
    {
        $usdt = $this->wallet();                                   // follows the market
        $btc = $this->wallet(['coin' => 'BTC', 'network' => 'Bitcoin', 'address' => '1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2']);   // no market, no rate
        $ton = $this->wallet(['coin' => 'TON', 'network' => 'TON', 'address' => 'UQCDrgGaI6gWK-qlyxx6YU6O_aFKoDK0hsm8SYhNg5X7ykZc']);   // TON market not read yet

        $this->assertTrue(OfflineCrypto::ready($this->tenant->fresh(), $usdt));
        $this->assertFalse(OfflineCrypto::ready($this->tenant->fresh(), $btc));
        $this->assertFalse(OfflineCrypto::ready($this->tenant->fresh(), $ton));

        OfflineCrypto::update($this->tenant->fresh(), $btc, ['rate' => 4_750_000_000]);
        $this->assertTrue(OfflineCrypto::ready($this->tenant->fresh(), $btc));
        OfflineCrypto::update($this->tenant->fresh(), $usdt, ['active' => false]);
        $this->assertFalse(OfflineCrypto::ready($this->tenant->fresh(), $usdt));

        $this->assertSame([$btc], array_column(OfflineCrypto::readyWallets($this->tenant->fresh()), 'id'));
    }

    // ── the admin: list, ➕ wizard, view, edit, toggle, 🗑 ───────────────

    public function test_the_admin_adds_a_wallet_one_prompt_at_a_time_and_sees_it_in_the_list(): void
    {
        $this->tap($this->tenant, 'admin:offlinecrypto', self::OWNER);
        $this->assertButton('ocwnew');

        $this->tap($this->tenant, 'ocwnew', self::OWNER);
        $this->tap($this->tenant, 'ocwcoin:USDT', self::OWNER);
        $this->assertButton('ocwnet:0');
        $this->tap($this->tenant, 'ocwnet:0', self::OWNER);                      // TRC20
        $this->assertArmed($this->admin(), 'ocwaddr');

        // A wrong address is asked again, not stored.
        $this->say($this->tenant, '0x742d35Cc6634C0532925a3b844Bc454e4438f44e', self::OWNER);
        $this->assertArmed($this->admin(), 'ocwaddr');
        $this->assertSame([], OfflineCrypto::all($this->tenant->fresh()));

        $this->say($this->tenant, self::TRON, self::OWNER);
        $this->assertArmed($this->admin(), 'ocwmemo');
        $this->assertButton('ocwskip:memo');
        $this->tap($this->tenant, 'ocwskip:memo', self::OWNER);
        $this->assertArmed($this->admin(), 'ocwlabel');
        $this->say($this->tenant, 'کیف پول اصلی', self::OWNER);
        $this->assertArmed($this->admin(), 'ocwrate');
        $this->assertButton('ocwmarket');
        $this->tap($this->tenant, 'ocwmarket', self::OWNER);

        $this->assertNoWizard($this->admin());
        [$w] = OfflineCrypto::all($this->tenant->fresh());
        $this->assertSame(['USDT', 'TRC20', self::TRON, '', 'کیف پول اصلی', 0, true], [$w['coin'], $w['network'], $w['address'], $w['memo'], $w['label'], $w['rate'], $w['active']]);

        $this->tap($this->tenant, 'admin:offlinecrypto', self::OWNER);
        $this->assertButton("ocw:{$w['id']}");
        $this->assertButton("ocwdelask:{$w['id']}");
        $this->assertButton('ocwnew');
    }

    public function test_a_coin_and_network_the_admin_types_by_hand_need_their_own_rate(): void
    {
        $this->tap($this->tenant, 'ocwnew', self::OWNER);
        $this->tap($this->tenant, 'ocwcoin:x', self::OWNER);
        $this->say($this->tenant, 'not a symbol!', self::OWNER);
        $this->assertArmed($this->admin(), 'ocwcoin');
        $this->say($this->tenant, 'doge', self::OWNER);
        $this->tap($this->tenant, 'ocwnet:x', self::OWNER);
        $this->say($this->tenant, 'Dogecoin', self::OWNER);
        $this->say($this->tenant, 'D8vFz4p1L37jdg47HXKt5kyhpUNsCDwRFd', self::OWNER);
        $this->say($this->tenant, 'tag-77', self::OWNER);          // memo
        $this->tap($this->tenant, 'ocwskip:label', self::OWNER);
        $this->assertArmed($this->admin(), 'ocwrate');
        $this->assertNotContains('ocwmarket', $this->callbacks(), 'DOGE has no market behind it');
        $this->say($this->tenant, 'abc', self::OWNER);
        $this->assertArmed($this->admin(), 'ocwrate');
        $this->say($this->tenant, '۳۵۰۰', self::OWNER);

        [$w] = OfflineCrypto::all($this->tenant->fresh());
        $this->assertSame(['DOGE', 'Dogecoin', 'tag-77', 3500], [$w['coin'], $w['network'], $w['memo'], $w['rate']]);
    }

    public function test_cancelling_mid_wizard_stores_nothing_and_returns_to_the_list(): void
    {
        $this->tap($this->tenant, 'ocwnew', self::OWNER);
        $this->tap($this->tenant, 'ocwcoin:USDT', self::OWNER);
        $this->tap($this->tenant, 'ocwnet:0', self::OWNER);
        $this->say($this->tenant, self::TRON, self::OWNER);

        $this->cancelWizard($this->tenant, self::OWNER);

        $this->assertNoWizard($this->admin());
        $this->assertSame([], OfflineCrypto::all($this->tenant->fresh()));
        $this->assertButton('ocwnew');
    }

    public function test_a_wallet_is_viewed_edited_a_field_at_a_time_toggled_and_deleted_behind_a_confirmation(): void
    {
        $id = $this->wallet();
        $this->wallet(['coin' => 'TRX', 'network' => 'TRC20', 'address' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf', 'rate' => 6000]);

        $this->tap($this->tenant, "ocw:{$id}", self::OWNER);
        $this->assertStringContainsString(self::TRON, $this->screenText());
        foreach (['address', 'network', 'memo', 'label', 'rate'] as $field) {
            $this->assertButton("ocwedit:{$id}:{$field}");
        }

        $this->tap($this->tenant, "ocwedit:{$id}:rate", self::OWNER);
        $this->say($this->tenant, 'abc', self::OWNER);
        $this->assertArmed($this->admin(), "ocedit:{$id}:rate");
        $this->say($this->tenant, '95000', self::OWNER);
        $this->assertSame(95000, OfflineCrypto::find($this->tenant->fresh(), $id)['rate']);
        $this->tap($this->tenant, "ocwedit:{$id}:rate", self::OWNER);
        $this->say($this->tenant, '-', self::OWNER);                                   // back to the market
        $this->assertSame(0, OfflineCrypto::find($this->tenant->fresh(), $id)['rate']);

        $this->tap($this->tenant, "ocwedit:{$id}:memo", self::OWNER);
        $this->say($this->tenant, 'memo-1', self::OWNER);
        $this->tap($this->tenant, "ocwedit:{$id}:memo", self::OWNER);
        $this->say($this->tenant, '-', self::OWNER);
        $this->assertSame('', OfflineCrypto::find($this->tenant->fresh(), $id)['memo']);

        $this->tap($this->tenant, "ocwedit:{$id}:address", self::OWNER);
        $this->say($this->tenant, 'not an address', self::OWNER);
        $this->assertSame(self::TRON, OfflineCrypto::find($this->tenant->fresh(), $id)['address']);

        // A cancel on an edit step returns to that wallet.
        $this->tap($this->tenant, "ocwedit:{$id}:label", self::OWNER);
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertStringContainsString(self::TRON, $this->screenText());

        $this->tap($this->tenant, "ocwtog:{$id}", self::OWNER);
        $this->assertFalse(OfflineCrypto::find($this->tenant->fresh(), $id)['active']);

        $this->tap($this->tenant, "ocwdelask:{$id}", self::OWNER);
        $this->assertNotNull(OfflineCrypto::find($this->tenant->fresh(), $id), 'asking is not deleting');
        $this->tap($this->tenant, "ocwdel:{$id}", self::OWNER);
        $this->assertNull(OfflineCrypto::find($this->tenant->fresh(), $id));
        $this->assertCount(1, OfflineCrypto::all($this->tenant->fresh()), "another wallet's id is untouched");
        $this->tap($this->tenant, "ocwdel:{$id}", self::OWNER);   // a stale second tap says so instead of failing
    }

    public function test_only_an_admin_with_the_finance_scope_can_reach_any_of_it(): void
    {
        $id = $this->wallet();

        foreach (['admin:offlinecrypto', 'ocwnew', "ocwdel:{$id}", "ocwtog:{$id}", "ocwedit:{$id}:rate", 'ocwcoin:USDT'] as $tap) {
            $this->tap($this->tenant, $tap, self::BUYER);
        }

        $this->assertNotNull(OfflineCrypto::find($this->tenant->fresh(), $id));
        $this->assertTrue(OfflineCrypto::find($this->tenant->fresh(), $id)['active']);
    }

    public function test_wallets_are_per_shop(): void
    {
        $this->wallet();
        $other = Tenant::create(['slug' => 'oc'.random_int(1, 99999), 'name' => 'O', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '2:OC']);

        $this->assertSame([], OfflineCrypto::all($other));
        $this->assertFalse(PaymentRails::configured($other, 'offlinecrypto'));
        $this->assertTrue(PaymentRails::configured($this->tenant->fresh(), 'offlinecrypto'));
    }

    // ── the customer ────────────────────────────────────────────────────

    public function test_the_customer_picks_a_network_sees_the_exact_amount_and_the_address_and_files_a_hash(): void
    {
        $this->wallet(['label' => 'Main']);
        $this->wallet(['coin' => 'USDT', 'network' => 'BEP20', 'address' => '0x742d35Cc6634C0532925a3b844Bc454e4438f44e', 'memo' => 'm-9']);
        [$order] = $this->order();

        $this->tap($this->tenant, "orderback:{$order->id}", self::BUYER);
        $this->assertButton("pay:{$order->id}:offlinecrypto");

        // The network choice comes first, each option with what it comes to.
        $this->tap($this->tenant, "pay:{$order->id}:offlinecrypto", self::BUYER);
        $this->assertSame(0, Payment::where('rail', 'offlinecrypto')->count(), 'nothing exists until a network is chosen');
        $this->assertCount(2, array_filter($this->callbacks(), fn ($c) => str_starts_with($c, 'payoc:')));
        $this->assertStringContainsString('2.5', $this->screenText().implode(' ', array_column($this->buttons(), 'text')));

        $wallets = OfflineCrypto::all($this->tenant->fresh());
        $this->tap($this->tenant, "payoc:{$order->id}:{$wallets[1]['id']}", self::BUYER);

        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();
        $this->assertSame([$wallets[1]['id'], 'BEP20', $wallets[1]['address'], 'm-9', '2.5', 100000], [
            $payment->payload['oc_wallet'], $payment->payload['oc_network'], $payment->payload['oc_address'], $payment->payload['oc_memo'], $payment->payload['oc_amount'], $payment->payload['oc_rate'],
        ]);
        $text = $this->screenText();
        $this->assertStringContainsString('0x742d35Cc6634C0532925a3b844Bc454e4438f44e', $text);
        $this->assertStringContainsString('2.5', $text);
        $this->assertStringContainsString('m-9', $text);
        $this->assertButton("octx:{$payment->id}");
        $this->assertArmed(BotUser::where('telegram_id', self::BUYER)->firstOrFail(), "ocproof:{$order->id}:{$payment->id}");
        $copies = collect($this->buttons())->pluck('copy_text.text')->filter()->all();
        $this->assertContains('0x742d35Cc6634C0532925a3b844Bc454e4438f44e', $copies);
        $this->assertContains('2.5', $copies);

        // Prose is not a hash; the step stays armed.
        $this->say($this->tenant, 'I have paid, please check', self::BUYER);
        $this->assertNull($payment->fresh()->txid);
        $this->assertArmed(BotUser::where('telegram_id', self::BUYER)->firstOrFail(), "ocproof:{$order->id}:{$payment->id}");

        $this->say($this->tenant, self::TXID, self::BUYER);
        $this->assertSame(self::TXID, $payment->fresh()->txid);
        $this->assertNoWizard(BotUser::where('telegram_id', self::BUYER)->firstOrFail());
        Queue::assertPushed(DeliverReceiptForReviewJob::class, fn ($j) => $j->paymentId === $payment->id);
        $this->assertSame('pending', $payment->fresh()->status, 'nothing is credited until a person approves');
        $this->assertTrue(Payment::whereKey($payment->id)->awaitingReview()->whereIn('rail', Payment::REVIEWED_RAILS)->exists(), 'it is in the card-to-card review queue');
    }

    public function test_a_screenshot_is_filed_as_proof_and_a_reused_one_is_refused(): void
    {
        $id = $this->wallet();
        [$order] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();

        $this->photo('FILE_A', 'UNIQ_A');

        $fresh = $payment->fresh();
        $this->assertSame('FILE_A', $fresh->receipt_path);
        $this->assertSame('FILE_A', $fresh->payload['receipt_file_id']);
        Queue::assertPushed(DeliverReceiptForReviewJob::class);

        // The same screenshot behind a second payment is a re-used proof.
        [$second] = $this->order();
        $this->tap($this->tenant, "payoc:{$second->id}:{$id}", self::BUYER);
        $other = Payment::where('rail', 'offlinecrypto')->where('id', '!=', $payment->id)->firstOrFail();
        $this->photo('FILE_A2', 'UNIQ_A');
        $this->assertNull($other->fresh()->receipt_path);
    }

    public function test_a_hash_already_behind_another_payment_is_refused_and_a_second_proof_can_follow_the_first(): void
    {
        $id = $this->wallet();
        [$order] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();
        $this->say($this->tenant, self::TXID, self::BUYER);

        // The customer adds a screenshot afterwards: the re-armed step takes it and the card is re-delivered.
        $this->tap($this->tenant, "octx:{$payment->id}", self::BUYER);
        $this->photo('FILE_B', 'UNIQ_B');
        $this->assertSame(self::TXID, $payment->fresh()->txid);
        $this->assertSame('FILE_B', $payment->fresh()->receipt_path);

        [$second] = $this->order();
        $this->tap($this->tenant, "payoc:{$second->id}:{$id}", self::BUYER);
        $other = Payment::where('rail', 'offlinecrypto')->where('id', '!=', $payment->id)->firstOrFail();
        $this->say($this->tenant, self::TXID, self::BUYER);
        $this->assertNull($other->fresh()->txid, 'one transfer pays one order');
    }

    public function test_a_stranger_cannot_file_proof_on_someone_elses_invoice(): void
    {
        $id = $this->wallet();
        [$order] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();

        BotUser::create(['tenant_id' => $this->tenant->id, 'telegram_id' => 777, 'first_name' => 'Stranger']);
        $this->tap($this->tenant, "octx:{$payment->id}", 777);
        $this->assertStringContainsString('دیگر باز نیست', $this->alerts());
        $this->assertNull($payment->fresh()->txid);
    }

    public function test_the_reviewer_sees_the_wallet_amount_and_proof_and_approving_credits_the_order_once(): void
    {
        $id = $this->wallet();
        [$order, $user] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();
        $this->say($this->tenant, self::TXID, self::BUYER);

        $caption = ReceiptNotice::caption($payment->fresh());
        foreach ([self::TRON, 'TRC20', '2.5', self::TXID, 'ارز دیجیتال (واریز دستی)'] as $needle) {
            $this->assertStringContainsString($needle, $caption);
        }

        // The wallet is edited and then deleted after the invoice: the invoice and the card keep what was shown.
        OfflineCrypto::remove($this->tenant->fresh(), $id);
        $this->assertStringContainsString(self::TRON, ReceiptNotice::caption($payment->fresh()));

        $this->tap($this->tenant, "approve:{$payment->id}", self::OWNER);
        $this->assertSame('confirmed', $payment->fresh()->status);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance, 'the order amount in Toman');

        $this->tap($this->tenant, "approve:{$payment->id}", self::OWNER);   // a second tap on a settled card
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_buyer_cannot_approve_their_own_payment(): void
    {
        $id = $this->wallet();
        [$order, $user] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();
        $this->say($this->tenant, self::TXID, self::BUYER);

        $this->tap($this->tenant, "approve:{$payment->id}", self::BUYER);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);
    }

    public function test_the_same_transfer_spelled_another_way_is_still_a_duplicate_and_across_both_crypto_rails(): void
    {
        $id = $this->wallet();
        [$order] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $first = Payment::where('rail', 'offlinecrypto')->firstOrFail();
        $this->say($this->tenant, '0x'.strtoupper(self::TXID), self::BUYER);
        $this->assertSame(self::TXID, $first->fresh()->txid, 'stored in the one canonical spelling');

        [$second] = $this->order();
        $this->tap($this->tenant, "payoc:{$second->id}:{$id}", self::BUYER);
        $other = Payment::where('rail', 'offlinecrypto')->where('id', '!=', $first->id)->firstOrFail();
        $this->say($this->tenant, self::TXID, self::BUYER);
        $this->assertNull($other->fresh()->txid, 'the plain spelling of the same hash is the same transfer');
        $this->say($this->tenant, 'https://tronscan.org/#/transaction/'.strtoupper(self::TXID), self::BUYER);
        $this->assertNull($other->fresh()->txid, 'and so is the explorer link');

        // The on-chain-verified crypto rail files hashes lower-case without 0x; the manual one must meet it halfway.
        [$third, $buyer] = $this->order();
        $wallet = $third->payments()->create(['tenant_id' => $this->tenant->id, 'rail' => 'cryptowallet', 'amount' => 250000, 'currency' => 'IRT', 'status' => 'confirmed', 'txid' => str_repeat('ab', 32)]);
        [$fourth] = $this->order();
        $this->tap($this->tenant, "payoc:{$fourth->id}:{$id}", self::BUYER);
        $this->say($this->tenant, '0x'.strtoupper(str_repeat('ab', 32)), self::BUYER);
        $this->assertNull(Payment::where('order_id', $fourth->id)->where('rail', 'offlinecrypto')->firstOrFail()->txid, 'already behind a cryptowallet payment');

        // Another shop: a transfer is one transfer wherever it is pasted.
        $tenant2 = Tenant::create(['slug' => 'oc2'.random_int(1, 99999), 'name' => 'Two', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT', 'bot_token' => '2:OC', 'bot_username' => 'oc2bot',
            'branding' => ['admin_ids' => [self::OWNER]], 'switches' => ['payment_offlinecrypto' => true]]);
        $buyer2 = BotUser::create(['tenant_id' => $tenant2->id, 'telegram_id' => self::BUYER, 'first_name' => 'B2', 'wallet_balance' => 0]);
        $w2 = OfflineCrypto::add($tenant2, ['coin' => 'USDT', 'network' => 'TRC20', 'address' => self::TRON, 'rate' => 100000]);
        $order2 = Order::create(['tenant_id' => $tenant2->id, 'bot_user_id' => $buyer2->id, 'type' => 'topup', 'status' => 'pending', 'amount' => 250000, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);
        $this->tap($tenant2, "payoc:{$order2->id}:{$w2}", self::BUYER);
        $this->say($tenant2, self::TXID, self::BUYER);
        $this->assertNull(Payment::where('tenant_id', $tenant2->id)->where('rail', 'offlinecrypto')->firstOrFail()->txid);
    }

    public function test_a_rejected_proof_frees_its_hash_and_the_closed_invoice_takes_no_more_proof(): void
    {
        $id = $this->wallet();
        [$order, $user] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();
        $this->say($this->tenant, self::TXID, self::BUYER);

        app(PaymentReviewService::class)->reject($payment->fresh(), 'not_found', self::OWNER);
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->txid, 'the hash is given back');
        $this->assertSame(0, (int) $user->fresh()->wallet_balance);

        // Re-submitting on the dead invoice is refused politely and credits nothing; a new invoice is the way.
        $this->tap($this->tenant, "octx:{$payment->id}", self::BUYER);
        $this->assertStringContainsString('دیگر باز نیست', $this->alerts());
        $this->say($this->tenant, self::TXID, self::BUYER);
        $this->assertNull($payment->fresh()->txid);
    }

    public function test_approving_a_second_time_or_after_a_reject_credits_nothing_more(): void
    {
        $id = $this->wallet();
        [$order, $user] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();
        $this->say($this->tenant, self::TXID, self::BUYER);

        $service = app(PaymentReviewService::class);
        $first = $service->approve($payment->fresh(), self::OWNER);
        $second = $service->approve($payment->fresh(), self::OWNER);
        $this->assertTrue($first['processed']);
        $this->assertFalse($second['processed']);
        $this->assertSame(250000, (int) $user->fresh()->wallet_balance);

        $late = $service->reject($payment->fresh(), 'not_found', self::OWNER);
        $this->assertFalse($late['processed'], 'a confirmed payment cannot be rejected afterwards');
        $this->assertSame('confirmed', $payment->fresh()->status);
    }

    public function test_a_wallet_switched_off_or_deleted_after_the_invoice_still_takes_the_proof_and_keeps_its_snapshot(): void
    {
        $id = $this->wallet(['memo' => 'tag-1']);
        [$order] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $payment = Payment::where('rail', 'offlinecrypto')->firstOrFail();

        OfflineCrypto::update($this->tenant->fresh(), $id, ['active' => false, 'address' => '0x742d35Cc6634C0532925a3b844Bc454e4438f44e', 'rate' => 1]);
        $this->tenant->fresh()->update(['switches' => ['payment_offlinecrypto' => false]]);

        $this->tap($this->tenant, "octx:{$payment->id}", self::BUYER);
        $this->say($this->tenant, self::TXID, self::BUYER);

        $this->assertSame(self::TXID, $payment->fresh()->txid, 'the rail being off now does not strand a customer who already paid');
        $caption = ReceiptNotice::caption($payment->fresh());
        $this->assertStringContainsString(self::TRON, $caption, 'the address the customer was shown, not the edited one');
        $this->assertStringContainsString('tag-1', $caption);
        $this->assertStringContainsString('100,000', $caption, 'and the rate it was priced at');
        $this->assertSame('2.5', $payment->fresh()->payload['oc_amount']);
    }

    public function test_changing_a_wallets_network_keeps_the_address_valid_for_it(): void
    {
        $id = $this->wallet();

        $this->tap($this->tenant, "ocwedit:{$id}:network", self::OWNER);
        $this->say($this->tenant, 'BEP20', self::OWNER);   // a Tron address is not a BSC address
        $this->assertSame('TRC20', OfflineCrypto::find($this->tenant->fresh(), $id)['network']);
        $this->assertArmed($this->admin(), "ocedit:{$id}:network");

        $this->say($this->tenant, 'Tron', self::OWNER);    // a name the bot cannot judge by is only sanity-checked
        $this->assertSame('Tron', OfflineCrypto::find($this->tenant->fresh(), $id)['network']);
    }

    public function test_a_single_ready_wallet_goes_straight_to_its_invoice_and_two_ask_first(): void
    {
        $this->wallet();
        [$order] = $this->order();
        $this->tap($this->tenant, "pay:{$order->id}:offlinecrypto", self::BUYER);
        $this->assertSame(1, Payment::where('rail', 'offlinecrypto')->count());

        $this->wallet(['network' => 'BEP20', 'address' => '0x742d35Cc6634C0532925a3b844Bc454e4438f44e']);
        [$order2] = $this->order();
        $this->tap($this->tenant, "pay:{$order2->id}:offlinecrypto", self::BUYER);
        $this->assertSame(1, Payment::where('rail', 'offlinecrypto')->count(), 'two wallets: the customer chooses first');
    }

    public function test_a_wallet_without_a_rate_or_a_market_is_never_priced(): void
    {
        $id = $this->wallet(['coin' => 'TRX', 'network' => 'TRC20', 'address' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf', 'rate' => 0]);
        [$order] = $this->order();

        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);

        $this->assertSame(0, Payment::where('rail', 'offlinecrypto')->count());
        $this->assertFalse(PaymentRails::configured($this->tenant->fresh(), 'offlinecrypto'));

        // A market coin whose market price was never fetched is no better.
        PlatformSetting::put('usd_irt_rate', '0');
        $usdt = $this->wallet();
        $this->assertFalse(OfflineCrypto::ready($this->tenant->fresh(), $usdt));
    }

    /** @return list<array<string,mixed>> the edits the customer's chat received */
    private function customerEdits(Nutgram $fake): array
    {
        $out = [];
        foreach ($fake->getRequestHistory() as $r) {
            if (isset($r['request']) && str_ends_with((string) $r['request']->getUri(), 'editMessageText')) {
                $body = TelegramRequests::decode($r['request']);
                if (is_array($body) && (string) ($body['chat_id'] ?? '') === (string) self::BUYER) {
                    $out[] = $body;
                }
            }
        }

        return $out;
    }

    public function test_the_invoice_message_turns_into_paid_when_approved_and_into_rejected_when_rejected(): void
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();
        $id = $this->wallet();

        [$order, $user] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER, 41);
        $paid = Payment::where('rail', 'offlinecrypto')->sole();
        $this->assertSame(['p' => $paid->id, 'm' => 41], $user->fresh()->meta['invoice_screen'] ?? null);
        $this->say($this->tenant, self::TXID, self::BUYER);
        $before = count($this->customerEdits($fake));

        app(PaymentReviewService::class)->approve($paid->fresh(), self::OWNER);
        $edits = array_slice($this->customerEdits($fake), $before);
        $this->assertCount(1, $edits);
        $this->assertSame('41', (string) $edits[0]['message_id']);
        $this->assertStringContainsString('این فاکتور پرداخت و تأیید شد', (string) $edits[0]['text']);
        $this->assertStringNotContainsString(self::TRON, (string) $edits[0]['text']);
        $this->assertStringNotContainsString('نیازی به فرستادن رسید نیست', (string) $edits[0]['text'], 'that sentence is the bank-SMS card one');
        $this->assertNull($user->fresh()->meta['invoice_screen']);

        [$order2] = $this->order();
        $this->tap($this->tenant, "payoc:{$order2->id}:{$id}", self::BUYER, 52);
        $bad = Payment::where('rail', 'offlinecrypto')->where('id', '!=', $paid->id)->sole();
        $this->say($this->tenant, str_repeat('c', 64), self::BUYER);
        $before = count($this->customerEdits($fake));
        app(PaymentReviewService::class)->reject($bad->fresh(), 'not_found', self::OWNER);
        $edits = array_slice($this->customerEdits($fake), $before);
        $this->assertCount(1, $edits);
        $this->assertSame('52', (string) $edits[0]['message_id']);
        $this->assertStringContainsString('تأیید نشد', (string) $edits[0]['text']);
        $this->assertStringNotContainsString(self::TRON, (string) $edits[0]['text']);
    }

    public function test_an_invoice_the_customer_navigated_away_from_is_not_redrawn_as_paid(): void
    {
        $fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $fake);
        TelegramSender::flushBots();
        $id = $this->wallet();
        [$order, $user] = $this->order();
        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER, 41);
        $payment = Payment::where('rail', 'offlinecrypto')->sole();
        CardInvoiceMessage::released($user->fresh(), 41);
        $this->say($this->tenant, self::TXID, self::BUYER);
        $before = count($this->customerEdits($fake));

        app(PaymentReviewService::class)->approve($payment->fresh(), self::OWNER);

        $this->assertSame([], array_slice($this->customerEdits($fake), $before));
    }

    public function test_a_wallet_address_already_used_by_another_wallet_on_the_same_network_is_refused(): void
    {
        $a = $this->wallet();
        $b = $this->wallet(['network' => 'BEP20', 'address' => '0x742d35Cc6634C0532925a3b844Bc454e4438f44e']);
        $c = $this->wallet(['coin' => 'TRX', 'network' => 'TRC20', 'address' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf', 'rate' => 6000]);

        // c's address edited to a's address, both on TRC20: refused.
        $this->tap($this->tenant, "ocwedit:{$c}:address", self::OWNER);
        $this->say($this->tenant, self::TRON, self::OWNER);
        $this->assertSame('TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf', OfflineCrypto::find($this->tenant->fresh(), $c)['address']);
        $this->assertArmed($this->admin(), "ocedit:{$c}:address");
        $this->cancelWizard($this->tenant, self::OWNER);

        // Moving b onto TRC20 where a's address lives is refused for the same reason when addresses match.
        OfflineCrypto::update($this->tenant->fresh(), $b, ['address' => self::TRON]);   // stored directly: BEP20 + a Tron string
        $this->tap($this->tenant, "ocwedit:{$b}:network", self::OWNER);
        $this->say($this->tenant, 'TRC20', self::OWNER);
        $this->assertSame('BEP20', OfflineCrypto::find($this->tenant->fresh(), $b)['network']);

        // The same address on ANOTHER network is not a duplicate.
        $this->tap($this->tenant, "ocwedit:{$a}:address", self::OWNER);
        $this->say($this->tenant, self::TRON, self::OWNER);   // its own current value: fine
        $this->assertSame(self::TRON, OfflineCrypto::find($this->tenant->fresh(), $a)['address']);
    }

    public function test_a_stale_market_rate_is_never_used_but_a_typed_rate_is_exempt_and_the_admin_hears_once(): void
    {
        $market = $this->wallet();                                               // follows the USDT market
        $typed = $this->wallet(['network' => 'BEP20', 'address' => '0x742d35Cc6634C0532925a3b844Bc454e4438f44e', 'rate' => 95000]);
        [$order] = $this->order();

        // Fresh: both are offered.
        $this->assertCount(2, OfflineCrypto::readyWallets($this->tenant->fresh()));

        // The feed died an hour ago.
        PlatformSetting::put('usd_irt_rate_at', now()->subMinutes(OfflineCrypto::MARKET_MAX_AGE_MINUTES + 5)->toIso8601String());
        $tenant = $this->tenant->fresh();
        $this->assertSame(0, OfflineCrypto::rateFor(OfflineCrypto::find($tenant, $market)));
        $this->assertFalse(OfflineCrypto::ready($tenant, $market));
        $this->assertSame([$typed], array_column(OfflineCrypto::readyWallets($tenant), 'id'), "the seller's own rate is exempt");

        // The picker hides the stale wallet and a stale selection is refused, creating no payment.
        $this->tap($this->tenant, "pay:{$order->id}:offlinecrypto", self::BUYER);   // one ready wallet → straight to its invoice
        $this->assertSame($typed, Payment::where('rail', 'offlinecrypto')->sole()->payload['oc_wallet']);
        [$order2] = $this->order();
        $this->tap($this->tenant, "payoc:{$order2->id}:{$market}", self::BUYER);
        $this->assertSame(1, Payment::where('rail', 'offlinecrypto')->count());

        // The admin was told by the refused tap, and is not told again within the throttle window.
        $this->assertTrue(Cache::has(OfflineCrypto::staleAlertKey($this->tenant)));
        $this->assertFalse(OfflineCrypto::alertStale($this->tenant->fresh()), 'throttled');

        // Back to fresh: usable again.
        PlatformSetting::put('usd_irt_rate_at', now()->toIso8601String());
        $this->assertTrue(OfflineCrypto::ready($this->tenant->fresh(), $market));
    }

    // ── availability ────────────────────────────────────────────────────

    public function test_the_rail_is_offered_only_with_a_ready_wallet_and_only_while_switched_on(): void
    {
        $this->assertFalse(PaymentKeyboard::railReady($this->tenant->fresh(), 'offlinecrypto'), 'no wallet yet');
        [$order] = $this->order();

        $btc = $this->wallet(['coin' => 'BTC', 'network' => 'Bitcoin', 'address' => '1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2']);   // no rate
        $this->tap($this->tenant, "orderback:{$order->id}", self::BUYER);
        $this->assertNotContains("pay:{$order->id}:offlinecrypto", $this->callbacks());

        OfflineCrypto::update($this->tenant->fresh(), $btc, ['rate' => 4_750_000_000]);
        $this->tap($this->tenant, "orderback:{$order->id}", self::BUYER);
        $this->assertButton("pay:{$order->id}:offlinecrypto");

        // A stale button on a wallet that has since been paused is refused with a reason, not an exception.
        OfflineCrypto::update($this->tenant->fresh(), $btc, ['active' => false]);
        $this->tap($this->tenant, "payoc:{$order->id}:{$btc}", self::BUYER);
        $this->assertSame(0, Payment::where('rail', 'offlinecrypto')->count());

        $this->tenant->update(['switches' => ['payment_offlinecrypto' => false]]);
        $this->tap($this->tenant->fresh(), "pay:{$order->id}:offlinecrypto", self::BUYER);
        $this->assertSame(0, Payment::where('rail', 'offlinecrypto')->count());
    }

    public function test_the_provider_refuses_a_wallet_that_is_gone_or_has_no_rate(): void
    {
        $id = $this->wallet();
        [$order] = $this->order();
        $payment = $order->payments()->create(['tenant_id' => $this->tenant->id, 'rail' => 'offlinecrypto', 'amount' => 250000, 'currency' => 'IRT', 'status' => 'pending', 'payload' => ['oc_wallet' => $id]]);

        $this->assertSame('2.5', app(PaymentManager::class)->forRail('offlinecrypto')->createInvoice($payment)->copyValue);

        OfflineCrypto::remove($this->tenant->fresh(), $id);
        $this->expectException(\RuntimeException::class);
        app(PaymentManager::class)->forRail('offlinecrypto')->createInvoice($payment->fresh());
    }
    // ── Mirza parity: the seller's help message and the «amount too small» guard ──

    public function test_the_admin_sets_views_edits_and_clears_a_text_help_through_a_cancelable_step(): void
    {
        $this->tap($this->tenant, 'admin:offlinecrypto', self::OWNER);
        $this->assertButtonLike('/^ochelp$/');

        $this->tap($this->tenant, 'ochelp', self::OWNER);
        $this->assertButton('ochelpset');
        $this->assertNotContains('ochelpdelask', $this->callbacks(), 'nothing to delete yet');

        $this->tap($this->tenant, 'ochelpset', self::OWNER);
        $this->assertArmed($this->admin(), 'ochelp');
        $this->cancelWizard($this->tenant, self::OWNER);
        $this->assertNull(OfflineCrypto::help($this->tenant->fresh()), 'cancel stores nothing');

        $this->tap($this->tenant, 'ochelpset', self::OWNER);
        $this->say($this->tenant, "مرحله ۱: خرید از صرافی\nمرحله ۲: ارسال", self::OWNER);
        $help = OfflineCrypto::help($this->tenant->fresh());
        $this->assertSame('text', $help['type']);
        $this->assertStringContainsString("\n", $help['text'], 'newlines are content');

        $this->tap($this->tenant, 'ochelp', self::OWNER);
        $this->assertButton('ochelpview');
        $this->tap($this->tenant, 'ochelpdelask', self::OWNER);
        $this->assertNotNull(OfflineCrypto::help($this->tenant->fresh()), 'asking is not deleting');
        $this->tap($this->tenant, 'ochelpdel', self::OWNER);
        $this->assertNull(OfflineCrypto::help($this->tenant->fresh()));
        $this->tap($this->tenant, 'ochelp', self::BUYER);   // a customer reaches nothing here
    }

    public function test_a_photo_or_video_help_with_a_caption_is_stored_and_a_customer_cannot_set_it(): void
    {
        $this->tap($this->tenant, 'ochelpset', self::OWNER);
        $this->dispatchUpdate($this->tenant, ['message' => [
            'message_id' => 5, 'date' => time(), 'chat' => ['id' => self::OWNER, 'type' => 'private'], 'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
            'caption' => 'آموزش تصویری', 'photo' => [['file_id' => 'HELPPHOTO', 'file_unique_id' => 'HP', 'width' => 10, 'height' => 10]],
        ]]);
        $this->assertSame(['photo', 'HELPPHOTO', 'آموزش تصویری'], array_values(array_intersect_key(OfflineCrypto::help($this->tenant->fresh()), array_flip(['type', 'file_id', 'caption']))));

        $this->tap($this->tenant, 'ochelpset', self::OWNER);
        $this->dispatchUpdate($this->tenant, ['message' => [
            'message_id' => 6, 'date' => time(), 'chat' => ['id' => self::OWNER, 'type' => 'private'], 'from' => ['id' => self::OWNER, 'is_bot' => false, 'first_name' => 'O'],
            'caption' => 'ویدیو', 'video' => ['file_id' => 'HELPVIDEO', 'file_unique_id' => 'HV', 'width' => 10, 'height' => 10, 'duration' => 3],
        ]]);
        $this->assertSame(['video', 'HELPVIDEO'], [OfflineCrypto::help($this->tenant->fresh())['type'], OfflineCrypto::help($this->tenant->fresh())['file_id']]);

        OfflineCrypto::setHelp($this->tenant->fresh(), null);
        $this->tap($this->tenant, 'ochelpset', self::BUYER);
        $this->assertNull(OfflineCrypto::help($this->tenant->fresh()));
    }

    public function test_the_help_message_is_sent_with_the_invoice_and_only_when_one_is_set(): void
    {
        $id = $this->wallet();
        [$order] = $this->order();

        $this->tap($this->tenant, "payoc:{$order->id}:{$id}", self::BUYER);
        $this->assertNotContains('sendPhoto', array_column($this->calls, 'method'));
        $this->assertCount(0, array_filter($this->calls, fn ($c) => $c['method'] === 'sendMessage' && str_contains((string) ($c['params']['text'] ?? ''), 'HELP-TEXT')));

        OfflineCrypto::setHelp($this->tenant->fresh(), ['type' => 'text', 'text' => 'HELP-TEXT how to buy USDT']);
        [$second] = $this->order();
        $this->tap($this->tenant, "payoc:{$second->id}:{$id}", self::BUYER);
        $this->assertCount(1, array_filter($this->calls, fn ($c) => $c['method'] === 'sendMessage' && str_contains((string) ($c['params']['text'] ?? ''), 'HELP-TEXT')));

        OfflineCrypto::setHelp($this->tenant->fresh(), ['type' => 'photo', 'file_id' => 'PH', 'caption' => 'cap']);
        [$third] = $this->order();
        $this->tap($this->tenant, "payoc:{$third->id}:{$id}", self::BUYER);
        $this->assertContains('sendPhoto', array_column($this->calls, 'method'));
    }

    public function test_an_amount_too_small_for_the_coin_is_refused_everywhere_it_could_be_asked(): void
    {
        $usdt = $this->wallet();
        $this->assertTrue(OfflineCrypto::tooSmall(500, 100000, 'USDT'), '0.005 USDT is dust');
        $this->assertFalse(OfflineCrypto::tooSmall(250000, 100000, 'USDT'));

        $user = BotUser::where('telegram_id', self::BUYER)->firstOrFail();
        $order = Order::create(['tenant_id' => $this->tenant->id, 'bot_user_id' => $user->id, 'type' => 'topup', 'status' => 'pending', 'amount' => 500, 'currency' => 'IRT', 'meta' => ['wallet_topup' => true]]);

        // The picker hides it, the stale button is refused with a reason, and the provider refuses on its own.
        $this->tap($this->tenant, "pay:{$order->id}:offlinecrypto", self::BUYER);
        $this->assertCount(0, array_filter($this->callbacks(), fn ($c) => str_starts_with($c, 'payoc:')));
        $this->assertStringContainsString('خیلی کم', $this->alerts());

        $this->tap($this->tenant, "payoc:{$order->id}:{$usdt}", self::BUYER);
        $this->assertSame(0, Payment::where('rail', 'offlinecrypto')->count());

        $payment = $order->payments()->create(['tenant_id' => $this->tenant->id, 'rail' => 'offlinecrypto', 'amount' => 500, 'currency' => 'IRT', 'status' => 'pending', 'payload' => ['oc_wallet' => $usdt]]);
        $this->expectException(InvoiceRefused::class);
        app(PaymentManager::class)->forRail('offlinecrypto')->createInvoice($payment);
    }
}
