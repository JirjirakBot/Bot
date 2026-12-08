<?php

namespace App\Filament\Reseller\Resources\Transactions\Pages;

use App\Filament\Reseller\Resources\Transactions\TransactionResource;
use Filament\Resources\Pages\ListRecords;

class ListTransactions extends ListRecords
{
    protected static string $resource = TransactionResource::class;
}
