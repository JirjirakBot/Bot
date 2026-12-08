<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\TelegramSender;
use App\Support\TicketAttachments;
use App\Support\WelcomePhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use Tests\Support\TelegramRequests;
use Tests\Support\WalksBot;
use Tests\TestCase;

/**
 * Photos and files on a support ticket, both ways.
 *
 * The rules that make it safe rather than merely working:
 *
 *   • a customer's upload is judged by its CONTENT, capped at 10 MB and budgeted per customer;
 *   • it reaches the shop the way the ticket's text alert would have — the support stream, else the
 *     admins' DMs — and what the message keeps is Telegram's file_id, with a local copy only when no
 *     staff chat took it;
 *   • the mini-app is given a signed link to OUR proxy, never Telegram's URL (the bot token is in its
 *     path), and the proxy re-checks that the requester owns the ticket;
 *   • an admin answering with a photo while «✍️ پاسخ» is armed replies with it — it is not filed as a
 *     card receipt, which is what every other photo sent to the bot is.
 */
class TicketAttachmentsTest extends TestCase
{
    use RefreshDatabase;
    use WalksBot;

    private const TOKEN = '123456:TEST_TOKEN';

    private const ADMIN = 999;

    private ?Nutgram $fake = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
    }

    protected function tearDown(): void
    {
        BotFactory::fakeUsing(null);
        TelegramSender::flushBots();
        parent::tearDown();
    }

    private function tenant(string $slug = 'shop', array $admins = [self::ADMIN]): Tenant
    {
        return Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => self::TOKEN, 'bot_username' => 'shopbot',
            'branding' => ['admin_ids' => $admins],
        ]);
    }

    /** The bot the controller reaches through TelegramSender, faked and inspectable. */
    private function fakeBot(): Nutgram
    {
        $this->fake = Nutgram::fake();
        BotFactory::fakeUsing(fn () => $this->fake);
        TelegramSender::flushBots();

        return $this->fake;
    }

    private function initData(BotUser $user): string
    {
        $params = [
            'auth_date' => (string) time(),
            'query_id' => 'AAts',
            'user' => json_encode(['id' => (int) $user->telegram_id, 'first_name' => 'T'], JSON_UNESCAPED_UNICODE),
        ];
        ksort($params);
        $check = [];
        foreach ($params as $k => $v) {
            $check[] = "{$k}={$v}";
        }
        $secret = hash_hmac('sha256', self::TOKEN, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', implode("\n", $check), $secret);

        return http_build_query($params);
    }

    private function upload(Tenant $t, BotUser $u, string $path, array $fields)
    {
        return $this->post("/app/{$t->slug}/api/{$path}", array_merge(['initData' => $this->initData($u)], $fields), ['Accept' => 'application/json']);
    }

    private function openTicket(Tenant $t, BotUser $u): Ticket
    {
        $ticket = Ticket::create([
            'tenant_id' => $t->id, 'bot_user_id' => $u->id, 'subject' => 'وصل نمی‌شود',
            'status' => 'open', 'last_message_at' => now(),
        ]);
        $ticket->post('user', 'وصل نمی‌شود');

        return $ticket;
    }

    /** @return list<string> Telegram methods the controller's bot called */
    private function sentMethods(): array
    {
        $out = [];
        foreach ($this->fake?->getRequestHistory() ?? [] as $r) {
            if (isset($r['request'])) {
                $out[] = basename($r['request']->getUri()->getPath());
            }
        }

        return $out;
    }

    private function photoResult(string $big = 'AgBIG'): array
    {
        return ['message_id' => 70, 'date' => time(), 'chat' => ['id' => self::ADMIN, 'type' => 'private'], 'photo' => [
            ['file_id' => 'AgSMALL', 'file_unique_id' => 's', 'width' => 90, 'height' => 90],
            ['file_id' => $big, 'file_unique_id' => 'b', 'width' => 800, 'height' => 800],
        ]];
    }

    // ── customer uploads ─────────────────────────────────────────────

    public function test_a_customer_photo_reaches_the_admins_and_is_kept_as_a_file_id(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5001, 'first_name' => 'Ali']);
        $ticket = $this->openTicket($t, $u);
        $this->fakeBot()->willReceivePartial($this->photoResult());

        $this->upload($t, $u, 'ticketReply', ['id' => $ticket->id, 'body' => 'این خطا را می‌دهد', 'file' => UploadedFile::fake()->image('shot.png', 40, 40)])
            ->assertOk()->assertJsonPath('message.att.image', true);

        $m = $ticket->messages()->get()->last();
        $this->assertSame('photo', $m->attachment_type);
        $this->assertSame('AgBIG', $m->attachment_file_id, 'the LARGEST size is the one kept');
        $this->assertNull($m->attachment_path, 'a delivered upload is not also kept on disk');
        $this->assertSame('این خطا را می‌دهد', $m->body);
        $this->assertContains('sendPhoto', $this->sentMethods());
        $this->assertNotContains('sendMessage', $this->sentMethods(), 'the photo IS the alert — no second text ping');
    }

    public function test_a_file_can_open_a_new_ticket_on_its_own(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5002]);
        $this->fakeBot()->willReceivePartial(['message_id' => 71, 'date' => time(), 'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'document' => ['file_id' => 'BQDOC', 'file_unique_id' => 'd', 'file_name' => 'invoice.pdf']]);

        $id = $this->upload($t, $u, 'ticketCreate', ['body' => '', 'file' => UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf')])
            ->assertOk()->json('id');

        $m = Ticket::findOrFail($id)->messages()->firstOrFail();
        $this->assertSame('document', $m->attachment_type);
        $this->assertSame('BQDOC', $m->attachment_file_id);
        $this->assertSame('invoice.pdf', $m->attachment_name);
        $this->assertContains('sendDocument', $this->sentMethods());
    }

    public function test_a_file_type_outside_the_list_is_refused_and_nothing_is_written(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5003]);
        $this->fakeBot();

        $this->upload($t, $u, 'ticketCreate', ['body' => 'hi', 'file' => UploadedFile::fake()->create('setup.exe', 50, 'application/x-msdownload')])
            ->assertStatus(422);

        $this->assertSame(0, Ticket::count(), 'a refused upload left an empty ticket behind');
        $this->assertSame([], $this->sentMethods());
    }

    public function test_a_file_over_ten_megabytes_is_refused(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5004]);
        $ticket = $this->openTicket($t, $u);
        $this->fakeBot();

        $this->upload($t, $u, 'ticketReply', ['id' => $ticket->id, 'file' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')])
            ->assertStatus(422)->assertJsonPath('error', 'حجم فایل حداکثر ۱۰ مگابایت است.');

        $this->assertSame(1, $ticket->messages()->count());
    }

    public function test_uploads_are_budgeted_per_customer(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5005]);
        $other = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5006]);
        $ticket = $this->openTicket($t, $u);
        $otherTicket = $this->openTicket($t, $other);
        $this->fakeBot();
        // The budget lives in the cache, and the key is what is under test — hit it directly rather
        // than paying for ten real uploads through the write tier's per-minute limit.
        for ($i = 0; $i < TicketAttachments::UPLOADS_PER_WINDOW; $i++) {
            RateLimiter::hit("ticket-upload:{$t->id}:{$u->id}", TicketAttachments::WINDOW_SECONDS);
        }

        $this->upload($t, $u, 'ticketReply', ['id' => $ticket->id, 'file' => UploadedFile::fake()->image('a.png')])
            ->assertStatus(429);
        // …and one customer's spent budget is nobody else's.
        $this->upload($t, $other, 'ticketReply', ['id' => $otherTicket->id, 'file' => UploadedFile::fake()->image('b.png')])
            ->assertOk();
    }

    public function test_an_upload_no_staff_chat_took_is_kept_on_disk_and_announced_in_text(): void
    {
        // No admin ids, no channel: nobody can be sent the photo.
        $t = $this->tenant('quiet', []);
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5007]);
        $ticket = $this->openTicket($t, $u);
        $this->fakeBot();

        $this->upload($t, $u, 'ticketReply', ['id' => $ticket->id, 'file' => UploadedFile::fake()->image('a.png')])->assertOk();

        $m = $ticket->messages()->get()->last();
        $this->assertNull($m->attachment_file_id);
        $this->assertNotNull($m->attachment_path, 'the customer\'s file was lost');
        Storage::assertExists($m->attachment_path);
    }

    // ── the proxy ────────────────────────────────────────────────────

    private function attachedMessage(Ticket $ticket, string $sender = 'user', array $att = []): TicketMessage
    {
        return $ticket->post($sender, 'ببینید', $att + [
            'attachment_type' => 'photo', 'attachment_file_id' => 'AgFILE',
            'attachment_name' => 'photo.jpg', 'attachment_mime' => 'image/jpeg', 'attachment_size' => 5,
        ]);
    }

    public function test_the_thread_links_to_our_proxy_and_never_to_telegram(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5010]);
        $ticket = $this->openTicket($t, $u);
        $this->attachedMessage($ticket, 'admin');

        $json = $this->postJson("/app/{$t->slug}/api/ticket", ['initData' => $this->initData($u), 'id' => $ticket->id])->assertOk();

        $url = (string) $json->json('messages.1.att.url');
        $this->assertStringStartsWith("/app/{$t->slug}/file/", $url);
        $this->assertStringNotContainsString(self::TOKEN, $json->getContent());
        $this->assertStringNotContainsString('api.telegram.org', $json->getContent());
        $this->assertStringNotContainsString('AgFILE', $json->getContent(), 'the file_id is ours, not the client\'s');
    }

    public function test_the_proxy_fetches_through_telegram_server_side_with_cache_headers(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5011]);
        $ticket = $this->openTicket($t, $u);
        $m = $this->attachedMessage($ticket, 'admin');
        $this->fakeBot()->willReceivePartial(['file_id' => 'AgFILE', 'file_unique_id' => 'u', 'file_path' => 'photos/file_1.jpg']);
        Http::fake(['*' => Http::response('JPEGBYTES', 200)]);

        $res = $this->get(TicketAttachments::url($t, $u, $m))->assertOk();

        $this->assertSame('JPEGBYTES', $res->getContent());
        $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=', (string) $res->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'photos/file_1.jpg'));
        foreach ($res->headers->all() as $values) {
            $this->assertStringNotContainsString(self::TOKEN, implode(' ', $values));
        }
    }

    public function test_a_locally_kept_upload_is_served_from_disk(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5012]);
        $ticket = $this->openTicket($t, $u);
        Storage::put('ticket-attachments/x.txt', 'hello');
        $m = $this->attachedMessage($ticket, 'user', ['attachment_type' => 'document', 'attachment_file_id' => null,
            'attachment_path' => 'ticket-attachments/x.txt', 'attachment_name' => 'log.txt', 'attachment_mime' => 'text/plain']);
        Http::fake();

        $res = $this->get(TicketAttachments::url($t, $u, $m))->assertOk();

        $this->assertSame('hello', $res->getContent());
        $this->assertStringStartsWith('attachment;', (string) $res->headers->get('Content-Disposition'), 'only images are inline');
        Http::assertNothingSent();
    }

    public function test_an_unsigned_or_tampered_link_is_refused(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5013]);
        $m = $this->attachedMessage($this->openTicket($t, $u));

        $this->get("/app/{$t->slug}/file/{$m->id}?u={$u->id}")->assertStatus(403);
        $signed = TicketAttachments::url($t, $u, $m);
        $this->get(str_replace("u={$u->id}", 'u='.($u->id + 1), $signed))->assertStatus(403);
    }

    /**
     * Two customers of the SAME shop: a cross-tenant pair would be stopped by the tenant scope and
     * the ownership line would never run.
     */
    public function test_a_customer_cannot_open_another_customers_attachment(): void
    {
        $t = $this->tenant();
        $owner = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5014]);
        $stranger = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5015]);
        $m = $this->attachedMessage($this->openTicket($t, $owner));
        $this->fakeBot();
        Http::fake(['*' => Http::response('SECRET', 200)]);

        // A validly signed link — minted for the stranger — to the owner's message.
        $this->get(TicketAttachments::url($t, $stranger, $m))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_a_link_stops_working_once_the_customer_is_banned(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5016]);
        $m = $this->attachedMessage($this->openTicket($t, $u));
        $url = TicketAttachments::url($t, $u, $m);

        $u->forceFill(['is_banned' => true])->save();

        $this->get($url)->assertForbidden();
    }

    public function test_an_admin_document_of_an_unsafe_type_is_served_as_a_download(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5017]);
        $m = $this->attachedMessage($this->openTicket($t, $u), 'admin', ['attachment_type' => 'document', 'attachment_mime' => 'text/html', 'attachment_name' => 'x.html']);
        $this->fakeBot()->willReceivePartial(['file_id' => 'AgFILE', 'file_unique_id' => 'u', 'file_path' => 'documents/x.html']);
        Http::fake(['*' => Http::response('<script>alert(1)</script>', 200)]);

        $res = $this->get(TicketAttachments::url($t, $u, $m))->assertOk();

        $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'), 'HTML served as a page on our origin');
        $this->assertStringStartsWith('attachment;', (string) $res->headers->get('Content-Disposition'));
    }

    /**
     * Telegram's file URL has the bot token in its path, and a transport error quotes the URL it
     * failed on («cURL error 28 … for https://api.telegram.org/file/bot<token>/…»). Reporting that
     * exception as-is wrote the shop's bot token into the error log on every slow download.
     */
    public function test_a_failed_download_never_writes_the_bot_token_into_the_log(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5018]);
        $m = $this->attachedMessage($this->openTicket($t, $u), 'admin');
        $this->fakeBot()->willReceivePartial(['file_id' => 'AgFILE', 'file_unique_id' => 'u', 'file_path' => 'photos/file_1.jpg']);
        // Laravel's own stand-in for a dead connection, with cURL's wording: «… for <the full URL>».
        Http::fake(['*' => Http::failedConnection()]);
        Exceptions::fake();

        $this->get(TicketAttachments::url($t, $u, $m))->assertStatus(502);

        Exceptions::assertReportedCount(1);
        // Whatever the token (the fake bot has its own), no `bot<id>:<secret>` survives anywhere in
        // the reported chain — the chain is what the log formatter prints.
        Exceptions::assertNotReported(function (\Exception $e) {
            for ($x = $e; $x; $x = $x->getPrevious()) {
                if (preg_match('#bot\d+:[A-Za-z0-9_-]{10,}#', $x->getMessage())) {
                    return true;
                }
            }

            return false;
        });
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'cURL error'));
    }

    /** The signature covers the shop too: a link minted in one shop is no key to another's files. */
    public function test_a_link_minted_in_one_shop_does_not_open_in_another(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5019]);
        $m = $this->attachedMessage($this->openTicket($t, $u));
        $this->tenant('other');

        $this->get(str_replace("/app/{$t->slug}/", '/app/other/', TicketAttachments::url($t, $u, $m)))->assertStatus(403);
    }

    /** A note never has a link minted for it — and the proxy refuses one even if it did. */
    public function test_the_proxy_never_serves_an_internal_notes_file(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5021]);
        $ticket = $this->openTicket($t, $u);
        $note = $ticket->note(self::ADMIN, 'محرمانه');
        $note->update(['attachment_type' => 'photo', 'attachment_file_id' => 'AgNOTE', 'attachment_mime' => 'image/jpeg']);
        $this->fakeBot();
        Http::fake(['*' => Http::response('SECRET', 200)]);

        $this->get(TicketAttachments::url($t, $u, $note))->assertNotFound();
        Http::assertNothingSent();
    }

    /** `file[]=…` is not a file: it used to reach refusal(?UploadedFile) as an array and answer 500. */
    public function test_a_list_of_files_is_refused_not_a_server_error(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5022]);
        $ticket = $this->openTicket($t, $u);
        $this->fakeBot();

        $this->upload($t, $u, 'ticketReply', ['id' => $ticket->id, 'body' => 'x', 'file' => [
            UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.png'),
        ]])->assertStatus(422);

        $this->assertSame(1, $ticket->messages()->count());
    }

    /**
     * An upload whose type is read from its BYTES. UploadedFile::fake() answers getMimeType() from the
     * file NAME, so a test built on it proves nothing about a renamed file — which is the whole claim.
     */
    private function realFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'tkt');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** A page renamed to look like a PDF is judged by what it is. */
    public function test_a_renamed_html_page_is_refused_by_its_content(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5024]);
        $ticket = $this->openTicket($t, $u);
        $this->fakeBot();

        $this->upload($t, $u, 'ticketReply', ['id' => $ticket->id, 'file' => $this->realFile('invoice.pdf',
            '<!DOCTYPE html><html><body><script>fetch("/x")</script></body></html>')])
            ->assertStatus(422);

        $this->assertSame(1, $ticket->messages()->count());
        $this->assertSame([], $this->sentMethods());
    }

    /**
     * An SVG is an image by name and a page by nature (it runs script). Refused on upload whatever it
     * is called, and — when an admin sends one as a document — served as bytes to download, never
     * rendered on our origin.
     */
    public function test_an_svg_is_never_accepted_or_rendered(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5023]);
        $ticket = $this->openTicket($t, $u);
        $this->fakeBot();
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $this->upload($t, $u, 'ticketReply', ['id' => $ticket->id, 'file' => $this->realFile('shot.png', $svg)])
            ->assertStatus(422);

        $m = $this->attachedMessage($ticket, 'admin', ['attachment_type' => 'document', 'attachment_mime' => 'image/svg+xml', 'attachment_name' => 'x.svg']);
        $this->fakeBot()->willReceivePartial(['file_id' => 'AgFILE', 'file_unique_id' => 'u', 'file_path' => 'documents/x.svg']);
        Http::fake(['*' => Http::response($svg, 200)]);

        $res = $this->get(TicketAttachments::url($t, $u, $m))->assertOk();
        $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment;', (string) $res->headers->get('Content-Disposition'));
    }

    /**
     * The local copy exists only because nobody on the staff side had the file yet. Once it has been
     * uploaded to Telegram (the admin opened it) it lives there, by file_id — and the copy on disk was
     * kept forever, ten megabytes at a time.
     */
    public function test_a_local_copy_is_removed_once_the_file_has_been_uploaded(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5025]);
        $ticket = $this->openTicket($t, $u);
        Storage::put("ticket-attachments/{$t->id}/q.txt", 'hello');
        $m = $this->attachedMessage($ticket, 'user', ['attachment_type' => 'document', 'attachment_file_id' => null,
            'attachment_path' => "ticket-attachments/{$t->id}/q.txt", 'attachment_name' => 'log.txt', 'attachment_mime' => 'text/plain']);
        $bot = $this->fakeBot();
        $bot->willReceivePartial(['message_id' => 71, 'date' => time(), 'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'document' => ['file_id' => 'BQUPLOADED', 'file_unique_id' => 'd', 'file_name' => 'log.txt']]);

        TicketAttachments::deliver($bot, self::ADMIN, $m, 'پیوست');

        $this->assertSame('BQUPLOADED', $m->fresh()->attachment_file_id);
        $this->assertNull($m->fresh()->attachment_path);
        Storage::assertMissing("ticket-attachments/{$t->id}/q.txt");
    }

    /** The rows go with the shop by foreign key; the files kept on disk have to go too. */
    public function test_deleting_a_shop_removes_its_kept_uploads(): void
    {
        $t = $this->tenant();
        $other = $this->tenant('other');
        Storage::put("ticket-attachments/{$t->id}/a.pdf", 'x');
        Storage::put("ticket-attachments/{$other->id}/b.pdf", 'y');

        $t->delete();

        Storage::assertMissing("ticket-attachments/{$t->id}/a.pdf");
        Storage::assertExists("ticket-attachments/{$other->id}/b.pdf");
    }

    /**
     * A customer's upload goes to the staff with the message as its caption. The body may be 2000
     * characters of emoji, which a character cut left at ~2000 UTF-16 units: sendPhoto AND the
     * sendDocument fallback were both refused, and the file never reached the staff.
     */
    public function test_an_emoji_heavy_message_still_fits_the_uploads_caption(): void
    {
        $t = $this->tenant();
        $u = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5026, 'first_name' => 'Ali']);
        $ticket = $this->openTicket($t, $u);
        $this->fakeBot()->willReceivePartial($this->photoResult());

        $this->upload($t, $u, 'ticketReply', ['id' => $ticket->id, 'body' => str_repeat('😭', 1500), 'file' => UploadedFile::fake()->image('s.png')])
            ->assertOk();

        $request = collect($this->fake->getRequestHistory())->first(fn ($r) => isset($r['request']) && str_ends_with($r['request']->getUri()->getPath(), 'sendPhoto'));
        $this->assertNotNull($request);
        preg_match('/name="caption"\r\n(?:[^\r\n]*\r\n)*\r\n(.*?)\r\n--/s', TelegramRequests::raw($request['request']), $m);
        $caption = $m[1] ?? '';
        $this->assertNotSame('', $caption, 'no caption found in the upload');
        $this->assertLessThanOrEqual(TicketAttachments::CAPTION_UNITS, intdiv(strlen(mb_convert_encoding($caption, 'UTF-16LE', 'UTF-8')), 2));
    }

    public function test_the_caption_cut_counts_utf16_units_and_keeps_the_tail_whole(): void
    {
        $units = fn (string $s) => intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);

        $this->assertSame('سلام', TicketAttachments::caption('سلام'), 'a short caption is untouched');
        $cut = TicketAttachments::caption(str_repeat('🔥', 1000), "\n\n✏️ ویرایش شد");
        $this->assertLessThanOrEqual(1024, $units($cut));
        $this->assertStringEndsWith("…\n\n✏️ ویرایش شد", $cut);
        $this->assertSame(1024, $units(TicketAttachments::caption(str_repeat('ب', 1024))), 'exactly the limit is not cut');
    }

    // ── the admin side, in the bot ───────────────────────────────────

    private function customerWithTicket(Tenant $t): array
    {
        $customer = BotUser::create(['tenant_id' => $t->id, 'telegram_id' => 5020, 'first_name' => 'Sara']);
        BotUser::create(['tenant_id' => $t->id, 'telegram_id' => self::ADMIN, 'first_name' => 'Admin']);

        return [$customer, $this->openTicket($t, $customer)];
    }

    private function sendPhoto(Tenant $t, int $from, string $caption): void
    {
        $this->dispatchUpdate($t, ['message' => [
            'message_id' => random_int(2, 99999), 'date' => time(),
            'chat' => ['id' => $from, 'type' => 'private'],
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'caption' => $caption,
            'photo' => [
                ['file_id' => 'AdminSmall', 'file_unique_id' => 'as', 'width' => 90, 'height' => 90, 'file_size' => 900],
                ['file_id' => 'AdminBig', 'file_unique_id' => 'ab', 'width' => 900, 'height' => 900, 'file_size' => 90000],
            ],
        ]]);
    }

    public function test_an_admin_replies_with_a_photo_while_the_reply_step_is_armed(): void
    {
        $t = $this->tenant();
        [$customer, $ticket] = $this->customerWithTicket($t);

        $this->tap($t, "treply:{$ticket->id}", self::ADMIN);
        $this->sendPhoto($t, self::ADMIN, 'این تنظیم را بزنید');

        $m = $ticket->messages()->get()->last();
        $this->assertSame('admin', $m->sender);
        $this->assertSame('AdminBig', $m->attachment_file_id);
        $this->assertSame('این تنظیم را بزنید', $m->body);

        $toCustomer = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'sendPhoto'
            && (string) ($c['params']['chat_id'] ?? '') === (string) $customer->telegram_id));
        $this->assertCount(1, $toCustomer, 'the customer was not sent the photo');
        $this->assertSame('AdminBig', $toCustomer[0]['params']['photo']);
        $this->assertStringContainsString('این تنظیم را بزنید', (string) $toCustomer[0]['params']['caption']);
        $this->assertNull(BotUser::where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null, 'the reply step stayed armed');
    }

    /**
     * `awaiting` outlives an admin's role. Someone removed from the staff with «✍️ پاسخ» still armed
     * is a customer again, and their next photo is a card receipt — not a message on somebody's ticket.
     */
    public function test_a_demoted_admins_stale_reply_step_does_not_swallow_their_receipt_photo(): void
    {
        $t = $this->tenant('shop', [self::ADMIN, 1234]);
        [, $ticket] = $this->customerWithTicket($t);
        $this->tap($t, "treply:{$ticket->id}", self::ADMIN);
        $t->update(['branding' => ['admin_ids' => [1234]]]);

        $this->sendPhoto($t, self::ADMIN, 'رسید');

        $this->assertSame(1, $ticket->messages()->count(), 'the receipt was filed as a ticket reply');
        $this->assertStringContainsString('رسید', $this->everything(), 'the receipt queue never answered');
    }

    /**
     * Every other photo step is a capture of its own, armed by its own `awaiting`: the welcome picture
     * is one. Arming it replaces the reply step, and the photo goes where the admin last asked.
     */
    public function test_a_welcome_photo_is_not_taken_for_a_ticket_reply(): void
    {
        $t = $this->tenant();
        [, $ticket] = $this->customerWithTicket($t);
        $this->tap($t, "treply:{$ticket->id}", self::ADMIN);
        $admin = BotUser::where('tenant_id', $t->id)->where('telegram_id', self::ADMIN)->first();
        $admin->update(['meta' => array_merge($admin->meta ?? [], ['awaiting' => 'welcomeimg'])]);

        $this->sendPhoto($t, self::ADMIN, '');

        $this->assertSame(1, $ticket->messages()->count(), 'the welcome picture was sent to a customer as a ticket reply');
        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'sendPhoto')));
        $this->assertSame('AdminBig', WelcomePhoto::of($t->fresh()), 'the welcome step never got it');
    }

    public function test_an_admin_photo_with_no_reply_armed_is_not_filed_on_a_ticket(): void
    {
        $t = $this->tenant();
        [, $ticket] = $this->customerWithTicket($t);

        $this->sendPhoto($t, self::ADMIN, 'random');

        $this->assertSame(1, $ticket->messages()->count());
    }

    public function test_the_admin_can_list_and_open_a_tickets_attachments(): void
    {
        $t = $this->tenant();
        [, $ticket] = $this->customerWithTicket($t);
        $m = $this->attachedMessage($ticket, 'user', ['attachment_type' => 'document', 'attachment_file_id' => 'BQX', 'attachment_name' => 'log.txt']);

        $this->tap($t, "aticket:{$ticket->id}", self::ADMIN);
        $this->assertContains("tatts:{$ticket->id}:0", $this->callbacks());
        $this->assertStringContainsString('📄 log.txt', $this->screenText(), 'the thread does not name the file');

        $this->tap($t, "tatts:{$ticket->id}:0", self::ADMIN);
        $this->assertContains("tatt:{$m->id}", $this->callbacks());

        $this->tap($t, "tatt:{$m->id}", self::ADMIN);
        $sent = array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'sendDocument'));
        $this->assertCount(1, $sent);
        $this->assertSame('BQX', $sent[0]['params']['document']);
        $this->assertSame((string) self::ADMIN, (string) $sent[0]['params']['chat_id']);
    }

    public function test_another_shops_attachment_cannot_be_opened_by_id(): void
    {
        $t = $this->tenant();
        $this->customerWithTicket($t);
        $other = $this->tenant('other');
        $stranger = BotUser::create(['tenant_id' => $other->id, 'telegram_id' => 6000]);
        $m = $this->attachedMessage($this->openTicket($other, $stranger));

        $this->tap($t, "tatt:{$m->id}", self::ADMIN);

        $this->assertSame([], array_values(array_filter($this->calls, fn ($c) => in_array($c['method'], ['sendPhoto', 'sendDocument'], true))));
        $this->assertStringContainsString('پیدا نشد', $this->alerts());
    }
}
