<?php

namespace App\Filament\Resources\HomeDeals\Pages;

use App\Filament\Resources\HomeDeals\HomeDealResource;
use App\Models\HomeDeal;
use Filament\Resources\Pages\CreateRecord;

class CreateHomeDeal extends CreateRecord
{
    protected static string $resource = HomeDealResource::class;

    /** A new deal goes to the end of the row. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['sort_order'] = (int) HomeDeal::max('sort_order') + 1;
        $data['created_by'] = auth()->id();

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
