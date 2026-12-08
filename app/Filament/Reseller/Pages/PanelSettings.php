<?php

namespace App\Filament\Reseller\Pages;

use App\Models\Reseller;
use App\Support\OutboundUrl;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Str;

class PanelSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static ?string $navigationLabel = 'اتصال API';

    protected static ?int $navigationSort = 90;

    protected string $view = 'filament.reseller.pages.panel-settings';

    /** The token in the clear — set only on the request that made it. */
    public string $token = '';

    public bool $hasToken = false;

    public string $apiBase = '';

    public bool $apiEnabled = false;

    public ?string $webhookUrl = null;

    public bool $hasWebhookSecret = false;

    /** The signing key, read fresh — shown so the reseller can verify our POSTs. */
    public function webhookSecret(): ?string
    {
        return Filament::auth()->user()->webhook_secret;
    }

    public function getTitle(): string
    {
        return 'اتصال API';
    }

    public function mount(): void
    {
        /** @var Reseller $r */
        $r = Filament::auth()->user();
        // Only a hash is kept, so the token is shown once: when it is made. A reseller who has one sees
        // that it exists and can make a new one; the first visit makes the first one, as before.
        $this->token = empty($r->panel_token) ? $r->issuePanelToken() : '';
        $this->hasToken = true;
        $this->apiBase = rtrim((string) config('services.telegram.webhook_base_url', config('app.url')), '/').'/api/reseller';
        $this->apiEnabled = (bool) $r->api_enabled;
        $this->webhookUrl = $r->webhook_url;
        // The secret itself is never shown again after it is set — only whether one exists.
        $this->hasWebhookSecret = ! empty($r->webhook_secret);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('webhook')
                ->label('تنظیم Webhook')
                ->icon('heroicon-o-bell-alert')
                ->color('gray')
                ->modalHeading('اعلان خودکار (Webhook)')
                ->modalDescription('آدرس شما پس از آماده شدن هر سرویس فراخوانی می‌شود، تا نیازی به بررسی مکرر نداشته باشید.')
                ->fillForm(fn () => ['webhook_url' => Filament::auth()->user()->webhook_url])
                ->schema([
                    TextInput::make('webhook_url')
                        ->label('آدرس Webhook')
                        ->url()
                        ->maxLength(255)
                        ->helperText('باید https باشد. برای خاموش کردن، خالی بگذارید.'),
                ])
                ->action(function (array $data): void {
                    /** @var Reseller $r */
                    $r = Filament::auth()->user();
                    $url = trim((string) ($data['webhook_url'] ?? ''));

                    // Posted to from inside our network, so it must be a PUBLIC https address: no
                    // localhost, no private or link-local ranges (resolved — OutboundUrl), no
                    // credentials in the URL. The helper text always said https; now it is enforced.
                    if ($url !== '') {
                        [$clean, $error] = OutboundUrl::normalise($url);
                        if ($error === null && ! str_starts_with((string) $clean, 'https://')) {
                            $error = 'آدرس Webhook باید با https شروع شود.';
                        }
                        if ($error !== null) {
                            Notification::make()->title($error)->danger()->send();

                            return;
                        }
                        $url = (string) $clean;
                    }

                    // A new secret is minted whenever a URL is set, and cleared when it is removed.
                    // Rotating it with the destination is deliberate: a secret that outlived the URL
                    // it was issued for would keep signing requests to an endpoint the reseller has
                    // already moved away from.
                    $r->forceFill([
                        'webhook_url' => $url !== '' ? $url : null,
                        'webhook_secret' => $url !== '' ? Str::random(48) : null,
                    ])->save();

                    $this->webhookUrl = $r->webhook_url;
                    $this->hasWebhookSecret = ! empty($r->webhook_secret);

                    Notification::make()
                        ->title($url !== '' ? 'Webhook ذخیره شد — کلید امضا در همین صفحه است' : 'Webhook خاموش شد')
                        ->success()
                        ->send();
                }),

            Action::make('regenerate')
                ->label('ساخت توکن جدید')
                ->icon('heroicon-o-arrow-path')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('ساخت توکن API جدید')
                ->modalDescription('با تغییر توکن، توکن قبلی از کار می‌افتد و باید در همه‌ی اتصال‌ها به‌روزرسانی شود.')
                ->modalSubmitActionLabel('بله، توکن جدید ساخته شود')
                ->action(function (): void {
                    /** @var Reseller $r */
                    $r = Filament::auth()->user();
                    $this->token = $r->issuePanelToken();
                    Notification::make()->title('توکن جدید ساخته شد')->success()->send();
                }),
        ];
    }
}
