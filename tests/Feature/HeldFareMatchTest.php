<?php

namespace Tests\Feature;

use App\Http\Controllers\FlightBookingController;
use App\Mail\UnTicketedConfirmationAlert;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\ExchangeRate;
use App\Models\FlightBooking;
use App\Services\Corporate\CompanyWallet;
use App\Services\Flights\FlightPlatformHold;
use App\Services\Flights\FlightSupplierControl;
use App\Services\Flights\SkylinkFareRefresh;
use App\Services\SkylinkFlightService;
use App\Support\FareConditions;
use App\Support\FlightMarkup;
use App\Support\FlightMatch;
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

    /** Added to every price quoted from now on. */
    private int $priceRise = 0;

    private int $lastPrice = self::PRICE_NGN;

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

    // ── Offering the other fare, before payment ──────────────────────────

    public function test_both_fares_are_shown_and_nothing_is_charged(): void
    {
        $booking = $this->atPayment();
        $this->fakeSkylink([$this->lesserOffer()], expiredTokens: ['btk_original']);

        $this->post(route('flights.payment.gateway.process'))->assertRedirect(route('flights.price-change'));

        $this->get(route('flights.price-change'))->assertOk()
            ->assertSee('Your fare is no longer available')
            ->assertSeeInOrder(['Fare type', 'Economy Flex', 'Economy Light'])
            ->assertSeeInOrder(['Checked bags', '2 pieces', '1 piece', 'Less than your fare'])
            ->assertSeeInOrder(['Refunds', 'Allowed', 'Not allowed', 'Less than your fare'])
            ->assertSee('Continue with this fare')
            ->assertSee('Going back keeps your saved booking');

        $this->assertNothingChanged($booking);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/v2/payments'));
    }

    public function test_agreeing_moves_the_booking_to_that_fare_and_its_rules(): void
    {
        $booking = $this->atPayment();
        $booking->update([
            'total_price' => $booking->total_price + 15000,
            'extra_services_snapshot' => ['baggage' => [['line_total' => 15000]]],
        ]);
        $this->fakeSkylink([$this->lesserOffer()], expiredTokens: ['btk_original']);
        $this->post(route('flights.payment.gateway.process'));

        $this->post(route('flights.price-change.accept'))->assertRedirect(route('flights.payment.gateway'));

        $after = $booking->fresh();
        $this->assertSame('btk_fresh', $after->fare_source_code);
        $this->assertSame('Economy Light', $after->flight_snapshot['fareBrand']);
        $this->assertFalse($after->flight_snapshot['isRefundable']);
        $this->assertSame('1 PC', $after->flight_snapshot['segments'][1]['baggage']);
        $this->assertSame('1 PC', $after->flight_snapshot['fareBreakdown'][0]['baggage'][0]);
        // The fare difference, with the extras kept.
        $this->assertEqualsWithDelta((float) $booking->fresh()->flight_snapshot['price'] + 15000, (float) $after->total_price, 0.01);
        $this->assertEqualsWithDelta(-200000, (float) $after->total_price - (float) $booking->total_price, 10); // dollar rounding
        $this->assertSame('pending', $after->payment_status);

        $log = ActivityLog::query()->where('action', 'flight_other_fare_accepted')->sole();
        $this->assertTrue($log->subject->is($booking));
        $this->assertSame(['2 pieces', '1 piece'], [$log->properties['before']['checked'], $log->properties['after']['checked']]);

        // Paying now goes ahead on the agreed fare, with no second question.
        $this->post(route('flights.payment.gateway.process'))->assertRedirect('https://checkout.example.test/pay');
        $this->assertEquals($after->total_price, $booking->fresh()->payment_amount);
    }

    public function test_a_fare_that_gives_as_much_is_offered_before_a_cheaper_lesser_one(): void
    {
        $this->atPayment();
        $this->fakeSkylink([
            $this->lesserOffer(),
            $this->offer('btk_flexplus_dear', ['checked' => '3 PC', 'brand' => 'Economy Flex Plus'], self::PRICE_NGN + 90000),
            $this->offer('btk_flexplus', ['checked' => '3 PC', 'brand' => 'Economy Flex Plus'], self::PRICE_NGN + 60000),
        ], expiredTokens: ['btk_original']);

        $this->post(route('flights.payment.gateway.process'));

        $this->get(route('flights.price-change'))
            ->assertSeeInOrder(['Checked bags', '2 pieces', '3 pieces', 'Better than your fare'])
            ->assertDontSee('Less than your fare');
        $this->assertEqualsWithDelta(60000, session('corporatePriceChange.new_fare') - $this->flightPrice(), 10);
    }

    public function test_a_further_rise_on_the_other_fare_asks_again(): void
    {
        $booking = $this->atPayment();
        $this->fakeSkylink([$this->lesserOffer()], expiredTokens: ['btk_original']);
        $this->post(route('flights.payment.gateway.process'));
        $this->priceRise = 30000;

        $this->post(route('flights.price-change.accept'))->assertRedirect(route('flights.price-change'));

        $this->get(route('flights.price-change'))->assertSee('Your fare is no longer available')->assertSee('went up again');
        $this->assertNothingChanged($booking);

        $this->post(route('flights.price-change.accept'))->assertRedirect(route('flights.payment.gateway'));
        $this->assertSame('Economy Light', $booking->fresh()->flight_snapshot['fareBrand']);
    }

    public function test_going_back_leaves_the_saved_booking_alone(): void
    {
        $booking = $this->atPayment();
        $this->fakeSkylink([$this->lesserOffer()], expiredTokens: ['btk_original']);
        $this->post(route('flights.payment.gateway.process'));

        // From an email on another device: there are no results to go back to.
        $this->get(route('flights.price-change'))->assertSee(route('air').'"', false)->assertSee('Search for another flight');
        session(['searchParamsStore' => ['trip' => 'oneway']]);
        $this->get(route('flights.price-change'))->assertSee('Go back to results');

        $this->assertNothingChanged($booking);
    }

    public function test_another_visitor_can_neither_see_nor_accept_it(): void
    {
        $booking = $this->booking();
        session(['corporatePriceChange' => ['booking_id' => $booking->id, 'new_fare' => 1, 'other_fare' => $booking->flight_snapshot]]);

        $this->get(route('flights.price-change'))->assertRedirect(route('air.flight-s'));
        $this->post(route('flights.price-change.accept'))->assertRedirect(route('air.flight-s'));
        $this->assertNothingChanged($booking);
    }

    public function test_an_other_fare_that_cannot_be_priced_is_not_offered(): void
    {
        $booking = $this->atPayment();
        $this->fakeSkylink([$this->lesserOffer()], expiredTokens: ['btk_original', 'btk_light']);

        $this->post(route('flights.payment.gateway.process'))
            ->assertRedirect(route('air.flight-s'))
            ->assertSessionHas('fareUnavailable', ['message' => SkylinkFareRefresh::UNAVAILABLE, 'alternate' => null]);

        $this->assertNothingChanged($booking);
    }

    public function test_a_company_wallet_pays_for_the_fare_agreed_to(): void
    {
        $company = Company::create([
            'name' => 'Acme', 'cac_number' => 'RC900', 'contact_name' => 'Ada', 'contact_email' => 'ada@acme.test', 'status' => 'active',
        ]);
        app(CompanyWallet::class)->post($company, 'top_up', 2000000, 'seed:'.$company->id);
        $booker = $company->users()->create(['name' => 'Booker', 'email' => 'booker@acme.test', 'password' => 'correct-horse-42', 'role' => 'booker']);
        $this->post(route('business.login.store'), ['email' => $booker->email, 'password' => 'correct-horse-42']);
        // The first request after signing in clears any earlier checkout.
        $this->get(route('business.dashboard'))->assertOk();
        $booking = $this->atPayment(['company_id' => $company->id, 'company_user_id' => $booker->id]);
        $this->fakeSkylink([$this->lesserOffer()], expiredTokens: ['btk_original']);

        $this->post(route('flights.payment.wallet'))->assertRedirect(route('flights.price-change'));
        $this->assertEquals(2000000, (float) $company->fresh()->wallet_balance);

        $this->post(route('flights.price-change.accept'))->assertRedirect(route('flights.payment.gateway'));
        $this->assertSame($booker->id, ActivityLog::query()->where('action', 'flight_other_fare_accepted')->sole()->company_user_id);

        $this->post(route('flights.payment.wallet'));
        $this->assertEqualsWithDelta(2000000 - (float) $booking->fresh()->total_price, (float) $company->fresh()->wallet_balance, 0.01);
    }

    // ── After payment ────────────────────────────────────────────────────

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
        $this->assertArrayNotHasKey('flight', $result);

        $reserve = new \ReflectionMethod(FlightBookingController::class, '_reservePlatformHeldBooking');
        $this->assertStringContainsString('Both payments were received', $reserve->invoke(app(FlightBookingController::class), $booking));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'flights/reserve'));
        $this->assertSame('failed', $booking->fresh()->booking_status);
    }

    // ── One card per flight on the results page ──────────────────────────

    public function test_results_carry_what_the_page_needs_to_list_better_fares(): void
    {
        $tagged = FlightMatch::tag([$this->flight(self::FLEX), $this->flight(['checked' => '1 PC', 'refundable' => null, 'changeable' => null])]);

        $this->assertSame($tagged[0]['matchKey'], $tagged[1]['matchKey']);
        $this->assertSame(['checked' => 46, 'refund' => 1, 'change' => 1], $tagged[0]['fareFeatures']);
        $this->assertSame(['checked' => 23, 'refund' => 0, 'change' => 0], $tagged[1]['fareFeatures']);
    }

    #[DataProvider('allowances')]
    public function test_allowances_in_words(?string $checked, ?string $leg, string $words, int $kg): void
    {
        $flight = $this->flight(['checked' => $checked] + ($leg ? ['leg_checked' => $leg] : []));

        $this->assertSame($words, FareConditions::describe($flight)['checked']);
        $this->assertSame($kg, FareConditions::features($flight)['checked']);
    }

    public static function allowances(): array
    {
        return [
            ['2 PC', null, '2 pieces', 46],
            ['1P', null, '1 piece', 23],
            ['0P', null, 'None', 0],
            ['30KG', null, '30 kg', 30],
            ['2 PC (32kg)', null, '2 pieces of 32 kg', 64],
            [null, null, 'Not stated', 0],
            ['2 PC', '1 PC', '1 piece on some flights', 23],
        ];
    }

    /** TravelNext answers "Yes" and "No", and "No" is a truthy string. */
    public function test_travelnext_wording_is_understood(): void
    {
        $flight = fn (string $answer): array => ['segments' => [], 'fareBreakdown' => [['refundAllowed' => $answer, 'changeAllowed' => $answer, 'baggage' => ['23K']]]];

        $this->assertSame(['checked' => 23, 'refund' => 1, 'change' => 1], FareConditions::features($flight('Yes')));
        $this->assertSame(['checked' => 23, 'refund' => 0, 'change' => 0], FareConditions::features($flight('No')));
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

    private function flightPrice(): float
    {
        return (float) FlightMarkup::apply($this->flight(self::FLEX), null)['price'];
    }

    private function assertNothingChanged(FlightBooking $booking): void
    {
        $fresh = $booking->fresh();

        $this->assertSame('btk_original', $fresh->fare_source_code);
        $this->assertSame('Economy Flex', $fresh->flight_snapshot['fareBrand']);
        $this->assertEquals($booking->total_price, $fresh->total_price);
        $this->assertSame('on_hold', $fresh->booking_status);
    }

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
            // Pricing hands back a new token, which prices like the one it replaced.
            $priced = (string) ($request['booking_token'] ?? '');
            $price = collect($offers)->firstWhere('booking_token', $priced)['price'] ?? $this->lastPrice;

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
                        'original_price' => $price, 'verified_price' => ($this->lastPrice = $price) + $this->priceRise, 'currency' => 'NGN',
                    ]]),
                str_contains($url, '/api/v2/payments') => Http::response(['data' => ['payments' => ['redirectLink' => 'https://checkout.example.test/pay']]]),
                str_ends_with($url, 'flights/reserve') => Http::response(['success' => true, 'data' => ['pnr' => 'SKY1', 'status' => 'confirmed']]),
                default => Http::response(['success' => false, 'message' => 'not expected'], 500),
            };
        });
    }
}
