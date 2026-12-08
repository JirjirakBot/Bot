<?php

namespace Tests\Feature;

use App\Services\Migration\SourceDetector;
use App\Services\Migration\WizSkySource;
use App\Support\BackupFile;
use App\Support\JsonDump;
use RuntimeException;
use Tests\TestCase;

/**
 * WizSky's reading of the shapes its real backup carries only a few of — each branch the main suite's
 * fixture does not reach, one small document per case.
 */
class WizSkySourceEdgeTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    // ── customers ───────────────────────────────────────────────────────

    public function test_a_reseller_is_recognised_from_either_place_wizsky_keeps_one(): void
    {
        $customers = $this->customers([
            'user_profiles' => ['1' => $this->profile(1), '2' => $this->profile(2, ['reseller_status' => 'approved']), '3' => $this->profile(3)],
            'resellers' => ['1' => ['balance' => 0]],
        ]);

        $this->assertTrue($customers[1]['is_agent'], 'keyed in `resellers`');
        $this->assertTrue($customers[2]['is_agent'], 'approved on the profile');
        $this->assertFalse($customers[3]['is_agent']);
    }

    public function test_a_ban_that_has_run_out_is_not_a_ban(): void
    {
        $customers = $this->customers(['user_profiles' => [
            '1' => $this->profile(1, ['is_banned' => true, 'ban_expiry_timestamp' => time() - 3600]),
            '2' => $this->profile(2, ['is_banned' => true, 'ban_expiry_timestamp' => time() + 3600]),
            '3' => $this->profile(3, ['is_banned' => true]),
        ]]);

        $this->assertFalse($customers[1]['banned']);
        $this->assertTrue($customers[2]['banned']);
        $this->assertTrue($customers[3]['banned'], 'no expiry is a ban for good');
    }

    public function test_a_customer_is_never_their_own_referrer(): void
    {
        $customers = $this->customers(['user_profiles' => ['5' => $this->profile(5, ['referrer_id' => 5])]]);

        $this->assertNull($customers[5]['referred_by']);
    }

    /** Tests counted on the profile whose service is gone arrive undated, ahead of the dated ones. */
    public function test_trials_are_the_dated_tests_topped_up_to_the_profiles_count(): void
    {
        $customers = $this->customers([
            'user_profiles' => ['1' => $this->profile(1, ['test_account_uses' => 3])],
            'user_services' => ['1' => [$this->service(9, 1, ['is_test' => true, 'purchase_date' => '2026-06-01'])]],
        ]);

        $trials = $customers[1]['trials'];
        $this->assertCount(3, $trials);
        $this->assertSame([null, null], array_slice($trials, 0, 2));
        $this->assertSame(strtotime('2026-06-01'), $trials[2]);
    }

    /** A service whose owner has no profile would be skipped without a word; the owner is created bare. */
    public function test_an_owner_with_no_profile_is_still_a_customer(): void
    {
        $customers = $this->customers([
            'user_profiles' => ['1' => $this->profile(1)],
            'user_services' => ['7' => [$this->service(1, 7)]],
            'transactions' => [$this->tx(1, 8, 'credit', 1000, ['authority' => 'c_8'])],
        ]);

        $this->assertEqualsCanonicalizing([1, 7, 8], array_keys($customers));
        $this->assertSame(0, $customers[7]['wallet']);
    }

    /** WizSky's own «first purchase made» travels with the customer, when the profile carries it. */
    public function test_the_first_purchase_flag_travels_only_when_wizsky_keeps_one(): void
    {
        $customers = $this->customers(['user_profiles' => [
            '1' => $this->profile(1, ['referral_first_purchase_completed' => true]),
            '2' => $this->profile(2, ['referral_first_purchase_completed' => false]),
            '3' => $this->profile(3),
        ]]);

        $this->assertTrue($customers[1]['bought']);
        $this->assertFalse($customers[2]['bought']);
        $this->assertArrayNotHasKey('bought', $customers[3], 'no flag: the importer infers it');
    }

    // ── services ────────────────────────────────────────────────────────

    public function test_a_plan_sold_in_megabytes_and_a_test_measured_in_hours(): void
    {
        $services = $this->services([
            'user_profiles' => ['1' => $this->profile(1)],
            'plans' => [['id' => 50, 'name' => 'mini', 'data' => 512, 'data_unit' => 'MB', 'days' => 30, 'connections' => 1, 'price' => 1000]],
            'user_services' => ['1' => [
                $this->service(1, 1, ['plan_id' => 50]),
                $this->service(2, 1, ['is_test' => true, 'purchase_date' => '2026-06-01',
                    'initial_specs' => ['data' => 0.1, 'days' => 6, 'expiry_unit' => 'hours']]),
            ]],
        ]);

        $this->assertSame(0.5, $services['1']['volume_gb']);
        $this->assertSame(strtotime('2026-06-01') + 86400 + 6 * 3600, $services['2']['expires_at']);
    }

    /** A value that is one service rather than a list of them is taken as one. */
    public function test_an_owner_whose_services_are_a_single_object_still_imports_it(): void
    {
        $services = $this->services([
            'user_profiles' => ['1' => $this->profile(1)],
            'user_services' => ['1' => $this->service(4, 1)],
        ]);

        $this->assertArrayHasKey('4', $services);
    }

    public function test_a_plan_nothing_remembers_is_offered_at_the_price_it_was_mostly_sold_at(): void
    {
        $plans = $this->source([
            'user_profiles' => ['1' => $this->profile(1)],
            'user_services' => ['1' => [
                $this->service(1, 1, ['plan_id' => 77, 'price_at_purchase' => 90000]),
                $this->service(2, 1, ['plan_id' => 77, 'price_at_purchase' => 90000]),
                $this->service(3, 1, ['plan_id' => 77, 'price_at_purchase' => 60000]),
            ]],
        ])->summary()['plans'];

        $this->assertSame(90000, $plans['77']['price']);
        $this->assertNull($plans['77']['volume_gb'], 'the size is not invented');
    }

    // ── pairing purchases with services ─────────────────────────────────

    /**
     * A renewal onto another plan moves the service's date; the original purchase still finds it by
     * plan, weeks earlier. And two identical purchases land on two services, not both on the first.
     */
    public function test_purchases_pair_by_plan_on_any_day_one_to_one(): void
    {
        $source = $this->source([
            'user_profiles' => ['1' => $this->profile(1)],
            'user_services' => ['1' => [
                $this->service(1, 1, ['plan_id' => 10, 'purchase_date' => '2026-07-20', 'price_at_purchase' => 50000]),
                $this->service(2, 1, ['plan_id' => 10, 'purchase_date' => '2026-07-21', 'price_at_purchase' => 50000]),
            ]],
            'transactions' => [
                $this->tx(1, 1, 'purchase', 50000, ['status' => 'completed', 'authority' => 'p1', 'gift_code_data' => ['plan_id' => 10],
                    'description' => 'خرید موفق پلن «x» با فیش', 'created_at' => '2026-06-01T10:00:00+00:00']),
                $this->tx(2, 1, 'purchase', 50000, ['status' => 'completed', 'authority' => 'p2', 'gift_code_data' => ['plan_id' => 10],
                    'description' => 'خرید موفق پلن «x» با فیش', 'created_at' => '2026-06-02T10:00:00+00:00']),
            ],
        ]);

        $links = $this->links($source);
        $this->assertEqualsCanonicalizing(['1', '2'], array_values($links));
        $this->assertCount(2, array_unique($links));
    }

    /** With no plan to go on, the price does — but never onto a service bought BEFORE the payment. */
    public function test_a_purchase_pairs_by_price_only_with_a_service_bought_after_it(): void
    {
        $source = $this->source([
            'user_profiles' => ['1' => $this->profile(1)],
            'user_services' => ['1' => [
                // Nearer in time, but bought two days BEFORE the payment: it cannot be what it paid for.
                $this->service(1, 1, ['plan_id' => 10, 'purchase_date' => '2026-06-29', 'price_at_purchase' => 70000]),
                $this->service(2, 1, ['plan_id' => 11, 'purchase_date' => '2026-07-10', 'price_at_purchase' => 70000]),
            ]],
            'transactions' => [$this->tx(1, 1, 'purchase_wallet', 70000, ['description' => 'خرید پلن «x» از کیف پول',
                'created_at' => '2026-07-01T10:00:00+00:00'])],
        ]);

        $this->assertSame(['1' => '2'], $this->links($source));
        $services = iterator_to_array($this->keyed($source->services()));
        $this->assertSame(70000, $services['2']['amount'], 'it carries what was paid');
        $this->assertSame(0, $services['1']['amount'], 'the unpaired one carries nothing');
    }

    // ── the rest of the ledger ──────────────────────────────────────────

    public function test_crypto_upgrades_wallet_renewals_and_store_purchases_are_read_by_what_they_were(): void
    {
        $source = $this->source([
            'user_profiles' => ['1' => $this->profile(1, ['balance' => 0])],
            'transactions' => [
                $this->tx(1, 1, 'manual_crypto', 1000000, ['status' => 'completed', 'description' => 'manual_crypto flow=w admin=9']),
                $this->tx(2, 1, 'manual_crypto', 100000, ['status' => 'completed', 'description' => 'manual_crypto flow=p admin=9']),
                $this->tx(3, 1, 'extension', 160000, ['status' => 'completed', 'authority' => 'e_1', 'description' => 'در انتظار تایید فیش ارتقاء سرویس']),
                $this->tx(4, 1, 'extension', 80000, ['description' => 'ارتقاء سرویس (+5GB)']),
                $this->tx(5, 1, 'renewal', 30000, ['description' => 'تمدید پلن «x» از کیف پول']),
                $this->tx(6, 1, 'digital_purchase_wallet', 100000, ['description' => 'خرید محصول دیجیتال «x»']),
                $this->tx(7, 1, 'reseller_package_purchase', 1000000, ['status' => 'completed', 'description' => 'خرید بسته منابع «x» با کیف پول']),
                $this->tx(8, 1, 'credit', 50000, ['status' => 'failed', 'authority' => 'c_1', 'description' => 'در انتظار تایید فیش شارژ حساب']),
                $this->tx(9, 1, 'referral_reward', 50000, ['description' => 'جایزه تکمیل هدف دعوت دوستان']),
            ],
        ]);

        $pay = iterator_to_array($this->keyed($source->payments()));
        $this->assertSame(['crypto', 'topup', true, 'confirmed'], $this->shape($pay['1']));
        $this->assertSame(['crypto', 'new', false, 'confirmed'], $this->shape($pay['2']));
        $this->assertSame(['card', 'topup', false, 'confirmed'], $this->shape($pay['3']), 'an approved receipt upgrade keeps its «در انتظار» text');
        $this->assertSame(['wallet', 'topup', false, 'confirmed'], $this->shape($pay['4']));
        $this->assertSame(['wallet', 'renew', false, 'confirmed'], $this->shape($pay['5']));
        $this->assertSame(['wallet', 'new', false, 'confirmed'], $this->shape($pay['6']));
        $this->assertSame(['wallet', 'new', false, 'confirmed'], $this->shape($pay['7']));
        $this->assertSame(['card', 'topup', true, 'failed'], $this->shape($pay['8']));
        $this->assertArrayNotHasKey('9', $pay, 'a referral reward is the shop giving, not a payment');

        $wallet = iterator_to_array($this->keyed($source->walletMovements()));
        $this->assertSame(1000000, $wallet['1']['amount']);
        $this->assertArrayNotHasKey('2', $wallet, 'a crypto purchase never touched the wallet');
        $this->assertArrayNotHasKey('3', $wallet, 'nor did an upgrade paid by receipt');
        $this->assertSame(-80000, $wallet['4']['amount']);
        $this->assertSame(-30000, $wallet['5']['amount']);
        $this->assertSame(-100000, $wallet['6']['amount']);
        $this->assertSame(-1000000, $wallet['7']['amount']);
        $this->assertArrayNotHasKey('8', $wallet, 'a declined receipt credited nothing');
        $this->assertSame('commission', $wallet['9']['type']);
    }

    /** An unlogged debit leaves the walk-back below zero somewhere; WizSky has no debt, so it stops at 0. */
    public function test_the_walked_back_balance_never_reads_as_debt(): void
    {
        $source = $this->source([
            'user_profiles' => ['1' => $this->profile(1, ['balance' => 5000])],
            'transactions' => [
                $this->tx(1, 1, 'credit', 160000, ['description' => 'شارژ کیف پول توسط ادمین 9']),
                $this->tx(2, 1, 'credit', 10000, ['description' => 'شارژ کیف پول توسط ادمین 9']),
            ],
        ]);

        $wallet = iterator_to_array($this->keyed($source->walletMovements()));
        $this->assertSame(5000, $wallet['2']['balance_after']);
        $this->assertSame(0, $wallet['1']['balance_after']);
    }

    // ── a file that is not what it claims ───────────────────────────────

    /** A truncated upload is refused with a reason the seller can act on, not read as an empty shop. */
    public function test_a_broken_json_is_refused_with_a_reason(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('JSON');

        $this->source('{"user_profiles": {')->matches();
    }

    /** A bare list is not a backup: JsonDump refuses it, and the detector claims it for nobody. */
    public function test_a_bare_json_list_is_nobodys_backup(): void
    {
        $path = $this->file('[1, 2, 3]');
        $this->assertNull(SourceDetector::detect(BackupFile::open($path)));

        $this->expectException(RuntimeException::class);
        (new JsonDump($path))->hasTable('user_profiles');
    }

    public function test_a_json_too_large_to_decode_is_refused_before_it_is_read(): void
    {
        $path = $this->file('');
        $handle = fopen($path, 'r+');
        ftruncate($handle, JsonDump::MAX_BYTES + 1);   // sparse: instant, and nothing to decode
        fclose($handle);

        $this->expectException(RuntimeException::class);
        (new JsonDump($path))->hasTable('user_profiles');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function source(array|string $document): WizSkySource
    {
        $path = $this->file(is_string($document) ? $document : json_encode($document + [
            'user_profiles' => (object) [], 'user_services' => (object) [], 'transactions' => [],
        ], JSON_UNESCAPED_UNICODE));

        return new WizSkySource(BackupFile::open($path));
    }

    private function file(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'skye').'.json';
        file_put_contents($path, $content);

        return $this->files[] = $path;
    }

    /** @return array<int,array> customers by Telegram id */
    private function customers(array $document): array
    {
        $out = [];
        foreach ($this->source($document)->customers() as $row) {
            $out[$row['telegram_id']] = $row;
        }

        return $out;
    }

    /** @return array<string,array> services by ref */
    private function services(array $document): array
    {
        return iterator_to_array($this->keyed($this->source($document)->services()));
    }

    /** @return array<string,string> payment ref => service ref */
    private function links(WizSkySource $source): array
    {
        $out = [];
        foreach ($source->payments() as $p) {
            if ($p['service_ref'] !== null) {
                $out[$p['ref']] = $p['service_ref'];
            }
        }

        return $out;
    }

    private function keyed(iterable $rows): \Generator
    {
        foreach ($rows as $row) {
            yield $row['ref'] => $row;
        }
    }

    private function shape(array $payment): array
    {
        return [$payment['rail'], $payment['kind'], $payment['wallet_load'], $payment['status']];
    }

    private function profile(int $id, array $over = []): array
    {
        return $over + [
            'telegram_id' => $id, 'balance' => 0, 'is_banned' => false, 'ban_expiry_timestamp' => null,
            'test_account_uses' => 0, 'phone_number' => null, 'created_at' => null, 'referrer_id' => null,
            'reseller_status' => null,
        ];
    }

    private function service(int $id, int $user, array $over = []): array
    {
        return $over + [
            'id' => $id, 'user_telegram_id' => $user, 'openvpn_username' => 'u'.$id, 'panel_id' => 1,
            'sub_url' => null, 'purchase_date' => '2026-07-01', 'plan_id' => null, 'plan_name' => null,
            'price_at_purchase' => 0, 'is_test' => false, 'initial_specs' => null, 'is_active_in_panel' => true,
            'panel_status' => 'active',
        ];
    }

    private function tx(int $id, int $user, string $type, int $amount, array $over = []): array
    {
        return $over + [
            'id' => $id, 'user_telegram_id' => $user, 'amount' => $amount, 'transaction_type' => $type,
            'status' => 'pending', 'description' => '', 'created_at' => '2026-07-01T10:00:00+00:00',
            'is_exempt' => false, 'authority' => null, 'gift_code_data' => null,
        ];
    }
}
