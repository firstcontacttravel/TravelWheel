<?php

namespace Tests\Feature;

use App\Mail\UnTicketedConfirmationAlert;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\ExchangeRate;
use App\Models\FlightBooking;
use App\Services\Corporate\CompanyWallet;
use App\Services\Flights\FlightPlatformHold;
use App\Services\Flights\FlightSupplierControl;
use App\Services\SkylinkFlightService;
use App\Support\FlightMarkup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A SkyLink fare that falls between checkout and Pay costs the customer the
 * lower price, shown before they pay it. And a payment made on a page opened
 * before the price moved is never lost.
 */
class LowerFareTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_NGN = 900000;

    private int $verifiedPrice = self::PRICE_NGN;

    /** Each reference SeerBit says is paid, or 'down' when it can't answer. */
    private array|string $seerbitPaid = [];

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

    public function test_a_lower_fare_is_shown_then_paid(): void
    {
        $booking = $this->atPayment();
        $this->verifiedPrice = self::PRICE_NGN - 60000;

        $this->post(route('flights.payment.gateway.process'))
            ->assertRedirect(route('flights.payment.gateway'))
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'the fare has dropped from ₦930,000.00 to ₦870,000.00')
                && str_contains($status, 'Your new total is ₦885,000.00'));

        // Nobody is sent to pay an amount they haven't seen.
        $this->assertSame(0, $this->checkouts);
        $lowered = $booking->fresh();
        $this->assertEquals(870000, $lowered->flight_snapshot['price']);
        $this->assertEquals(885000, $lowered->total_price, 'The ₦15,000 of extras stay.');
        $this->assertEquals(840000, $lowered->supplier_price);
        $this->assertSame('pending', $lowered->payment_status);

        $this->get(route('flights.payment.gateway'))->assertOk()
            ->assertSee('Good news: the fare has dropped')
            ->assertSee('Pay ₦885,000.00');

        $log = ActivityLog::query()->where('action', 'flight_lower_fare_applied')->sole();
        $this->assertTrue($log->subject->is($booking));
        $this->assertEquals([930000, 870000], [$log->properties['old_fare'], $log->properties['fare']]);

        $this->post(route('flights.payment.gateway.process'))->assertRedirect('https://checkout.example.test/1');
        $this->assertEquals(885000, $booking->fresh()->payment_amount);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/v2/payments') && (float) $request['amount'] === 885000.0);
    }

    public function test_a_drop_within_currency_rounding_changes_nothing(): void
    {
        $booking = $this->atPayment();
        $this->verifiedPrice = self::PRICE_NGN - 45;

        $this->post(route('flights.payment.gateway.process'))->assertRedirect('https://checkout.example.test/1');

        $this->assertEquals($booking->total_price, $booking->fresh()->total_price);
        $this->assertEquals($booking->total_price, $booking->fresh()->payment_amount);
    }

    public function test_a_company_wallet_pays_the_lower_fare(): void
    {
        $company = Company::create([
            'name' => 'Acme', 'cac_number' => 'RC901', 'contact_name' => 'Ada', 'contact_email' => 'ada@acme.test', 'status' => 'active',
        ]);
        app(CompanyWallet::class)->post($company, 'top_up', 2000000, 'seed:'.$company->id);
        $booker = $company->users()->create(['name' => 'Booker', 'email' => 'booker@acme.test', 'password' => 'correct-horse-42', 'role' => 'booker']);
        $this->post(route('business.login.store'), ['email' => $booker->email, 'password' => 'correct-horse-42']);
        $this->get(route('business.dashboard'))->assertOk();
        $booking = $this->atPayment(['company_id' => $company->id, 'company_user_id' => $booker->id]);
        $this->verifiedPrice = self::PRICE_NGN - 60000;

        $this->post(route('flights.payment.wallet'))->assertRedirect(route('flights.payment.gateway'));
        $this->assertEquals(2000000, (float) $company->fresh()->wallet_balance);
        $this->assertSame($booker->id, ActivityLog::query()->where('action', 'flight_lower_fare_applied')->sole()->company_user_id);

        $this->post(route('flights.payment.wallet'))->assertRedirect(route('flights.confirmation'));
        $this->assertEqualsWithDelta(2000000 - (float) $booking->fresh()->total_price, (float) $company->fresh()->wallet_balance, 0.01);
        $this->assertLessThan((float) $booking->total_price, (float) $booking->fresh()->total_price);
    }

    // ── After payment ────────────────────────────────────────────────────

    public function test_a_drop_after_payment_leaves_what_was_paid_and_records_our_cost(): void
    {
        $booking = $this->atPayment();
        $this->post(route('flights.payment.gateway.process'));
        $reference = $booking->fresh()->payment_reference;
        $this->seerbitPaid = [$reference];
        $this->verifiedPrice = self::PRICE_NGN - 60000;

        $this->get(route('payments.seerbit.callback', ['paymentReference' => $reference]))->assertRedirect(route('flights.confirmation'));

        $paid = $booking->fresh();
        $this->assertSame('confirmed', $paid->booking_status);
        $this->assertEquals($booking->total_price, $paid->total_price);
        $this->assertEquals($booking->flight_snapshot['price'], $paid->flight_snapshot['price']);
        $this->assertEquals(840000, $paid->supplier_price);
    }

    // ── A payment page opened before the price moved ─────────────────────

    public function test_a_card_payment_already_made_is_used_instead_of_lowering_the_price(): void
    {
        $booking = $this->atPayment();
        $this->post(route('flights.payment.gateway.process'));
        $reference = $booking->fresh()->payment_reference;
        $this->seerbitPaid = [$reference];
        $this->verifiedPrice = self::PRICE_NGN - 60000;

        $this->post(route('flights.payment.gateway.process'))
            ->assertRedirect(route('payments.seerbit.callback', ['paymentReference' => $reference]));

        $this->assertEquals($booking->total_price, $booking->fresh()->total_price);
        $this->assertSame($reference, $booking->fresh()->payment_reference);
    }

    public function test_the_new_amount_gets_a_new_payment_not_the_old_page(): void
    {
        [$booking, $oldReference] = $this->pricedDownAfterOpeningCheckout();

        $this->assertNotSame($oldReference, $booking->payment_reference);
        $this->assertEquals(885000, $booking->payment_amount);
        $this->assertSame(2, $this->checkouts);
    }

    public function test_paying_on_the_old_page_alerts_support_once_and_stops_a_second_payment(): void
    {
        [$booking, $oldReference] = $this->pricedDownAfterOpeningCheckout();
        $this->seerbitPaid = [$oldReference];

        $this->post(route('payments.seerbit.webhook'), ['paymentReference' => $oldReference])->assertOk();
        $this->get(route('payments.seerbit.callback', ['paymentReference' => $oldReference]))
            ->assertRedirect(route('air.flight-s'))
            ->assertSessionHasErrors(['error' => 'We received your payment for TW-LOWER1, but the price had changed since you opened that payment page. Our team has been alerted and will contact you shortly. Please do not pay again.']);

        Mail::assertSent(UnTicketedConfirmationAlert::class, 1);
        $this->assertSame(['paid', 'failed'], [$booking->fresh()->payment_status, $booking->fresh()->booking_status]);
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'flights/reserve'));

        $this->post(route('flights.payment.gateway.process'))
            ->assertRedirect(route('flights.payment.gateway'))
            ->assertSessionHasErrors('error');
        $this->assertSame(2, $this->checkouts);
    }

    public function test_a_second_payment_on_a_finished_booking_asks_for_a_refund_and_changes_nothing(): void
    {
        [$booking, $oldReference] = $this->pricedDownAfterOpeningCheckout();
        $this->seerbitPaid = [$booking->payment_reference, $oldReference];
        $this->get(route('payments.seerbit.callback', ['paymentReference' => $booking->payment_reference]));
        $this->assertSame('confirmed', $booking->fresh()->booking_status);

        $this->post(route('payments.seerbit.webhook'), ['paymentReference' => $oldReference])->assertOk();

        $this->assertSame(['paid', 'confirmed'], [$booking->fresh()->payment_status, $booking->fresh()->booking_status]);
        Mail::assertSent(UnTicketedConfirmationAlert::class, 1);
    }

    public function test_an_old_page_left_unpaid_is_ignored(): void
    {
        [$booking, $oldReference] = $this->pricedDownAfterOpeningCheckout();

        $this->get(route('payments.seerbit.callback', ['paymentReference' => $oldReference]))
            ->assertSessionHasErrors(['error' => 'Payment record not found.']);

        $this->assertSame('pending', $booking->fresh()->payment_status);
        Mail::assertNotSent(UnTicketedConfirmationAlert::class);
    }

    public function test_when_seerbit_cannot_be_asked_a_person_is(): void
    {
        [$booking, $oldReference] = $this->pricedDownAfterOpeningCheckout();
        $this->seerbitPaid = 'down';

        $this->post(route('payments.seerbit.webhook'), ['paymentReference' => $oldReference])->assertOk();
        $this->get(route('payments.seerbit.callback', ['paymentReference' => $oldReference]))->assertSessionHasErrors('error');

        Mail::assertSent(UnTicketedConfirmationAlert::class, 1);
        $this->assertSame('pending', $booking->fresh()->payment_status);
    }

    public function test_an_unknown_reference_asks_seerbit_nothing(): void
    {
        $this->get(route('payments.seerbit.callback', ['paymentReference' => 'MADE-UP']))->assertSessionHasErrors(['error' => 'Payment record not found.']);
        $this->post(route('payments.seerbit.webhook'), ['paymentReference' => 'MADE-UP'])->assertOk();

        Http::assertNothingSent();
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    /**
     * Opened the gateway at the old price, came back, and paid again after a drop.
     *
     * @return array{FlightBooking, string}
     */
    private function pricedDownAfterOpeningCheckout(): array
    {
        $booking = $this->atPayment();
        $this->post(route('flights.payment.gateway.process'))->assertRedirect('https://checkout.example.test/1');
        $oldReference = (string) $booking->fresh()->payment_reference;

        $this->verifiedPrice = self::PRICE_NGN - 60000;
        $this->post(route('flights.payment.gateway.process'))->assertRedirect(route('flights.payment.gateway'));
        $this->post(route('flights.payment.gateway.process'))->assertRedirect('https://checkout.example.test/2');

        return [$booking->fresh(), $oldReference];
    }

    private function atPayment(array $overrides = []): FlightBooking
    {
        $flight = FlightMarkup::apply(app(SkylinkFlightService::class)->mapSearchResult($this->offer(), ['trip' => 'oneway', 'adults' => 1, 'childs' => 0, 'kids' => 0]), null);
        $extras = ['baggage' => [['line_total' => 15000]]];
        $booking = FlightBooking::create(array_merge([
            'booking_ref' => 'TW-LOWER1',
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
            'total_price' => $flight['price'] + 15000,
            'supplier_price' => $flight['supplierPrice'],
            'extra_services_snapshot' => $extras,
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

        session([
            'flightBookingDbId' => $booking->id,
            'bookingFlight' => ['flight' => $booking->flight_snapshot],
            'bookingContact' => ['email' => 'traveller@example.test', 'phone' => '8000000000', 'country_code' => '234'],
            'bookingPassengers' => $booking->passengers_snapshot,
            'selectedExtras' => $extras,
        ]);

        return $booking;
    }

    private function offer(): array
    {
        $depart = now()->addDays(40);

        return [
            'price' => self::PRICE_NGN, 'actual_adult_base' => self::PRICE_NGN, 'currency' => 'NGN', 'booking_token' => 'btk_original',
            'baggage_allowance' => ['checked' => '1 PC', 'cabin' => '7 kg'],
            'segments' => [[[
                'img' => 'AT', 'flight_no' => 'AT576', 'airline' => 'Royal Air Maroc', 'class' => 'economy', 'class_letter' => 'O',
                'departure_code' => 'LOS', 'departure_time' => '07:15 pm', 'departure_date' => $depart->format('d-m-Y'),
                'arrival_code' => 'DXB', 'arrival_time' => '02:00 am', 'arrival_date' => $depart->copy()->addDay()->format('d-m-Y'),
                'duration_time' => '6h 45m', 'seg_duration' => '6h 45m', 'refundable' => 1,
            ]]],
        ];
    }

    private function fakeSuppliers(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/encrypt/keys') => Http::response(['data' => ['EncryptedSecKey' => ['encryptedKey' => 'k']]]),
                str_contains($url, '/payments/query/') => $this->seerbitPaid === 'down'
                    ? Http::response([], 503)
                    : Http::response(['data' => ['payments' => in_array(basename($url), $this->seerbitPaid, true)
                        ? ['gatewayCode' => '00', 'gatewayMessage' => 'Successful', 'amount' => 5000000, 'currency' => 'NGN']
                        : ['gatewayCode' => 'S20', 'gatewayMessage' => 'Pending', 'amount' => 0, 'currency' => 'NGN']]]),
                str_contains($url, '/api/v2/payments') => Http::response(['data' => ['payments' => ['redirectLink' => 'https://checkout.example.test/'.(++$this->checkouts)]]]),
                str_ends_with($url, '/api/login') => Http::response(['data' => ['access_token' => 'test-token', 'expires_in' => 900]]),
                str_ends_with($url, 'flights/pricing') => Http::response(['success' => true, 'data' => [
                    'booking_token' => 'btk_repriced', 'verified' => true,
                    'original_price' => self::PRICE_NGN, 'verified_price' => $this->verifiedPrice, 'currency' => 'NGN',
                ]]),
                str_ends_with($url, 'flights/reserve') => Http::response(['success' => true, 'data' => ['pnr' => 'SKY-PNR-9', 'status' => 'confirmed']]),
                default => Http::response(['success' => false, 'message' => 'not expected'], 500),
            };
        });
    }
}
