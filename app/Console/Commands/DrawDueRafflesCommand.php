<?php

namespace App\Console\Commands;

use App\Models\Raffle;
use App\Services\RaffleService;
use App\Support\AdminNotifier;
use App\Support\NoticeAction;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Draws every raffle whose end time has passed — «دستی + خودکار در پایان».
 *
 * The same RaffleService::draw() the card's «🎲 قرعه‌کشی» calls, so an automatic draw cannot differ
 * from a manual one. The draw locks the raffle and refuses one already drawn, which is what makes an
 * admin tapping at the same minute harmless.
 *
 * The shop is told it happened, with the winners — by the draw itself, on the «📊 گزارش‌ها» stream,
 * the same report a manual draw leaves: a draw nobody watched is still one the seller has to stand
 * behind. A draw that could NOT happen is an «🚨 هشدارهای فنی» notice instead. Both fall back to the
 * admins' DMs, which is all this command used to send.
 */
class DrawDueRafflesCommand extends Command
{
    protected $signature = 'bot:raffles-due';

    protected $description = 'Draw raffles whose end time has passed';

    public function handle(RaffleService $raffles): int
    {
        $drawn = 0;

        foreach ($raffles->due() as $raffle) {
            // A shop that switched its bot off is not handing out prizes; the raffle waits and is drawn
            // the first minute the bot is back on.
            if (! $raffle->tenant->switch('bot', true)) {
                continue;
            }

            if (($why = $raffles->drawRefusal($raffle)) !== null) {
                // Past its end and still not drawable — a prize left incomplete. Closed, so it stops
                // taking entries, and left for the admin; nothing is drawn against a broken prize.
                // The end time is cleared with it, or this raffle is «due» again next minute and the
                // admin is told the same thing sixty times an hour.
                $raffle->update(['status' => Raffle::CLOSED, 'ends_at' => null]);
                $this->tellAdmins($raffle, "⚠️ زمان قرعه‌کشی «{$raffle->title}» رسید، اما انجام نشد:\n{$why}\n\nثبت‌نام بسته شد؛ بعد از اصلاح، از روی کارت قرعه‌کشی دستی انجامش دهید.");

                continue;
            }

            try {
                // The draw reports itself (RaffleService::reportDraw) — once, whoever drew it.
                $raffles->draw($raffle);
            } catch (Throwable $e) {
                report($e);

                continue;
            }
            $drawn++;
        }

        $this->info("Raffles drawn: {$drawn}.");

        return self::SUCCESS;
    }

    private function tellAdmins(Raffle $raffle, string $text): void
    {
        AdminNotifier::send($raffle->tenant, $text, InlineKeyboardMarkup::make()->addRow(
            NoticeAction::button('🎲 مشاهدهٔ قرعه‌کشی', "araf:{$raffle->id}"),
        ), 'ops');
    }
}
