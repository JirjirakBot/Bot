<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The one admin id a shop cannot remove from itself.
 *
 * «At least one admin must remain» was never enough on its own. Add a colleague, remove your own id,
 * and the rule is satisfied by an admin who may not exist — a mistyped id, or an account that never
 * opens the bot. Nothing in the admin screens can tell that apart from a real colleague, and the
 * mistake is unrecoverable from inside the bot by construction: the screen that grants admin access is
 * itself admin-only. What is left is a shop with customers, plans and paid-up days, and nobody who can
 * open it.
 *
 * So for a shop provisioned for a customer, the account it was provisioned for (`owner_admin_id`) is locked
 * here — the same rule the installer's own ids live under. Ownership still moves; it moves from
 * the provisioner, which knows who bought the service instead of taking a text field's word for it.
 */
class TenantOwnerLockTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 909;

    private const COLLEAGUE = 4242;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge([
                'name' => 'Shop',
                'admin_ids' => [self::OWNER, self::COLLEAGUE],
                'owner_admin_id' => self::OWNER,
            ], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::OWNER, 'first_name' => 'Owner']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::OWNER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    public function test_the_owner_row_carries_a_lock_and_no_delete_button(): void
    {
        $tenant = $this->shop();

        $out = $this->tap($tenant, 'admin:admins');

        $this->assertStringContainsString('🔒 '.self::OWNER, $out, 'the owner is marked as locked');
        $this->assertStringContainsString('admdelask:'.self::COLLEAGUE, $out, 'the colleague can still be removed');
        $this->assertStringNotContainsString('admdelask:'.self::OWNER, $out, 'no button offers to remove the owner');
    }

    public function test_the_owner_cannot_be_removed_from_the_confirmation_step(): void
    {
        $tenant = $this->shop();

        $out = $this->tap($tenant, 'admdelask:'.self::OWNER);

        $this->assertStringContainsString('صاحب ربات', $out);
        $this->assertSame([self::OWNER, self::COLLEAGUE], $tenant->refresh()->branding['admin_ids']);
    }

    /**
     * Callback data is replayable — an old confirmation message, or a tap crafted by hand. The write
     * itself has to refuse, not just the screen that leads to it.
     */
    public function test_the_owner_cannot_be_removed_by_replaying_the_confirmed_tap(): void
    {
        $tenant = $this->shop();

        $out = $this->tap($tenant, 'admdel:'.self::OWNER);

        $this->assertStringContainsString('صاحب ربات', $out);
        $this->assertSame([self::OWNER, self::COLLEAGUE], $tenant->refresh()->branding['admin_ids']);
    }

    public function test_anyone_who_is_not_the_owner_can_still_be_removed(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'admdel:'.self::COLLEAGUE);

        $this->assertSame([self::OWNER], array_values($tenant->refresh()->branding['admin_ids']));
    }

    /**
     * Shops that predate the recorded owner id keep exactly the behaviour they had — the last admin
     * rule, and nothing else. Nothing is inferred from the list: «the first entry» stops being the
     * owner the moment the list is edited, and guessing wrong here pins the wrong person in place.
     */
    public function test_a_shop_with_no_recorded_owner_is_unchanged(): void
    {
        $tenant = $this->shop(['owner_admin_id' => null]);

        $this->tap($tenant, 'admdel:'.self::OWNER);

        $this->assertSame([self::COLLEAGUE], array_values($tenant->refresh()->branding['admin_ids']));
    }

    public function test_the_last_admin_still_cannot_be_removed(): void
    {
        $tenant = $this->shop(['admin_ids' => [self::COLLEAGUE], 'owner_admin_id' => null]);

        $out = $this->tap($tenant, 'admdel:'.self::COLLEAGUE, from: self::COLLEAGUE);

        $this->assertStringContainsString('حداقل یک ادمین', $out);
        $this->assertSame([self::COLLEAGUE], array_values($tenant->refresh()->branding['admin_ids']));
    }
}
