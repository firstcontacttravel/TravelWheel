<?php

namespace Tests\Feature;

use App\Http\Controllers\FlightBookingController;
use App\Mail\UnTicketedConfirmationAlert;
use App\Models\ExchangeRate;
use App\Models\FlightBooking;
use App\Services\Flights\FlightPlatformHold;
use App\Services\Flights\FlightSupplierControl;
use App\Services\Flights\SkylinkFareRefresh;
use App\Services\SkylinkFlightService;
use App\Support\FareConditions;
use App\Support\FlightMarkup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * When a SkyLink token has expired, the fare is found again with a fresh
 * search. It has to be the fare the customer chose: the same flight is sold
 * at several, and the cheapest often has fewer bags or no refund.
 */
class HeldFareMatchTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_NGN = 900000;

    /** What the customer chose: refundable, changeable, two bags. */
    private const FLEX = ['checked' => '2 PC', 'cabin' => '7 kg', 'refundable' => true, 'changeable' => true, 'brand' => 'Economy Flex'];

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
    }

    // ── Which fares count as the same ────────────────────────────────────

    #[DataProvider('offers')]
    public function test_which_offers_are_the_fare_the_customer_chose(array $change, bool $same): void
    {
        $this->assertSame($same, FareConditions::same($this->flight(self::FLEX), $this->flight(array_merge(self::FLEX, $change))));
    }

    public static function offers(): array
    {
        return [
            'identical' => [[], true],
            'worded by another source' => [['checked' => '2P', 'cabin' => 'Upto 7Kg', 'brand' => 'ECO FLEX'], true],
            'no brand given' => [['brand' => null], true],
            'another brand' => [['brand' => 'Economy Light'], false],
            'fewer bags' => [['checked' => '1 PC'], false],
            'no bags' => [['checked' => null], false],
            'more bags' => [['checked' => '3 PC'], false],
            'heavier cabin bag' => [['cabin' => '8 KG'], false],
            'bags by weight' => [['checked' => '23 KG'], false],
            'fewer bags on one leg' => [['leg_checked' => '1 PC'], false],
            'not refundable' => [['refundable' => false], false],
            'refund unknown' => [['refundable' => null], false],
            'no changes' => [['changeable' => false], false],
            'changes unknown' => [['changeable' => null], false],
        ];
    }

    public function test_a_booking_saved_before_rules_and_brands_were_kept_still_finds_its_fare(): void
    {
        $held = $this->flight(array_merge(self::FLEX, ['changeable' => null]));
        unset($held['fareBrand']);

        $this->assertTrue(FareConditions::same($held, $this->flight(self::FLEX)));
        $this->assertFalse(FareConditions::same($held, $this->flight(array_merge(self::FLEX, ['changeable' => false]))));
    }

    // ── Finding the fare again ───────────────────────────────────────────

    public function test_a_cheaper_lesser_fare_on_the_same_flight_is_passed_over(): void
    {
        $this->fakeSkylink([
            $this->offer('btk_light', ['checked' => '1 PC', 'refundable' => false, 'brand' => 'Economy Light'], self::PRICE_NGN - 200000),
            $this->offer('btk_flex_dear', [], self::PRICE_NGN + 5000),
            $this->offer('btk_flex', ['checked' => '2P', 'cabin' => 'Upto 7Kg'], self::PRICE_NGN),
        ]);

        $result = app(FlightPlatformHold::class)->reconfirm($this->booking());

        $this->assertTrue($result['ok']);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'flights/pricing') && $request['booking_token'] === 'btk_flex');
    }

    public function test_paying_stops_uncharged_when_only_a_lesser_fare_is_left(): void
    {
        $booking = $this->booking();
        session([
            'flightBookingDbId' => $booking->id,
            'bookingFlight' => ['flight' => $booking->flight_snapshot],
            'bookingContact' => ['email' => 'traveller@example.test', 'phone' => '8000000000', 'country_code' => '234'],
            'bookingPassengers' => $booking->passengers_snapshot,
        ]);
        $this->fakeSkylink([$this->lesserOffer()], expiredTokens: ['btk_original']);

        $this->post(route('flights.payment.gateway.process'))
            ->assertRedirect(route('air.flight-s'))
            ->assertSessionHas('fareUnavailable', ['message' => SkylinkFareRefresh::UNAVAILABLE, 'alternate' => null]);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/v2/payments'));
        $this->assertSame('btk_original', $booking->fresh()->fare_source_code);
        $this->assertEquals($booking->total_price, $booking->fresh()->total_price);
    }

    public function test_after_payment_a_lesser_fare_is_never_reserved(): void
    {
        $booking = $this->booking();
        $booking->update([
            'payment_reference' => 'PAY-MATCH-1',
            'payment_gateway' => 'seerbit',
            'payment_flow' => 'skylink_reserve_full',
            'payment_amount' => $booking->total_price,
            'payment_currency' => 'NGN',
        ]);
        session(['flightBookingDbId' => $booking->id]);
        $this->fakeSkylink([$this->lesserOffer()], expiredTokens: ['btk_original']);

        $this->get(route('payments.seerbit.callback', ['paymentReference' => 'PAY-MATCH-1']))
            ->assertRedirect(route('flights.payment.gateway'))
            ->assertSessionHasErrors('error');

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'flights/reserve'));
        $this->assertSame('paid', $booking->fresh()->payment_status);
        $this->assertSame('failed', $booking->fresh()->booking_status);
        Mail::assertSent(UnTicketedConfirmationAlert::class);
    }

    public function test_travelflex_refuses_a_lesser_fare_before_and_after_payment(): void
    {
        $booking = $this->booking(['hold_type' => null, 'booking_status' => 'awaiting_deposit']);
        $this->fakeSkylink([$this->lesserOffer()]);

        $result = app(FlightPlatformHold::class)->reconfirm($booking);
        $this->assertSame('fare_differs', $result['reason']);
        $this->assertSame(FlightPlatformHold::UNAVAILABLE, $result['message']);

        $reserve = new \ReflectionMethod(FlightBookingController::class, '_reservePlatformHeldBooking');
        $this->assertStringContainsString('Both payments were received', $reserve->invoke(app(FlightBookingController::class), $booking));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'flights/reserve'));
        $this->assertSame('failed', $booking->fresh()->booking_status);
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    private function booking(array $overrides = []): FlightBooking
    {
        $flight = FlightMarkup::apply($this->flight(self::FLEX), null);

        return FlightBooking::create(array_merge([
            'booking_ref' => 'TW-MATCH1',
            'supplier' => 'skylink',
            'unique_id' => '',
            'fare_source_code' => 'btk_original',
            'fare_type' => 'Public',
            'booking_status' => 'on_hold',
            'payment_status' => 'pending',
            'payment_method' => 'gateway',
            'hold_type' => FlightPlatformHold::PAY_LATER,
            'tkt_time_limit' => now()->addHours(20),
            'currency' => 'NGN',
            'total_price' => $flight['price'],
            'flight_snapshot' => $flight,
            'passengers_snapshot' => [[
                'type' => 'ADT', 'title' => 'Mr', 'first_name' => 'Test', 'last_name' => 'Passenger',
                'gender' => 'M', 'dob' => '1990-01-01', 'nationality' => 'NG',
            ]],
            'adult_count' => 1,
            'child_count' => 0,
            'infant_count' => 0,
            'contact_email' => 'traveller@example.test',
            'contact_phone' => '8000000000',
            'contact_country_code' => '234',
        ], $overrides))->fresh();
    }

    private function flight(array $conditions): array
    {
        return app(SkylinkFlightService::class)->mapSearchResult(
            $this->offer('btk_original', $conditions),
            ['trip' => 'oneway', 'adults' => 1, 'childs' => 0, 'kids' => 0],
        );
    }

    private function lesserOffer(): array
    {
        return $this->offer('btk_light', ['checked' => '1 PC', 'refundable' => false, 'brand' => 'Economy Light'], self::PRICE_NGN - 200000);
    }

    /** One connecting flight at a given fare, in SkyLink's shape since 2026-12. */
    private function offer(string $token, array $conditions = [], int $priceNgn = self::PRICE_NGN): array
    {
        $fare = array_merge(self::FLEX, $conditions);
        $depart = now()->addDays(40);
        $leg = fn (string $number, string $from, string $to, string $time, ?string $checked): array => [
            'img' => 'KQ', 'flight_no' => $number, 'airline' => 'Kenya Airways', 'class' => 'economy', 'class_letter' => 'Q',
            'departure_code' => $from, 'departure_time' => $time, 'departure_date' => $depart->format('d-m-Y'),
            'arrival_code' => $to, 'arrival_time' => '11:30 pm', 'arrival_date' => $depart->format('d-m-Y'),
            'duration_time' => '12h', 'seg_duration' => '5h',
            'baggage' => $checked, 'cabin_baggage' => $fare['cabin'], 'refundable' => $fare['refundable'],
        ];

        return [
            'price' => $priceNgn,
            'actual_adult_base' => $priceNgn,
            'currency' => 'NGN',
            'booking_token' => $token,
            'baggage_allowance' => ['checked' => $fare['checked'], 'cabin' => $fare['cabin']],
            'fare_rules' => [
                'refundable' => $fare['refundable'],
                'changeable' => $fare['changeable'],
                'cancel_penalty' => ['allowed' => $fare['refundable'], 'amount' => null, 'currency' => null],
                'change_penalty' => ['allowed' => $fare['changeable'], 'amount' => null, 'currency' => null],
                'branded_fare' => $fare['brand'],
            ],
            'segments' => [[
                $leg('KQ535', 'LOS', 'NBO', '10:40 am', $fare['checked']),
                $leg('KQ100', 'NBO', 'LHR', '06:10 pm', $fare['leg_checked'] ?? $fare['checked']),
            ]],
        ];
    }

    private function fakeSkylink(array $offers, array $expiredTokens = []): void
    {
        Http::fake(function (Request $request) use ($offers, $expiredTokens) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/encrypt/keys') => Http::response(['data' => ['EncryptedSecKey' => ['encryptedKey' => 'k']]]),
                str_contains($url, '/payments/query/') => Http::response(['data' => ['payments' => [
                    'gatewayCode' => '00', 'gatewayMessage' => 'Successful', 'amount' => 5000000, 'currency' => 'NGN',
                ]]]),
                str_ends_with($url, '/api/login') => Http::response(['data' => ['access_token' => 'test-token', 'expires_in' => 900]]),
                str_ends_with($url, 'flights/search') => Http::response(['success' => true, 'data' => ['flights' => $offers]]),
                str_ends_with($url, 'flights/pricing') => in_array($request['booking_token'], $expiredTokens, true)
                    ? Http::response(['success' => false, 'message' => 'Offer expired. Please search again.'], 400)
                    : Http::response(['success' => true, 'data' => [
                        'booking_token' => 'btk_fresh', 'verified' => true,
                        'original_price' => self::PRICE_NGN, 'verified_price' => self::PRICE_NGN, 'currency' => 'NGN',
                    ]]),
                default => Http::response(['success' => false, 'message' => 'not expected'], 500),
            };
        });
    }
}
