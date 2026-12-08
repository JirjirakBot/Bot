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
 * One section for referrals, instead of three screens that did not mention each other.
 *
 * The reward TYPE was on its own screen; the four numbers around it — flat bonus, percentage, signup
 * gift, minimum purchase — sat among the price of a gigabyte on «مقادیر و قیمت‌ها»; the leaderboard,
 * milestones and contests were behind «باشگاه دعوت». A seller setting referrals up had to visit all
 * three and know they were related, which is exactly what a screen cannot tell you when the related
 * things are elsewhere.
 *
 * What is asserted here is the NAVIGATION, because that is the whole change: every referral control
 * reachable from one place, and every referral wizard returning to it.
 */
class ReferralSectionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private const CUSTOMER = 5551;

    private function shop(array $branding = []): Tenant
    {
        $tenant = Tenant::create([
            'slug' => 'shop', 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::CUSTOMER, 'first_name' => 'C']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'message' => [
                    'message_id' => 1, 'date' => 1000,
                    'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                ],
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

    public function test_every_referral_control_is_reachable_from_the_one_section(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'admin:referral');

        foreach ([
            'admin:refreward',                  // the reward type + its amount
            'setval:referral_percent',
            'refpayfrequency',
            'setval:referral_min_purchase',
            'admin:refgift',                    // what the INVITED user gets — and its own value
            'refbanner',                        // the banner — a picture, words, or both
            'txtedit:bot:invite',               // the invite TEXT, not just the banner above it
            'refpreview',                       // and what the two of them look like together
            'topu:refs',                        // who actually invites people
        ] as $control) {
            $this->assertStringContainsString($control, $body, "{$control} is not reachable from the section");
        }
    }

    public function test_the_shop_can_switch_the_percentage_reward_between_first_and_every_purchase(): void
    {
        $tenant = $this->shop(['referral_percent' => 15]);

        $this->tap($tenant, 'refpayfrequency');
        $this->assertTrue($tenant->fresh()->branding['referral_recurring_percent']);

        $this->tap($tenant->fresh(), 'refpayfrequency');
        $this->assertFalse($tenant->fresh()->branding['referral_recurring_percent']);
    }

    /**
     * The invitee's gift is a choice between three modes now, not a Toman figure, so the hub offers
     * the picker and the picker offers the one value that belongs to the chosen mode. The legacy
     * figure is still editable — it is what «مبلغ ثابت هنگام ثبت‌نام» pays — it has simply moved
     * behind the setting that decides whether it is paid at all.
     */
    public function test_the_invitee_gift_picker_offers_every_mode_and_the_chosen_modes_value(): void
    {
        $tenant = $this->shop(['referral_signup_gift' => 5000]);

        $body = $this->tap($tenant, 'admin:refgift');

        foreach (['refgiftset:none', 'refgiftset:signup_credit', 'refgiftset:code_percent', 'refgiftset:code_fixed'] as $mode) {
            $this->assertStringContainsString($mode, $body, "{$mode} is not offered");
        }
        // A legacy shop reads as signup_credit, so its own figure is the value on offer.
        $this->assertStringContainsString('setval:referral_signup_gift', $body);
        $this->assertStringNotContainsString('setval:referral_invitee_percent', $body,
            'the percentage belongs to the other mode and is not asked for here');
    }

    public function test_choosing_a_code_mode_offers_its_value_and_the_codes_expiry(): void
    {
        $tenant = $this->shop([
            'referral_invitee_gift' => 'code_percent',
            'referral_invitee_percent' => 20,
        ]);

        $body = $this->tap($tenant, 'admin:refgift');

        $this->assertStringContainsString('setval:referral_invitee_percent', $body);
        $this->assertStringContainsString('setval:referral_invitee_days', $body, 'a code has an expiry');
        $this->assertStringContainsString('۲۰', $body, 'the percentage is shown, in Persian digits');
        $this->assertStringNotContainsString('setval:referral_signup_gift', $body);
    }

    public function test_the_fixed_amount_mode_asks_for_toman_not_a_percentage(): void
    {
        $tenant = $this->shop([
            'referral_invitee_gift' => 'code_fixed',
            'referral_invitee_amount' => 50000,
        ]);

        $body = $this->tap($tenant, 'admin:refgift');

        $this->assertStringContainsString('setval:referral_invitee_amount', $body);
        $this->assertStringNotContainsString('setval:referral_invitee_percent', $body);
    }

    public function test_the_section_states_what_a_referrer_currently_gets(): void
    {
        // The commonest referral mistake is a shop paying a percentage it forgot it had set, so the
        // screen says the current settings before offering to change any of them.
        $tenant = $this->shop([
            'referral_percent' => 15,
            'referral_min_purchase' => 100000,
            'referral_signup_gift' => 5000,
        ]);

        $body = $this->tap($tenant, 'admin:referral');

        $this->assertStringContainsString('پاداش درصدی', $body);
        $this->assertStringContainsString('۱۵', $body, 'the percentage is shown, in Persian digits');
        $this->assertStringContainsString('حداقل خرید', $body);
    }

    public function test_the_growth_hub_offers_the_section_and_no_longer_its_insides(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'admin:growth');

        $this->assertStringContainsString('admin:referral', $body);
        $this->assertStringNotContainsString('admin:refgame', $body, 'the club is a row INSIDE the section now');
    }

    public function test_the_price_list_no_longer_holds_the_referral_numbers(): void
    {
        // They are a programme, not a price list. One door stays, so a seller who came looking for
        // «پاداش دعوت» among the numbers does not find nothing.
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'admin:values');

        $this->assertStringContainsString('admin:referral', $body, 'the door to the section stays');
        foreach ([
            'setval:referral_reward',
            'setval:referral_percent',
            'setval:referral_signup_gift',
            'setval:referral_min_purchase',
            'setval:referral_banner',
        ] as $moved) {
            $this->assertStringNotContainsString($moved, $body, "{$moved} should have moved to the section");
        }
    }

    public function test_a_referral_number_returns_to_the_section_after_it_is_saved(): void
    {
        // A wizard that saves and then drops the admin two screens away from where they started is
        // how a seller loses the thread half-way through setting something up.
        $tenant = $this->shop();

        $this->tap($tenant, 'setval:referral_percent');
        $body = $this->send($tenant, '15');

        $this->assertSame(15, (int) $tenant->fresh()->branding['referral_percent']);
        $this->assertStringContainsString('admin:referral', $body);
    }

    public function test_the_reward_amount_still_returns_to_the_reward_screen(): void
    {
        // It is asked from there, not from the section — the two are different rooms.
        $tenant = $this->shop();

        $this->tap($tenant, 'setval:referral_reward');
        $body = $this->send($tenant, '30000');

        $this->assertSame(30000, (int) $tenant->fresh()->branding['referral_reward']);
        $this->assertStringContainsString('admin:refreward', $body);
    }

    public function test_the_join_reward_is_set_from_the_reward_screen_in_one_validated_step(): void
    {
        $tenant = $this->shop();

        $this->assertStringContainsString('setval:referral_join_reward', $this->tap($tenant, 'admin:refreward'));

        $this->tap($tenant, 'setval:referral_join_reward');
        $this->assertStringContainsString('عدد نیست', $this->send($tenant, 'پنج هزار'));
        $this->assertArrayNotHasKey('referral_join_reward', $tenant->fresh()->branding ?? []);

        // Still armed after a refusal; Persian digits are read.
        $body = $this->send($tenant, '۵۰۰۰');
        $this->assertSame(5000, (int) $tenant->fresh()->branding['referral_join_reward']);
        $this->assertStringContainsString('admin:refreward', $body, 'saving returns to the reward screen');

        // Capped like the other amounts: a slipped finger is not a fifty-million-toman bounty per account.
        $this->tap($tenant, 'setval:referral_join_reward');
        $this->assertStringContainsString('❌', $this->send($tenant, '50000000'));
        $this->assertSame(5000, (int) $tenant->fresh()->branding['referral_join_reward']);

        // ❌ لغو returns to the screen it was asked from.
        $this->assertStringContainsString('refmodeset:wallet', $this->tap($tenant, 'cancel'));
    }

    public function test_the_top_referrers_report_counts_invitations_and_not_purchases(): void
    {
        $tenant = $this->shop();
        $host = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 8001, 'first_name' => 'Host']);
        foreach ([8101, 8102, 8103] as $id) {
            BotUser::create([
                'tenant_id' => $tenant->id, 'telegram_id' => $id,
                'first_name' => 'Guest', 'referrer_id' => $host->id,
            ]);
        }

        $body = $this->tap($tenant, 'topu:refs');

        $this->assertStringContainsString('بیشترین دعوت موفق', $body);
        $this->assertStringContainsString('Host', $body);
        $this->assertStringContainsString('3', $body, 'three invitations, whether or not they bought');
    }

    // ── the two texts of one screen ──────────────────────────────────────

    /**
     * «داخل متن دعوت دوستان همون ۵ خط بالا رو میذارم ولی وقتی کاربر دکمه رو میزنه کلی جزئیات اضافی
     * زیرش میاد».
     *
     * The invite screen assembles TWO seller-editable texts — «بنر دعوت» above, the `invite` text
     * below — and nothing said so. The banner was for a long time the only invite-related text
     * reachable from the referral section, so a seller writing their invite message wrote it there
     * and the other text kept printing underneath.
     *
     * Both are still shown, because a shop using both on purpose must not lose one silently. What is
     * pinned here is that the seller is TOLD, and can see the assembled result from the screen where
     * the settings are.
     */
    public function test_the_section_warns_when_both_invite_texts_are_set(): void
    {
        $tenant = $this->shop([
            'referral_banner' => 'به جمع ما بپیوندید',
            'texts' => ['invite' => 'با دعوت هر دوست ۱۰ گیگ بگیرید'],
        ]);

        $this->assertStringContainsString('هم بنر و هم متن دعوت پر است', $this->tap($tenant, 'admin:referral'));
    }

    /** With only one of them set there is nothing to warn about. */
    public function test_the_section_says_nothing_when_only_one_text_is_set(): void
    {
        $tenant = $this->shop(['texts' => ['invite' => 'با دعوت هر دوست ۱۰ گیگ بگیرید']]);

        $this->assertStringNotContainsString('هم بنر و هم متن دعوت پر است', $this->tap($tenant, 'admin:referral'));
    }

    public function test_the_preview_shows_the_banner_above_the_invite_text(): void
    {
        $tenant = $this->shop([
            'referral_banner' => 'BANNER-LINE',
            'texts' => ['invite' => 'BODY-LINE'],
        ]);

        $body = $this->tap($tenant, 'refpreview');

        $this->assertLessThan(
            strpos($body, 'BODY-LINE'),
            strpos($body, 'BANNER-LINE'),
            'the banner prints above the invite text, and the preview has to show that order',
        );
    }

    /**
     * `{reward}` has to name what this shop actually pays.
     *
     * The invite screen knew two of the four reward modes — a percentage or a Toman amount — so a
     * shop rewarding «۱۰ گیگ حجم هدیه» told every customer that «۲۰,۰۰۰ تومان به کیف پول شما اضافه
     * می‌شود»: the default cash figure, which that shop had never set and was never going to pay.
     * Rewriting the whole invite text by hand was the only way out, which is how a seller ends up
     * with two texts on one screen.
     */
    public function test_the_invite_text_promises_the_reward_this_shop_actually_pays(): void
    {
        $tenant = $this->shop(['referral_reward_mode' => 'volume', 'referral_reward_gb' => 10]);

        $body = $this->tap($tenant, 'menu:invite', from: self::CUSTOMER);

        $this->assertStringContainsString('۱۰ گیگ حجم رایگان', $body);
        $this->assertStringNotContainsString('تومان', $body);
    }

    public function test_free_days_are_promised_as_days(): void
    {
        $tenant = $this->shop(['referral_reward_mode' => 'days', 'referral_reward_days' => 7]);

        $this->assertStringContainsString('۷ روز اشتراک رایگان', $this->tap($tenant, 'menu:invite', from: self::CUSTOMER));
    }

    /**
     * A mode whose value the seller never set pays cash, exactly as OrderService does when the
     * mode cannot be delivered — so the promise matches the payout.
     */
    public function test_a_reward_mode_with_no_value_falls_back_to_the_cash_figure(): void
    {
        $tenant = $this->shop(['referral_reward_mode' => 'volume', 'referral_reward' => 30000]);

        $this->assertStringContainsString('تومان', $this->tap($tenant, 'menu:invite', from: self::CUSTOMER));
    }

    public function test_a_customer_cannot_open_the_section(): void
    {
        $tenant = $this->shop();

        $body = $this->tap($tenant, 'admin:referral', from: self::CUSTOMER);

        $this->assertStringNotContainsString('admin:refreward', $body);
    }

    /**
     * One update through the whole pipeline — global middleware included — with the API METHOD
     * of every call in the output.
     *
     * `processUpdate()` on its own skips global middleware (Nutgram attaches it in `preflight()`,
     * which only `run()` calls), and the banner photo is captured THERE: the bot's `onPhoto`
     * belongs to the card-receipt queue, so a picture has to be claimed before it reaches it. A
     * test that dispatches the other way exercises a path production never takes.
     */
    private function pipeline(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);

        $preflight = new \ReflectionMethod(Nutgram::class, 'preflight');
        $preflight->setAccessible(true);
        $preflight->invoke($bot);

        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(['update_id' => random_int(1000, 99999)] + $payload, Update::class));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= $r['request']->getUri()->getPath()."\n".urldecode(TelegramRequests::raw($r['request']))."\n";
            }
        }

        return $out;
    }

    /** A photo message from `$from`, the way an admin actually sends a banner. */
    private function sendPhoto(Tenant $tenant, int $from = self::ADMIN): string
    {
        return $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'photo' => [
                ['file_id' => 'SMALL', 'file_unique_id' => 'u1', 'width' => 90, 'height' => 45],
                ['file_id' => 'BANNER-FILE-ID', 'file_unique_id' => 'u2', 'width' => 1024, 'height' => 512],
            ],
        ]]);
    }

    /** A button tap, with the API method of each call in the output. */
    private function tapCalls(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    // ── the banner is a picture ─────────────────────────────────────────

    /**
     * The bug this screen exists for: «this is wrong for upload image. also not work».
     *
     * «🖼 بنر» armed a TEXT step, so the image an admin sent instead reached the bot with nothing
     * expecting it — and a photo nothing expects is a payment receipt. The reply was «در حال حاضر
     * سفارشی در انتظار رسید ندارید», twice, for an admin who had done exactly the right thing.
     */
    public function test_a_banner_image_is_stored_and_not_mistaken_for_a_payment_receipt(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'refbannerphoto');
        $out = $this->sendPhoto($tenant);

        $this->assertSame('BANNER-FILE-ID', $tenant->fresh()->branding['referral_banner_photo'] ?? null,
            'the largest size is what a banner should keep');
        $this->assertStringContainsString('عکس بنر ذخیره شد', $out);
        $this->assertStringNotContainsString('در انتظار رسید', $out, 'never the receipt queue');
    }

    /** With an image set, the card the customer forwards IS the photo. */
    public function test_the_invite_page_is_sent_as_the_banner_photo(): void
    {
        $tenant = $this->shop(['referral_banner_photo' => 'BANNER-FILE-ID']);

        $out = $this->tapCalls($tenant, 'menu:invite', self::CUSTOMER);

        $this->assertStringContainsString('BANNER-FILE-ID', $out);
        $this->assertStringContainsString('sendPhoto', $out, 'a text edit cannot become a photo');
        // The way back rides the SECOND message now, not the caption — see the forwarding tests.
        $this->assertStringContainsString('menu:main', $out);
    }

    // ── the card the customer forwards ──────────────────────────────────

    /**
     * The invite screen is two messages, and the split is the feature.
     *
     * What a customer will actually send a friend is an advertisement, not a bare URL — so the
     * seller's banner plus the link is its own message with NOTHING else on it, and everything that
     * is for the customer alone (their count, the reward, the buttons) goes below it. One message
     * carrying both means every forward also forwards «👤 تعداد دعوت‌شدگان: ۳».
     */
    public function test_the_forwardable_card_is_its_own_message_and_the_explanation_is_another(): void
    {
        $tenant = $this->shop(['referral_banner' => 'اینترنت بدون قطعی']);

        $calls = $this->inviteCalls($tenant);

        $this->assertCount(2, $calls, 'exactly two messages: the card, then the explanation');
        $this->assertStringContainsString('اینترنت بدون قطعی', $calls[0]);
        $this->assertStringNotContainsString('تعداد دعوت‌شدگان', $calls[0], 'the card carries nothing personal');
        // An inline keyboard does not survive a forward, so the card must not have one.
        $this->assertStringNotContainsString('reply_markup', $calls[0]);
        $this->assertStringContainsString('تعداد دعوت‌شدگان', $calls[1]);
        $this->assertStringContainsString('menu:main', $calls[1], 'the buttons live on the second message');
    }

    /**
     * The link travels as `<a href>` behind the bot's @username, never as the raw URL.
     *
     * `https://t.me/shopbot?start=5551` printed in full reads as spam AND is fragile: the payload on
     * the end IS the attribution, so a customer tidying the link up before sending it drops
     * `?start=` and the referral silently stops paying them.
     */
    public function test_the_referral_link_hides_inside_the_bot_handle(): void
    {
        $tenant = $this->shop();

        $card = $this->inviteCalls($tenant)[0];

        $this->assertStringContainsString('<a href=', $card);
        $this->assertStringContainsString('start='.self::CUSTOMER, $card, 'the payload is the whole point');
        $this->assertStringContainsString('@shopbot', $card);
        $this->assertStringContainsString('HTML', $card, 'an anchor needs a parse mode to be one');
    }

    /** And the customer is told the link is in there, because nothing on screen shows it. */
    public function test_the_customer_is_told_to_forward_it_unchanged(): void
    {
        $tenant = $this->shop();

        $explain = $this->inviteCalls($tenant)[1];

        $this->assertStringContainsString('فوروارد', $explain);
        $this->assertStringContainsString('تغییر ندهید', $explain);
    }

    /**
     * The banner is free text a seller typed, and the card is HTML — so one «<» in it would make
     * Telegram reject the whole message and the invite screen would simply not appear.
     */
    public function test_a_banner_containing_markup_does_not_break_the_card(): void
    {
        $tenant = $this->shop(['referral_banner' => 'قیمت <۵۰> تومان & تخفیف']);

        $card = $this->inviteCalls($tenant)[0];

        $this->assertStringContainsString('&lt;', $card);
        $this->assertStringContainsString('&amp;', $card);
        // The anchor this class adds is still real markup, not escaped along with the seller's text.
        $this->assertStringContainsString('<a href=', $card);
    }

    /** A shop with no @username has no deep link to hide — and must still draw the screen. */
    public function test_a_shop_without_a_bot_username_still_gets_a_screen(): void
    {
        $tenant = $this->shop();
        $tenant->forceFill(['bot_username' => null])->save();

        $calls = $this->inviteCalls($tenant);

        $this->assertCount(2, $calls);
        $this->assertStringNotContainsString('<a href=', $calls[0], 'no link rather than a broken one');
        $this->assertStringNotContainsString('فوروارد', $calls[1], 'and nothing to forward is not promised');
    }

    /**
     * The message bodies of the invite screen, in the order the customer receives them.
     *
     * @return list<string>
     */
    private function inviteCalls(Tenant $tenant): array
    {
        $out = [];
        foreach (explode("\n", $this->tapCalls($tenant, 'menu:invite', self::CUSTOMER)) as $line) {
            if ($line === '' || ! str_contains($line, 'text')) {
                continue;
            }
            $out[] = $line;
        }

        return $out;
    }

    /** No image, no change: the invite page stays the edit-in-place screen it has always been. */
    public function test_without_an_image_the_invite_page_is_still_edited_in_place(): void
    {
        $tenant = $this->shop();

        $out = $this->tapCalls($tenant, 'menu:invite', self::CUSTOMER);

        $this->assertStringContainsString('editMessageText', $out);
        $this->assertStringNotContainsString('sendPhoto', $out);
    }

    /** Each half of the banner is removable on its own; deleting one must not take the other. */
    public function test_the_image_and_the_words_are_deleted_separately(): void
    {
        $tenant = $this->shop(['referral_banner_photo' => 'BANNER-FILE-ID', 'referral_banner' => 'به ما بپیوندید']);

        $this->tap($tenant, 'refbannerclear:photo');
        $this->assertSame('', $tenant->fresh()->branding['referral_banner_photo']);
        $this->assertSame('به ما بپیوندید', $tenant->fresh()->branding['referral_banner'], 'the words survive');

        $this->tap($tenant, 'refbannerclear:text');
        $this->assertSame('', $tenant->fresh()->branding['referral_banner']);
    }

    private function send(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'message' => [
                'message_id' => 2, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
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
}
