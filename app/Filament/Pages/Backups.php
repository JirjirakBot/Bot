<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Services\DatabaseDumper;
use App\Services\SafeRestore;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UnitEnum;

/**
 * Super-admin full-database backup + restore. Backup streams a gzipped SQL dump;
 * restore uploads a .sql.gz and overwrites the whole database (destructive — typed confirmation).
 */
class Backups extends Page
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'gray';
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?string $navigationLabel = 'پشتیبان‌گیری';

    protected static string|UnitEnum|null $navigationGroup = 'زیرساخت و سامانه';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.pages.backups';

    public function getTitle(): string|Htmlable
    {
        return 'پشتیبان‌گیری و بازیابی';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'از کل پایگاه‌داده پشتیبان بگیرید یا از یک فایل پشتیبان بازیابی کنید.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')
                ->label('دانلود پشتیبان')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('primary')
                ->action(function () {
                    $stamp = now()->format('Ymd_His');
                    $path = storage_path("app/backups/full-{$stamp}.sql.gz");
                    (new DatabaseDumper)->dumpTo($path);

                    return response()->download($path, basename($path), [
                        'Content-Type' => 'application/gzip',
                    ])->deleteFileAfterSend(true);
                }),

            Action::make('restore')
                ->label('بازیابی از فایل')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('danger')
                ->modalHeading('بازیابی پایگاه‌داده')
                ->modalDescription('⚠️ کل پایگاه‌داده فعلی با محتوای فایل جایگزین می‌شود. این عملیات بازگشت‌ناپذیر است — ابتدا از وضعیت فعلی پشتیبان بگیرید.')
                ->modalSubmitActionLabel('بازیابی کن')
                ->schema([
                    FileUpload::make('dump')
                        ->label('فایل پشتیبان (.sql.gz)')
                        ->disk('local')
                        ->directory('restores')
                        ->acceptedFileTypes(['application/gzip', 'application/x-gzip', 'application/octet-stream'])
                        ->required(),
                    TextInput::make('confirm')
                        ->label('برای تأیید، عبارت RESTORE را وارد کنید')
                        ->required()
                        ->rule('in:RESTORE')
                        ->validationMessages(['in' => 'برای تأیید باید دقیقاً RESTORE را وارد کنید.']),
                ])
                ->action(function (array $data): void {
                    $path = Storage::disk('local')->path($data['dump']);
                    try {
                        $res = app(SafeRestore::class)->restore($path);
                        Notification::make()
                            ->title('بازیابی با موفقیت انجام شد')
                            ->body("{$res['statements']} دستور اجرا شد. یک پشتیبان پیش از بازیابی ذخیره شد.")
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()
                            ->title('خطا در بازیابی')
                            ->body(mb_substr($e->getMessage(), 0, 200))
                            ->danger()
                            ->send();
                    } finally {
                        @unlink($path);
                    }
                }),
        ];
    }
}
