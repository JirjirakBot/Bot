<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Support\BotText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `tenants.locale` used to be a promise the bot did not keep.
 *
 * The column existed, the tenant form offered فارسی / English, and the value was read exactly once
 * in the whole application — to copy the parent's setting onto a new reseller sub-tenant. Nothing
 * ever consulted it to choose a message, so every shop spoke Persian whatever it said.
 */
class BotTextLocaleTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(?string $locale, array $branding = []): Tenant
    {
        return Tenant::create([
            'slug' => 'loc-'.($locale ?? 'null').'-'.bin2hex(random_bytes(3)),
            'name' => 'Shop', 'type' => 'seller', 'currency' => 'IRT',
            'locale' => $locale, 'branding' => $branding,
        ]);
    }

    // ── resolution order ────────────────────────────────────────────────

    public function test_a_persian_shop_gets_the_persian_default(): void
    {
        $text = BotText::get($this->tenant('fa'), 'gift_prompt');

        $this->assertSame(BotText::BOT['gift_prompt'][1], $text);
    }

    public function test_an_english_shop_gets_the_english_wording(): void
    {
        $text = BotText::get($this->tenant('en'), 'gift_prompt');

        $this->assertStringContainsString('gift code', $text);
        $this->assertNotSame(BotText::BOT['gift_prompt'][1], $text);
    }

    /**
     * A seller's own wording beats the language setting.
     *
     * Someone who wrote their own welcome has said something more specific about their shop than
     * «this shop is in English» does, and having that silently replaced would be the worse surprise.
     */
    public function test_a_seller_override_wins_over_the_locale(): void
    {
        $tenant = $this->tenant('en', ['texts' => ['gift_prompt' => 'Send yer code, matey']]);

        $this->assertSame('Send yer code, matey', BotText::get($tenant, 'gift_prompt'));
    }

    /** The pre-CMS welcome override still wins, in any locale. */
    public function test_the_legacy_welcome_override_still_wins(): void
    {
        $tenant = $this->tenant('en', ['welcome_text' => 'Legacy hello']);

        $this->assertSame('Legacy hello', BotText::get($tenant, 'welcome'));
    }

    // ── degrading safely ────────────────────────────────────────────────

    /** An unknown locale is not an error; it is Persian. */
    public function test_an_unrecognised_locale_falls_back(): void
    {
        foreach (['de', 'EN-GB', 'nonsense'] as $locale) {
            $expected = strtolower($locale) === 'en' ? 'en' : BotText::FALLBACK_LOCALE;
            $this->assertSame($expected, BotText::locale($this->tenant($locale)), $locale);
        }
    }

    /**
     * The column is NOT NULL with a `fa` default, so this state cannot be persisted — but the
     * resolver is also handed unsaved tenants (the reseller sub-tenant is filled before it is saved),
     * and a null there must not resolve to a bot with no words in it.
     */
    public function test_a_null_locale_falls_back(): void
    {
        $this->assertSame(BotText::FALLBACK_LOCALE, BotText::locale(new Tenant(['locale' => null])));
    }

    /** Case and whitespace in the stored value must not cost a shop its language. */
    public function test_the_locale_is_normalised(): void
    {
        $this->assertSame('en', BotText::locale($this->tenant(' EN ')));
    }

    /**
     * A locale missing one key degrades that key alone.
     *
     * The alternative — falling back wholesale, or emitting an empty string — turns a translation gap
     * into either a language the shop did not choose or a blank message.
     */
    public function test_a_missing_translation_falls_back_per_key(): void
    {
        $translated = array_keys(BotText::TRANSLATIONS['en']['bot'] ?? []);
        $untranslated = array_diff(array_keys(BotText::BOT), $translated);
        $tenant = $this->tenant('en');

        foreach ($untranslated as $key) {
            $this->assertSame(BotText::BOT[$key][1], BotText::get($tenant, $key), $key);
        }

        // …and nothing resolves to an empty string in either locale.
        foreach (array_keys(BotText::BOT) as $key) {
            $this->assertNotSame('', trim(BotText::get($tenant, $key)), $key);
            $this->assertNotSame('', trim(BotText::get($this->tenant('fa'), $key)), $key);
        }
    }

    // ── the tables stay in step ─────────────────────────────────────────

    /** A translation for a key that no longer exists is dead weight and hides a rename. */
    public function test_no_translation_names_a_key_that_does_not_exist(): void
    {
        foreach (BotText::TRANSLATIONS as $locale => $scopes) {
            $this->assertSame(
                [],
                array_diff(array_keys($scopes['bot'] ?? []), array_keys(BotText::BOT)),
                "[{$locale}] bot translations for unknown keys",
            );
            $this->assertSame(
                [],
                array_diff(array_keys($scopes['mini'] ?? []), array_keys(BotText::MINIAPP)),
                "[{$locale}] mini translations for unknown keys",
            );
        }
    }

    /** Every locale offered on the shop-settings form must resolve to something. */
    public function test_every_offered_locale_is_a_locale_we_can_serve(): void
    {
        $form = file_get_contents(app_path('Filament/Schemas/ShopSettingsForm.php'));
        preg_match("/Select::make\('locale'\).*?options\(\[(.*?)\]\)/s", $form, $m);
        preg_match_all("/'([a-z]{2})' =>/", $m[1] ?? '', $offered);

        $this->assertNotEmpty($offered[1], 'could not read the locale options off the shop-settings form');
        $this->assertSame(
            [],
            array_diff($offered[1], array_keys(BotText::LOCALES)),
            'the form offers a language BotText has no wording for',
        );
    }

    /** Interpolation still works in a translated string. */
    public function test_tokens_are_replaced_in_translated_text(): void
    {
        $text = BotText::get($this->tenant('en'), 'welcome', ['name' => 'Nova VPN']);

        $this->assertStringContainsString('Nova VPN', $text);
        $this->assertStringNotContainsString('{name}', $text);
    }

    /** Every token a Persian default uses must survive translation, or the value goes missing. */
    public function test_translations_keep_the_tokens_of_the_string_they_replace(): void
    {
        $missing = [];

        foreach (BotText::TRANSLATIONS as $locale => $scopes) {
            foreach (($scopes['bot'] ?? []) as $key => $translated) {
                preg_match_all('/\{(\w+)\}/', BotText::BOT[$key][1], $original);
                foreach (array_unique($original[1]) as $token) {
                    if (! str_contains($translated, '{'.$token.'}')) {
                        $missing[] = "[{$locale}] {$key} drops {{$token}}";
                    }
                }
            }
        }

        $this->assertSame([], $missing, implode("\n", $missing));
    }

    // ── mini app ────────────────────────────────────────────────────────

    public function test_miniapp_texts_follow_the_locale(): void
    {
        $fa = BotText::miniappTexts($this->tenant('fa'));
        $en = BotText::miniappTexts($this->tenant('en'));

        $this->assertSame('پشتیبانی', $fa['support_ttl']);
        $this->assertSame('Support', $en['support_ttl']);
    }

    public function test_a_miniapp_override_wins_over_the_locale(): void
    {
        $tenant = $this->tenant('en', ['miniapp_texts' => ['support_ttl' => 'Help desk']]);

        $this->assertSame('Help desk', BotText::miniappTexts($tenant)['support_ttl']);
    }

    public function test_every_miniapp_key_is_present_in_every_locale(): void
    {
        foreach (array_keys(BotText::LOCALES) as $locale) {
            $texts = BotText::miniappTexts($this->tenant($locale));
            $this->assertSame(array_keys(BotText::MINIAPP), array_keys($texts), $locale);
            foreach ($texts as $key => $value) {
                $this->assertNotSame('', trim((string) $value), "[{$locale}] {$key}");
            }
        }
    }
}
