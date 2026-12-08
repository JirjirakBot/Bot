<?php

namespace App\Filament\Reseller\Resources\Customers\Pages;

use App\Filament\Reseller\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\ListRecords;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;
}
