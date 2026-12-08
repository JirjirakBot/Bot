<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Tenant;
use App\Support\PremiumEmoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\TestCase;

/**
 * A panel named with a premium emoji must keep it.
 *
 * «من میخوام اسم پنل رو با اموجی پریمیوم بذارم، ولی بعد از ثبت اموجی پریمیوم نشون نمیده، علت چیه؟»
 *
 * Because a premium emoji is not a character. It arrives as an ordinary fallback GLYPH in `text`
 * plus a separate `custom_emoji` entity beside it, and the entity is the whole emoji — read `text`
 * alone and you keep the stand-in and throw away the thing the admin chose. Every other field that
 * accepts one is routed through `MessageHtml::withPremiumEmoji()`; the panel name was routed as a
 * plain answer, so it was the one place that silently downgraded.
 *
 * Where it then renders is Telegram's rule, not ours: message text yes, buttons never. A panel's
 * name is printed in text often enough for this to matter — the add and delete confirmations, and
 * «در حال انتقال سرویس به «…»» on a location change.
 */
class PanelNamePremiumEmojiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 4242;

    private const EMOJI_ID = '5456140674028019486';

    private function tenant(): Tenant
    {
        return Tenant::create([
            'slug' => 'shop'.uniqid(), 'name' => 'Shop', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => '1:T', 'bot_username' => 'shopbot',
            'branding' => ['name' => 'Shop', 'admin_ids' => [self::ADMIN]],
        ]);
    }

    private function dispatch(Tenant $tenant, array $payload): void
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate(
            array_merge(['update_id' => random_int(1000, 99999)], $payload),
            Update::class,
        ));
    }

    private function tap(Tenant $tenant, string $data): void
    {
        $this->dispatch($tenant, ['callback_query' => [
            'id' => '1', 'chat_instance' => '1', 'data' => $data,
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'message' => [
                'message_id' => 1, 'date' => 1000,
                'chat' => ['id' => self::ADMIN, 'type' => 'private'],
                'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            ],
        ]]);
    }

    private function send(Tenant $tenant, string $text, array $entities = []): void
    {
        $message = [
            'message_id' => 2, 'date' => 1000,
            'chat' => ['id' => self::ADMIN, 'type' => 'private'],
            'from' => ['id' => self::ADMIN, 'is_bot' => false, 'first_name' => 'A'],
            'text' => $text,
        ];
        if ($entities !== []) {
            $message['entities'] = $entities;
        }

        $this->dispatch($tenant, ['message' => $message]);
    }

    /** The wizard's stored name, before the panel row exists. */
    private function wizardName(Tenant $tenant): ?string
    {
        return BotUser::where('tenant_id', $tenant->id)
            ->where('telegram_id', self::ADMIN)
            ->first()?->meta['panel_wizard']['name'] ?? null;
    }

    public function test_a_premium_emoji_typed_into_a_panel_name_is_kept_not_flattened(): void
    {
        $tenant = $this->tenant();

        $this->tap($tenant, 'paneltype:3x-ui');
        // «🎧 آلمان», the 🎧 being a premium emoji: two UTF-16 units at offset 0.
        $this->send($tenant->fresh(), '🎧 آلمان', [
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID],
        ]);

        $this->assertSame(
            '<tg-emoji emoji-id="'.self::EMOJI_ID.'">🎧</tg-emoji> آلمان',
            $this->wizardName($tenant),
            'the entity is the emoji — storing only the text keeps the stand-in glyph',
        );
    }

    public function test_the_name_still_reads_as_plain_text_where_a_tag_cannot_render(): void
    {
        // Buttons carry no entities on any client, so the picker must show the fallback glyph
        // rather than the markup. PremiumEmoji::strip() is what every such site goes through.
        $tenant = $this->tenant();

        $this->tap($tenant, 'paneltype:3x-ui');
        $this->send($tenant->fresh(), '🎧 آلمان', [
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID],
        ]);

        $this->assertSame('🎧 آلمان', PremiumEmoji::strip((string) $this->wizardName($tenant)));
    }

    public function test_a_long_name_is_never_cut_through_the_middle_of_the_tag(): void
    {
        // Ui::label() counts the tag's ~50 characters of markup instead of the one glyph a reader
        // sees, so a 60-character cut lands inside it and Telegram prints
        // `<tg-emoji emoji-id="5">🎧</tg-emo` verbatim.
        $tenant = $this->tenant();

        $this->tap($tenant, 'paneltype:3x-ui');
        $this->send($tenant->fresh(), '🎧 '.str_repeat('آ', 80), [
            ['type' => 'custom_emoji', 'offset' => 0, 'length' => 2, 'custom_emoji_id' => self::EMOJI_ID],
        ]);

        $name = (string) $this->wizardName($tenant);

        $this->assertStringStartsWith('<tg-emoji emoji-id="'.self::EMOJI_ID.'">🎧</tg-emoji>', $name);
        $this->assertStringNotContainsString('</tg-emo ', $name);
        $this->assertSame(
            substr_count($name, '<tg-emoji'),
            substr_count($name, '</tg-emoji>'),
            'every opening tag must still have its closing tag',
        );
    }

    public function test_a_name_with_no_premium_emoji_is_stored_exactly_as_typed(): void
    {
        // Nothing is escaped on the way in — the outgoing normalizer owns escaping, and doing it
        // twice is how «A & B» reaches an admin as «A &amp; B».
        $tenant = $this->tenant();

        $this->tap($tenant, 'paneltype:3x-ui');
        $this->send($tenant->fresh(), 'A & B');

        $this->assertSame('A & B', $this->wizardName($tenant));
    }
}
