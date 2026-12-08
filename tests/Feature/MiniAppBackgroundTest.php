<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\MiniAppBackground;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/** «🖼 عکس پس‌زمینه» of the mini app: bounded storage, per-tenant, served and rendered. */
class MiniAppBackgroundTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 900;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function shop(string $slug = 'shop', array $branding = [], string $type = 'seller'): Tenant
    {
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => 'Shop', 'type' => $type, 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T'.$slug, 'bot_username' => $slug.'bot',
            'branding' => array_merge(['name' => 'Shop', 'admin_ids' => [self::ADMIN]], $branding),
        ]);
        BotUser::create(['tenant_id' => $tenant->id, 'telegram_id' => self::ADMIN, 'first_name' => 'A']);

        return $tenant;
    }

    /** A noisy PNG large enough to need scaling. */
    private function bigImage(int $w = 3000, int $h = 2000): string
    {
        $im = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < 4000; $i++) {
            imagefilledrectangle($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    public function test_a_large_picture_is_scaled_and_kept_small(): void
    {
        $tenant = $this->shop();

        $this->assertNull(MiniAppBackground::store($tenant, $this->bigImage()));

        $path = MiniAppBackground::absolutePath($tenant->fresh());
        $this->assertNotNull($path);
        [$w, $h] = getimagesize($path);
        $this->assertLessThanOrEqual(MiniAppBackground::MAX_EDGE, max($w, $h));
        $this->assertLessThanOrEqual(MiniAppBackground::MAX_BYTES * 2, filesize($path));
        $this->assertStringStartsWith('miniapp-bg/'.$tenant->id.'/', MiniAppBackground::of($tenant->fresh())['path']);
    }

    public function test_garbage_is_refused_and_nothing_is_stored(): void
    {
        $tenant = $this->shop();

        $this->assertNotNull(MiniAppBackground::store($tenant, 'not an image'));
        $this->assertNull(MiniAppBackground::of($tenant->fresh()));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_replacing_removes_the_old_file_and_clearing_removes_everything(): void
    {
        $tenant = $this->shop();
        MiniAppBackground::store($tenant, $this->bigImage(800, 600));
        $first = MiniAppBackground::of($tenant->fresh())['path'];

        $this->travel(2)->seconds();
        MiniAppBackground::store($tenant->fresh(), $this->bigImage(800, 600));
        $second = MiniAppBackground::of($tenant->fresh())['path'];

        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        MiniAppBackground::clear($tenant->fresh());
        $this->assertNull(MiniAppBackground::of($tenant->fresh()));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_each_shop_has_its_own_and_a_reseller_bot_does_not_inherit_the_parents(): void
    {
        $parent = $this->shop('parent');
        $sub = $this->shop('sub', type: 'reseller');
        $sub->update(['parent_tenant_id' => $parent->id]);

        MiniAppBackground::store($parent, $this->bigImage(600, 400));
        $this->assertNotNull(MiniAppBackground::url($parent->fresh()));
        $this->assertNull(MiniAppBackground::url($sub->fresh()), 'the sub-bot never reads the parent\'s picture');

        MiniAppBackground::store($sub->fresh(), $this->bigImage(600, 400));
        $subPath = MiniAppBackground::of($sub->fresh())['path'];

        // Anything the parent does to its own branding or picture leaves the sub-bot's alone.
        $parent->update(['branding' => array_merge($parent->branding, ['miniapp_palette' => 'rose'])]);
        MiniAppBackground::clear($parent->fresh());
        Storage::disk('public')->assertExists($subPath);
        $this->assertNotNull(MiniAppBackground::url($sub->fresh()));
    }

    public function test_a_path_that_is_not_this_shops_own_is_ignored(): void
    {
        $tenant = $this->shop();
        $tenant->update(['branding' => ['miniapp_bg' => ['path' => 'miniapp-bg/999/1.jpg', 'v' => 1]]]);

        $this->assertNull(MiniAppBackground::of($tenant->fresh()));
    }

    public function test_the_picture_is_served_and_the_page_draws_it(): void
    {
        $tenant = $this->shop('bgshop');
        MiniAppBackground::store($tenant, $this->bigImage(600, 400));
        $url = MiniAppBackground::url($tenant->fresh());

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/app/nope/bg')->assertNotFound();

        // The page puts the picture behind its screens (body.has-bg, the URL in the shell's style).
        $page = $this->get('/app/bgshop')->assertOk()->getContent();
        $this->assertStringContainsString("url('".$url."')", $page);
        $this->assertStringContainsString('class="has-bg"', $page);

        MiniAppBackground::clear($tenant->fresh());
        $this->get($url)->assertNotFound();
        $after = $this->get('/app/bgshop')->getContent();
        $this->assertStringNotContainsString($url, $after);
        $this->assertStringNotContainsString('class="has-bg"', $after);
    }

    // ── the bot side ────────────────────────────────────────────────────

    private function pipeline(Tenant $tenant, array $payload, int $from = self::ADMIN): string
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

    private function tap(Tenant $tenant, string $data, int $from = self::ADMIN): string
    {
        return $this->pipeline($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 77, 'date' => 1000,
                'chat' => ['id' => $from, 'type' => 'private'],
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'A'],
                'text' => 'old screen',
            ],
        ]]);
    }

    private function awaiting(Tenant $tenant): ?string
    {
        return BotUser::where('tenant_id', $tenant->id)->where('telegram_id', self::ADMIN)->first()->meta['awaiting'] ?? null;
    }

    public function test_the_wizard_arms_one_photo_step_catches_the_photo_not_as_a_receipt_and_cancels(): void
    {
        $tenant = $this->shop();

        $this->tap($tenant, 'mbgset');
        $this->assertSame('mbgphoto', $this->awaiting($tenant));

        // The fake bot cannot download the file, which proves the photo reached THIS step (a receipt
        // would have answered about waiting orders) and that a failed download keeps the step armed.
        $out = $this->pipeline($tenant, ['message' => [
            'message_id' => 3, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'photo' => [['file_id' => 'F1', 'file_unique_id' => 'u1', 'width' => 1280, 'height' => 720]],
        ]]);
        $this->assertStringNotContainsString('در انتظار رسید', $out);
        $this->assertSame('mbgphoto', $this->awaiting($tenant));

        $this->tap($tenant, 'cancel');
        $this->assertNull($this->awaiting($tenant));
    }

    public function test_a_picture_sent_as_a_file_is_answered_and_the_step_stays_armed(): void
    {
        $tenant = $this->shop();
        $this->tap($tenant, 'mbgset');

        $out = $this->pipeline($tenant, ['message' => [
            'message_id' => 4, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'document' => ['file_id' => 'D1', 'file_unique_id' => 'ud1', 'file_name' => 'bg.png', 'mime_type' => 'image/png'],
        ]]);

        $this->assertStringContainsString('این مرحله عکس می‌خواهد', $out);
        $this->assertSame('mbgphoto', $this->awaiting($tenant));
    }

    public function test_the_screen_lists_view_and_remove_only_when_a_picture_exists_and_remove_is_confirmed(): void
    {
        $tenant = $this->shop();

        $out = $this->tap($tenant, 'mbg');
        $this->assertStringContainsString('mbgset', $out);
        $this->assertStringNotContainsString('mbgclearask', $out);

        MiniAppBackground::store($tenant, $this->bigImage(600, 400));
        $out = $this->tap($tenant->fresh(), 'mbg');
        $this->assertStringContainsString('mbgview', $out);
        $this->assertStringContainsString('mbgclearask', $out);

        $this->tap($tenant->fresh(), 'mbgclearask');
        $this->assertNotNull(MiniAppBackground::of($tenant->fresh()), 'the first tap only asks');

        $this->tap($tenant->fresh(), 'mbgclear');
        $this->assertNull(MiniAppBackground::of($tenant->fresh()));
    }
}
