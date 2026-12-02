<?php

namespace Tests\Feature;

use App\Mail\UnTicketedConfirmationAlert;
use App\Models\Company;
use App\Models\ExchangeRate;
use App\Models\FlightBooking;
use App\Models\FlightSupplierCall;
use App\Services\Corporate\CompanyWallet;
use App\Services\Flights\FlightPlatformHold;
use App\Services\Flights\FlightSupplierControl;
use App\Services\Flights\SkylinkFareRefresh;
use App\Services\SkylinkFlightService;
use App\Support\FlightMarkup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A held fare whose token has expired is found again with a search, which can
 * outlast our time limit. SkyLink finishes it meanwhile, so asking again is
 * quick: before payment a page does that, after payment we ask once more.
 */
class SlowFareCheckTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_NGN = 900000;

    /** How many searches time out before one answers. */
    private int $timeouts = 0;

    /** What a search that answers adds to the price. */
    private int $rise = 0;

    private int $searches = 0;

    private int $pricings = 0;

    private int $checkouts = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.skylink.base_url' => 'https://247travels.test/api/',
            'services.skylink.email' => 'partner@example.test',
            'services.skylink.password' => 'secret',
            'services.skylink.search_cache_ttl' => 0,
            'services.seerbit.public_key' => 'test-public',
            'services.seerbit.secret_key' => 'test-secret',
        ]);
        FlightMarkup::forgetCachedConfiguration();
        ExchangeRate::query()->updateOrCreate(['currency' => 'USD'], ['rate' => 1500]);
        app(FlightSupplierControl::class)->enable('skylink', null);
        Mail::fake();
        $this->fakeSuppliers();
    }

    // ── Before payment ───────────────────────────────────────────────────

    public function test_a_slow_search_is_asked_again_and_goes_on_to_payment(): void
    {
        $booking = $this->atPayment();
        $this->timeouts = 2;

        $this->post(route('flights.payment.gateway.process'))->assertRedirect(route('flights.fare-check'));
        $this->get(route('flights.fare-check'))->assertOk()
            ->assertSee('Confirming your fare with the airline')
            ->assertSee('Nothing has been charged.')
            ->assertSee('action="'.route('flights.payment.gateway.process').'"', false);

        $this->post(route('flights.payment.gateway.process'))->assertRedirect(route('flights.fare-check'));
        $this->get(route('flights.fare-check'))->assertSee('Still checking');

        $this->post(route('flights.payment.gateway.process'))->assertRedirect('https://checkout.example.test/1');

        $this->assertSame('btk_fresh', $booking->fresh()->fare_source_code);
        $this->assertEquals($booking->total_price, $booking->fresh()->payment_amount);
        // The expired token was tried once, then only the fare that was found.
        $this->assertSame(2, $this->pricings);
        $this->assertNull(session('fareCheck'));
    }

    public function test_after_four_tries_the_customer_is_told_and_nothing_is_charged(): void
    {
        $booking = $this->atPayment();
        $this->timeouts = 99;

        foreach ([1, 2, 3] as $try) {
            $this->post(route('flights.payment.gateway.process'))->assertRedirect(route('flights.fare-check'));
        }
        $this->post(route('flights.payment.gateway.process'))
            ->assertRedirect(route('flights.payment.gateway'))
            ->assertSessionHasErrors(['error' => SkylinkFareRefresh::UNCONFIRMED]);

        $this->assertSame([4, 0], [$this->searches, $this->checkouts]);
        $this->assertSame('btk_original', $booking->fresh()->fare_source_code);
        // Only the last counts towards SkyLink's automatic cut-off.
        $this->assertSame(3, FlightSupplierCall::query()->where('call_type', 'search_retry')->count());
        $this->assertSame(1, FlightSupplierCall::query()->where('call_type', 'search')->where('success', false)->count());

        // Pressing Pay again starts a fresh set of tries.
        $this->post(route('flights.payment.gateway.process'))->assertRedirect(route('flights.fare-check'));
    }

    public function test_a_real_failure_is_not_retried(): void
    {
        $this->atPayment();
        $this->timeouts = -1;

        $this->post(route('flights.payment.gateway.process'))
            ->assertRedirect(route('flights.payment.gateway'))
            ->assertSessionHasErrors(['error' => SkylinkFareRefresh::UNCONFIRMED]);

        $this->assertSame(1, $this->searches);
    }

    public function test_a_price_rise_found_after_waiting_is_still_put_to_the_customer(): void
    {
        $booking = $this->atPayment();
        $this->timeouts = 1;
        $this->rise = 45000;
        $this->post(route('flights.payment.gateway.process'));

        $this->post(route('flights.payment.gateway.process'))->assertRedirect(route('flights.price-change'));

        // The customer takes a while, so the quoted token has expired too.
        $this->searches = 0;
        $this->post(route('flights.price-change.accept'))->assertRedirect(route('flights.fare-check'));
        $this->get(route('flights.fare-check'))->assertSee('action="'.route('flights.price-change.accept').'"', false);
        $this->post(route('flights.price-change.accept'))->assertRedirect(route('flights.payment.gateway'));

        $this->assertEqualsWithDelta((float) $booking->total_price + 45000, (float) $booking->fresh()->total_price, 10);
    }

    public function test_the_wallet_waits_too_and_is_debited_once(): void
    {
        $company = Company::create([
            'name' => 'Acme', 'cac_number' => 'RC902', 'contact_name' => 'Ada', 'contact_email' => 'ada@acme.test', 'status' => 'active',
        ]);
        app(CompanyWallet::class)->post($company, 'top_up', 2000000, 'seed:'.$company->id);
        $booker = $company->users()->create(['name' => 'Booker', 'email' => 'booker@acme.test', 'password' => 'correct-horse-42', 'role' => 'booker']);
        $this->post(route('business.login.store'), ['email' => $booker->email, 'password' => 'correct-horse-42']);
        $this->get(route('business.dashboard'))->assertOk();
        $booking = $this->atPayment(['company_id' => $company->id, 'company_user_id' => $booker->id]);
        $this->timeouts = 1;

        $this->post(route('flights.payment.wallet'))->assertRedirect(route('flights.fare-check'));
        $this->get(route('flights.fare-check'))->assertSee('action="'.route('flights.payment.wallet').'"', false);
        $this->assertEquals(2000000, (float) $company->fresh()->wallet_balance);

        $this->post(route('flights.payment.wallet'))->assertRedirect(route('flights.confirmation'));
        $this->assertEqualsWithDelta(2000000 - (float) $booking->total_price, (float) $company->fresh()->wallet_balance, 0.01);
    }

    public function test_the_waiting_page_has_nothing_to_do_without_a_check_or_after_a_refusal(): void
    {
        $this->get(route('flights.fare-check'))->assertRedirect(route('flights.payment.gateway'));

        $this->atPayment();
        $this->timeouts = 99;
        $this->post(route('flights.payment.gateway.process'));
        $this->travel(3)->minutes();
        $this->get(route('flights.fare-check'))->assertRedirect(route('flights.payment.gateway'));
    }

    public function test_a_deadline_that_passes_while_waiting_stops_it(): void
    {
        $booking = $this->atPayment();
        $this->timeouts = 99;
        $this->post(route('flights.payment.gateway.process'));
        $booking->fresh()->update(['tkt_time_limit' => now()->subMinute()]);

        $this->post(route('flights.payment.gateway.process'))
            ->assertRedirect(route('air.flight-s'))
            ->assertSessionHasErrors(['error' => FlightPlatformHold::PAY_LATER_EXPIRED]);
        $this->assertSame(1, $this->searches);
    }

    // ── After payment ────────────────────────────────────────────────────

    public function test_after_payment_a_slow_search_is_asked_once_more_then_reserved(): void
    {
        $booking = $this->paid();
        $this->timeouts = 1;

        $this->get(route('payments.seerbit.callback', ['paymentReference' => 'PAY-SLOW-1']))->assertRedirect(route('flights.confirmation'));

        $this->assertSame('confirmed', $booking->fresh()->booking_status);
        $this->assertSame(2, $this->searches);
        Mail::assertNotSent(UnTicketedConfirmationAlert::class);
    }

    public function test_after_payment_two_slow_searches_go_to_support(): void
    {
        $booking = $this->paid();
        $this->timeouts = 99;

        $this->get(route('payments.seerbit.callback', ['paymentReference' => 'PAY-SLOW-1']))->assertSessionHasErrors('error');

        $this->assertSame(['paid', 'failed'], [$booking->fresh()->payment_status, $booking->fresh()->booking_status]);
        $this->assertSame(2, $this->searches);
        Mail::assertSent(UnTicketedConfirmationAlert::class, 1);
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    private function atPayment(array $overrides = []): FlightBooking
    {
        $booking = $this->booking($overrides);
        session([
            'flightBookingDbId' => $booking->id,
            'bookingFlight' => ['flight' => $booking->flight_snapshot],
            'bookingContact' => ['email' => 'traveller@example.test', 'phone' => '8000000000', 'country_code' => '234'],
            'bookingPassengers' => $booking->passengers_snapshot,
        ]);

        return $booking;
    }

    private function paid(): FlightBooking
    {
        $booking = $this->booking();
        $booking->update([
            'payment_reference' => 'PAY-SLOW-1', 'payment_gateway' => 'seerbit', 'payment_flow' => 'skylink_reserve_full',
            'payment_amount' => $booking->total_price, 'payment_currency' => 'NGN',
        ]);
        session(['flightBookingDbId' => $booking->id]);

        return $booking;
    }

    private function booking(array $overrides = []): FlightBooking
    {
        $flight = FlightMarkup::apply(app(SkylinkFlightService::class)->mapSearchResult($this->offer('btk_original'), ['trip' => 'oneway', 'adults' => 1, 'childs' => 0, 'kids' => 0]), null);

        return FlightBooking::create(array_merge([
            'booking_ref' => 'TW-SLOW1', 'supplier' => 'skylink', 'unique_id' => '', 'fare_source_code' => 'btk_original', 'fare_type' => 'Public',
            'booking_status' => 'on_hold', 'payment_status' => 'pending', 'payment_method' => 'gateway',
            'hold_type' => FlightPlatformHold::PAY_LATER, 'tkt_time_limit' => now()->addHours(20),
            'currency' => 'NGN', 'total_price' => $flight['price'], 'flight_snapshot' => $flight,
            'passengers_snapshot' => [[
                'type' => 'ADT', 'title' => 'Mr', 'first_name' => 'Test', 'last_name' => 'Passenger',
                'gender' => 'M', 'dob' => '1990-01-01', 'nationality' => 'NG',
            ]],
            'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0,
            'contact_email' => 'traveller@example.test', 'contact_phone' => '8000000000', 'contact_country_code' => '234',
        ], $overrides))->fresh();
    }

    private function offer(string $token): array
    {
        $depart = now()->addDays(40);

        return [
            'price' => self::PRICE_NGN, 'actual_adult_base' => self::PRICE_NGN, 'currency' => 'NGN', 'booking_token' => $token,
            'baggage_allowance' => ['checked' => '1 PC', 'cabin' => '7 kg'],
            'segments' => [[[
                'img' => 'AT', 'flight_no' => 'AT576', 'airline' => 'Royal Air Maroc', 'class' => 'economy', 'class_letter' => 'O',
                'departure_code' => 'LOS', 'departure_time' => '07:15 pm', 'departure_date' => $depart->format('d-m-Y'),
                'arrival_code' => 'DXB', 'arrival_time' => '02:00 am', 'arrival_date' => $depart->copy()->addDay()->format('d-m-Y'),
                'duration_time' => '6h 45m', 'seg_duration' => '6h 45m', 'refundable' => 1,
            ]]],
        ];
    }

    private function search()
    {
        $this->searches++;

        return match (true) {
            $this->timeouts < 0 => Http::response(['success' => false, 'message' => 'Upstream error'], 502),
            $this->searches <= $this->timeouts => throw new ConnectionException('cURL error 28: Operation timed out after 20000 milliseconds'),
            default => Http::response(['success' => true, 'data' => ['flights' => [$this->offer('btk_found')]]]),
        };
    }

    private function fakeSuppliers(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/encrypt/keys') => Http::response(['data' => ['EncryptedSecKey' => ['encryptedKey' => 'k']]]),
                str_contains($url, '/payments/query/') => Http::response(['data' => ['payments' => [
                    'gatewayCode' => '00', 'gatewayMessage' => 'Successful', 'amount' => 5000000, 'currency' => 'NGN',
                ]]]),
                str_contains($url, '/api/v2/payments') => Http::response(['data' => ['payments' => ['redirectLink' => 'https://checkout.example.test/'.(++$this->checkouts)]]]),
                str_ends_with($url, '/api/login') => Http::response(['data' => ['access_token' => 'test-token', 'expires_in' => 900]]),
                str_ends_with($url, 'flights/search') => $this->search(),
                str_ends_with($url, 'flights/pricing') => ++$this->pricings && $request['booking_token'] !== 'btk_found'
                    ? Http::response(['success' => false, 'message' => 'Offer expired. Please search again.'], 400)
                    : Http::response(['success' => true, 'data' => [
                        'booking_token' => 'btk_fresh', 'verified' => true,
                        'original_price' => self::PRICE_NGN, 'verified_price' => self::PRICE_NGN + $this->rise, 'currency' => 'NGN',
                    ]]),
                str_ends_with($url, 'flights/reserve') => Http::response(['success' => true, 'data' => ['pnr' => 'SKY-PNR-9', 'status' => 'confirmed']]),
                default => Http::response(['success' => false, 'message' => 'not expected'], 500),
            };
        });
    }
}
