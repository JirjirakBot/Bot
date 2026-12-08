<?php

namespace Tests\Feature;

use App\Bot\Screens\InviteScreen;
use App\Models\Tenant;
use App\Support\BotText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The invite screen states the rules the payout actually follows (OrderService::rewardReferrer),
 * from the shop's own settings — never a wallet credit to a shop that pays in days.
 */
class InviteTermsTest extends TestCase
{
    use RefreshDatabase;

    private function shop(array $branding): Tenant
    {
        return Tenant::create([
            'slug' => 'inv'.random_int(1, 99999), 'name' => 'S', 'type' => 'seller', 'status' => 'active', 'currency' => 'IRT',
            'bot_token' => '1:INV', 'bot_username' => 'invbot', 'branding' => $branding + ['name' => 'S'],
        ]);
    }

    public function test_a_cash_reward_says_where_it_can_be_spent_and_what_qualifies(): void
    {
        $terms = implode("\n", InviteScreen::terms($this->shop(['referral_reward' => 25000, 'referral_min_purchase' => 100000])));

        $this->assertStringContainsString('اولین خرید پولی', $terms);
        $this->assertStringContainsString('100,000', $terms);   // Ui::toman, the shop's own digit style
        $this->assertStringContainsString('کیف پول همین ربات', $terms);
        $this->assertStringContainsString('فقط یک بار', $terms);
    }

    public function test_a_days_reward_is_never_described_as_wallet_money_except_as_its_fallback(): void
    {
        $terms = implode("\n", InviteScreen::terms($this->shop(['referral_reward_mode' => 'days', 'referral_reward_days' => 7, 'referral_reward' => 0])));

        $this->assertStringContainsString('به سرویس فعال شما اضافه می‌شود', $terms);
        $this->assertStringNotContainsString('کیف پول', $terms);
    }

    public function test_a_recurring_percentage_counts_every_purchase_and_renewal(): void
    {
        $terms = implode("\n", InviteScreen::terms($this->shop(['referral_percent' => 10, 'referral_recurring_percent' => true])));

        $this->assertStringContainsString('هر خرید و تمدید', $terms);
        $this->assertStringNotContainsString('فقط یک بار', $terms);
    }

    public function test_a_shop_that_pays_nothing_promises_no_payout(): void
    {
        $terms = implode("\n", InviteScreen::terms($this->shop(['referral_reward' => 0, 'referral_percent' => 0])));

        $this->assertStringNotContainsString('کیف پول', $terms);
        $this->assertStringNotContainsString('پاداش به', $terms);
        $this->assertFalse(InviteScreen::paysReward($this->shop(['referral_reward' => 0, 'referral_percent' => 0])));
        $this->assertTrue(InviteScreen::paysReward($this->shop(['referral_reward' => 25000])));
        $this->assertTrue(InviteScreen::paysReward($this->shop(['referral_reward' => 0, 'referral_percent' => 5])));
        $this->assertTrue(InviteScreen::paysReward($this->shop(['referral_reward_mode' => 'days', 'referral_reward_days' => 7, 'referral_reward' => 0])));
    }

    public function test_the_default_invite_text_no_longer_promises_a_wallet_credit(): void
    {
        $text = BotText::get($this->shop([]), 'invite', ['reward' => '۷ روز اشتراک رایگان', 'count' => 0, 'link' => '—']);

        $this->assertStringNotContainsString('کیف پول', $text);
        $this->assertStringContainsString('۷ روز اشتراک رایگان', $text);
    }
}
