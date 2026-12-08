<?php

namespace App\Filament\Store\Resources\Payments\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Store\Resources\Payments\PaymentResource;
use App\Models\Payment;
use App\Support\AdminTabs;
use App\Support\StorePageStats;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListPayments extends ListRecords
{
    use HasJirjirakHeader;

    protected static string $resource = PaymentResource::class;

    protected function headerTone(): string
    {
        return 'primary';
    }

    /** This shop's own figures (StorePageStats scopes every query and its cache to the shop). */
    protected function headerStats(): array
    {
        return StorePageStats::for('payments', static::getResource()::shopKey());
    }

    public function getSubheading(): ?string
    {
        return 'پرداخت‌ها و رسیدهای مشتریان؛ تأیید و رد رسید در خود ربات انجام می‌شود.';
    }

    /** The slices a seller comes for, one tap each; every count is this shop's alone. */
    public function getTabs(): array
    {
        return AdminTabs::make('payments', Payment::class, [
            'all' => ['همه', null],
            'review' => ['منتظر بررسی', fn (Builder $q) => $q->awaitingReview(), 'warning'],
            'confirmed' => ['تأییدشده', fn (Builder $q) => $q->where('status', 'confirmed'), 'success'],
            'failed' => ['ناموفق', fn (Builder $q) => $q->where('status', 'failed'), 'danger'],
        ], static::getResource()::shopKey());
    }
}
