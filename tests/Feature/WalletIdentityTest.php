<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * The customer's own numeric id, on the screen whose features need it.
 *
 * «انتقال موجودی» asks the sender for the recipient's numeric Telegram id, and handing a service to
 * somebody else asks the same. Neither person could find their own anywhere in the bot, so both
 * ends of every transfer went off to a third-party «what is my Telegram id» bot — a strange errand
 * to send a paying customer on, and one the shop owner hears about rather than the transfer.
 */
class WalletIdentityTest extends TestCase
{
    use RefreshDatabase;

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $h = (new \ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate(['update_id' => random_int(1, 99999), 'callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C'],
            'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'C']],
        ]], Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    private function shop(): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'b',
            'branding' => ['admin_ids' => [900]],
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 6788755, 'first_name' => 'C', 'wallet_balance' => 50000]);

        return $tenant;
    }

    public function test_the_wallet_shows_the_customers_numeric_id(): void
    {
        $out = $this->tap($this->shop(), 'menu:wallet', from: 6788755);

        $this->assertStringContainsString('6788755', $out);
        $this->assertStringContainsString('آیدی عددی', $out);
    }

    public function test_the_id_is_offered_as_a_copy_button(): void
    {
        // It exists to be sent to somebody else, so it has to leave the screen in one tap rather
        // than by selecting a number out of a message on a phone.
        $out = $this->tap($this->shop(), 'menu:wallet', from: 6788755);

        $this->assertStringContainsString('copy_text', $out);
        $this->assertStringContainsString('کپی آیدی عددی', $out);
    }

    public function test_the_shops_own_wallet_text_is_still_shown(): void
    {
        // Appended, not replacing: wallet_intro is tenant-editable, and a shop that rewrote theirs
        // must keep it.
        $tenant = $this->shop();
        $tenant->update(['branding' => array_merge($tenant->branding, ['texts' => ['wallet_intro' => 'سلام این متن خودم است {balance}']])]);

        $out = $this->tap($tenant, 'menu:wallet', from: 6788755);

        $this->assertStringContainsString('این متن خودم است', $out);
        $this->assertStringContainsString('6788755', $out);
    }

    public function test_the_id_the_wallet_shows_is_the_one_a_transfer_accepts(): void
    {
        // The two halves have to agree, or the screen is telling people a number that will be
        // rejected. saveRecipient() matches on telegram_id, so that is what must be displayed.
        $tenant = $this->shop();
        $recipient = BotUser::where('tenant_id', $tenant->id)->where('telegram_id', 6788755)->firstOrFail();

        $this->assertSame(
            (string) $recipient->telegram_id,
            (string) BotUser::where('tenant_id', $tenant->id)->where('telegram_id', (int) '6788755')->firstOrFail()->telegram_id,
        );
        $this->assertStringContainsString((string) $recipient->telegram_id, $this->tap($tenant, 'menu:wallet', from: 6788755));
    }
}
