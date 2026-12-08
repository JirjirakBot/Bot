<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\AdminNotifier;
use App\Support\GatewayHealth;
use App\Support\Num;
use App\Support\PaymentKeyboard;
use App\Support\PaymentRails;
use App\Support\Switches;
use App\Support\Ui;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Probe every online payment provider's API host once for the whole server, and keep the verdict
 * (GatewayHealth) that hides a dead rail from customers. The shops that use a rail hear once when it
 * goes down and once when it is back.
 */
class GatewayHealthCommand extends Command
{
    protected $signature = 'bot:gateway-health';

    protected $description = 'Probe online payment providers; hide a rail that is unreachable from this server';

    public function handle(): int
    {
        foreach (array_keys(GatewayHealth::probes()) as $rail) {
            $flip = GatewayHealth::record($rail, GatewayHealth::probe($rail));
            if ($flip === 'down') {
                GatewayHealth::remember($rail, $this->announce($rail, true));
            } elseif ($flip === 'up') {
                $this->announce($rail, false);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Tell the shops that use $rail. Going down: every operational shop with the rail switched on and
     * configured. Coming back: exactly the shops that were told it went down.
     *
     * @return list<int> the tenant ids told
     */
    private function announce(string $rail, bool $down): array
    {
        $label = PaymentKeyboard::RAIL_LABELS[$rail] ?? $rail;
        $told = [];
        $before = GatewayHealth::state($rail)['notified'] ?? [];

        Tenant::where('status', 'active')->orderBy('id')->each(function (Tenant $tenant) use ($rail, $down, $label, $before, &$told) {
            try {
                if (! $tenant->isOperational() || ! $tenant->bot_token) {
                    return;
                }
                $uses = $down
                    ? Switches::enabled($tenant, 'payment_'.$rail) && PaymentRails::configured($tenant, $rail)
                    : in_array($tenant->id, $before, true);
                if (! $uses) {
                    return;
                }
                $told[] = $tenant->id;
                if (! Switches::enabled($tenant, GatewayHealth::SWITCH)) {
                    return;
                }
                $kb = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('💳 پرداخت‌ها', callback_data: 'admin:payments'));
                if ($down) {
                    $hidden = GatewayHealth::hasAnotherWay($tenant, $rail);
                    AdminNotifier::send($tenant, Ui::screen(
                        '🔌 درگاه در دسترس نیست',
                        'سرور ربات، '.$label.' را پس از '.Num::persian((string) GatewayHealth::DOWN_AFTER).' بررسی پیاپی نمی‌تواند برساند.',
                        '',
                        $hidden
                            ? 'تا وصل‌شدن دوباره، این روش به مشتری‌ها نشان داده نمی‌شود تا منتظر خطا نمانند. پرداخت‌های ازقبل‌ساخته‌شده دست‌نخورده می‌مانند و با اتصال دوباره تأیید می‌شوند.'
                            : 'این تنها روش پرداخت فعال شماست، برای همین همچنان نمایش داده می‌شود؛ اما مشتری ممکن است هنگام پرداخت خطا بگیرد. اگر می‌توانید، کارت‌به‌کارت را هم روشن کنید.',
                    ), $kb, 'ops');
                } else {
                    AdminNotifier::send($tenant, Ui::screen(
                        '✅ درگاه دوباره در دسترس است',
                        $label.' دوباره پاسخ می‌دهد و به مشتری‌ها نشان داده می‌شود.',
                    ), $kb, 'ops');
                }
            } catch (Throwable $e) {
                report($e);
            }
        });

        return $told;
    }
}
