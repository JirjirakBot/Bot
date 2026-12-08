<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BotUser;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A stamp that says «already done this» has to survive being written.
 *
 * `stampMeta()` compiles to a JSON-path update, and MySQL's `JSON_SET` has two silent no-ops: a NULL
 * document stays NULL, and a JSON array has nowhere to put a key. Every `meta` column is nullable,
 * and a good deal of the code that creates these rows writes `'meta' => []` — so on the live
 * database the stamp was written, reported success, and changed nothing.
 *
 * The shape of that is worse than it sounds. These stamps are idempotency guards, and it is the
 * FIRST write that fails — the one on a row nobody has stamped before — so the guarded thing repeats
 * for ever: an expiry reminder every hour, a traffic alert on every sync, an imported service billed
 * for the history its anchor exists to forgive.
 *
 * sqlite makes an object out of nothing without complaint, so every one of these assertions passed on
 * it while the live database dropped the write. They are worth keeping anyway — this file is what
 * the MySQL run (SUITE_MYSQL_DATABASE, see Tests\TestCase) is pointed at to prove the difference is
 * gone.
 */
class MetaStampSurvivesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{Tenant,BotUser} */
    private function shop(): array
    {
        $tenant = Tenant::create([
            'slug' => 'stamp-'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:STAMP', 'branding' => ['admin_ids' => [1]],
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 4242, 'first_name' => 'Ali']);

        return [$tenant, $user];
    }

    private function order(Tenant $tenant, BotUser $user, mixed $meta): Order
    {
        return Order::create([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new',
            'status' => 'paid', 'amount' => 1000, 'currency' => 'IRT', 'meta' => $meta,
        ]);
    }

    public function test_a_stamp_lands_on_a_row_whose_meta_was_never_set(): void
    {
        [$tenant, $user] = $this->shop();
        $order = $this->order($tenant, $user, null);

        $order->stampMeta(['recovery_attempts' => 1]);

        // Re-read, not the in-memory copy: the in-memory sync always looked right, which is exactly
        // why nobody noticed the column had not moved.
        $this->assertSame(1, (int) (Order::findOrFail($order->id)->meta['recovery_attempts'] ?? 0));
    }

    public function test_a_stamp_lands_on_a_row_whose_meta_is_an_empty_array(): void
    {
        [$tenant, $user] = $this->shop();
        $order = $this->order($tenant, $user, []);

        $order->stampMeta(['recovery_alerted' => true]);

        $this->assertTrue((bool) (Order::findOrFail($order->id)->meta['recovery_alerted'] ?? false));
    }

    public function test_an_existing_meta_object_keeps_everything_it_had(): void
    {
        [$tenant, $user] = $this->shop();
        $order = $this->order($tenant, $user, ['manual' => true, 'fulfilment' => 'seller']);

        $order->stampMeta(['recovery_attempts' => 2]);

        $fresh = Order::findOrFail($order->id)->meta;
        $this->assertTrue((bool) $fresh['manual']);
        $this->assertSame('seller', $fresh['fulfilment']);
        $this->assertSame(2, (int) $fresh['recovery_attempts']);
    }

    /** Two stamps of different keys, the concurrency case this trait exists for. */
    public function test_two_stamps_on_a_fresh_row_do_not_erase_one_another(): void
    {
        [$tenant, $user] = $this->shop();
        $order = $this->order($tenant, $user, null);

        $order->stampMeta(['recovery_attempts' => 1]);
        Order::findOrFail($order->id)->stampMeta(['recovery_alerted' => true]);

        $fresh = Order::findOrFail($order->id)->meta;
        $this->assertSame(1, (int) ($fresh['recovery_attempts'] ?? 0));
        $this->assertTrue((bool) ($fresh['recovery_alerted'] ?? false));
    }

    /**
     * A stale copy in memory must not erase what another process wrote in between.
     *
     * The first fix asked the in-memory model whether `meta` was null and wrote `{}` if so. In a
     * page loop that is a data-loss race: the sync job loads a hundred accounts, the expiry job
     * stamps one a second later, and the sync job's copy still says null — so it wrote `{}` over the
     * other job's stamp and then added its own. Exactly the loss this trait exists to prevent, moved
     * one line up. The normalisation now happens in the WHERE, decided by the database.
     */
    public function test_a_stale_model_does_not_erase_a_stamp_written_in_between(): void
    {
        [$tenant, $user] = $this->shop();
        $stale = $this->order($tenant, $user, null);   // loaded while meta was NULL

        // Somebody else stamps the same row before we do.
        Order::findOrFail($stale->id)->stampMeta(['reminders_sent' => [3]]);

        $stale->stampMeta(['recovery_attempts' => 1]);   // our copy still believes meta is null

        $fresh = Order::findOrFail($stale->id)->meta;
        $this->assertSame([3], $fresh['reminders_sent'] ?? null, 'the other process’s stamp survives');
        $this->assertSame(1, (int) ($fresh['recovery_attempts'] ?? 0), 'and ours landed beside it');
    }

    public function test_the_same_holds_for_a_service(): void
    {
        [$tenant, $user] = $this->shop();
        $order = $this->order($tenant, $user, null);
        $account = Account::create([
            'order_id' => $order->id, 'tenant_id' => $tenant->id, 'bot_user_id' => $user->id,
            'panel_id' => null, 'external_id' => 'x-1', 'status' => 'active', 'meta' => null,
        ]);

        $account->stampMeta(['inactive_notified' => true]);

        $this->assertTrue((bool) (Account::findOrFail($account->id)->meta['inactive_notified'] ?? false));
    }
}
