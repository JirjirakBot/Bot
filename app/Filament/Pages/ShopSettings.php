<?php

namespace App\Filament\Pages;

use App\Bot\BotFactory;
use App\Filament\Concerns\ArmsTenantWebhook;
use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Schemas\ShopSettingsForm;
use App\Models\Tenant;
use App\Services\Provisioning\TenantProvisioner;
use App\Support\AdminPanelScope;
use App\Support\Switches;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;
use UnitEnum;

/**
 * «تنظیمات فروشگاه» — the one screen for the one shop of this install.
 *
 * A free-edition install hosts exactly one shop (plus its resellers' own sub-bots, which their
 * resellers manage from inside the bot), so there is no list of shops and no «new shop» button: the
 * first shop is made by `php artisan bot:create-shop` at install time, and this page edits it —
 * bot token and webhook, name, admins, branding and every switch.
 *
 * The actions here answer the questions asked when the bot seems broken: is it reachable, does
 * Telegram have anything queued for it, will a message sent right now arrive.
 *
 * ── Two JSON columns, and why saving has to patch them ──────────────────────────────────────
 *
 * `branding` and `switches` each hold far more than this form shows. Filament state is
 * per-declared-component, so `$data['branding']` arrives holding only the keys the form drew — and
 * `fill()` writes an ATTRIBUTE, not a patch. Saving therefore replaced each whole column with the
 * handful of keys on screen and silently deleted the rest. For branding that meant losing
 * `admin_ids` — so the shop's admins stopped being admins, and if the `bot` master switch was off as
 * well, nobody could turn it back on. mutateFormDataBeforeSave merges both columns over what is
 * stored, which is what makes this screen a form rather than a replacement.
 */
class ShopSettings extends Page
{
    use ArmsTenantWebhook;
    use HasJirjirakHeader;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'تنظیمات فروشگاه';

    protected static string|UnitEnum|null $navigationGroup = 'زیرساخت و سامانه';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'shop-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The shop being edited (null on an install that has no shop yet). */
    protected ?Tenant $record = null;

    /** The token/secret as they were BEFORE this save, captured so afterSave can see what changed. */
    private ?string $tokenBeforeSave = null;

    private ?string $secretBeforeSave = null;

    protected function headerTone(): string
    {
        return 'sky';
    }

    public function getTitle(): string|Htmlable
    {
        return 'تنظیمات فروشگاه';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->getRecord() === null
            ? 'این نصب هنوز فروشگاهی ندارد.'
            : 'ربات، ادمین‌ها، ظاهر و کلیدهای فروشگاه شما — یک‌جا.';
    }

    /** The one shop of this install. */
    public function getRecord(): ?Tenant
    {
        return $this->record ??= Tenant::root();
    }

    public function mount(): void
    {
        $record = $this->getRecord();

        if ($record !== null) {
            $this->form->fill($this->mutateFormDataBeforeFill($record->attributesToArray()));
        }
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->model($this->getRecord() ?? Tenant::class)
            ->operation('edit')
            ->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        return ShopSettingsForm::configure($schema);
    }

    public function content(Schema $schema): Schema
    {
        if ($this->getRecord() === null) {
            return $schema->components([
                Section::make('هنوز فروشگاهی ساخته نشده')
                    ->description('فروشگاه این نصب را یک‌بار از ترمینال سرور بسازید: php artisan bot:create-shop — سپس همین صفحه را دوباره باز کنید.')
                    ->icon('heroicon-o-building-storefront'),
            ]);
        }

        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label('ذخیره تنظیمات')
                            ->submit('save')
                            ->keyBindings(['mod+s']),
                    ])->key('form-actions'),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        if ($this->getRecord() === null) {
            return [];
        }

        return [
            Action::make('health')
                ->label('بررسی سلامت ربات')
                ->icon('heroicon-o-heart')
                ->color('info')
                ->action(fn () => $this->reportHealth()),

            // Re-arming is useful with nothing changed too: the public URL moves whenever the tunnel
            // or the domain is changed, and the webhook then points at an address that no longer
            // exists. This is the one-tap version of `php artisan bot:set-webhook {slug}`.
            Action::make('armWebhook')
                ->label('اتصال مجدد وبهوک')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(fn () => $this->armWebhookFor($this->getRecord())),

            ActionGroup::make([
                Action::make('wake')
                    ->label('روشن‌کردن ربات')
                    ->icon('heroicon-o-bolt')
                    ->color('success')
                    ->visible(fn (): bool => ! $this->getRecord()->switch('bot', true))
                    ->requiresConfirmation()
                    ->modalDescription('کلید اصلی ربات روشن می‌شود و فروشگاه دوباره به مشتری‌ها پاسخ می‌دهد.')
                    ->action(fn () => $this->wake()),

                Action::make('testMessage')
                    ->label('ارسال پیام آزمایشی')
                    ->icon('heroicon-o-paper-airplane')
                    ->schema([
                        TextInput::make('chat_id')
                            ->label('شناسهٔ عددی گیرنده')
                            ->helperText('پیش‌فرض، اولین ادمین ثبت‌شدهٔ فروشگاه است. گیرنده باید حداقل یک بار ربات را استارت کرده باشد.')
                            ->numeric()
                            ->required()
                            ->default(fn (): ?int => ($this->getRecord()->branding['admin_ids'][0] ?? null) !== null
                                ? (int) $this->getRecord()->branding['admin_ids'][0]
                                : null),
                        Textarea::make('text')
                            ->label('متن پیام')
                            ->required()
                            ->rows(3)
                            ->default('🧪 پیام آزمایشی از پنل مدیریت — این ربات به‌درستی متصل است.'),
                    ])
                    ->action(fn (array $data) => $this->sendTest((int) $data['chat_id'], (string) $data['text'])),

                Action::make('openMiniApp')
                    ->label('باز کردن مینی‌اپ')
                    ->icon('heroicon-o-device-phone-mobile')
                    ->url(fn (): ?string => self::miniAppUrl($this->getRecord()->slug))
                    ->openUrlInNewTab()
                    ->visible(fn (): bool => self::miniAppUrl($this->getRecord()->slug) !== null),
            ])
                ->label('ابزارها')
                ->icon('heroicon-o-wrench-screwdriver')
                ->button(),
        ];
    }

    private static function miniAppUrl(?string $slug): ?string
    {
        $base = rtrim((string) config('services.telegram.webhook_base_url'), '/');

        return ($base !== '' && $slug) ? $base.'/app/'.$slug : null;
    }

    /**
     * Ask Telegram what it thinks of this bot, and say so.
     *
     * `getWebhookInfo` is the answer to «the bot is not responding», and it is not guessable from
     * anything stored here: it reports the URL Telegram is actually delivering to, how many updates
     * are backed up behind a failing endpoint, and the last delivery error in Telegram's own words.
     * A queue of thousands with a connection error is a tunnel that is down; a queue of zero with a
     * different URL is a webhook pointed at somebody else's server.
     */
    private function reportHealth(): void
    {
        $tenant = $this->getRecord();

        if (blank($tenant->bot_token)) {
            Notification::make()->warning()
                ->title('توکن ربات ثبت نشده است')
                ->body('تا وقتی توکنی نباشد، چیزی برای بررسی وجود ندارد.')
                ->send();

            return;
        }

        try {
            $bot = BotFactory::make($tenant->bot_token, $tenant);
            $me = $bot->getMe();
            $hook = $bot->getWebhookInfo();
        } catch (Throwable $e) {
            Notification::make()->danger()
                ->title('تلگرام پاسخ نداد')
                ->body(mb_substr($e->getMessage(), 0, 300))
                ->persistent()
                ->send();

            return;
        }

        $expected = rtrim((string) config('services.telegram.webhook_base_url'), '/').'/bot/webhook/'.$tenant->webhook_secret;
        $actual = (string) ($hook->url ?? '');
        $pending = (int) ($hook->pending_update_count ?? 0);
        $lastError = trim((string) ($hook->last_error_message ?? ''));

        $lines = [
            '🤖 ربات: @'.($me->username ?? '—'),
            '🔗 وبهوک: '.($actual !== '' ? $actual : '— تنظیم نشده'),
            '📥 در صف: '.number_format($pending),
        ];
        if ($lastError !== '') {
            $lines[] = '⚠️ آخرین خطای تلگرام: '.$lastError;
        }
        if ($actual !== '' && $actual !== $expected) {
            $lines[] = '❗ آدرس وبهوک با آدرس این سرور یکی نیست — «اتصال مجدد وبهوک» را بزنید.';
        }

        // Anything a shop's owner would call broken gets a persistent, loud notification; a healthy
        // bot gets a quiet one that disappears on its own.
        $unhealthy = $actual === '' || $lastError !== '' || $pending > 100 || ($actual !== '' && $actual !== $expected);

        $notification = Notification::make()
            ->title($unhealthy ? 'ربات مشکل دارد' : 'ربات سالم است')
            ->body(implode("\n", $lines));

        $unhealthy
            ? $notification->warning()->persistent()->send()
            : $notification->success()->send();

        // The username is authoritative here and cheap to keep — it drifts whenever the owner renames
        // their bot, and every deep link in the shop is built from it.
        if (($me->username ?? null) && $me->username !== $tenant->bot_username) {
            $tenant->update(['bot_username' => $me->username]);
            $this->data['bot_username'] = $me->username;
        }

        // And the DISPLAY name, which this call has always carried and nobody stored: it is what the
        // shop is called in front of its own customers — «🛍 EXAMPLE SHOP».
        $display = trim((string) ($me->first_name ?? ''));

        if ($display !== '' && $display !== ($tenant->branding['bot_name'] ?? null)) {
            $tenant->update(['branding' => array_merge($tenant->branding ?? [], ['bot_name' => $display])]);
        }
    }

    /**
     * The shop's switches as the form has to hold them: every toggle it draws, with the DEFAULT
     * where the shop has never set one.
     *
     * A switch that ships on has no key in the column until somebody changes it. Handed to the form
     * as it is stored, each of those arrived at its toggle as «off» — and the first save wrote that
     * down: renewals, card-to-card, the crons, every notice. Once an operator opened one
     * shop to change a single setting and switched nineteen of its features off without touching
     * them.
     *
     * @param  array<string,mixed>  $stored
     * @return array<string,mixed>
     */
    private function switchesForForm(array $stored): array
    {
        foreach (array_keys($this->form->getFlatFields(withHidden: true)) as $path) {
            if (! str_starts_with((string) $path, 'switches.')) {
                continue;
            }
            $key = substr((string) $path, strlen('switches.'));
            if (! array_key_exists($key, $stored)) {
                $stored[$key] = Switches::defaultFor($key);
            }
        }

        return $stored;
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['switches'] = $this->switchesForForm(is_array($data['switches'] ?? null) ? $data['switches'] : []);

        return $data;
    }

    private function wake(): void
    {
        $tenant = $this->getRecord();
        $tenant->update(['switches' => array_merge($tenant->switches ?? [], ['bot' => true])]);
        // The stored column is sparse — see switchesForForm().
        $this->data['switches'] = $this->switchesForForm($tenant->switches ?? []);

        Notification::make()->success()
            ->title('ربات روشن شد')
            ->body('فروشگاه دوباره به مشتری‌ها پاسخ می‌دهد.')
            ->send();
    }

    private function sendTest(int $chatId, string $text): void
    {
        $tenant = $this->getRecord();

        if (blank($tenant->bot_token)) {
            Notification::make()->warning()->title('توکن ربات ثبت نشده است')->send();

            return;
        }

        try {
            BotFactory::make($tenant->bot_token, $tenant)->sendMessage(text: $text, chat_id: $chatId);
        } catch (Throwable $e) {
            Notification::make()->danger()
                ->title('ارسال ناموفق بود')
                // Telegram's own wording is the useful part: «chat not found» means the recipient has
                // never started this bot, which is a different problem from a bad token.
                ->body(mb_substr($e->getMessage(), 0, 300))
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->success()->title('پیام آزمایشی ارسال شد')->send();
    }

    /**
     * Merge the JSON columns instead of replacing them — see the class docblock.
     *
     * Both are patched the same way and for the same reason. `switches` is the less obvious of the
     * two only because the form draws every switch it knows about; a key this build has never heard
     * of — an older release's, or one a future release adds — would still be dropped without this.
     *
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        // A switch the shop never set stays unset while the form agrees with its default. Written
        // down, «on because it is the default» becomes «on because somebody chose it» — and the day
        // the form gets a state wrong, it becomes «off» for a shop that never touched it.
        if (is_array($data['switches'] ?? null)) {
            $stored = $this->getRecord()->switches ?? [];
            foreach ($data['switches'] as $key => $value) {
                if (! array_key_exists($key, $stored) && (bool) $value === Switches::defaultFor((string) $key)) {
                    unset($data['switches'][$key]);
                }
            }
        }

        foreach (['branding', 'switches'] as $column) {
            if (is_array($data[$column] ?? null)) {
                $data[$column] = array_replace($this->getRecord()->{$column} ?? [], $data[$column]);
            }
        }

        // An admin taken off the list here loses their scope, exemptions and the panels they were
        // limited to (AdminPanelScope), as they do in the bot's «ادمین‌ها» screen: re-added later, they
        // would otherwise come back under limits nobody set for them this time.
        if (is_array($data['branding']['admin_ids'] ?? null)) {
            $kept = array_map('strval', $data['branding']['admin_ids']);
            foreach (['admin_scopes', 'admin_exemptions', AdminPanelScope::KEY] as $perAdmin) {
                if (! is_array($data['branding'][$perAdmin] ?? null)) {
                    continue;
                }
                $data['branding'][$perAdmin] = array_filter(
                    $data['branding'][$perAdmin],
                    fn ($entry, $id): bool => in_array((string) $id, $kept, true),
                    ARRAY_FILTER_USE_BOTH,
                );
                if ($data['branding'][$perAdmin] === []) {
                    unset($data['branding'][$perAdmin]);
                }
            }
        }

        return $data;
    }

    public function save(): void
    {
        $record = $this->getRecord();
        if ($record === null) {
            return;
        }

        $data = $this->mutateFormDataBeforeSave($this->form->getState());

        $this->beforeSave();

        $record->update($data);

        $this->afterSave();

        Notification::make()->success()->title('تنظیمات ذخیره شد')->send();
    }

    /** Runs before the record is written, so these are the outgoing values. */
    protected function beforeSave(): void
    {
        $this->tokenBeforeSave = (string) $this->getRecord()->bot_token;
        $this->secretBeforeSave = (string) $this->getRecord()->webhook_secret;
    }

    /**
     * Changing the shop's bot token or webhook secret here used to leave it unreachable: the new bot
     * had no webhook, and — worse — the REPLACED bot kept its own webhook pointed at the same secret,
     * so it went on serving the shop's customers in the new bot's place.
     */
    protected function afterSave(): void
    {
        $tenant = $this->getRecord()->refresh();

        $tokenChanged = $this->tokenBeforeSave !== (string) $tenant->bot_token;

        if (! $tokenChanged && $this->secretBeforeSave === (string) $tenant->webhook_secret) {
            return; // nothing about the bot's connection moved
        }

        if ($tokenChanged && $this->tokenBeforeSave !== '') {
            app(TenantProvisioner::class)->disarmBot($this->tokenBeforeSave);
        }

        $this->armWebhookFor($tenant);
    }
}
