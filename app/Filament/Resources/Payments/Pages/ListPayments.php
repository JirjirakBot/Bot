<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Payment;
use App\Support\AdminPageStats;
use App\Support\AdminTabs;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListPayments extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'primary';
    }

    /** @return list<array{label: string, value: string, tone?: string}> */
    protected function headerStats(): array
    {
        return AdminPageStats::for('payments');
    }

    protected static string $resource = PaymentResource::class;

    public function getSubheading(): ?string
    {
        return 'پرداخت‌ها و رسیدها.';
    }

    /** The slices an operator comes for, one tap each, with their size on the tab. */
    public function getTabs(): array
    {
        return AdminTabs::make('payments', Payment::class, [
            'all' => ['همه', null],
            'review' => ['منتظر بررسی', fn (Builder $q) => $q->awaitingReview(), 'warning'],
            'confirmed' => ['تأییدشده', fn (Builder $q) => $q->where('status', 'confirmed'), 'success'],
            'failed' => ['ناموفق', fn (Builder $q) => $q->where('status', 'failed'), 'danger'],
            'expired' => ['منقضی', fn (Builder $q) => $q->where('status', 'expired'), 'gray'],
        ]);
    }
}
