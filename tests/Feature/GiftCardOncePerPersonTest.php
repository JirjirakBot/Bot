<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\GiftCode;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use App\Support\GiftClaim;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * A gift card with a quantity is for that many PEOPLE — one use each.
 *
 * «کد هدیه» carries a `max_uses` so a seller can post one code to a channel and let fifty different
 * customers each take a top-up. The one thing it must never be is fifty top-ups for whoever finds it
 * first, and a `unique(gift_code_id, bot_user_id)` index on the redemption table was supposed to be
 * the whole of that promise.
 *
 * It was not, for a reason nothing in the gift-code code says out loud: `bot_users` is per TENANT. A
 * shop and its resellers' white-label bots are one shop to a customer with several chat windows, the
 * card is looked up in the OWNER's catalogue so it is redeemable from every one of them, and the same
 * Telegram account therefore holds a different `bot_user_id` — and a fresh shot at that unique index
 * — in each. One person against a shop with four resellers had five clean redemptions of a card that
 * says «هر کاربر یک بار».
 *
 * The same hole TrialPolicy exists to close for free tests, and closed the same way: count the
 * PERSON, on `telegram_id`, across the family.
 */
class GiftCardOncePerPersonTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 5150;

    private int $shops = 0;

    private function shop(array $attrs = []): Tenant
    {
        $n = ++$this->shops;

        return Tenant::create(array_merge([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => ['name' => 'Shop', 'admin_ids' => [900]],
        ], $attrs));
    }

    /** A reseller's own white-label bot, selling the owner's catalogue. */
    private function subBot(Tenant $owner): Tenant
    {
        $n = ++$this->shops;
        $sub = Tenant::create([
            'slug' => "sub{$n}", 'name' => 'Sub', 'type' => 'reseller', 'parent_tenant_id' => $owner->id,
            'status' => 'active', 'currency' => 'IRT', 'bot_token' => "1:S{$n}", 'bot_username' => "subbot{$n}",
            'branding' => ['name' => 'Sub'],
        ]);
        $agent = BotUser::create(['tenant_id' => $owner->id, 'telegram_id' => 8000 + $n, 'first_name' => 'R']);
        Reseller::create([
            'tenant_id' => $sub->id, 'parent_tenant_id' => $owner->id, 'bot_user_id' => $agent->id,
            'tier' => 'normal', 'status' => 'active',
        ]);

        return $sub;
    }

    private function card(Tenant $tenant, int $maxUses = 50, int $amount = 10000): GiftCode
    {
        return GiftCode::create([
            'tenant_id' => $tenant->id, 'code' => 'NOWRUZ', 'amount' => $amount,
            'max_uses' => $maxUses, 'used_count' => 0, 'is_active' => true,
        ]);
    }

    private function customer(Tenant $tenant, int $telegramId = self::CUSTOMER): BotUser
    {
        return BotUser::create([
            'tenant_id' => $tenant->id, 'telegram_id' => $telegramId, 'first_name' => 'C',
        ]);
    }

    private function type(Tenant $tenant, string $text, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
                'text' => $text,
            ],
        ], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    /** Arm the «کد هدیه» step and type the code, the way a customer reaches it. */
    private function redeem(Tenant $tenant, BotUser $user, string $code = 'NOWRUZ'): string
    {
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'gift'])]);

        return $this->type($tenant, $code, (int) $user->telegram_id);
    }

    // ── the rule ────────────────────────────────────────────────────────

    public function test_one_person_gets_one_use_of_a_fifty_use_card(): void
    {
        $shop = $this->shop();
        $card = $this->card($shop);
        $user = $this->customer($shop);

        $first = $this->redeem($shop, $user);
        $this->assertStringContainsString('اعمال شد', $first);
        $this->assertSame(10000, (int) $user->fresh()->wallet_balance);

        $second = $this->redeem($shop, $user->fresh());

        $this->assertStringContainsString('قبلاً', $second);
        $this->assertSame(10000, (int) $user->fresh()->wallet_balance, 'and no second credit');
        $this->assertSame(1, (int) $card->fresh()->used_count);
    }

    public function test_the_quantity_is_still_shared_between_different_people(): void
    {
        // The other half: one-per-person must not become one-per-card.
        $shop = $this->shop();
        $card = $this->card($shop, maxUses: 3);

        foreach ([101, 102, 103] as $id) {
            $body = $this->redeem($shop, $this->customer($shop, $id));
            $this->assertStringContainsString('اعمال شد', $body, "customer {$id} takes their own use");
        }

        $this->assertSame(3, (int) $card->fresh()->used_count);
        $this->assertStringContainsString('ظرفیت', $this->redeem($shop, $this->customer($shop, 104)));
    }

    public function test_the_same_person_cannot_collect_the_card_again_from_a_resellers_bot(): void
    {
        // The hole. `bot_users` is per tenant, so this one Telegram account has two rows and two
        // clean shots at the unique index — while the card belongs to the owner and is redeemable in
        // both windows.
        $owner = $this->shop();
        $sub = $this->subBot($owner);
        $card = $this->card($owner);

        $inShop = $this->customer($owner);
        $inSub = $this->customer($sub);
        $this->assertNotSame($inShop->id, $inSub->id, 'the fixture is the two identities the bug needs');

        $this->assertStringContainsString('اعمال شد', $this->redeem($owner, $inShop));
        $body = $this->redeem($sub, $inSub);

        $this->assertStringContainsString('قبلاً', $body);
        $this->assertSame(1, (int) $card->fresh()->used_count, 'one person, one use of the card');
        $this->assertSame(0, (int) $inSub->fresh()->wallet_balance);
        $this->assertSame(1, DB::table('gift_code_redemptions')->where('gift_code_id', $card->id)->count());
    }

    public function test_a_different_person_in_the_resellers_bot_is_not_blocked_by_it(): void
    {
        // The family check keys on telegram_id, so it must not collapse the whole sub-bot into one
        // claimant — that would turn a reseller's customers into a single allowance.
        $owner = $this->shop();
        $sub = $this->subBot($owner);
        $card = $this->card($owner);

        $this->assertStringContainsString('اعمال شد', $this->redeem($owner, $this->customer($owner, 201)));
        $this->assertStringContainsString('اعمال شد', $this->redeem($sub, $this->customer($sub, 202)));

        $this->assertSame(2, (int) $card->fresh()->used_count);
    }

    public function test_the_claim_is_one_function_so_the_mini_app_cannot_disagree_with_the_bot(): void
    {
        // Both redemption paths held their own transaction, the mini app's under a comment saying it
        // was «the same atomic reservation the bot uses». It was, until the family rule existed.
        $shop = $this->shop();
        $card = $this->card($shop);
        $user = $this->customer($shop);

        $this->assertSame(GiftClaim::OK, GiftClaim::claim($card, $user, $shop));
        $this->assertSame(GiftClaim::USED, GiftClaim::claim($card->fresh(), $user->fresh(), $shop));

        foreach ([app_path('Http/Controllers/MiniAppController.php'), app_path('Bot/Screens/GiftCodeScreen.php')] as $file) {
            $source = file_get_contents($file);
            $this->assertStringContainsString('GiftClaim::claim(', $source, basename($file).' redeems through the shared claim');
            $this->assertStringNotContainsString(
                "DB::table('gift_code_redemptions')",
                $source,
                basename($file).' must not hold its own copy of the reservation',
            );
        }
    }

    /**
     * The code as a customer actually types it — Persian digits, or pasted with a direction mark.
     *
     * The seller's code is stored canonical (PromoCode::canonical: Latin digits, upper case, only
     * «A-Z 0-9 _ -»), but the redeem looked the typed text up as-is. A Persian keyboard types
     * «۱۴۰۴», and a code copied out of a channel post often carries an invisible RLM; neither equals
     * «NOWRUZ1404» in any collation, so a real code was answered «❌ این کد معتبر نیست».
     */
    public function test_a_code_typed_with_persian_digits_or_pasted_with_a_direction_mark_still_redeems(): void
    {
        $shop = $this->shop();
        $card = GiftCode::create([
            'tenant_id' => $shop->id, 'code' => 'NOWRUZ1404', 'amount' => 10000,
            'max_uses' => 50, 'used_count' => 0, 'is_active' => true,
        ]);

        $first = $this->customer($shop, 401);
        $this->assertStringContainsString('اعمال شد', $this->redeem($shop, $first, 'NOWRUZ۱۴۰۴'));
        $this->assertSame(10000, (int) $first->fresh()->wallet_balance);

        $second = $this->customer($shop, 402);
        $this->redeem($shop, $second, "\u{200F}NOWRUZ1404\u{200F}");
        $this->assertSame(10000, (int) $second->fresh()->wallet_balance);
        $this->assertSame(2, (int) $card->fresh()->used_count);
    }

    /**
     * A credit that fails must not spend the use.
     *
     * The use was claimed (and committed) first and the wallet credited afterwards, outside it — so a
     * credit that threw left the person «already used» with nothing in their wallet, and the card one
     * use shorter for everybody else. GiftClaim::claim() takes what the card gives as a callback for
     * exactly this; the product cards already used it.
     */
    public function test_a_wallet_credit_that_fails_does_not_spend_the_use(): void
    {
        $shop = $this->shop();
        $card = $this->card($shop);
        $user = $this->customer($shop);

        $this->app->instance(WalletService::class, new class extends WalletService
        {
            public function credit(BotUser $user, int $amount, string $type, ?string $description = null, ?Model $reference = null): WalletTransaction
            {
                throw new \RuntimeException('ledger down');
            }
        });

        try {
            $this->redeem($shop, $user);
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, (int) $card->fresh()->used_count, 'the use rolled back with the credit');
        $this->assertFalse(DB::table('gift_code_redemptions')->where('bot_user_id', $user->id)->exists());

        $this->app->forgetInstance(WalletService::class);
        $this->assertStringContainsString('اعمال شد', $this->redeem($shop, $user->fresh()), 'and the card is still theirs to redeem');
        $this->assertSame(10000, (int) $user->fresh()->wallet_balance);
    }

    public function test_a_spent_card_says_so_rather_than_saying_you_already_used_it(): void
    {
        // Two different refusals that a seller has to be able to tell apart from a support message:
        // «the card is finished» is the shop's problem, «you have had yours» is not.
        $shop = $this->shop();
        $card = $this->card($shop, maxUses: 1);
        $this->redeem($shop, $this->customer($shop, 301));

        $body = $this->redeem($shop, $this->customer($shop, 302));

        $this->assertStringContainsString('ظرفیت', $body);
        $this->assertStringNotContainsString('قبلاً', $body);
        $this->assertSame(1, (int) $card->fresh()->used_count);
    }
}
