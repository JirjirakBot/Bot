<?php

namespace App\Jobs;

use App\Bot\Screens\LotteryScreen;
use App\Models\Tenant;
use App\Support\TelegramSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The wheel turning, then stopping on what the customer won.
 *
 * The prize is already drawn and handed over when this runs (LotteryScreen::spin, one transaction);
 * this only SHOWS it. A reel of prize symbols slides past a pointer, slowing down, and stops on the
 * symbol of the prize the server drew — so the animation can never promise what the draw did not
 * give. Telegram's own 🎰 dice was the obvious alternative and the wrong one: its reels are rolled by
 * Telegram, and a «777» over «برنده نشدید» is a slot machine lying to the customer.
 *
 * A queued job and not the webhook, because the frames are seconds apart, and a request that sleeps
 * holds an Octane worker for the whole sleep (the outage TelegramSender's wait budget describes).
 *
 * One try: a frame sent twice is noise, and the prize does not depend on this. What does is the
 * result — so if the last edit cannot land (the message is gone, the edit is refused) the result is
 * sent as a new message instead, and a frame that fails is skipped rather than ending the reveal.
 */
class LotterySpinRevealJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Milliseconds before each frame — the reel slowing to a stop. */
    public const PAUSES = [350, 450, 600, 800, 1000];

    /** The reel. Each prize kind has its own symbol on it; the rest are only scenery. */
    public const REEL = ['💰', '🎁', '🎟', '⭐️', '📦', '💎', '😔', '🎉'];

    public function __construct(
        public int $tenantId,
        public int $chatId,
        public int $messageId,
        public string $symbol,
        public string $resultText,
        public ?string $parseMode = null,
        public ?string $code = null,
    ) {
        $this->onQueue('high');
    }

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        if (! $tenant) {
            return;
        }

        $frames = self::frames($this->symbol);
        foreach ($frames as $i => $strip) {
            Sleep::for(self::PAUSES[$i] ?? 500)->milliseconds();
            if ($i === count($frames) - 1) {
                break;   // the last position is drawn with the result, below
            }
            try {
                TelegramSender::toTenantChat($tenant, $this->chatId, fn ($bot) => $bot->editMessageText(
                    text: self::spinning($strip),
                    chat_id: $this->chatId,
                    message_id: $this->messageId,
                ));
            } catch (Throwable) {
                // a dropped frame is a stutter, not a lost prize
            }
        }

        $text = "🎰 گردونه شانس\n\n".end($frames)."\n\n".$this->resultText;
        $kb = LotteryScreen::resultKeyboard($this->code);

        $outcome = 'failed';
        try {
            $outcome = TelegramSender::toTenantChat($tenant, $this->chatId, fn ($bot) => $bot->editMessageText(
                text: $text,
                chat_id: $this->chatId,
                message_id: $this->messageId,
                reply_markup: $kb,
                parse_mode: $this->parseMode,
            ));
        } catch (Throwable $e) {
            report($e);
        }

        if ($outcome !== 'sent') {
            TelegramSender::toTenantChat($tenant, $this->chatId, fn ($bot) => $bot->sendMessage(
                text: $text,
                chat_id: $this->chatId,
                reply_markup: $kb,
                parse_mode: $this->parseMode,
            ));
        }
    }

    /** The symbol a prize stops the reel on. */
    public static function symbolFor(array $prize, bool $blank): string
    {
        return match (true) {
            $blank => '😔',
            ($prize['kind'] ?? null) === 'discount' => '🎟',
            ($prize['kind'] ?? null) === 'config' => '📦',
            default => '💰',
        };
    }

    /**
     * One three-symbol window per frame, the middle one under the pointer, the last on `$symbol`.
     * Steps shrink as the reel slows: 3, 2, 2, 1, then the stop.
     *
     * @return list<string>
     */
    public static function frames(string $symbol): array
    {
        $n = count(self::REEL);
        $stop = array_search($symbol, self::REEL, true);
        $stop = $stop === false ? 0 : $stop;

        $back = [7, 5, 3, 1, 0];
        $out = [];
        foreach ($back as $k) {
            $at = (($stop - $k) % $n + $n) % $n;
            $out[] = self::REEL[($at - 1 + $n) % $n].' ▸ '.self::REEL[$at].' ◂ '.self::REEL[($at + 1) % $n];
        }

        return $out;
    }

    public static function spinning(string $strip): string
    {
        return "🎰 گردونه شانس\n\n{$strip}\n\n🌀 گردونه در حال چرخش…";
    }
}
