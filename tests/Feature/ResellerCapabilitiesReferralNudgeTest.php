<?php

namespace Tests\Feature;

use App\Bot\BotHandlers;
use App\Models\BotUser;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\Exemptions;
use App\Support\ResellerProgram;
use App\Support\TelegramSender;
use App\Support\ResellerInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use ReflectionProperty;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use Tests\Support\TelegramRequests;
use Tests\TestCase;

/**
 * Three reseller features: the ✅/❌ capability list, referral settings inside a sub-bot, and the
 * «start working» nudge.
 */
class ResellerCapabilitiesReferralNudgeTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 910;

    private int $n = 0;

    /** @return array{0:Tenant,1:Tenant,2:Reseller} */
    private function world(array $attrs = [], bool $withBot = true): array
    {
        $n = ++$this->n;
        $owner = Tenant::create([
            'slug' => "own{$n}", 'name' => 'Owner', 'type' => 'seller', 'status' => 'active',
            'currency' => 'IRT', 'bot_token' => "1:O{$n}", 'bot_username' => "ownbot{$n}",
            'branding' => ['name' => 'Owner', 'admin_ids' => [self::PERSON]],
        ]);
        $person = BotUser::create(['tenant_id' => $owner->id, 'telegram_id' => self::PERSON + $n, 'first_name' => 'R']);
        $sub = null;
        if ($withBot) {
            $sub = Tenant::create([
                'slug' => "sub{$n}", 'name' => 'Sub', 'type' => 'reseller', 'status' => 'active',
                'currency' => 'IRT', 'bot_token' => "2:S{$n}", 'bot_username' => "subbot{$n}",
                'parent_tenant_id' => $owner->id,
                'branding' => ['name' => 'Sub', 'admin_ids' => [self::PERSON + $n], 'referral_percent' => 7],
            ]);
            BotUser::create(['tenant_id' => $sub->id, 'telegram_id' => self::PERSON + $n, 'first_name' => 'R']);
        }
        $reseller = Reseller::create(array_merge([
            'parent_tenant_id' => $owner->id, 'tenant_id' => $sub?->id, 'bot_user_id' => $person->id,
            'status' => 'active', 'tier' => 'normal', 'credit' => 100000, 'discount_percent' => 20,
        ], $attrs));
        if ($sub) {
            $sub->update(['reseller_id' => $reseller->id]);
        }

        return [$owner, $sub, $reseller];
    }

    private function tap(Tenant $tenant, string $data, int $from): string
    {
        $bot = Nutgram::fake();
        BotHandlers::register($bot, $tenant);
        $hydrator = (new ReflectionProperty(Nutgram::class, 'hydrator'))->getValue($bot);
        $bot->processUpdate($hydrator->hydrate([
            'update_id' => random_int(1000, 99999),
            'callback_query' => [
                'id' => '1', 'chat_instance' => '1', 'data' => $data,
                'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'R'],
                'message' => ['message_id' => 1, 'date' => 1000, 'chat' => ['id' => $from, 'type' => 'private'],
                    'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'R']],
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

    // ── 1. capabilities ────────────────────────────────────────────────

    public function test_capability_list_reads_the_real_flags(): void
    {
        [, , $r] = $this->world(['api_enabled' => true, 'exemptions' => [Exemptions::RENEW]]);

        $text = ResellerInfo::capabilityText($r->fresh());

        $this->assertStringContainsString('✅ وب‌سرویس API', $text);
        $this->assertStringContainsString('✅ معافیت از پرداخت تمدید', $text);
        $this->assertStringContainsString('❌ معافیت از پرداخت خرید', $text);
        $this->assertStringContainsString('❌ سرویس دلخواه', $text);
        $this->assertStringContainsString('❌ سقف بدهی', $text);
    }

    public function test_limits_screen_and_owner_card_show_the_list(): void
    {
        [$owner, $sub, $r] = $this->world(['api_enabled' => false]);

        $this->assertStringContainsString('❌ وب‌سرویس API', $this->tap($sub, 'reseller:limits', self::PERSON + $this->n));
        $this->assertStringContainsString('وضعیت قابلیت‌ها', $this->tap($owner, 'adminres:'.$r->id, self::PERSON));
    }

    // ── 2. referral inside the sub-bot ─────────────────────────────────

    public function test_reseller_menu_has_the_referral_button_and_it_opens_the_sub_bots_own_settings(): void
    {
        [$owner, $sub] = $this->world();
        $from = self::PERSON + $this->n;

        $this->assertStringContainsString('admin:referral', $this->tap($sub, 'rgrp:promo', $from));

        $screen = $this->tap($sub, 'admin:referral', $from);
        $this->assertStringContainsString('دعوت', $screen);
        $this->assertStringContainsString('۷٪', $screen, 'shows the SUB-tenant percent (7), not the parent default');
        $this->assertNull($owner->fresh()->branding['referral_percent'] ?? null);
    }

    // ── 3. nudge ───────────────────────────────────────────────────────

    private function fakeShopBot(Tenant $shop): Nutgram
    {
        $fake = Nutgram::fake();
        $stamp = (new ReflectionMethod(TelegramSender::class, 'settingsStamp'))->invoke(null, $shop->fresh());
        $bots = new ReflectionProperty(TelegramSender::class, 'bots');
        $stamps = new ReflectionProperty(TelegramSender::class, 'stamps');
        $bots->setValue(null, array_merge($bots->getValue() ?? [], ['t'.$shop->id => $fake]));
        $stamps->setValue(null, array_merge($stamps->getValue() ?? [], ['t'.$shop->id => $stamp]));

        return $fake;
    }

    private function sentCount(Nutgram $fake): int
    {
        return substr_count(implode("\n", array_map(
            fn ($r) => isset($r['request']) ? TelegramRequests::raw($r['request']) : '',
            $fake->getRequestHistory(),
        )), 'reseller:menu');
    }

}
