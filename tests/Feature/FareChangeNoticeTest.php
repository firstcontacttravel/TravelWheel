<?php

namespace Tests\Feature;

use App\Livewire\Pages\FlightBooking;
use App\Models\ExchangeRate;
use App\Services\Flights\FlightSupplierControl;
use App\Services\SkylinkFlightService;
use App\Support\FlightMarkup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The fare confirmed when a flight is picked can differ from the results
 * page. A rise is put to the customer before the form; a drop is mentioned.
 */
class FareChangeNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.skylink.base_url' => 'https://skylink.test/api/',
            'services.skylink.email' => 'partner@example.com',
            'services.skylink.password' => 'secret',
        ]);
        FlightMarkup::forgetCachedConfiguration();
        ExchangeRate::query()->updateOrCreate(['currency' => 'USD'], ['rate' => 1500]);
        app(FlightSupplierControl::class)->enable(SkylinkFlightService::KEY, null);
    }

    public function test_a_rise_is_caught_even_when_skylink_says_nothing_changed(): void
    {
        $shown = $this->pickFlight(verified: 847500);
        $change = session('fareChange');

        $this->assertSame($shown, $change['old']);
        $this->assertEqualsWithDelta(28500, $change['new'] - $change['old'], 0.01);

        $this->get(route('flights.booking'))->assertOk()
            ->assertSee('The fare has changed')
            ->assertSee(number_format($change['old'], 2))
            ->assertSee(number_format($change['new'], 2))
            ->assertSee('Back to results');

        // Asked once: a reload after deciding doesn't ask again.
        $this->get(route('flights.booking'))->assertOk()->assertDontSee('The fare has changed');
    }

    public function test_the_question_survives_the_forms_own_updates(): void
    {
        $this->pickFlight(verified: 847500);

        $page = Livewire::test(FlightBooking::class)->assertSee('The fare has changed');
        session()->forget('fareChange');
        $page->set('contactEmail', 'a@example.com')->assertSee('The fare has changed');
    }

    public function test_a_drop_is_mentioned_without_asking(): void
    {
        $this->pickFlight(verified: 809400);

        $this->get(route('flights.booking'))->assertOk()
            ->assertSee('the fare has dropped')
            ->assertDontSee('The fare has changed');
    }

    public function test_an_unchanged_fare_says_nothing(): void
    {
        $this->pickFlight(verified: 819000);

        $this->assertNull(session('fareChange'));
        $this->get(route('flights.booking'))->assertOk()
            ->assertDontSee('The fare has changed')
            ->assertDontSee('the fare has dropped');
    }

    public function test_the_search_limit_is_sent_and_can_be_turned_off(): void
    {
        Http::fake([
            '*/api/login' => Http::response($this->login()),
            '*/api/flights/search' => Http::response(['success' => true, 'data' => ['flights' => [], 'meta' => []]]),
        ]);
        $criteria = ['trip' => 'oneway', 'from' => 'LOS', 'to' => 'LHR', 'depart' => now()->addMonth()->format('d/m/Y'), 'adults' => 1];

        config(['services.skylink.search_limit' => 200]);
        app(SkylinkFlightService::class)->search($criteria);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), 'flights/search') && $request['limit'] === 200
            && $request->hasHeader('Accept-Encoding', 'gzip'));

        config(['services.skylink.search_limit' => 0]);
        app(SkylinkFlightService::class)->search($criteria);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), 'flights/search') && ! isset($request['limit']));
    }

    /** Picks a flight shown at a supplier fare of NGN 819,000. Returns the price on its card. */
    private function pickFlight(int $verified): float
    {
        $segment = [
            'from' => 'LOS', 'to' => 'LHR', 'fromCountry' => 'Nigeria', 'toCountry' => 'United Kingdom',
            'departDT' => now()->addMonth()->toIso8601String(), 'arriveDT' => now()->addMonth()->addHours(7)->toIso8601String(),
            'airline' => 'Virgin Atlantic', 'airlineCode' => 'VS', 'flightNo' => 'VS412', 'cabin' => 'Economy',
        ];
        $flight = FlightMarkup::apply([
            'fareSourceCode' => 'btk_shown', 'source' => 'skylink', 'price' => 546.0, 'baseFare' => 546.0, 'currency' => 'USD',
            'cabin' => 'Economy', 'directionInd' => 'oneway', 'segments' => [$segment], 'returnSegments' => [],
            'fareBreakdown' => [['passengerType' => 'ADT', 'qty' => 1, 'baseFare' => 546.0, 'totalFare' => 546.0]],
        ], null);

        Http::fake([
            '*/api/login' => Http::response($this->login()),
            '*/api/flights/pricing' => Http::response(['success' => true, 'data' => [
                'booking_token' => 'btk_fresh', 'verified' => true, 'price_changed' => false,
                'original_price' => 819000, 'verified_price' => $verified, 'currency' => 'NGN',
            ]]),
        ]);
        session([
            'searchParamsStore' => ['trip' => 'oneway', 'adults' => 1, 'childs' => 0, 'kids' => 0],
            'supplementResultsStore' => ['skylink' => [$flight]],
        ]);

        $this->post(route('flights.select'), ['fare_source_code' => 'btk_shown', 'source' => 'skylink'])
            ->assertRedirect(route('flights.booking'));

        return $flight['price'];
    }

    private function login(): array
    {
        return ['status' => 'success', 'data' => ['access_token' => 'test-token', 'expires_in' => 900]];
    }
}
