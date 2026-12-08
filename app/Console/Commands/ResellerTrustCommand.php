<?php

namespace App\Console\Commands;

use App\Models\Reseller;
use App\Models\Tenant;
use App\Support\ResellerTrust;
use App\Support\TelegramSender;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «🎖 امتیاز اعتماد» — daily: recompute every trading reseller's trust score and, for shops that
 * switched «سطح خودکار» on, move them along the level ladder (ResellerTrust::applyLevel). A reseller
 * who moved is told in the SHOP's bot. Scores are computed for every shop (they are shown on the
 * card) but levels move only where the owner opted in.
 */
class ResellerTrustCommand extends Command
{
    protected $signature = 'bot:reseller-trust';

    protected $description = 'Recompute reseller trust scores and apply automatic level changes';

    public function handle(): int
    {
        $scored = 0;
        $moved = 0;

        Tenant::where('status', 'active')->whereNotNull('bot_token')->orderBy('id')->each(function (Tenant $shop) use (&$scored, &$moved): void {
            // Only a shop's own bot has resellers; isOperational(): a shop under a suspended parent
            // still reads `active` on its own row.
            if ($shop->type === 'reseller' || ! $shop->isOperational()) {
                return;
            }
            $auto = ResellerTrust::settings($shop)['auto_level'];

            Reseller::where('parent_tenant_id', $shop->id)->where('status', 'active')->with(['botUser', 'priceLevel'])->orderBy('id')
                ->each(function (Reseller $reseller) use ($shop, $auto, &$scored, &$moved): void {
                    if (! $reseller->isTrading()) {
                        return;
                    }
                    ResellerTrust::refresh($reseller, $shop);
                    $scored++;

                    $move = $auto ? ResellerTrust::applyLevel($reseller, $shop) : null;
                    if ($move === null) {
                        return;
                    }
                    $moved++;
                    $chat = $reseller->botUser?->telegram_id;
                    if ($chat && $shop->switch('bot', true)) {
                        TelegramSender::toTenantChat($shop, $chat, fn ($bot) => $bot->sendMessage(
                            text: ResellerTrust::moveNotice($move),
                            chat_id: $chat,
                            reply_markup: InlineKeyboardMarkup::make()->addRow(
                                InlineKeyboardButton::make('🎖 سطح من', callback_data: 'reseller:mylevel'),
                            ),
                        ));
                    }
                });
        });

        $this->info("reseller scores: {$scored}, level moves: {$moved}");

        return self::SUCCESS;
    }
}
