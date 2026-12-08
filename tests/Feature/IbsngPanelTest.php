<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Data\AccountSpec;
use App\Panels\Exceptions\PanelRequestFailed;
use App\Panels\Exceptions\UnsupportedPanelOperation;
use App\Panels\Ibsng\IbsngAdapter;
use App\Panels\PanelAdapterFactory;
use App\Panels\PanelType;
use App\Support\LoginCredential;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * IBSng — a small simulator of the admin web pages the adapter drives (see IbsngAdapter): a cookie session
 * (modelled as a flag the login sets), the user-info page with its labelled rows, the edit page that holds the
 * password, the two-step user creation and the delete page.
 *
 * Shaped from the flow of a third-party bot, NOT recorded from a live IBSng.
 */
class IbsngPanelTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    /** @var array<string, array<string,mixed>> name => user */
    private array $users = [];

    /** @var array<string,string> uid => group, made by step 1 and not named yet */
    private array $pending = [];

    private int $next = 10;

    private bool $session = false;

    private int $logins = 0;

    private bool $down = false;

    /** @var (callable(Request): mixed)|null answers first when it returns something (Http::fake stacks) */
    private $override = null;

    /** @var list<string> "METHOD path" */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn (Request $r) => $this->site($r));
    }

    private function site(Request $r)
    {
        if ($this->override !== null && ($answer = ($this->override)($r)) !== null) {
            return $answer;
        }
        if ($this->down) {
            return Http::response('bad gateway', 502);
        }
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $form = $r->data();
        $this->calls[] = $r->method().' '.$path;

        if ($path === '/IBSng/admin/' && $r->method() === 'POST') {
            if (($form['username'] ?? '') === 'system' && ($form['password'] ?? '') === 'pw') {
                $this->session = true;
                $this->logins++;

                return Http::response('', 302, ['Location' => '/IBSng/admin/admin_index.php']);
            }

            return Http::response('<html>Login <input name="password"></html>');
        }
        if (! $this->session) {
            return Http::response('<html>Login <input name="password"></html>');
        }

        if ($path === '/IBSng/admin/user/user_info.php') {
            $name = (string) ($q['normal_username_multi'] ?? '');

            return isset($this->users[$name]) ? Http::response($this->infoPage($this->users[$name])) : Http::response('<html>user does not exists</html>');
        }
        if ($path === '/IBSng/admin/user/add_new_users.php') {
            $uid = (string) $this->next++;
            $this->pending[$uid] = (string) ($form['group_name'] ?? '');
            if ($this->pending[$uid] === 'no-such-group') {
                unset($this->pending[$uid]);

                return Http::response('<html>Group does not exist</html>');
            }

            return Http::response('', 302, ['Location' => '/IBSng/admin/plugins/edit.php?edit_user=1&user_id='.$uid.'&su=1']);
        }
        if ($path === '/IBSng/admin/plugins/edit.php') {
            if (isset($form['normal_username'])) {
                $uid = (string) ($form['target_id'] ?? '');
                foreach ($this->users as $u) {
                    if ($u['username'] === $form['normal_username']) {
                        return Http::response('<html>username already exist</html>');
                    }
                }
                $this->users[$form['normal_username']] = [
                    'uid' => $uid, 'username' => $form['normal_username'], 'password' => $form['password'],
                    'group' => $this->pending[$uid] ?? 'g', 'limit' => '10.00 GB', 'used' => '0.00 GB',
                    'expiry' => '2999-01-01 00:00', 'locked' => false,
                ];
                unset($this->pending[$uid]);

                return Http::response('', 302, ['Location' => '/IBSng/admin/user/user_info.php?user_id_multi='.$uid]);
            }
            foreach ($this->users as $u) {
                if ($u['uid'] === (string) ($form['user_id'] ?? '')) {
                    return Http::response('<table><tr><td><input type=text id="password" name="password" value="'.$u['password'].'"></td></tr></table>');
                }
            }

            return Http::response('<html></html>');
        }
        if ($path === '/IBSng/admin/user/del_user.php') {
            foreach ($this->users as $n => $u) {
                if ($u['uid'] === (string) ($form['user_id'] ?? '')) {
                    unset($this->users[$n]);

                    return Http::response('<html>User Successfully deleted</html>');
                }
            }
            unset($this->pending[(string) ($form['user_id'] ?? '')]);

            return Http::response('<html>no such user</html>');
        }

        return Http::response('not found', 404);
    }

    /** @param array<string,mixed> $u */
    private function infoPage(array $u): string
    {
        return '<html><body><table>'
            .'<tr><td class="Form_Content_Row_Left_dark">User ID</td><td class="Form_Content_Row_Right_light">'.$u['uid'].'</td></tr>'
            .'<tr><td class="Form_Content_Row_Left_dark">Credit</td><td>5 <a class="x" href="/IBSng/admin/user/change_credit.php?user_id='.$u['uid'].'">change</a></td></tr>'
            .'<tr><td>Group</td><td><a href="/IBSng/admin/group/group_info.php?group_name='.rawurlencode($u['group']).'">'.$u['group'].'</a></td></tr>'
            .'<tr><td>Status</td><td>Offline</td></tr>'
            .'<tr><td>Lock</td><td>'.($u['locked'] ? 'Yes' : 'No').'</td></tr>'
            .'<tr><td>Nearest Expiration Date:</td><td>'.$u['expiry'].'</td></tr>'
            .'<tr><td><nobr> Traffic Limit</nobr></td><td>'.$u['limit'].'</td><td>'.$u['used'].'</td></tr>'
            .'</table></body></html>';
    }

    private function adapter(array $attrs = []): IbsngAdapter
    {
        $tenant = Tenant::create(['slug' => 'ib'.Str::random(6), 'name' => 'I', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT']);
        $panel = Panel::create(array_merge([
            'tenant_id' => $tenant->id, 'type' => 'ibsng', 'name' => 'IBS', 'base_url' => 'http://ibs.test',
            'username' => 'system', 'password' => 'pw', 'status' => 'active', 'audience' => 'all',
        ], $attrs));
        $adapter = app(PanelAdapterFactory::class)->make($panel);
        $this->assertInstanceOf(IbsngAdapter::class, $adapter);

        return $adapter;
    }

    private function spec(array $o = []): AccountSpec
    {
        return new AccountSpec(...array_merge([
            'label' => 'ali_123', 'protocols' => [], 'dataLimitGb' => 10.0,
            'expiresAt' => CarbonImmutable::now()->addDays(30), 'locationRef' => 'plan-10g',
        ], $o));
    }

    public function test_the_type_is_a_login_type_on_a_fixed_plan(): void
    {
        $this->assertTrue(PanelType::needsLogin('ibsng'));
        $this->assertTrue(PanelType::fixedPlan('ibsng'));
        $this->assertSame(5, PanelType::wizardSteps('ibsng'));
        $this->assertSame('http://ibs.test', \App\Bot\Screens\PanelScreen::tidyBaseUrl('ibsng', 'http://ibs.test/IBSng/admin/'));

        $panel = $this->adapter() && true ? Panel::latest('id')->first() : null;
        $this->assertFalse($panel->renewable());
        $this->assertFalse($panel->sellsExtraGb());
        $this->assertFalse($panel->sellsExtraDays());
        $this->assertFalse($panel->sellsCustom());
    }

    public function test_health_is_a_successful_login(): void
    {
        $this->assertTrue($this->adapter()->health()->reachable);
        $this->assertFalse($this->adapter(['password' => 'wrong'])->health()->reachable);
        $this->down = true;
        $this->assertFalse($this->adapter()->health()->reachable);
    }

    public function test_no_groups_are_discovered_because_ibsng_has_no_list_the_bot_can_read(): void
    {
        $this->assertSame([], $this->adapter()->listLocations());
    }

    public function test_create_makes_the_user_in_the_group_and_hands_back_credentials(): void
    {
        $adapter = $this->adapter();
        $r = $adapter->createAccount($this->spec());

        $this->assertSame('ali_123', $r->externalId);
        $this->assertNull($r->subscriptionUrl);
        $login = LoginCredential::parse($r->configs[0]);
        $this->assertSame('ali_123', $login['username']);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{10}$/', $login['password']);
        $this->assertSame($this->users['ali_123']['password'], $login['password']);
        $this->assertSame(['plan-10g'], $r->locationRefs);
        // the group's plan is what the account reports
        $this->assertSame(10.0, $r->dataLimitGb);
        $this->assertSame('active', $r->status);
        $this->assertSame([], $this->pending, 'no empty user left behind');
        $this->assertSame(1, $this->logins, 'one session for the whole operation');
    }

    public function test_a_group_that_is_not_there_fails_and_leaves_nothing(): void
    {
        $this->expectException(PanelRequestFailed::class);
        try {
            $this->adapter()->createAccount($this->spec(['locationRef' => 'no-such-group']));
        } finally {
            $this->assertSame([], $this->users);
        }
    }

    public function test_a_missing_group_is_refused_before_anything_is_sent(): void
    {
        $adapter = $this->adapter();

        try {
            $adapter->createAccount($this->spec(['locationRef' => null]));
            $this->fail('expected a failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('group', $e->getMessage());
        }
        $this->assertSame([], $this->calls);
    }

    public function test_a_taken_name_moves_on_and_a_retry_adopts_its_own(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $second = $adapter->createAccount($this->spec());
        $this->assertSame('ali_123_2', $second->externalId);

        $claimed = $adapter->createAccount($this->spec(['claim' => fn (string $n) => $n === 'ali_123']));
        $this->assertSame('ali_123', $claimed->externalId);
        $this->assertCount(2, $this->users);
    }

    public function test_the_read_parses_usage_limit_expiry_and_the_lock(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->users['ali_123']['used'] = '2.50 GB';
        $this->users['ali_123']['expiry'] = '2027/03/01 12:00';
        $r = $adapter->getAccount('ali_123');
        $this->assertSame((int) (2.5 * self::GB), $r->usedTrafficBytes);
        $this->assertSame('2027-03-01', $r->expiresAt->format('Y-m-d'));
        $this->assertSame(config('app.timezone'), $r->expiresAt->getTimezone()->getName());

        $this->users['ali_123']['limit'] = '500 MB';
        $this->users['ali_123']['used'] = '500 MB';
        $this->assertSame('limited', $adapter->getAccount('ali_123')->status);
        $this->assertSame(round(500 / 1024, 3), $adapter->getAccount('ali_123')->dataLimitGb);

        $this->users['ali_123']['limit'] = 'Unlimited';
        $this->users['ali_123']['used'] = '1.00 GB';
        $r = $adapter->getAccount('ali_123');
        $this->assertNull($r->dataLimitGb);
        $this->assertSame('active', $r->status);

        $this->users['ali_123']['expiry'] = '---------------';
        $this->assertNull($adapter->getAccount('ali_123')->expiresAt);

        $this->users['ali_123']['expiry'] = '1403/01/01 00:00';
        $this->assertNull($adapter->getAccount('ali_123')->expiresAt, 'a Jalali date is not read as a date');

        $this->users['ali_123']['expiry'] = '2020-01-01 00:00';
        $this->assertSame('expired', $adapter->getAccount('ali_123')->status);

        $this->users['ali_123']['locked'] = true;
        $this->assertSame('disabled', $adapter->getAccount('ali_123')->status);
    }

    public function test_a_lapsed_session_is_logged_in_again(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->session = false;

        $this->assertSame('ali_123', $adapter->getAccount('ali_123')->externalId);
        $this->assertSame(2, $this->logins);
    }

    public function test_a_wrong_login_is_a_host_wide_failure_and_not_a_missing_user(): void
    {
        try {
            $this->adapter(['password' => 'wrong'])->getAccount('ali_123');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertTrue($e->login);
            $this->assertFalse($e->isNotFound());
        }
    }

    public function test_an_unknown_user_is_a_404_the_sweep_can_recognise_and_a_proxy_page_is_not(): void
    {
        $adapter = $this->adapter();
        try {
            $adapter->getAccount('ghost');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertTrue($e->isNotFound());
        }
        $this->assertSame([], $adapter->getAccounts(['ghost']));
        $this->assertSame([], $adapter->unreadable());

        // a page that is neither «does not exists» nor a user is an error, never «absent»
        Http::fake(fn () => Http::response('<html>maintenance</html>', 200, ['Location' => '/IBSng/admin/admin_index.php']));
        $other = $this->adapter();
        $this->assertSame([], $other->getAccounts(['ali_123']));
    }

    public function test_delete_removes_the_user_and_a_missing_one_is_success(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $adapter->createAccount($this->spec(['label' => 'other']));

        $adapter->deleteAccount('ali_123');
        $this->assertArrayNotHasKey('ali_123', $this->users);
        $this->assertArrayHasKey('other', $this->users);

        $adapter->deleteAccount('ali_123');
        $this->assertTrue(true);
    }

    public function test_everything_that_changes_a_running_account_says_it_cannot(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());
        $this->calls = [];

        foreach ([
            fn () => $adapter->extend('ali_123', CarbonImmutable::now()->addDay()),
            fn () => $adapter->addTraffic('ali_123', 5),
            fn () => $adapter->setDataLimit('ali_123', 5),
            fn () => $adapter->resetTraffic('ali_123'),
            fn () => $adapter->setEnabled('ali_123', false),
            fn () => $adapter->revokeSubscription('ali_123'),
        ] as $i => $change) {
            try {
                $change();
                $this->fail("operation {$i} pretended to work");
            } catch (UnsupportedPanelOperation $e) {
                $this->assertStringContainsString('IBSng cannot', $e->getMessage());
            }
        }

        $this->assertSame([], $this->calls, 'nothing was sent for them');
        $this->assertFalse($adapter->supportsDelayedStart());
        $this->assertSame([], $adapter->listOnline());
        $this->assertSame([], $adapter->configFiles('ali_123'));
    }

    public function test_a_read_with_no_password_on_the_edit_page_reports_no_credential_instead_of_a_blank_one(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        // the session lapsed mid-read: the edit page answers with something that holds no password input
        $this->override = fn (Request $r) => str_contains($r->url(), '/plugins/edit.php') ? Http::response('<html>login</html>') : null;
        $read = $adapter->getAccount('ali_123');

        // `login://ali_123:` would overwrite the stored password in every sync (configs => $r->configs ?: stored)
        $this->assertSame([], $read->configs);
        $this->assertSame('active', $read->status);
    }

    public function test_a_create_whose_read_back_has_no_password_still_hands_over_the_one_it_set(): void
    {
        $this->override = function (Request $r) {
            // the password-read posts user_id + edit_user, the creation posts normal_username
            $f = $r->data();
            return str_contains($r->url(), '/plugins/edit.php') && ! isset($f['normal_username']) && isset($f['user_id'])
                ? Http::response('<html>no password here</html>') : null;
        };

        $made = $this->adapter()->createAccount($this->spec());
        $login = LoginCredential::in($made->configs);

        $this->assertNotNull($login);
        $this->assertSame('ali_123', $login['username']);
        $this->assertSame($this->users['ali_123']['password'], $login['password']);
        $this->assertNotSame('', $login['password']);
    }

    public function test_a_404_page_on_the_user_lookup_is_an_unreadable_account_not_a_vanished_one(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        // a wrong base path or a proxy's own 404 page: not IBSng's «does not exists»
        $this->override = fn (Request $r) => str_contains($r->url(), 'user_info.php') ? Http::response('<html><title>404 Not Found</title></html>', 404) : null;

        try {
            $adapter->getAccount('ali_123');
            $this->fail('expected a failure');
        } catch (PanelRequestFailed $e) {
            $this->assertFalse($e->isNotFound());
        }
        $this->assertSame([], $adapter->getAccounts(['ali_123']));
        $this->assertSame(['ali_123'], $adapter->unreadable());
    }

    public function test_a_session_lapsing_before_a_delete_fails_loudly_and_a_retry_deletes(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $lapse = true;
        $this->override = function (Request $r) use (&$lapse) {
            if ($lapse && str_contains($r->url(), 'del_user.php')) {
                $lapse = false;

                return Http::response('<html>Login <input name="password"></html>');
            }

            return null;
        };

        try {
            $adapter->deleteAccount('ali_123');
            $this->fail('a delete the panel did not confirm must not look like success');
        } catch (PanelRequestFailed) {
        }
        $this->assertArrayHasKey('ali_123', $this->users);

        $adapter->deleteAccount('ali_123');
        $this->assertArrayNotHasKey('ali_123', $this->users);
    }

    public function test_a_failed_second_step_takes_the_nameless_user_back_and_an_unreachable_panel_creates_nothing(): void
    {
        $adapter = $this->adapter();
        $this->override = fn (Request $r) => str_contains($r->url(), 'plugins/edit.php?') ? Http::response('<html>boom</html>', 200) : null;

        try {
            $adapter->createAccount($this->spec());
            $this->fail('expected a failure');
        } catch (PanelRequestFailed) {
        }
        $this->assertSame([], $this->users);
        $this->assertSame([], $this->pending, 'step 1 user removed again');

        $this->override = null;
        $this->down = true;
        try {
            $this->adapter()->createAccount($this->spec());
            $this->fail('expected a failure');
        } catch (\Throwable) {
        }
        $this->assertSame([], $this->users);
    }

    public function test_a_group_with_a_wild_name_is_refused_before_anything_is_sent(): void
    {
        foreach (['a&b=1', "x\ny", 'g<script>', ''] as $bad) {
            try {
                $this->adapter()->createAccount($this->spec(['locationRef' => $bad]));
                $this->fail("«{$bad}» must be refused");
            } catch (\RuntimeException $e) {
                $this->assertNotInstanceOf(PanelRequestFailed::class, $e);
            }
        }
        $this->assertSame([], $this->calls, 'not even a login');
    }

    public function test_the_page_values_are_parsed_in_the_units_ibsng_prints(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        foreach ([['500 MB', '1.5 GB', 500 / 1024, 1.5 * self::GB], ['1.5 T', '0.00 GB', 1.5 * 1024, 0], ['Unlimited', '2 GB', null, 2 * self::GB]] as [$limit, $used, $gb, $bytes]) {
            $this->users['ali_123']['limit'] = $limit;
            $this->users['ali_123']['used'] = $used;
            $r = $adapter->getAccount('ali_123');
            $this->assertEqualsWithDelta((float) $gb, (float) $r->dataLimitGb, 0.001, $limit);
            $this->assertEqualsWithDelta($bytes, $r->usedTrafficBytes, 2);
        }
    }

    public function test_the_expiry_is_read_in_the_app_zone_and_a_jalali_or_blank_date_is_none(): void
    {
        $adapter = $this->adapter();
        $adapter->createAccount($this->spec());

        $this->users['ali_123']['expiry'] = '2031-03-05 10:30';
        $r = $adapter->getAccount('ali_123');
        $this->assertSame('2031-03-05 10:30', $r->expiresAt->format('Y-m-d H:i'));
        $this->assertSame(config('app.timezone'), $r->expiresAt->getTimezone()->getName());

        foreach (['1409/12/14 10:30', '---', '', 'Never'] as $text) {
            $this->users['ali_123']['expiry'] = $text;
            $this->assertNull($adapter->getAccount('ali_123')->expiresAt, "«{$text}»");
        }
    }
}
