<?php

namespace Tests\Unit;

use App\Models\Tenant;
use App\Support\OnboardingGate;
use App\Support\RequiredChannels;
use PHPUnit\Framework\TestCase;

class RequiredChannelsTest extends TestCase
{
    public function test_a_chat_id_is_read_in_its_long_or_short_form(): void
    {
        $this->assertSame(-1001234567890, RequiredChannels::chatId('-1001234567890'));
        $this->assertSame(-1001234567890, RequiredChannels::chatId('۱۲۳۴۵۶۷۸۹۰'), 'bare digits of a channel id, Persian digits too');
        $this->assertSame(-987654, RequiredChannels::chatId('-987654'), 'a basic group');
        $this->assertNull(RequiredChannels::chatId('@name'));
        $this->assertNull(RequiredChannels::chatId('12'));
    }

    public function test_invite_links_of_every_t_me_shape_are_accepted(): void
    {
        $this->assertSame('https://t.me/+AbC-dE_f', RequiredChannels::inviteLink('https://t.me/+AbC-dE_f'));
        $this->assertSame('https://t.me/joinchat/XyZ', RequiredChannels::inviteLink('t.me/joinchat/XyZ'));
        $this->assertSame('https://t.me/publicgroup', RequiredChannels::inviteLink('telegram.me/publicgroup'));
        $this->assertNull(RequiredChannels::inviteLink('https://example.com/+x'));
        $this->assertNull(RequiredChannels::inviteLink('hello'));
    }

    public function test_membership_statuses(): void
    {
        $this->assertFalse(RequiredChannels::isMember((object) ['status' => 'left']));
        $this->assertFalse(RequiredChannels::isMember((object) ['status' => 'kicked']));
        $this->assertTrue(RequiredChannels::isMember((object) ['status' => 'member']));
        $this->assertTrue(RequiredChannels::isMember((object) ['status' => 'restricted', 'is_member' => true]), 'muted, still in');
        $this->assertFalse(RequiredChannels::isMember((object) ['status' => 'restricted', 'is_member' => false]));
    }

    public function test_public_and_private_chats_make_one_list(): void
    {
        $tenant = new Tenant;
        $tenant->branding = [
            'channels' => ['@news', ['username' => 'vip'], ''],
            RequiredChannels::PRIVATE_KEY => [['id' => -1001, 'title' => 'Club', 'invite' => ''], ['id' => 0]],
        ];

        $all = RequiredChannels::all($tenant);

        $this->assertSame(['@news', '@vip', -1001], array_column($all, 'chat'));
        $this->assertNull($all[2]['url'], 'no invite link, no join button');
        $this->assertTrue($all[2]['private']);
    }

    public function test_the_purchase_always_asks_and_start_only_when_chosen(): void
    {
        $tenant = new Tenant;
        $tenant->branding = [];
        $this->assertTrue(RequiredChannels::enforcedAt($tenant, OnboardingGate::BUY));
        $this->assertFalse(RequiredChannels::enforcedAt($tenant, OnboardingGate::START));

        $tenant->branding = [RequiredChannels::MODE_KEY => RequiredChannels::MODE_START];
        $this->assertTrue(RequiredChannels::enforcedAt($tenant, OnboardingGate::START));
    }
}
