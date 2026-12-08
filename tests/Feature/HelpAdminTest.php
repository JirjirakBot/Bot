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
 * FAQ entries and app download links — the last of the seven zero-coverage traits (113 statements).
 *
 * Low stakes next to pricing, with one exception that makes it worth care: this is the only admin
 * collection whose contents are drawn straight into a CUSTOMER-facing keyboard. A blank question
 * becomes a button labelled «❓ » that leads nowhere, and an app entry's URL is attached to a button
 * Telegram itself validates — so what this screen accepts decides whether the help screen renders at
 * all for everybody.
 */
class HelpAdminTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    private int $shops = 0;

    private function shop(array $branding = []): Tenant
    {
        $n = ++$this->shops;
        $tenant = Tenant::create([
            'slug' => "shop{$n}", 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:T{$n}", 'bot_username' => "shopbot{$n}",
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return $tenant;
    }

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function type(Tenant $tenant, string $text, int $from = self::ADMIN): string
    {
        return $this->dispatch($tenant, ['message' => [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ]]);
    }

    private function dispatch(Tenant $tenant, array $payload): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));

        $out = '';
        foreach ($bot->getRequestHistory() as $r) {
            if (isset($r['request'])) {
                $out .= TelegramRequests::raw($r['request'])."\n";
            }
        }

        return $out;
    }

    private function addFaq(Tenant $tenant, string $q, string $a): array
    {
        $this->tap($tenant, 'hfaqadd');
        $this->type($tenant, $q);
        $this->type($tenant, $a);

        return $tenant->fresh()->branding['faqs'] ?? [];
    }

    private function addApp(Tenant $tenant, string $name, string $url): array
    {
        $this->tap($tenant, 'happadd');
        $this->type($tenant, $name);
        $this->type($tenant, $url);

        return $tenant->fresh()->branding['apps'] ?? [];
    }

    private function admin(): BotUser
    {
        return BotUser::where('telegram_id', self::ADMIN)->firstOrFail();
    }

    // ── what the admin writes is what the customer sees ──────────────────

    public function test_an_entry_added_here_reaches_the_customer_help_screen(): void
    {
        // The only thing this domain is for. Both collections are read back through source(), so a
        // reseller's customers see the owner's help — this asserts the write and the read agree.
        $tenant = $this->shop();
        $this->addFaq($tenant, 'چطور وصل شوم؟', 'اپ را نصب کنید و لینک را وارد کنید.');
        $this->addApp($tenant, 'v2rayNG', 'https://example.test/v2rayng.apk');

        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5001, 'first_name' => 'C']);
        $body = $this->tap($tenant->fresh(), 'menu:help', from: (int) $customer->telegram_id);

        $id = $tenant->fresh()->branding['faqs'][0]['id'];
        $this->assertStringContainsString("faq:{$id}", $body, 'the question is offered, by its id');
        $this->assertStringContainsString('example.test', $body, 'and the download is a real link button');

        $answer = $this->tap($tenant->fresh(), "faq:{$id}", from: (int) $customer->telegram_id);
        $this->assertStringContainsString('اپ را نصب', $answer);
    }

    public function test_a_blank_question_is_refused_so_the_help_screen_never_grows_an_empty_button(): void
    {
        // A whitespace-only question passed the `if (! $q)` check further down (a space is truthy) and
        // was stored, drawing «❓ » into every customer's help keyboard with an unreachable answer
        // behind it.
        $tenant = $this->shop();

        $this->tap($tenant, 'hfaqadd');
        $body = $this->type($tenant, '   ');

        $this->assertStringContainsString('خالی', $body);
        $this->assertSame('faqq', $this->admin()->meta['awaiting'], 'the step stays open');
        $this->assertSame([], $tenant->fresh()->branding['faqs'] ?? []);
    }

    public function test_a_blank_app_name_is_refused(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'happadd');
        $this->type($tenant, ' ');

        $this->assertSame('appname', $this->admin()->meta['awaiting']);
        $this->assertSame([], $tenant->fresh()->branding['apps'] ?? []);
    }

    public function test_a_download_link_must_be_a_url_because_telegram_validates_the_button(): void
    {
        // Telegram rejects a non-http button URL with BUTTON_URL_INVALID and refuses the WHOLE
        // message — so one bad app entry would take down the entire help screen, not just its row.
        $tenant = $this->shop();

        $this->tap($tenant, 'happadd');
        $this->type($tenant, 'v2rayNG');
        $body = $this->type($tenant, 'در گوگل سرچ کنید');

        $this->assertStringContainsString('http', $body);
        $this->assertSame([], $tenant->fresh()->branding['apps'] ?? []);

        $this->type($tenant, 'https://example.test/app.apk');
        $this->assertSame('https://example.test/app.apk', $tenant->fresh()->branding['apps'][0]['url']);
    }

    // ── the wizards ─────────────────────────────────────────────────────

    public function test_the_faq_wizard_stores_the_question_and_its_answer(): void
    {
        $faqs = $this->addFaq($this->shop(), 'سؤال', 'پاسخ');

        $this->assertSameIgnoringKeyOrder([['q' => 'سؤال', 'a' => 'پاسخ']], array_map(fn ($f) => array_diff_key($f, ['id' => 1]), $faqs));
        $this->assertMatchesRegularExpression('/^h[a-z0-9]{5}$/', $faqs[0]['id'], 'a new entry has its own id');
    }

    public function test_finishing_a_wizard_leaves_no_conversation_behind(): void
    {
        // The same residue every wizard used to leave, and the same correction: `awaiting` is nulled by
        // handleFallback before any handler runs, so a finished wizard never captures the next
        // message. Clearing the payload AND the trail is about leaving the row in an honest state,
        // not about preventing a swallow that could not happen.
        $tenant = $this->shop();
        $this->addFaq($tenant, 'س', 'پ');

        $meta = $this->admin()->meta ?? [];
        $this->assertNull($meta['awaiting'] ?? null);
        $this->assertSame([], $meta['step_trail'] ?? []);

        $body = $this->type($tenant, 'یک پیام معمولی');
        $this->assertStringNotContainsString('ناقص', $body);
        $this->assertCount(1, $tenant->fresh()->branding['faqs'], 'and no second entry appeared');
    }

    public function test_an_answer_step_with_no_question_behind_it_saves_nothing(): void
    {
        $tenant = $this->shop();
        $this->admin()->update(['meta' => ['awaiting' => 'faqa', 'help_wizard' => []]]);

        $body = $this->type($tenant, 'پاسخ بی‌سؤال');

        $this->assertSame([], $tenant->fresh()->branding['faqs'] ?? []);
        $this->assertStringContainsString('ناقص', $body);
    }

    public function test_editing_replaces_the_entry_in_place_rather_than_appending_a_copy(): void
    {
        // The edit and add wizards share both steps and differ only by `edit_ref` surviving in meta —
        // if it were dropped, every edit would silently duplicate the entry.
        $tenant = $this->shop(['faqs' => [['q' => 'اول', 'a' => 'یک', 'id' => 'haaaa1'], ['q' => 'دوم', 'a' => 'دو', 'id' => 'hbbbb2']]]);

        $this->tap($tenant, 'faqedit:hbbbb2');
        $this->type($tenant, 'دوم ویرایش‌شده');
        $this->type($tenant, 'دوی جدید');

        $faqs = $tenant->fresh()->branding['faqs'];
        $this->assertCount(2, $faqs, 'edited, not appended');
        $this->assertSame('دوم ویرایش‌شده', $faqs[1]['q']);
        $this->assertSame('hbbbb2', $faqs[1]['id'], 'and keeps its id');
        $this->assertSame('اول', $faqs[0]['q'], 'the other entry is untouched');
    }

    public function test_editing_an_app_replaces_it_in_place(): void
    {
        $tenant = $this->shop(['apps' => [['name' => 'A', 'url' => 'https://a.test', 'id' => 'haaaa1']]]);

        $this->tap($tenant, 'appedit:haaaa1');
        $this->type($tenant, 'A2');
        $this->type($tenant, 'https://a2.test');

        $this->assertSameIgnoringKeyOrder([['name' => 'A2', 'url' => 'https://a2.test', 'id' => 'haaaa1']], $tenant->fresh()->branding['apps']);
    }

    public function test_editing_an_entry_that_is_already_gone_says_so(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'س', 'a' => 'پ']]]);

        $body = $this->tap($tenant, 'faqedit:hzzzz9');

        $this->assertStringContainsString('دیگر آن‌جا نیست', $body);
        $this->assertArrayNotHasKey('awaiting', $this->admin()->meta ?? [], 'no wizard was armed for a missing entry');
    }

    // ── deleting ────────────────────────────────────────────────────────

    public function test_deleting_a_faq_asks_first_and_shows_which_one(): void
    {
        // These were the last unconfirmed one-tap deletes in a list screen. The content is a question
        // and answer somebody typed by hand — nothing behind it to rebuild it from.
        $tenant = $this->shop(['faqs' => [['q' => 'اول', 'a' => 'یک', 'id' => 'haaaa1'], ['q' => 'دوم', 'a' => 'دو', 'id' => 'hbbbb2']]]);

        $ask = $this->tap($tenant, 'faqdelask:hbbbb2');
        $this->assertStringContainsString('دوم', $ask);
        $this->assertStringContainsString('faqdel:hbbbb2', $ask);
        $this->assertCount(2, $tenant->fresh()->branding['faqs'], 'the ask alone changes nothing');

        $this->tap($tenant, 'faqdel:hbbbb2');
        $this->assertSameIgnoringKeyOrder([['q' => 'اول', 'a' => 'یک', 'id' => 'haaaa1']], $tenant->fresh()->branding['faqs']);
    }

    public function test_deleting_an_app_asks_first(): void
    {
        $tenant = $this->shop(['apps' => [['name' => 'A', 'url' => 'https://a.test', 'id' => 'haaaa1']]]);

        $this->tap($tenant, 'appdelask:haaaa1');
        $this->assertCount(1, $tenant->fresh()->branding['apps']);

        $this->tap($tenant, 'appdel:haaaa1');
        $this->assertSame([], $tenant->fresh()->branding['apps']);
    }

    public function test_the_delete_dialog_for_a_missing_entry_falls_back_to_the_list(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'س', 'a' => 'پ']]]);

        $body = $this->tap($tenant, 'faqdelask:hzzzz9');

        $this->assertStringContainsString('دیگر آن‌جا نیست', $body);
        $this->assertStringContainsString('hfaqadd', $body, 'redrawn as the list is now');
        $this->assertCount(1, $tenant->fresh()->branding['faqs']);
    }

    public function test_deleting_reindexes_so_the_next_tap_hits_what_the_list_shows(): void
    {
        // The customer side still reads a legacy entry by position, so a hole left by unset() would
        // make later rows point one place off.
        $tenant = $this->shop(['faqs' => [
            ['q' => 'a', 'a' => '1', 'id' => 'haaaa1'], ['q' => 'b', 'a' => '2', 'id' => 'hbbbb2'], ['q' => 'c', 'a' => '3', 'id' => 'hcccc3'],
        ]]);

        $this->tap($tenant, 'faqdel:haaaa1');

        $faqs = $tenant->fresh()->branding['faqs'];
        $this->assertSame([0, 1], array_keys($faqs), 'keys are contiguous from zero');
        $this->assertSame('b', $faqs[0]['q']);
    }

    // ── the list, and who may reach it ──────────────────────────────────

    public function test_the_list_counts_both_collections_and_always_offers_an_add_button(): void
    {
        $tenant = $this->shop([
            'faqs' => [['q' => 'a', 'a' => '1'], ['q' => 'b', 'a' => '2']],
            'apps' => [['name' => 'A', 'url' => 'https://a.test']],
        ]);

        $body = $this->tap($tenant, 'admin:help');

        $this->assertStringContainsString('hfaqadd', $body);
        $this->assertStringContainsString('happadd', $body);
        $branding = $tenant->fresh()->branding;
        $this->assertStringContainsString('faqedit:'.$branding['faqs'][1]['id'], $body, 'legacy entries got ids when the list was drawn');
        $this->assertStringContainsString('appdelask:'.$branding['apps'][0]['id'], $body);
    }

    public function test_an_empty_shop_still_shows_the_add_buttons(): void
    {
        // The house rule: an add button lives anywhere a list is drawn, including when it is empty.
        $body = $this->tap($this->shop(), 'admin:help');

        $this->assertStringContainsString('hfaqadd', $body);
        $this->assertStringContainsString('happadd', $body);
    }

    public function test_a_stranger_cannot_add_or_delete_help_content(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'س', 'a' => 'پ']]]);

        $this->tap($tenant, 'admin:help');
        $this->tap($tenant, 'faqdel:'.$tenant->fresh()->branding['faqs'][0]['id'], from: 4242);
        $this->tap($tenant, 'hfaqadd', from: 4242);

        $this->assertCount(1, $tenant->fresh()->branding['faqs']);
        $this->assertSame(0, BotUser::where('telegram_id', 4242)->whereNotNull('meta->awaiting')->count());
    }

    // ── stable ids: a stale tap never lands on another entry ────────────

    public function test_a_stale_delete_confirm_after_another_entry_was_deleted_removes_nothing_else(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'اول', 'a' => '1'], ['q' => 'دوم', 'a' => '2'], ['q' => 'سوم', 'a' => '3']]]);
        // Whatever the list's buttons name each entry by.
        preg_match_all('/"faqdelask:([^"]+)"/', $this->tap($tenant, 'admin:help'), $m);
        [$first, $second, $third] = $m[1];

        // «🗑 دوم» opened and left on screen; meanwhile «اول» is deleted from a fresh list.
        $this->assertStringContainsString('دوم', $this->tap($tenant, "faqdelask:{$second}"));
        $this->tap($tenant, "faqdel:{$first}");

        // The old confirm now: «دوم» goes — never «سوم», which has moved into its slot.
        $this->tap($tenant, "faqdel:{$second}");
        $this->assertSame(['سوم'], array_column($tenant->fresh()->branding['faqs'], 'q'));

        // Confirmed twice: nothing more goes, and the admin is told the list moved on.
        $body = $this->tap($tenant, "faqdel:{$second}");
        $this->assertSame(['سوم'], array_column($tenant->fresh()->branding['faqs'], 'q'));
        $this->assertStringContainsString('دیگر آن‌جا نیست', $body);
        $this->assertStringContainsString("faqedit:{$third}", $body, 'the refreshed list');
    }

    public function test_a_confirm_drawn_before_ids_existed_is_refused_rather_than_guessed(): void
    {
        // A pre-id message still carries «faqdel:1». By now slot 1 may hold a different question.
        $tenant = $this->shop(['faqs' => [['q' => 'اول', 'a' => '1'], ['q' => 'دوم', 'a' => '2']], 'apps' => [['name' => 'A', 'url' => 'https://a.test']]]);

        foreach (['faqdel:1', 'faqdelask:1', 'faqedit:1', 'appdel:0', 'appdelask:0', 'appedit:0'] as $legacy) {
            $body = $this->tap($tenant, $legacy);
            $this->assertStringContainsString('دیگر آن‌جا نیست', $body, $legacy);
        }

        $this->assertSame(['اول', 'دوم'], array_column($tenant->fresh()->branding['faqs'], 'q'));
        $this->assertCount(1, $tenant->fresh()->branding['apps']);
        $this->assertArrayNotHasKey('awaiting', $this->admin()->meta ?? []);
    }

    public function test_a_stale_app_delete_removes_only_its_own_app(): void
    {
        $tenant = $this->shop(['apps' => [['name' => 'A', 'url' => 'https://a.test'], ['name' => 'B', 'url' => 'https://b.test']]]);
        $this->tap($tenant, 'admin:help');
        [$a, $b] = array_column($tenant->fresh()->branding['apps'], 'id');

        $this->tap($tenant, "appdel:{$a}");
        $this->tap($tenant, "appdel:{$a}");

        $this->assertSame(['B'], array_column($tenant->fresh()->branding['apps'], 'name'));
        $this->assertSame($b, $tenant->fresh()->branding['apps'][0]['id']);
    }

    public function test_an_edit_whose_entry_was_deleted_meanwhile_is_kept_as_a_new_entry(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'اول', 'a' => '1', 'id' => 'haaaa1'], ['q' => 'دوم', 'a' => '2', 'id' => 'hbbbb2']]]);

        $this->tap($tenant, 'faqedit:haaaa1');
        $this->type($tenant, 'اول ویرایش‌شده');
        // Another admin deletes «اول» while the answer is being typed.
        $tenant->update(['branding' => array_merge($tenant->fresh()->branding, ['faqs' => [['q' => 'دوم', 'a' => '2', 'id' => 'hbbbb2']]])]);
        $body = $this->type($tenant, 'پاسخ تازه');

        $faqs = $tenant->fresh()->branding['faqs'];
        $this->assertSame(['دوم', 'اول ویرایش‌شده'], array_column($faqs, 'q'), '«دوم» is never overwritten');
        $this->assertStringContainsString('به‌عنوان سؤال تازه', $body);
    }

    public function test_an_edit_begun_before_ids_existed_still_lands_on_its_entry(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'اول', 'a' => '1'], ['q' => 'دوم', 'a' => '2']]]);
        $this->admin()->update(['meta' => ['awaiting' => 'faqa', 'help_wizard' => ['edit_i' => 1, 'q' => 'دوم ویرایش‌شده']]]);

        $this->type($tenant, 'پاسخ');

        $this->assertSame(['اول', 'دوم ویرایش‌شده'], array_column($tenant->fresh()->branding['faqs'], 'q'));
    }

    public function test_customers_reach_a_legacy_entry_by_position_and_a_stamped_one_by_id(): void
    {
        $tenant = $this->shop(['faqs' => [['q' => 'اول', 'a' => 'جواب اول'], ['q' => 'دوم', 'a' => 'جواب دوم']]]);
        $customer = BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => 5002, 'first_name' => 'C']);

        // Before the admin ever opens the list: positions, as always, and nothing is written.
        $this->assertStringContainsString('faq:1', $this->tap($tenant->fresh(), 'menu:help', from: 5002));
        $this->assertStringContainsString('جواب دوم', $this->tap($tenant->fresh(), 'faq:1', from: 5002));
        $this->assertArrayNotHasKey('id', $tenant->fresh()->branding['faqs'][0], 'the customer side never writes');

        $this->tap($tenant, 'admin:help');
        $id = $tenant->fresh()->branding['faqs'][1]['id'];
        $this->assertStringContainsString("faq:{$id}", $this->tap($tenant->fresh(), 'menu:help', from: 5002));
        $this->assertStringContainsString('جواب دوم', $this->tap($tenant->fresh(), "faq:{$id}", from: 5002));
        // An old customer message's position still opens something rather than nothing.
        $this->assertStringContainsString('جواب دوم', $this->tap($tenant->fresh(), 'faq:1', from: 5002));
        $this->assertSame((int) $customer->id, (int) $customer->fresh()->id);
    }
}
