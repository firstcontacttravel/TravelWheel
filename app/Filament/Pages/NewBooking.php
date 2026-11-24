<?php

namespace App\Filament\Pages;

use App\Filament\Booking\StaffBookingActions;
use App\Models\StaffBooking;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Where the CEO, Finance and Operations book for a customer without going to
 * the website, and follow those bookings until they're paid: where things
 * stand, a product to start from, then every booking staff have made.
 */
class NewBooking extends Page implements HasTable
{
    use InteractsWithTable;

    /** How far back the summary looks: an unpaid booking older than this has long expired. */
    private const SUMMARY_DAYS = 60;

    protected string $view = 'filament.pages.new-booking';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPlusCircle;

    protected static ?int $navigationSort = -1;

    protected static ?string $navigationLabel = 'New Booking';

    protected static ?string $title = 'New Booking';

    public static function canAccess(): bool
    {
        return auth()->user()?->canBookForCustomers() ?? false;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Book for a customer, then send them a payment link or let Finance record how they paid.';
    }

    /**
     * Every product staff can book, grouped as the website groups them.
     *
     * @return array<string, list<array{label: string, note: string, icon: string, url: string}>>
     */
    public function products(): array
    {
        $groups = [
            'Air travel' => [
                ['label' => 'Flight', 'note' => 'Search airlines and hold a fare', 'icon' => 'heroicon-o-paper-airplane', 'url' => BookFlight::getUrl()],
                ['label' => 'Visa', 'note' => 'Start an application for the customer', 'icon' => 'heroicon-o-identification', 'url' => config('visa.enabled') ? BookVisa::getUrl() : null],
                ['label' => 'Travel Insurance', 'note' => 'Quote and cover a trip', 'icon' => 'heroicon-o-shield-check', 'url' => BookInsurance::getUrl()],
            ],
            'Ground travel' => [
                ['label' => 'Car Hire', 'note' => 'A car and driver by the hour or day', 'icon' => 'heroicon-o-truck', 'url' => BookGroundTransport::getUrl(['tab' => 'car'])],
                ['label' => "Pick up 'n' Drop off", 'note' => 'Rides between airports and cities', 'icon' => 'heroicon-o-map-pin', 'url' => BookGroundTransport::getUrl(['tab' => 'transfer'])],
            ],
            'At the airport' => [
                ['label' => 'Lounge', 'note' => 'Lounge access before a flight', 'icon' => 'heroicon-o-building-office', 'url' => BookLounge::getUrl()],
                ['label' => 'Protocol', 'note' => 'Meet and assist through the airport', 'icon' => 'heroicon-o-user-group', 'url' => BookProtocol::getUrl()],
                ['label' => 'Travel Assist', 'note' => 'Yellow Card and flight assistance', 'icon' => 'heroicon-o-lifebuoy', 'url' => BookTravelAssist::getUrl()],
            ],
            'Shipping' => [
                ['label' => 'Air Cargo', 'note' => 'Send documents and parcels', 'icon' => 'heroicon-o-cube', 'url' => BookAirCargo::getUrl()],
            ],
        ];

        return array_map(fn (array $products): array => array_values(array_filter($products, fn (array $product): bool => $product['url'] !== null)), $groups);
    }

    /** Where staff bookings stand: what's waiting for money, what's running out, what came in. */
    public function summary(): array
    {
        $bookings = StaffBooking::query()
            ->with('bookable')
            ->where('created_at', '>=', now()->subDays(self::SUMMARY_DAYS))
            ->get();

        $awaiting = $bookings->filter(fn (StaffBooking $booking): bool => $booking->isAwaitingPayment());
        $paidThisMonth = $bookings->filter(fn (StaffBooking $booking): bool => $booking->paymentState() === 'paid' && $booking->created_at->isCurrentMonth());
        $runningOut = $awaiting->filter(fn (StaffBooking $booking): bool => ($payBy = $booking->payBy()) !== null && $payBy->isFuture() && $payBy->lte(now()->addDay()));
        $mine = $bookings->filter(fn (StaffBooking $booking): bool => $booking->created_by === auth()->id() && $booking->created_at->isCurrentMonth());

        return [
            'awaiting' => ['count' => $awaiting->count(), 'value' => $this->sum($awaiting)],
            'paid' => ['count' => $paidThisMonth->count(), 'value' => $this->sum($paidThisMonth)],
            'runningOut' => $runningOut->count(),
            'mine' => $mine->count(),
        ];
    }

    private function sum(Collection $bookings): float
    {
        return (float) $bookings->sum(fn (StaffBooking $booking): float => (float) $booking->total());
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(StaffBooking::query()->with(['bookable', 'creator', 'recorder']))
            ->heading('Bookings')
            ->description('Every booking staff have made for a customer, newest first.')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reference')
                    ->state(fn (StaffBooking $record): ?string => $record->bookingReference())
                    ->copyable()
                    ->copyMessage('Reference copied')
                    ->weight('bold')
                    ->description(fn (StaffBooking $record): string => $record->productLabel()),
                TextColumn::make('customer')
                    ->state(fn (StaffBooking $record): ?string => $record->customerName())
                    ->description(fn (StaffBooking $record): ?string => $record->customerEmail()),
                TextColumn::make('amount')
                    ->state(fn (StaffBooking $record) => $record->total())
                    ->money('NGN')
                    ->alignEnd()
                    ->placeholder('Priced when finished'),
                TextColumn::make('payment')
                    ->state(fn (StaffBooking $record): string => ucfirst(str_replace('_', ' ', (string) $record->paymentState())))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Paid', 'Confirmed', 'Completed' => 'success',
                        'Cancelled', 'Failed', 'Expired' => 'danger',
                        'Billed with main fee' => 'info',
                        default => 'warning',
                    })
                    ->description(fn (StaffBooking $record): ?string => match (true) {
                        $record->recorded_at !== null => (StaffBooking::RECORDED_METHODS[$record->recorded_method] ?? $record->recorded_method).' recorded by '.$record->recorder?->name,
                        $record->isAwaitingPayment() && $record->payBy()?->isFuture() => 'Pay by '.$record->payBy()->timezone('Africa/Lagos')->format('j M, H:i'),
                        $record->link_sent_at !== null => 'Link sent '.$record->link_sent_at->diffForHumans(),
                        default => null,
                    }),
                TextColumn::make('creator.name')->label('Booked by'),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->since()
                    ->dateTimeTooltip('j M Y, H:i', 'Africa/Lagos')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('product')
                    ->label('Product')
                    ->options(collect(StaffBooking::PRODUCTS)->map(fn (array $product): string => $product['label'])->sort()->all())
                    ->query(fn (Builder $query, array $data): Builder => $data['value'] ? $query->where('bookable_type', $data['value']) : $query),
                SelectFilter::make('period')
                    ->label('Created')
                    ->options(['today' => 'Today', 'week' => 'Last 7 days', 'month' => 'This month', 'last_month' => 'Last month'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'today' => $query->where('created_at', '>=', today()),
                        'week' => $query->where('created_at', '>=', now()->subDays(7)),
                        'month' => $query->where('created_at', '>=', now()->startOfMonth()),
                        'last_month' => $query->whereBetween('created_at', [now()->subMonthNoOverflow()->startOfMonth(), now()->startOfMonth()]),
                        default => $query,
                    }),
                Filter::make('mine')
                    ->label('Only my bookings')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('created_by', auth()->id())),
            ])
            ->recordActions(StaffBookingActions::all())
            ->emptyStateIcon('heroicon-o-ticket')
            ->emptyStateHeading('No bookings yet')
            ->emptyStateDescription('Choose a product above to book for a customer. It will appear here until it is paid.');
    }
}
