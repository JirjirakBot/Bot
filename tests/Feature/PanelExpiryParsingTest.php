<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Marzban\MarzbanAdapter;
use App\Panels\PasarGuard\PasarGuardAdapter;
use App\Panels\ThreeXui\ThreeXuiAdapter;
use App\Support\Jalali;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * How a panel reports "expires at", and the 1970 bug.
 *
 * Newer PasarGuard/Marzban builds return `expire` as an ISO-8601 STRING instead of unix seconds.
 * The adapters cast it with `(int)`, and `(int) "2026-07-28T02:25:00Z"` is 2026 — positive, so the
 * `> 0` "is it set?" guard waved it through — and 2026 seconds after the epoch is 1970-01-01.
 *
 * A freshly-minted 5-hour free trial was therefore announced to admins as
 * «📅 انقضا: ۱۳۴۸/۱۰/۱۱» (= 1970-01-01 in Jalali), and, being a past date, was then read as
 * already-expired by the sync, grace and cleanup crons.
 */
class PanelExpiryParsingTest extends TestCase
{
    use RefreshDatabase;

    private function panel(string $type): Panel
    {
        $tenant = Tenant::create([
            'slug' => 'x'.Str::random(6), 'name' => 'X', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);

        return Panel::create([
            'tenant_id' => $tenant->id, 'type' => $type, 'name' => 'P',
            'base_url' => 'http://panel.test', 'token' => 'tok', 'status' => 'active', 'audience' => 'all',
        ]);
    }

    /**
     * The exact shape from the bug report.
     *
     * The ISO instant is computed relative to now, not hardcoded: a fixed date makes the
     * `isFuture()` assertion — the whole point of the test — silently rot into a failure the
     * day it passes, which is exactly what happened to the original 2026-07-28 fixture.
     */
    public function test_an_iso_expire_string_is_read_as_a_real_date_not_as_1970(): void
    {
        Cache::flush();
        $expiry = now()->addDays(30)->utc()->startOfSecond();
        Http::fake(['*/api/user/*' => Http::response([
            'username' => 'u1o267',
            'status' => 'active',
            'data_limit' => 107374182,           // 0.1 GB
            'used_traffic' => 0,
            'expire' => $expiry->format('Y-m-d\TH:i:s\Z'),  // ISO-8601, not unix seconds
            'links' => ['vless://x'],
        ])]);

        $result = (new PasarGuardAdapter($this->panel('pasarguard')))->getAccount('u1o267');

        $this->assertNotNull($result->expiresAt);
        $this->assertSame($expiry->format('Y-m-d'), $result->expiresAt->utc()->format('Y-m-d'));
        $this->assertTrue($result->expiresAt->isFuture(), 'a fresh trial must not be born expired');

        // The line the seller actually saw in the admin alert.
        $this->assertNotSame('۱۳۴۸/۱۰/۱۱', Jalali::date($result->expiresAt));
    }

    public function test_classic_unix_seconds_still_work(): void
    {
        Cache::flush();
        $ts = now()->addDays(30)->getTimestamp();
        Http::fake(['*/api/user/*' => Http::response([
            'username' => 'u1', 'status' => 'active', 'data_limit' => 0,
            'used_traffic' => 0, 'expire' => $ts, 'links' => [],
        ])]);

        $result = (new MarzbanAdapter($this->panel('marzban')))->getAccount('u1');

        $this->assertSame($ts, $result->expiresAt?->getTimestamp());
    }

    /** @return array<string, array{0:mixed}> */
    public static function nonDates(): array
    {
        return [
            'never (0)' => [0],
            'null' => [null],
            'empty string' => [''],
            'negative (3x-ui start-on-first-use)' => [-18000],
            'a DURATION in seconds, not a timestamp' => [18000],  // 5h → would land in 1970
            'unparseable' => ['soon'],
        ];
    }

    /**
     * Anything that is not a real date must come back null so the caller keeps the expiry it
     * computed itself — never a 1970 date, which reads as "already expired" everywhere.
     */
    #[DataProvider('nonDates')]
    public function test_non_dates_never_become_a_1970_expiry(mixed $expire): void
    {
        Cache::flush();
        Http::fake(['*/api/user/*' => Http::response([
            'username' => 'u1', 'status' => 'active', 'data_limit' => 0,
            'used_traffic' => 0, 'expire' => $expire, 'links' => [],
        ])]);

        $result = (new MarzbanAdapter($this->panel('marzban')))->getAccount('u1');

        $this->assertNull($result->expiresAt, 'must be "unknown", never a bogus date');
    }

    public function test_three_x_ui_reads_epoch_millis_and_rejects_a_bare_duration(): void
    {
        $expiry = now()->addHours(5)->startOfSecond();

        Http::fake([
            '*/panel/api/clients/get/*' => Http::response([
                'success' => true,
                'obj' => ['client' => [
                    'email' => 'u1o1', 'enable' => true, 'totalGB' => 107374182,
                    'expiryTime' => $expiry->getTimestamp() * 1000, 'subId' => 'abc',
                ], 'usedTraffic' => 0],
            ]),
            '*/panel/api/clients/links/*' => Http::response(['success' => true, 'obj' => []]),
            '*/panel/api/setting/all' => Http::response(['success' => true, 'obj' => ['subEnable' => false]]),
        ]);

        $result = (new ThreeXuiAdapter($this->panel('3x-ui')))->getAccount('u1o1');
        $this->assertSame($expiry->getTimestamp(), $result->expiresAt?->getTimestamp());
    }

    public function test_three_x_ui_rejects_a_bare_duration_in_the_expiry_field(): void
    {
        // 18_000_000 ms is a 5-hour DURATION; read as an absolute epoch it is 1970-01-01.
        Http::fake([
            '*/panel/api/clients/get/*' => Http::response([
                'success' => true,
                'obj' => ['client' => [
                    'email' => 'u1o1', 'enable' => true, 'totalGB' => 0,
                    'expiryTime' => 18000000, 'subId' => 'abc',
                ], 'usedTraffic' => 0],
            ]),
            '*/panel/api/clients/links/*' => Http::response(['success' => true, 'obj' => []]),
            '*/panel/api/setting/all' => Http::response(['success' => true, 'obj' => ['subEnable' => false]]),
        ]);

        $this->assertNull((new ThreeXuiAdapter($this->panel('3x-ui')))->getAccount('u1o1')->expiresAt);
    }
}
