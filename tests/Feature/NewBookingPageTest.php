<?php

namespace Tests\Feature;

use App\Filament\Pages\BookFlight;
use App\Filament\Pages\BookGroundTransport;
use App\Filament\Pages\NewBooking;
use App\Models\CarHire;
use App\Models\Department;
use App\Models\StaffBooking;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class NewBookingPageTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->me = User::factory()->create(['department_id' => Department::where('slug', 'operations')->value('id')]);
        $this->actingAs($this->me);
    }

    private function carHire(float $amount, string $status, ?User $by = null, $at = null): StaffBooking
    {
        $hire = CarHire::create([
            'car_type' => 'Sedan', 'category' => 'standard', 'car_model' => 'Corolla', 'full_name' => 'Ada Obi',
            'email' => 'ada@example.com', 'phone_number' => '08000000000', 'passengers' => 1,
            'pickup_location' => 'Ikeja', 'dropoff_location' => 'Lekki', 'pickup_date' => now()->addDays(2)->format('Y-m-d'),
            'pickup_time' => '09:00', 'amount' => $amount, 'payment_option' => 'card', 'payment_reference' => 'CAR-'.Str::random(8),
            'payment_status' => $status, 'driver_assigned' => false,
        ]);

        $booking = StaffBooking::create([
            'bookable_type' => CarHire::class, 'bookable_id' => $hire->id, 'created_by' => ($by ?? $this->me)->id, 'pay_token' => Str::random(40),
        ]);
        if ($at) {
            $booking->forceFill(['created_at' => $at])->saveQuietly();
        }

        return $booking;
    }

    public function test_the_page_shows_where_bookings_stand_and_every_product(): void
    {
        $this->carHire(45000, 'pending');
        $this->carHire(30000, 'pending', User::factory()->create(['department_id' => $this->me->department_id]));
        $this->carHire(100000, 'successful');

        $page = Livewire::test(NewBooking::class);

        $this->assertSame(['awaiting' => ['count' => 2, 'value' => 75000.0], 'paid' => ['count' => 1, 'value' => 100000.0], 'runningOut' => 0, 'mine' => 2], $page->instance()->summary());

        $this->get(NewBooking::getUrl())
            ->assertOk()
            ->assertSeeInOrder(['Awaiting payment', '₦75,000 to collect', 'Paid this month', '₦100,000', 'Booked by you this month'])
            ->assertSeeInOrder(['Start a booking', 'Air travel', 'Flight', 'Ground travel', 'Car Hire', 'At the airport', 'Lounge', 'Shipping', 'Air Cargo'])
            ->assertSee(BookFlight::getUrl(), false)
            ->assertSee(BookGroundTransport::getUrl(['tab' => 'car']), false);
    }

    public function test_old_and_last_month_bookings_stay_out_of_this_months_figures(): void
    {
        $this->carHire(100000, 'successful', at: now()->subMonthNoOverflow()->startOfMonth()->addDay());
        $this->carHire(20000, 'pending', at: now()->subDays(90));

        $summary = Livewire::test(NewBooking::class)->instance()->summary();

        $this->assertSame(0, $summary['paid']['count']);
        $this->assertSame(0, $summary['awaiting']['count'], 'Beyond the 60 days the summary looks back');
    }

    public function test_the_list_filters_by_product_and_by_who_booked(): void
    {
        $mine = $this->carHire(45000, 'pending');
        $theirs = $this->carHire(30000, 'pending', User::factory()->create(['department_id' => $this->me->department_id]));

        Livewire::test(NewBooking::class)
            ->assertCanSeeTableRecords([$mine, $theirs])
            ->filterTable('mine', true)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->resetTableFilters()
            ->filterTable('product', \App\Models\LoungeBooking::class)
            ->assertCanNotSeeTableRecords([$mine, $theirs]);
    }

    public function test_an_empty_list_says_what_to_do(): void
    {
        $this->get(NewBooking::getUrl())->assertOk()->assertSee('No bookings yet')->assertSee('Choose a product above');
    }
}
