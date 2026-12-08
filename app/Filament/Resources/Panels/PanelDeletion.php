<?php

namespace App\Filament\Resources\Panels;

use App\Jobs\DeletePanelJob;
use App\Models\AuditLog;
use App\Models\Panel;
use App\Services\PanelTeardown;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Deleting a panel from the admin console — the bot's «🗑 حذف پنل», not a second door around it.
 *
 * Filament's stock DeleteAction ran `$panel->delete()`: every service on the panel cascaded away with
 * no warning, no audit row and no word to its customers — reseller customers included. Both
 * doors now go through PanelTeardown:
 *
 *  · the record page's delete shows the same counts and consequences the bot's confirmation does,
 *    offers the same three scopes and the same «notify the customers» choice, and then queues
 *    DeletePanelJob — the delete-without-moving the bot offers behind its warning, off the request,
 *    with the operator named on every row it leaves (`platform:panel`, their user id);
 *  · the bulk delete only removes panels with nothing live on them and names the ones it skipped:
 *    a list checkbox is no place to delete hundreds of people's services, so those go one at a time
 *    from their own page, where the cost is on screen.
 */
final class PanelDeletion
{
    public static function action(): Action
    {
        return Action::make('delete')
            ->label('حذف سرور')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (Panel $record): string => 'حذف سرور «'.$record->name.'»')
            ->modalDescription(fn (Panel $record): HtmlString => self::describe($record))
            ->modalSubmitActionLabel('حذف')
            ->schema(fn (Panel $record): array => self::fields($record))
            ->action(function (array $data, Panel $record, $livewire): void {
                self::delete($record, (string) ($data['scope'] ?? 'panel'), (bool) ($data['notify'] ?? true));

                Notification::make()
                    ->title('حذف سرور شروع شد')
                    ->body('سرور از فروش خارج شد و سرویس‌هایش در پس‌زمینه پاک می‌شوند؛ چند لحظه بعد از فهرست سرورها هم می‌رود.')
                    ->success()
                    ->send();
                $livewire->redirect(PanelResource::getUrl('index'));
            });
    }

    public static function bulkAction(): BulkAction
    {
        return BulkAction::make('delete')
            ->label('حذف سرورهای انتخاب‌شده')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('حذف سرورهای انتخاب‌شده')
            ->modalDescription('فقط سرورهایی حذف می‌شوند که سرویس فعال یا پنل نمایندگی فعال ندارند. '
                .'سروری را که هنوز سرویس فعال دارد از صفحهٔ خودش حذف کنید تا پیش از حذف، پیامدهایش را ببینید.')
            ->modalSubmitActionLabel('حذف')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                ['deleted' => $deleted, 'skipped' => $skipped] = self::deleteIdle($records);

                $notice = Notification::make()->title(count($deleted).' سرور حذف شد');
                if ($skipped !== []) {
                    $notice->body('این سرورها سرویس فعال دارند و حذف نشدند: '.implode('، ', $skipped))->warning();
                } else {
                    $notice->success();
                }
                $notice->send();
            });
    }

    /**
     * Queue one panel's delete through PanelTeardown (DeletePanelJob), audited the way the bot's is.
     *
     * `$scope` is the bot's: `panel` alone, `plans` also removes the products only this panel could
     * deliver, `all` also removes the orders (the shop's sales history for this server). Queued rather
     * than run here for the bot's reason: a big panel's audit rows and cascade do not fit in a request.
     */
    public static function delete(Panel $panel, string $scope, bool $notify): void
    {
        $scope = in_array($scope, ['panel', 'plans', 'all'], true) ? $scope : 'panel';

        DeletePanelJob::dispatch((int) $panel->id, $scope, $notify, null, self::operator());
    }

    /**
     * The bulk door: the panels with nothing live on them go, the rest are named and left alone.
     *
     * Done here, like the bot's ordinary delete: nothing live means no per-service trail and nobody
     * to tell, only the panel's own row and its expired services.
     *
     * @param  iterable<Panel>  $panels
     * @return array{deleted: list<string>, skipped: list<string>}
     */
    public static function deleteIdle(iterable $panels): array
    {
        $deleted = [];
        $skipped = [];
        foreach ($panels as $panel) {
            if (PanelTeardown::liveServices($panel) > 0) {
                $skipped[] = (string) $panel->name;

                continue;
            }
            $tenant = $panel->tenant;
            $removed = PanelTeardown::run($panel);
            if ($removed === null) {
                continue;   // gone already
            }
            AuditLog::record((int) $panel->tenant_id, 'panel.deleted', null, $tenant, [
                'panel' => (string) $panel->name,
                'mode' => 'panel',
                'without_moving' => false,
                'notify' => false,
                'via' => 'platform',
                'user_id' => self::operator(),
            ] + $removed);
            $deleted[] = (string) $panel->name;
        }

        return ['deleted' => $deleted, 'skipped' => $skipped];
    }

    /** The console user doing it — named on the trail, since they have no Telegram id to be. */
    private static function operator(): ?int
    {
        $id = auth()->id();

        return $id === null ? null : (int) $id;
    }

    /** @return list<Radio|Toggle> */
    private static function fields(Panel $panel): array
    {
        $what = PanelTeardown::preview($panel);

        $scopes = ['panel' => 'فقط سرور و سرویس‌هایش'];
        if ($what['plans'] > 0) {
            $scopes['plans'] = 'به‌علاوهٔ '.$what['plans'].' محصولی که فقط روی این سرور فروخته می‌شود';
        }
        if ($what['orders'] > 0) {
            $scopes['all'] = 'به‌علاوهٔ '.$what['orders'].' سفارش'.($what['plans'] > 0 ? ' و آن محصولات' : '')
                .' — '.number_format($what['revenue']).' تومان از سوابق فروش پاک می‌شود و برگشت‌پذیر نیست';
        }

        $fields = [
            Radio::make('scope')
                ->label('چه چیزهایی حذف شود')
                ->options($scopes)
                ->default('panel')
                ->required(),
        ];
        if ($what['active'] > 0) {
            $fields[] = Toggle::make('notify')
                ->label('به مشتریانی که سرویسشان حذف می‌شود پیام بده')
                ->helperText('هر مشتری یک پیام می‌گیرد؛ مشتریان نماینده از ربات خود نماینده.')
                ->default(true);
        }

        return $fields;
    }

    /** The bot's confirmation, as the modal's text. */
    private static function describe(Panel $panel): HtmlString
    {
        $what = PanelTeardown::preview($panel);
        $lines = ['سرویس‌های این سرور: '.$what['accounts'].' مورد ('.$what['active'].' فعال)'];
        if ($what['reseller'] > 0) {
            $lines[] = 'از این تعداد، سرویس مشتریان نماینده‌ها: '.$what['reseller'].' مورد';
        }

        if ($what['active'] === 0) {
            $lines[] = 'سرویس فعالی روی این سرور نیست. سرویس‌های منقضی از ربات پاک می‌شوند و روی خود سرور می‌مانند.';
            $money = PanelTeardown::inFlight($panel);
            array_push($lines, ...self::inFlightLines($money['services']));

            return self::html($lines);
        }

        $force = PanelTeardown::forcePreview($panel);
        $lines[] = 'سرویس‌های فعالی که حذف می‌شوند: '.$force['live'].' مورد، از '.$force['customers'].' مشتری';
        if ($force['reseller'] > 0) {
            $lines[] = 'از این‌ها، سرویس مشتریان نماینده‌ها: '.$force['reseller'].' مورد';
        }
        $lines[] = '';
        $lines[] = '⚠️ این سرور هنوز سرویس فعال دارد و سرویس‌ها منتقل نمی‌شوند:';
        $lines[] = '• سرویس‌ها از ربات و از «سرویس‌های من» مشتریان پاک می‌شوند و دیگر از ربات قابل تمدید، افزایش حجم، انتقال یا بازپرداخت نیستند.';
        $lines[] = '• روی خود سرور دست به چیزی زده نمی‌شود؛ کانفیگ‌ها تا وقتی سرور روشن است با همان حجم و انقضای روی پنل کار می‌کنند.';
        $lines[] = '• پولی به کسی برنمی‌گردد'.($force['reseller'] > 0 ? '، به اعتبار نماینده‌ها هم' : '').'.';
        array_push($lines, ...self::inFlightLines($force['inFlight']));

        return self::html($lines);
    }

    /** @return list<string> */
    private static function inFlightLines(int $services): array
    {
        return [
            ...($services > 0 ? ['• برای '.$services.' سرویس، سفارش پرداخت‌شده یا رسیدِ در انتظار بررسی هست؛ آن سفارش‌ها انجام نمی‌شوند و مبلغشان را باید دستی برگرداند.'] : []),
        ];
    }

    /** @param  list<string>  $lines */
    private static function html(array $lines): HtmlString
    {
        return new HtmlString(implode('<br>', array_map(fn (string $l): string => e($l), $lines)));
    }
}
