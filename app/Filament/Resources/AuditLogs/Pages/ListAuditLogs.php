<?php

namespace App\Filament\Resources\AuditLogs\Pages;

use App\Filament\Concerns\HasJirjirakHeader;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Support\AdminPageStats;
use Filament\Resources\Pages\ListRecords;

class ListAuditLogs extends ListRecords
{
    use HasJirjirakHeader;

    protected function headerTone(): string
    {
        return 'gray';
    }

    /** @return list<array{label: string, value: string, tone?: string}> */
    protected function headerStats(): array
    {
        return AdminPageStats::for('audit');
    }

    protected static string $resource = AuditLogResource::class;

    public function getSubheading(): ?string
    {
        return 'کارهای مدیریتی و رخدادهای مهم، به ترتیب زمان.';
    }
}
