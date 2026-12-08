<?php

namespace Tests\Feature;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\Guards;
use App\Bot\Screens\NotifyChannelScreen;
use App\Filament\Pages\ShopSettings;
use App\Models\Tenant;
use App\Support\NotificationChannels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\RunningMode\Fake;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * A shop must never be able to lock its own operator out.
 *
 * Two settings can do it between them: `switches.bot`, which closes the bot to everybody, and
 * `branding.admin_ids`, which decides who «everybody» excludes. Turn the first off while the second
 * is wrong and there is no route back in from Telegram at all — the setting that would fix it is
 * behind the gate it caused.
 *
 * The tests below pin the three things that keep that from happening: the console form cannot lose
 * the admin list, the master switch recognises staff generously, and the CLI can put somebody back.
 */
class AdminAccessRecoveryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Saving the store form must PATCH branding, not replace it.
     *
     * Filament form state is per-declared-component, so `$data['branding']` holds only the keys the
     * form draws — and `fill()` writes an attribute rather than a patch. One save therefore replaced
     * the whole JSON column with those keys and silently deleted everything else in it: the admin
     * ids, the notification channels, the rewritten bot texts, the menu layout.
     */
    public function test_editing_a_store_keeps_the_branding_the_form_does_not_show(): void
    {
        $tenant = $this->tenant(['branding' => [
            'admin_ids' => [111],
            'faqs' => [['q' => 'چطور؟', 'a' => 'اینطور']],
            'notify_channels' => ['orders' => ['chat_id' => -100, 'title' => 'ops']],
        ]]);

        $page = new ShopSettings;
        (new ReflectionProperty($page, 'record'))->setValue($page, $tenant);

        $merged = (new ReflectionMethod($page, 'mutateFormDataBeforeSave'))
            ->invoke($page, ['branding' => ['admin_ids' => [111, 222], 'miniapp_color' => '#fff']]);

        $this->assertSame([111, 222], $merged['branding']['admin_ids'], 'the field on the form still wins');
        $this->assertSame('#fff', $merged['branding']['miniapp_color']);
        $this->assertArrayHasKey('faqs', $merged['branding'], 'a key the form never showed must survive the save');
        $this->assertArrayHasKey('notify_channels', $merged['branding']);
    }

    /**
     * `switches` is patched on save for the same reason branding is.
     *
     * Less obvious than branding only because the form now draws every switch this build knows
     * about — so the keys it would drop are the ones it has never heard of: an older release's, or
     * one a future release adds and an operator on an older console then unknowingly deletes.
     */
    public function test_saving_keeps_switches_the_form_does_not_draw(): void
    {
        $tenant = $this->tenant(['switches' => ['bot' => true, 'a_switch_from_the_future' => true]]);

        $page = new ShopSettings;
        (new ReflectionProperty($page, 'record'))->setValue($page, $tenant);

        $merged = (new ReflectionMethod($page, 'mutateFormDataBeforeSave'))
            ->invoke($page, ['switches' => ['bot' => false]]);

        $this->assertFalse($merged['switches']['bot'], 'the toggle on the form still wins');
        $this->assertTrue($merged['switches']['a_switch_from_the_future'], 'a key the form never drew must survive');
    }

    public function test_the_store_form_offers_the_admin_ids_field_and_never_writes_payment_config(): void
    {
        $source = file_get_contents(app_path('Filament/Schemas/ShopSettingsForm.php'));

        $this->assertStringContainsString(
            "TagsInput::make('branding.admin_ids')",
            $source,
            'the console is the only place a shop that lost its admins can get them back',
        );

        // payment_config is NESTED — gateway.merchant_id, nowpay.api_key, customgw.pay_url — and
        // any flat editor for it does not edit the credentials, it flattens them: one save and a
        // shop stops taking money. Stated as «no component is bound to that attribute at all»
        // rather than as the shape of whichever read-only component currently displays it, because
        // the previous version of this assertion pinned the implementation and broke the moment the
        // form was redesigned — while the rule it was defending had not changed.
        $this->assertStringNotContainsString(
            "::make('payment_config')",
            $source,
            'no form component may bind to payment_config; show it, never write it',
        );
    }

    /**
     * The master switch recognises anybody the shop has ever called staff.
     *
     * `admin_ids` and `admin_scopes` describe the same people and nothing keeps them agreeing. That
     * disagreement is harmless everywhere except here, where it is the difference between a shop
     * being switched off and a shop being bricked.
     */
    public function test_a_scoped_admin_missing_from_the_id_list_can_still_reach_a_switched_off_bot(): void
    {
        $tenant = $this->tenant(['branding' => [
            'admin_ids' => [111],
            'admin_scopes' => ['222' => ['settings']],
        ]]);
        $guards = app(Guards::class);

        $this->assertTrue($guards->isStaff($tenant, 111));
        $this->assertTrue($guards->isStaff($tenant, 222), 'a scope row is a record of staff too');
        $this->assertFalse($guards->isStaff($tenant, 333));
        // …and it grants nothing on its own.
        $this->assertFalse($guards->isAdmin($tenant, 222));
    }

    public function test_the_rescue_command_adds_an_admin_and_wakes_the_bot(): void
    {
        $tenant = $this->tenant(['switches' => ['bot' => false], 'branding' => ['admin_ids' => []]]);

        $this->artisan('bot:tenant-admin', ['tenant' => $tenant->slug, 'telegram_id' => '555', '--wake' => true])
            ->assertSuccessful();

        $tenant->refresh();
        $this->assertSame([555], $tenant->branding['admin_ids']);
        $this->assertTrue($tenant->switch('bot', true));
    }

    public function test_the_rescue_command_refuses_a_username(): void
    {
        $tenant = $this->tenant();

        $this->artisan('bot:tenant-admin', ['tenant' => $tenant->slug, 'telegram_id' => '@someone'])
            ->assertFailed();
    }

    // ── notification topics ─────────────────────────────────────────────

    /**
     * A forum group lets one chat carry every stream, each in its own topic — which is only true if
     * binding a second stream to the same group does NOT inherit the first one's topic.
     */
    public function test_streams_share_a_forum_group_without_sharing_a_topic(): void
    {
        $tenant = $this->tenant();

        NotificationChannels::put($tenant, 'orders', [
            'chat_id' => -1001, 'title' => 'Ops', 'thread_id' => null,
            'topic_name' => null, 'is_forum' => true, 'staff_review' => false,
        ]);
        NotificationChannels::setTopic($tenant, 'orders', 12, '📥 سفارش‌ها');

        $orders = NotificationChannels::for($tenant, 'orders');
        $this->assertSame(12, $orders['thread_id']);
        $this->assertSame('📥 سفارش‌ها', $orders['topic_name']);

        $forum = NotificationChannels::forum($tenant);
        $this->assertSame(-1001, $forum['chat_id']);

        // Clearing sends the stream back to the group's general area, and forgets the stale name.
        NotificationChannels::setTopic($tenant, 'orders', null);
        $this->assertNull(NotificationChannels::for($tenant, 'orders')['thread_id']);
        $this->assertNull(NotificationChannels::for($tenant, 'orders')['topic_name']);
    }

    public function test_a_plain_channel_is_never_offered_topic_controls(): void
    {
        $tenant = $this->tenant();
        NotificationChannels::put($tenant, 'sales', [
            'chat_id' => -1002, 'title' => 'Sales', 'thread_id' => null,
            'topic_name' => null, 'is_forum' => false, 'staff_review' => false,
        ]);

        $this->assertNull(NotificationChannels::forum($tenant));
        $this->assertFalse(NotificationChannels::for($tenant, 'sales')['is_forum']);
    }

    /**
     * A group binds by being POSTED IN, not only by promoting the bot.
     *
     * Promotion capture rides on `my_chat_member`, which fires on a CHANGE of status — so a bot that
     * is already an administrator produces no update at all. Anybody who built their group before
     * going looking for this screen (which is everybody) could arm the stream forever and nothing
     * would happen, with demote-and-re-promote as the only undocumented cure.
     */
    public function test_an_armed_admin_binds_a_group_by_posting_in_it(): void
    {
        $tenant = $this->tenant(['branding' => ['admin_ids' => [555]]]);
        $context = $this->context($tenant, 555);
        $admin = $context->user();
        $admin->update(['meta' => ['nc_arm' => ['stream' => 'orders', 'at' => now()->toIso8601String()]]]);

        $bound = app(NotifyChannelScreen::class)->captureFromMessage(
            $context, $admin, -1001, 12, 'Ops', true, '📥 سفارش‌ها',
        );

        $this->assertTrue($bound);
        $config = NotificationChannels::for($tenant->fresh(), 'orders');
        $this->assertSame(-1001, $config['chat_id']);
        $this->assertSame(12, $config['thread_id'], 'a message inside a topic names its own thread');
        $this->assertTrue($config['is_forum']);
        $this->assertArrayNotHasKey('nc_arm', $admin->fresh()->meta ?? [], 'the arm is spent');
    }

    /** An ordinary group message from somebody who armed nothing must stay an ordinary message. */
    public function test_a_group_message_with_no_armed_stream_binds_nothing(): void
    {
        $tenant = $this->tenant(['branding' => ['admin_ids' => [555]]]);
        $context = $this->context($tenant, 555);

        $this->assertFalse(app(NotifyChannelScreen::class)->captureFromMessage(
            $context, $context->user(), -1001, null, 'Ops', false, null,
        ));
        $this->assertNull(NotificationChannels::for($tenant->fresh(), 'orders'));
    }

    /** An arm left sitting for the afternoon must not swallow whatever group they wander into. */
    public function test_a_stale_arm_is_dropped_rather_than_honoured(): void
    {
        $tenant = $this->tenant(['branding' => ['admin_ids' => [555]]]);
        $context = $this->context($tenant, 555);
        $admin = $context->user();
        $admin->update(['meta' => ['nc_arm' => ['stream' => 'orders', 'at' => now()->subMinutes(16)->toIso8601String()]]]);

        $this->assertFalse(app(NotifyChannelScreen::class)->captureFromMessage(
            $context, $admin, -1001, null, 'Ops', false, null,
        ));
        $this->assertNull(NotificationChannels::for($tenant->fresh(), 'orders'));
        $this->assertArrayNotHasKey('nc_arm', $admin->fresh()->meta ?? []);
    }

    /** Being in the group is not being staff: only an admin of THIS shop may redirect its alerts. */
    public function test_a_non_admin_cannot_redirect_a_shops_alerts(): void
    {
        $tenant = $this->tenant(['branding' => ['admin_ids' => [999]]]);
        $context = $this->context($tenant, 555);
        $stranger = $context->user();
        $stranger->update(['meta' => ['nc_arm' => ['stream' => 'orders', 'at' => now()->toIso8601String()]]]);

        $this->assertFalse(app(NotifyChannelScreen::class)->captureFromMessage(
            $context, $stranger, -1001, null, 'Ops', false, null,
        ));
        $this->assertNull(NotificationChannels::for($tenant->fresh(), 'orders'));
    }

    /** A fake bot reporting a Telegram id, the way an update would. */
    private function context(Tenant $tenant, int $telegramId): BotContext
    {
        $bot = Nutgram::fake();
        $bot->setRunningMode(new Fake);
        $bot->processUpdate((new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot)->hydrate([
            'update_id' => 1,
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'Ali'],
                'text' => 'hi',
            ],
        ], Update::class));

        return new BotContext($bot, $tenant);
    }

    private function tenant(array $attrs = []): Tenant
    {
        return Tenant::create(array_merge([
            'type' => 'seller',
            'name' => 'Shop',
            'slug' => 's-'.Str::lower(Str::random(8)),
            'bot_token' => '123:token',
            'status' => 'active',
            'currency' => 'IRT',
            'branding' => ['admin_ids' => [111]],
        ], $attrs));
    }
}
