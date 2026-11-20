<?php

namespace App\Filament\Resources\HomeDeals\Pages;

use App\Filament\Resources\HomeDeals\HomeDealResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditHomeDeal extends EditRecord
{
    protected static string $resource = HomeDealResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
