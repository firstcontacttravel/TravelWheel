<?php

namespace App\Filament\Resources\HomeDeals\Pages;

use App\Filament\Resources\HomeDeals\HomeDealResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListHomeDeals extends ListRecords
{
    protected static string $resource = HomeDealResource::class;

    public function getSubheading(): ?string
    {
        return 'The cards in the Deals section of the home page, in the order shown. Drag to reorder.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('viewHome')
                ->label('View home page')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('gray')
                ->url(fn (): string => route('home'), shouldOpenInNewTab: true),
            CreateAction::make()->label('Add a deal'),
        ];
    }
}
