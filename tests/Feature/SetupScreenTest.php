<?php

namespace Tests\Feature;

use App\Bot\Screens\ResellerSelfScreen;
use App\Bot\Screens\SetupScreen;
use App\Models\BotUser;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\WalksBot;
use Tests\TestCase;

/** «🚀 راه‌اندازی» lives in its own screen (it used to hide inside ResellerSelfScreen). */
class SetupScreenTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    public function test_the_checklist_opens_from_its_own_screen_with_a_plain_back_button(): void
    {
        $t = Tenant::create([
            'slug' => 'setup', 'name' => 'S', 'type' => 'seller', 'currency' => 'IRT', 'bot_token' => '1:S',
            'status' => 'active', 'branding' => ['admin_ids' => [777]],
        ]);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 777]);

        $this->tap($t, 'admin:setup', 777);

        $this->assertStringContainsString('راه‌اندازی فروشگاه', $this->screenText());
        $this->assertButton('admin:menu');
        $this->assertSame('🔙 بازگشت', $this->buttonLabelFor('admin:menu'));
        $this->assertTrue(method_exists(SetupScreen::class, 'setup'));
        $this->assertFalse(method_exists(ResellerSelfScreen::class, 'setup'));
    }
}
