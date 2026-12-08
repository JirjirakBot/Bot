<?php

namespace Tests\Feature;

use App\Models\Panel;
use App\Models\Tenant;
use App\Panels\Contracts\PanelAdapter;
use App\Panels\PanelAdapterFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * Marzban deletes the account and THEN announces it — and the announcement can throw.
 *
 * `app/routers/user.py:152` validates the deleted user's owning admin and raises a pydantic
 * ValidationError when there is not one, which is a shape the panel's own API produces. The
 * transaction has already committed by then, so the account is gone and the request answers
 * «500 Internal Server Error». Verified against a live panel: the user is a 404 immediately after.
 *
 * The bot believed the status code. So «🗑 حذف سرویس», «حذف + بازگشت وجه», the trial purge and the
 * second half of a location change all reported a failure that had not happened, and left the shop
 * acting on a service that no longer existed anywhere.
 *
 * The 404 half is the same bug with a different cause: this was the one adapter of five that raised
 * «already gone» as an error instead of treating it as the desired end state.
 */
class MarzbanDeleteVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function adapter(): PanelAdapter
    {
        $tenant = Tenant::create([
            'slug' => 'mz'.Str::random(5), 'name' => 'M', 'type' => 'seller',
            'status' => 'active', 'currency' => 'IRT',
        ]);
        $panel = Panel::create([
            'tenant_id' => $tenant->id, 'type' => 'marzban', 'name' => 'M',
            'base_url' => 'http://marzban.test:8000', 'token' => 'tok',
            'status' => 'active', 'audience' => 'all',
        ]);

        return app(PanelAdapterFactory::class)->make($panel);
    }

    /** The live failure: a 500 from the announcement, over an account that is already gone. */
    public function test_a_five_hundred_over_an_account_that_is_gone_is_a_successful_delete(): void
    {
        Http::fake([
            '*/api/user/svc-1' => Http::sequence()
                ->push('Internal Server Error', 500)   // DELETE — the report crashed after the commit
                ->push(['detail' => 'User not found'], 404),  // GET — it really is gone
        ]);

        $this->adapter()->deleteAccount('svc-1');

        $this->assertTrue(true, 'deleteAccount() threw over an account the panel no longer has');
    }

    /** Already gone is the desired end state — the four sibling adapters have always said so. */
    public function test_deleting_an_account_the_panel_never_had_is_not_an_error(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'User not found'], 404)]);

        $this->adapter()->deleteAccount('never-existed');

        $this->assertTrue(true);
    }

    /**
     * A 500 over an account that is STILL THERE is a real failure and must stay one.
     *
     * This is the half that makes the fix safe: the caller deletes the local row and refunds on a
     * successful return, so swallowing a genuine failure would leave a live account on the panel
     * that the shop has stopped billing for and can no longer see.
     */
    public function test_a_five_hundred_over_an_account_that_survived_still_fails(): void
    {
        Http::fake([
            '*/api/user/svc-2' => Http::sequence()
                ->push('Internal Server Error', 500)
                ->push(['username' => 'svc-2', 'status' => 'active'], 200),
        ]);

        $this->expectException(Throwable::class);

        $this->adapter()->deleteAccount('svc-2');
    }

    /** An unanswerable panel establishes nothing, so nothing is claimed. */
    public function test_a_panel_that_cannot_be_re_asked_is_not_assumed_to_have_deleted_anything(): void
    {
        Http::fake([
            '*/api/user/svc-3' => Http::sequence()
                ->push('Internal Server Error', 500)
                ->push('gateway is down', 502),
        ]);

        $this->expectException(Throwable::class);

        $this->adapter()->deleteAccount('svc-3');
    }

    /** The ordinary case is unchanged and costs no extra request. */
    public function test_a_clean_delete_does_not_re_read_the_account(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'ok'], 200)]);

        $this->adapter()->deleteAccount('svc-4');

        Http::assertSentCount(1);
    }
}
