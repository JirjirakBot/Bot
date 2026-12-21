<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Bot\Screens\ConnectGuideScreen;
use App\Models\Account;
use App\Models\BotUser;
use App\Models\JourneyEvent;
use App\Models\Order;
use App\Models\Panel;
use App\Models\Tenant;
use App\Support\Journey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * «🧭 راهنمای اتصال»: one device question, one recommended app with three steps, and a fallback that
 * works with no import at all. It uses only the shop's enabled apps, never offers an app on a device
 * it does not run on, and records an opened guide — never a connection.
 */
class ConnectGuideTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://shop.example.com';

    private const CUSTOMER = 4401;

    private function world(array $branding = [], array $account = []): array
    {
        config(['services.telegram.webhook_base_url' => self::BASE]);
        $tenant = Tenant::create([
            'slug' => 'cg'.random_int(1, 99999), 'name' => 'Road', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:CG', 'bot_username' => 'roadbot', 'branding' => array_merge(['name' => 'Road'], $branding),
        ]);
        $user = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'A']);
        $panel = Panel::create(['tenant_id' => $tenant->id, 'type' => '3x-ui', 'name' => 'P', 'base_url' => 'http://p.test', 'token' => 't', 'status' => 'active', 'audience' => 'all']);
        $order = Order::create(['tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'type' => 'new', 'status' => 'active', 'amount' => 1000, 'currency' => 'IRT']);
        $row = Account::create(array_merge([
            'tenant_id' => $tenant->id, 'bot_user_id' => $user->id, 'panel_id' => $panel->id, 'order_id' => $order->id,
            'external_id' => 'u1', 'status' => 'active', 'sub_token' => str_repeat('a1', 16),
            'subscription_url' => 'https://panel.example.com/sub/secret-token',
        ], $account));

        return [$tenant, $row->fresh(), $user];
    }

    /** @return list<array{text:string, url:?string, callback:?string}> */
    private static function buttons($kb): array
    {
        $out = [];
        foreach ($kb->inline_keyboard as $row) {
            foreach ($row as $b) {
                $out[] = ['text' => $b->text, 'url' => $b->url, 'callback' => $b->callback_data, 'copy' => $b->copy_text?->text ?? null];
            }
        }

        return $out;
    }

    public function test_android_gets_the_verified_app_first_with_steps_import_download_and_the_copy_fallback(): void
    {
        [$tenant, $account] = $this->world(['install_apps' => ['v2box', 'v2rayng', 'streisand', 'hiddify']]);

        [$text, $kb] = ConnectGuideScreen::guide($tenant, $account, 'android');
        $buttons = self::buttons($kb);

        $this->assertStringContainsString('v2rayNG', $text);
        $this->assertStringContainsString('۳. در برنامه یک سرور', $text);
        $this->assertStringContainsString('Import from clipboard', $text);
        $this->assertSame('➕ افزودن به v2rayNG', $buttons[0]['text']);
        $this->assertSame(self::BASE.'/i/v2rayng/'.$account->sub_token, $buttons[0]['url']);
        $this->assertStringContainsString('play.google.com', (string) $buttons[1]['url']);
        // The alternative is the next app that runs on Android — Hiddify — not iPhone-only Streisand.
        $this->assertSame('🔁 برنامهٔ دیگر: Hiddify', $buttons[2]['text']);
        $this->assertStringNotContainsString('Streisand', $text.json_encode($buttons));
        $this->assertContains('https://panel.example.com/sub/secret-token', array_column($buttons, 'copy'));
        // No Jirjirak branding in what the customer reads.
        $this->assertStringNotContainsStringIgnoringCase('jirjirak', $text);
        $this->assertStringNotContainsString('جیرجیرک', $text);
    }

    public function test_an_app_store_link_is_never_offered_on_a_device_it_does_not_fit(): void
    {
        [$tenant, $account] = $this->world(['install_apps' => ['v2box']]);

        [, $kb] = ConnectGuideScreen::guide($tenant, $account, 'android');
        $buttons = self::buttons($kb);

        $this->assertSame('➕ افزودن به V2Box', $buttons[0]['text']);
        $this->assertStringNotContainsString('apps.apple.com', json_encode($buttons));
    }

    public function test_a_device_no_enabled_app_runs_on_gets_the_shops_download_links_and_copy_paste(): void
    {
        [$tenant, $account] = $this->world([
            'install_apps' => ['v2rayng'],
            'apps' => [['id' => 'happ01', 'name' => 'v2rayN', 'url' => 'https://github.com/2dust/v2rayN/releases', 'platform' => 'windows']],
        ]);

        [$text, $kb] = ConnectGuideScreen::guide($tenant, $account, 'windows');
        $buttons = self::buttons($kb);

        $this->assertStringContainsString('لینک اشتراک را با دکمهٔ «📋 کپی لینک اشتراک» کپی کنید', $text);
        $this->assertSame('https://github.com/2dust/v2rayN/releases', $buttons[0]['url']);
        $this->assertStringNotContainsString('/i/', json_encode($buttons), 'no import offered where no enabled app runs');
    }

    public function test_without_a_public_host_the_guide_falls_back_to_copy_paste_instead_of_dead_buttons(): void
    {
        [$tenant, $account] = $this->world(['install_apps' => ['v2rayng']]);
        config(['services.telegram.webhook_base_url' => '']);

        [$text, $kb] = ConnectGuideScreen::guide($tenant, $account, 'android');

        $this->assertStringNotContainsString('/i/', json_encode(self::buttons($kb)));
        $this->assertStringContainsString('کپی لینک اشتراک', $text);
    }

    public function test_a_service_without_a_subscription_link_points_at_its_configs(): void
    {
        [$tenant, $account] = $this->world([], ['subscription_url' => null]);

        [$text, $kb] = ConnectGuideScreen::guide($tenant, $account, 'ios');

        $this->assertStringContainsString('لینک اشتراک ندارد', $text);
        $this->assertContains("svclink:{$account->id}", array_column(self::buttons($kb), 'callback'));
    }

    public function test_the_missing_link_fallback_uses_the_service_screens_own_button_name(): void
    {
        [$tenant, $account] = $this->world([], ['subscription_url' => null]);

        [$text, $kb] = ConnectGuideScreen::guide($tenant, $account, 'ios');

        $this->assertStringContainsString('«🔗 دریافت لینک و QR»', $text);
        $labels = array_column(self::buttons($kb), 'text');
        $this->assertContains('🔗 دریافت لینک و QR', $labels);
        $this->assertNotContains('🔗 دریافت لینک و کانفیگ', $labels);
    }

    public function test_the_device_is_asked_once_remembered_and_changeable_and_the_open_is_recorded(): void
    {
        [$tenant, $account, $user] = $this->world(['install_apps' => ['v2rayng', 'hiddify']]);

        $out = $this->tap($tenant, "cguide:{$account->id}");
        $this->assertStringContainsString('روی چه دستگاهی', $out);

        $out = $this->tap($tenant, "cgdev:{$account->id}:ios");
        $this->assertSame('ios', $user->fresh()->meta['device'] ?? null);
        $this->assertStringContainsString('Hiddify', $out);

        // Next time, straight to the remembered device.
        $out = $this->tap($tenant, "cguide:{$account->id}");
        $this->assertStringNotContainsString('روی چه دستگاهی', $out);
        $this->assertStringContainsString('آیفون', $out);

        $this->assertSame(1, JourneyEvent::where('stage', Journey::GUIDE)->where('bot_user_id', $user->id)->count());
    }

    public function test_another_customers_service_cannot_be_opened(): void
    {
        [$tenant, $account] = $this->world();
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 9911, 'first_name' => 'Other']);

        $out = $this->tap($tenant, "cgdev:{$account->id}:android", 9911);

        $this->assertStringNotContainsString('secret-token', $out);
        $this->assertStringContainsString('سرویس یافت نشد', $out);
    }

    public function test_the_import_page_records_an_attempt_not_a_connection(): void
    {
        [$tenant, $account, $user] = $this->world(['install_apps' => ['v2rayng']]);

        $this->get('/i/v2rayng/'.$account->sub_token)->assertOk();
        $this->get('/i/v2rayng/'.$account->sub_token)->assertOk();

        $this->assertSame(1, JourneyEvent::where('stage', Journey::IMPORT)->where('bot_user_id', $user->id)->count());
        $this->assertNull($account->fresh()->last_connect_at);
    }

    private function tap(Tenant $tenant, string $data, int $from = self::CUSTOMER): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant->fresh());
        $h = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($h->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'], 'text' => 'x'],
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

    /** With no one-tap install and no download link of the shop's own, the guide still names an app. */
    public function test_the_copy_paste_fallback_names_an_app_and_links_its_store(): void
    {
        [$tenant, $account] = $this->world(['install_apps' => ['v2rayng']]);
        config(['services.telegram.webhook_base_url' => '']);

        [$text, $kb] = ConnectGuideScreen::guide($tenant, $account, 'android');

        $this->assertStringContainsString('برنامهٔ v2rayNG را', $text);
        $this->assertStringNotContainsString('یک برنامهٔ V2Ray', $text);
        $this->assertContains('https://play.google.com/store/apps/details?id=com.v2ray.ang', array_column(self::buttons($kb), 'url'));
    }
}
