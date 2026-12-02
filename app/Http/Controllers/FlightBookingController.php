<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\CompanyWalletTopUp;
use App\Models\FlightBooking;
use App\Models\TravelFlexApplication;
use App\Services\AdminTicketingService;
use App\Services\DurableMailService;
use App\Services\Flights\FlightBookingGuard;
use App\Services\Flights\FlightBookingRecorder;
use App\Services\Flights\FlightPassengerRules;
use App\Services\Flights\FlightPlatformHold;
use App\Services\Flights\FlightSearchStore;
use App\Services\Flights\FlightSupplierRegistry;
use App\Services\Corporate\CompanyTravellers;
use App\Services\Corporate\CompanyWalletTopUps;
use App\Services\Corporate\CorporateContext;
use App\Services\Corporate\CorporateWalletPayments;
use App\Services\Corporate\InsufficientWalletBalance;
use App\Services\Flights\SkylinkFareRefresh;
use App\Services\SeerbitPaymentService;
use App\Services\SkylinkFlightService;
use App\Services\TravelFlexApplicationPdfService;
use App\Services\TravelFlexApplicationService;
use App\Services\TravelFlexFlowService;
use App\Services\TravelFlexRiskAssessmentService;
use App\Services\TravelnextFlightService;
use App\Support\FareConditions;
use App\Support\FlightDisplay;
use App\Support\FlightMarkup;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FlightBookingController extends Controller
{
    /**
     * Payment flows that begin a purchase with nothing yet at the supplier —
     * pay first, book after. A switched-off API is refused before these start.
     */
    private const PURCHASE_STARTING_FLOWS = ['webfare_full', 'skylink_reserve_full', 'travelflex_down_payment'];

    // =========================================================================
    //  select() — re-confirm the fare with its supplier → store in session
    // =========================================================================
    public function select(Request $request)
    {
        $this->_forgetStaleCheckoutSession();
        $suppliers = app(FlightSupplierRegistry::class);

        $validated = $request->validate([
            'fare_source_code' => 'required|string',
            // TravelNext's revalidate call needs this (it's their own
            // AirSearchResponse.session_id); SkyLink never uses it at all —
            // it's only ever carried along as a bookkeeping value there. Was
            // 'required', which broke every SkyLink booking whenever
            // TravelNext returned nothing for a search (searchSessionId then
            // defaults to '', which fails `required` and threw a validation
            // exception before SkyLink's select was ever reached — found via
            // live testing).
            'session_id' => 'nullable|string',
            'intent' => 'nullable|in:booking,travelflex',
            // Internal routing hint set by the results page's own form — never
            // customer-visible. Defaults to 'travelnext' so an old cached page
            // (or any request that omits it) keeps today's behavior exactly.
            'source' => ['nullable', Rule::in($suppliers->keys())],
        ]);
        $validated['session_id'] = $validated['session_id'] ?? '';

        // TravelFlex isn't offered to companies, whatever the form says.
        $checkoutIntent = app(CorporateContext::class)->user() ? 'booking' : ($validated['intent'] ?? 'booking');

        $supplier = $suppliers->get($validated['source'] ?? TravelnextFlightService::KEY);
        $searchParams = session('searchParamsStore', []);

        // The page posts back the session id of whichever API filled it. When
        // this fare came from a different API, that API's own search session
        // is the one it needs.
        $validated['session_id'] = (string) ((app(FlightSearchStore::class)->meta($supplier->key())['session_id'] ?? null) ?: $validated['session_id']);

        $searchedFlight = app(FlightSearchStore::class)->find($supplier->key(), $validated['fare_source_code']);

        // Switched off since the customer searched: nothing is sent to it.
        if ($refused = $this->_refuseIfSupplierOff($searchedFlight ?? [
            'source' => $supplier->key(),
            'fareSourceCode' => $validated['fare_source_code'],
        ])) {
            return $refused;
        }

        $result = $supplier->select(
            $validated['fare_source_code'],
            $searchedFlight,
            $searchParams,
            ['session_id' => $validated['session_id']],
        );

        if ($result['error']) {
            // Two ways of reporting a failure back to the results page have
            // always coexisted here; each supplier says which one it used.
            return ($result['surface'] ?? 'flash') === 'errors'
                ? back()->withErrors(['error' => $result['message']])
                : back()->with('error', $result['message']);
        }

        $mappedFlight = FlightMarkup::apply($result['data']['flight'], app(CorporateContext::class)->company());

        session([
            'bookingFlight' => $mappedFlight,
            'bookingSessionId' => $validated['session_id'],
            'bookingSearchParams' => $searchParams,
            'extraServices' => $result['data']['extraServices'],
            'fareRules' => $result['data']['fareRules'],
            'tripType' => $mappedFlight['directionInd'] ?? 'N/A',
            'bookingIntent' => $checkoutIntent,
        ]);

        return redirect()->route('flights.booking')->with('fareChange', $this->_fareChange($searchedFlight, $mappedFlight));
    }

    /**
     * The fare on the results page against the one the airline just confirmed,
     * when they differ by more than currency rounding. The booking page asks
     * about a rise and mentions a drop. Compares the prices themselves:
     * SkyLink's price_changed is often false when its price has moved.
     *
     * @return array{old: float, new: float}|null
     */
    private function _fareChange(?array $searchedFlight, array $mappedFlight): ?array
    {
        $old = (float) ($searchedFlight['price'] ?? 0);
        $new = (float) ($mappedFlight['price'] ?? 0);

        if ($old <= 0 || $new <= 0 || ($searchedFlight['currency'] ?? null) !== ($mappedFlight['currency'] ?? null)) {
            return null;
        }

        return abs($new - $old) > (float) config('flights.platform_hold.price_tolerance', 50)
            ? ['old' => $old, 'new' => $new]
            : null;
    }

    /**
     * TravelFlex with an API that can't hold seats: the booking is held here,
     * for config('flights.platform_hold.hold_hours'), with no reference at
     * the supplier — nothing is reserved until the customer pays. From here
     * the customer goes on to Fast Credit exactly as after an airline hold.
     *
     * No "your booking is on hold" email: it promises a seat reserved with
     * the airline and links to a resume page that needs an airline
     * reference. The TravelFlex application sends its own emails.
     */
    private function _placePlatformHold(array $mappedFlight, array $validated)
    {
        $hold = app(FlightPlatformHold::class);

        $dbBooking = $this->_persistBooking($mappedFlight, $validated, [], [
            'unique_id' => '',
            'booking_status' => 'on_hold',
            'payment_status' => 'pending',
            'tkt_time_limit' => $hold->holdUntil()->toIso8601String(),
            'extra_services_snapshot' => session('selectedExtras', []),
        ]);

        session([
            'bookingRef' => $dbBooking->booking_ref,
            'bookingTktTimeLimit' => optional($dbBooking->tkt_time_limit)->toIso8601String(),
            'bookingStatus' => 'ON_HOLD',
            'flightBookingDbId' => $dbBooking->id,
            'travelFlexRedirectTarget' => 'plan',
        ]);

        return redirect()->route('flights.travelflex.fastcredit');
    }

    /**
     * "Hold and pay later" for an API that can't hold seats. The booking is
     * saved here until FlightPlatformHold::payLaterUntil(); nothing is sent to
     * the supplier, so neither the seat nor the price is guaranteed. Paying
     * later runs the ordinary pay-first checkout on this same booking: the
     * fare is priced again, a rise is offered to accept or decline, and the
     * supplier booking is made only after payment.
     */
    private function _placePayLaterHold(array $mappedFlight, array $validated, ?FlightBooking $existing)
    {
        $hold = app(FlightPlatformHold::class);

        // Already held: choosing hold again doesn't start the time over, and
        // once it has run out the customer searches again for a current fare.
        if ($existing && $hold->isPayLater($existing) && $existing->payment_status === 'pending') {
            return $this->_refuseIfPayLaterExpired($existing) ?? $this->_keepPayLaterHold($existing, $validated);
        }

        $until = $hold->payLaterUntil($mappedFlight);
        $holdFields = [
            'booking_status' => 'on_hold',
            'payment_status' => 'pending',
            'hold_type' => FlightPlatformHold::PAY_LATER,
            'hold_reminder_sent_at' => null,
            'extra_services_snapshot' => session('selectedExtras', []),
        ];

        // Back from the pay page to hold instead: the same flight keeps its
        // booking rather than leaving a second, abandoned one behind.
        $reusable = $existing
            && $existing->payment_status === 'pending'
            && $existing->payment_method !== 'wallet'
            && blank($existing->unique_id)
            && in_array($existing->booking_status, ['pending_payment', 'on_hold'], true)
            && $existing->supplier === ($mappedFlight['source'] ?? null)
            && $existing->fare_source_code === ($mappedFlight['fareSourceCode'] ?? null);

        if ($reusable) {
            $existing->update($holdFields + [
                'tkt_time_limit' => $until,
                'passengers_snapshot' => $validated['passengers'],
                'contact_email' => $validated['contact']['email'] ?? $existing->contact_email,
                'contact_phone' => $validated['contact']['phone'] ?? $existing->contact_phone,
                'contact_area_code' => $validated['contact']['area_code'] ?? $existing->contact_area_code,
                'contact_country_code' => $validated['contact']['country_code'] ?? $existing->contact_country_code,
                'pending_email_sent' => false,
            ]);
            $dbBooking = $existing->fresh();
        } else {
            $dbBooking = $this->_persistBooking($mappedFlight, $validated, [], $holdFields + [
                'unique_id' => '',
                'payment_method' => 'gateway',
                'tkt_time_limit' => $until->toIso8601String(),
            ]);
        }

        session([
            'flightBookingDbId' => $dbBooking->id,
            'bookingRef' => $dbBooking->booking_ref,
            'bookingTktTimeLimit' => optional($dbBooking->tkt_time_limit)->toIso8601String(),
            'bookingStatus' => 'ON_HOLD',
        ]);

        $this->_sendPendingEmail($dbBooking, 'pay_later');

        return redirect()->route('flights.payment.gateway')->with('status', sprintf(
            'Booking %s is saved until %s (Lagos time). We have emailed you a link to pay. Your seat and price are not guaranteed until you pay.',
            $dbBooking->booking_ref,
            $dbBooking->tkt_time_limit->timezone('Africa/Lagos')->format('H:i, D d M'),
        ));
    }

    /**
     * Saves what the customer changed on a booking they already hold. The
     * deadline and fare stay as they were. The link is sent again only to a
     * new address, which would otherwise never get it.
     */
    private function _keepPayLaterHold(FlightBooking $booking, array $validated): \Illuminate\Http\RedirectResponse
    {
        $contact = $validated['contact'] ?? [];
        $oldEmail = strtolower(trim((string) $booking->contact_email));

        $booking->update([
            'passengers_snapshot' => $validated['passengers'],
            'contact_email' => $contact['email'] ?? $booking->contact_email,
            'contact_phone' => $contact['phone'] ?? $booking->contact_phone,
            'contact_area_code' => $contact['area_code'] ?? $booking->contact_area_code,
            'contact_country_code' => $contact['country_code'] ?? $booking->contact_country_code,
        ]);

        $newEmail = strtolower(trim((string) $booking->contact_email));

        if ($newEmail !== $oldEmail) {
            $this->_sendPendingEmail($booking->fresh(), 'pay_later', $newEmail);
        }

        session(['flightBookingDbId' => $booking->id, 'bookingRef' => $booking->booking_ref, 'bookingFlight' => $booking->flight_snapshot]);

        return redirect()->route('flights.payment.gateway')->with('status', sprintf(
            'Booking %s is already saved until %s (Lagos time), and that time can\'t be extended. Your details are up to date.%s Your seat and price are not guaranteed until you pay.',
            $booking->booking_ref,
            $booking->tkt_time_limit->timezone('Africa/Lagos')->format('H:i, D d M'),
            $newEmail !== $oldEmail ? ' We have emailed the payment link to '.$newEmail.'.' : '',
        ));
    }

    /**
     * The "Complete payment" link from a pay-later email: reopens the pay page
     * for that booking. The signature is the customer's proof of the link.
     */
    public function resumePayLaterHold(Request $request, string $bookingRef)
    {
        if (! $request->hasValidSignature()) {
            abort(403);
        }

        $booking = FlightBooking::where('booking_ref', $bookingRef)->firstOrFail();
        $hold = app(FlightPlatformHold::class);

        if (! $hold->isPayLater($booking)) {
            abort(404);
        }

        if ($booking->payment_status === 'paid' || filled($booking->unique_id)) {
            $this->_forgetStaleCheckoutSession();
            $this->_primeBookingSession($booking);
            session(['paymentMethod' => $booking->payment_method]);

            return redirect()->route('flights.confirmation');
        }

        if ($hold->payLaterExpired($booking) || $booking->payment_status !== 'pending') {
            return redirect()->route('air.flight-s')->withErrors(['error' => FlightPlatformHold::PAY_LATER_EXPIRED]);
        }

        if ($refused = $this->_refuseIfCompanyNotActive($booking)) {
            return $refused;
        }

        $this->_forgetStaleCheckoutSession();
        $this->_primeBookingSession($booking);
        session(['bookingContact' => [
            'email' => $booking->contact_email,
            'phone' => $booking->contact_phone,
            'area_code' => $booking->contact_area_code,
            'country_code' => $booking->contact_country_code,
        ]]);

        return redirect()->route('flights.payment.gateway');
    }

    /** No payment starts on a pay-later hold whose deadline has passed. */
    private function _refuseIfPayLaterExpired(?FlightBooking $booking): ?\Illuminate\Http\RedirectResponse
    {
        if (! app(FlightPlatformHold::class)->payLaterExpired($booking)) {
            return null;
        }

        $this->_forgetStaleCheckoutSession();

        return redirect()->route('air.flight-s')->withErrors(['error' => FlightPlatformHold::PAY_LATER_EXPIRED]);
    }

    private const CARD_ONLY = 'This booking can only be paid by card. Please choose card payment to continue.';

    private function _isPlatformHeld(?FlightBooking $booking): bool
    {
        return $booking !== null && app(FlightPlatformHold::class)->applies($booking);
    }

    private function _sessionBooking(): ?FlightBooking
    {
        return session('flightBookingDbId') ? FlightBooking::find(session('flightBookingDbId')) : null;
    }

    /**
     * Back to the results page with the "no longer available" notice when the
     * flight's API has been switched off and nothing exists at the supplier
     * yet — see FlightBookingGuard. Null when the booking may go ahead.
     */
    private function _refuseIfSupplierOff(array $flight, ?FlightBooking $booking = null): ?\Illuminate\Http\RedirectResponse
    {
        $refusal = app(FlightBookingGuard::class)->refusal($flight, $booking);

        return $refusal === null
            ? null
            : redirect()->route('air.flight-s')->with('fareUnavailable', $refusal);
    }

    /**
     * Stops payment on a booking whose company is suspended. A public booking
     * has no company, so this never applies to one.
     */
    private function _refuseIfCompanyNotActive(FlightBooking $booking): ?\Illuminate\Http\RedirectResponse
    {
        if ($booking->company_id === null || $booking->company?->isActive()) {
            return null;
        }

        return redirect()->route('business.login')
            ->withErrors(['email' => 'This company account is not available, so no payment was taken. Please contact TravelWheel.']);
    }

    // =========================================================================
    //  Paying from a company's wallet
    // =========================================================================

    /**
     * Debits the wallet and books, with no gateway in between. The order is the
     * same as a card payment: check everything, take the money, then call the
     * supplier. The lock and the paid check stop a double-click booking twice.
     */
    public function payFromWallet(Request $request, CorporateWalletPayments $payments)
    {
        $user = app(CorporateContext::class)->user();

        if (! $user) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Please sign in to your company account to pay from the wallet.']);
        }

        $lock = Cache::lock('flight-wallet-payment:'.(session('flightBookingDbId') ?: session()->getId()), 180);

        if (! $lock->get()) {
            return back()->withErrors(['error' => 'This payment is already being processed. Please wait a moment.']);
        }

        try {
            $existing = $this->_sessionBooking()?->fresh();

            if ($existing && $existing->company_id !== $user->company_id) {
                return redirect()->route('air.flight-s')->withErrors(['error' => 'This booking belongs to another account.']);
            }

            if ($existing && $existing->payment_method === 'wallet') {
                return $this->_redirectAfterWalletAlreadyUsed($existing);
            }

            if ($existing?->payment_status === 'awaiting_bank_transfer') {
                return back()->withErrors(['error' => 'You have already told us you paid this by bank transfer.']);
            }

            $bookingFlight = session('bookingFlight', []);
            $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;
            $isHeld = $existing && filled($existing->unique_id) && $existing->usesTravelNextApi();

            if (! $isHeld && (empty($mappedFlight) || empty(session('bookingContact')) || empty(session('bookingPassengers')))) {
                return redirect()->route('air.flight-s')->withErrors(['error' => 'Session expired. Please start over.']);
            }

            if (! $isHeld && ($refused = $this->_refuseIfSupplierOff($mappedFlight, $existing))) {
                return $refused;
            }

            $flow = match (true) {
                $isHeld => 'held_ticket_full',
                ($mappedFlight['source'] ?? null) === 'skylink' => 'skylink_reserve_full',
                default => 'webfare_full',
            };

            $booking = $this->_prepareSeerbitBooking($flow);

            // Remembered now, so turning back here (a short wallet, say) and
            // paying by card carries on with this booking, not a second one.
            session(['flightBookingDbId' => $booking->id, 'bookingRef' => $booking->booking_ref]);

            if ($refused = $this->_refuseIfCompanyNotActive($booking)) {
                return $refused;
            }

            if ($stopped = $this->_stopIfCardAlreadyUsed($booking)) {
                return $stopped;
            }

            if ($flow === 'skylink_reserve_full') {
                if ($refused = $this->_refuseIfPayLaterExpired($booking)) {
                    return $refused;
                }

                $refreshed = $this->_refreshBeforePayment($booking, 'wallet');

                if (! $refreshed['ok']) {
                    return $this->_stopBeforePayment($booking, $refreshed);
                }

                if ($lower = $this->_passOnLowerFare($booking->fresh(), $refreshed['flight'])) {
                    return $lower;
                }

                $booking = $booking->fresh();
            }

            $amount = $this->_fullPayableAmount($booking);

            try {
                $payments->debit($booking, $user, $amount, $flow);
            } catch (InsufficientWalletBalance) {
                return back()->withErrors(['error' => 'The company wallet doesn\'t have enough for this booking. Nothing has been charged.']);
            }

            $booking = $booking->fresh();

            session([
                'flightBookingDbId' => $booking->id,
                'bookingRef' => $booking->booking_ref,
                'paymentMethod' => 'wallet',
            ]);

            $response = match ($flow) {
                'skylink_reserve_full' => $this->_completeSkylinkReservation($booking, fareJustRefreshed: true),
                'webfare_full' => $this->_completeWebfarePayment($booking, $request),
                'held_ticket_full' => $this->_completeHeldTicketPayment($booking),
            };

            $booking = $booking->fresh();

            if ($booking->payment_status === 'paid') {
                $this->_sendPaymentReceipt($booking);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * An earlier card attempt on this booking may have gone through. Paying from
     * the wallet as well would charge the company twice, so SeerBit is asked
     * first, and if it can't answer the wallet waits.
     */
    private function _stopIfCardAlreadyUsed(FlightBooking $booking): ?\Illuminate\Http\RedirectResponse
    {
        if ($booking->payment_gateway !== 'seerbit' || blank($booking->payment_reference)) {
            return null;
        }

        $verification = app(SeerbitPaymentService::class)->verifyPayment($booking->payment_reference);

        if (! ($verification['query_succeeded'] ?? true)) {
            return back()->withErrors(['error' => 'We couldn\'t check your earlier card attempt, so nothing has been charged. Please try again shortly.']);
        }

        if ($verification['ok'] ?? false) {
            return redirect()->route('payments.seerbit.callback', ['paymentReference' => $booking->payment_reference]);
        }

        return null;
    }

    /** The wallet has already paid for this booking. Don't charge anything else. */
    private function _redirectAfterWalletAlreadyUsed(FlightBooking $booking): \Illuminate\Http\RedirectResponse
    {
        return $booking->payment_status === 'paid'
            ? $this->_toCompanyBookings()
            : redirect()->route('air.flight-s')->withErrors(['error' => 'This booking is closed. Please search again.']);
    }

    /** A company's people go to their bookings page. Staff booking for them have no login there. */
    private function _toCompanyBookings(?string $problem = null): \Illuminate\Http\RedirectResponse
    {
        if (app(CorporateContext::class)->actingStaff()) {
            if ($problem) {
                \Filament\Notifications\Notification::make()->danger()->title($problem)->persistent()->send();
            }

            return redirect()->to(\App\Filament\Resources\FlightBookings\FlightBookingResource::getUrl('index', panel: 'admin'));
        }

        $redirect = redirect()->route('business.bookings.index');

        return $problem ? $redirect->withErrors(['wallet' => $problem]) : $redirect;
    }

    /** The supplier clearly refused: the money goes back and the booker chooses again. */
    private function _returnWalletMoney(FlightBooking $booking, string $supplierMessage): \Illuminate\Http\RedirectResponse
    {
        $amount = app(CorporateWalletPayments::class)->returnAfterRefusal($booking, $supplierMessage);

        $this->_forgetStaleCheckoutSession();

        return redirect()->route('air.flight-s')->with('fareUnavailable', [
            'message' => 'The airline couldn\'t confirm this booking, so NGN '.number_format($amount, 2).' is back in your company wallet. Please choose another flight.',
            'alternate' => null,
        ]);
    }

    /** The outcome is unknown, so the money stays debited while operations finds out. */
    private function _holdWalletMoneyForReview(FlightBooking $booking, string $message): \Illuminate\Http\RedirectResponse
    {
        $this->_sendTicketingFailureAlert($booking->fresh(), 'Paid from the company wallet, but the supplier gave no clear answer: '.$message.' The seat may exist. Check with the supplier, then ticket it or credit the wallet.');
        $this->_forgetStaleCheckoutSession();

        return $this->_toCompanyBookings('We couldn\'t get a clear answer from the airline on '.$booking->booking_ref.'. The money is still held for this booking, and our team has been alerted. If the seat can\'t be confirmed, the money goes back to your wallet.');
    }

    /**
     * A card charge landing on a booking the wallet has paid for: never book
     * again, and tell support, because the card needs refunding.
     */
    private function _handleCardPaymentOnWalletBooking(FlightBooking $booking, SeerbitPaymentService $seerbit, string $reference): \Illuminate\Http\RedirectResponse
    {
        if ($seerbit->verifyPayment($reference)['ok'] ?? false) {
            $this->_sendTicketingFailureAlert($booking, 'A card payment ('.$reference.') went through on a booking already paid from the company wallet. Refund the card.');
        }

        return $this->_toCompanyBookings();
    }

    // =========================================================================
    //  Fare changed before payment: show what it is now and let the customer
    //  decide — a higher price, or another fare on the same flight
    // =========================================================================

    /**
     * Refreshes the fare for a customer about to pay ($action is what they
     * pressed: card, wallet or accept). When finding it again takes too long,
     * the result is still_searching and _stopBeforePayment() sends them to a
     * page that asks again by itself, as the results page does. The last of
     * those tries counts as a failure like any other.
     */
    private function _refreshBeforePayment(FlightBooking $booking, string $action, ?float $accepted = null, ?array $otherFare = null): array
    {
        $earlier = session('fareCheck');
        $attempt = is_array($earlier) && $earlier['booking_id'] === $booking->id && $earlier['action'] === $action && $earlier['at'] > now()->subMinutes(2)->timestamp
            ? (int) $earlier['attempt'] + 1
            : 1;

        $result = app(SkylinkFareRefresh::class)->refresh(
            $booking,
            $accepted,
            offerOther: true,
            chosen: $otherFare,
            canRetry: $attempt < FlightSupplierSearchController::MAX_ATTEMPTS,
            searchOnly: $attempt > 1,
        );

        ($result['reason'] ?? null) === 'still_searching'
            ? session(['fareCheck' => ['booking_id' => $booking->id, 'action' => $action, 'attempt' => $attempt, 'at' => now()->timestamp]])
            : session()->forget('fareCheck');

        return $result;
    }

    /** "We're confirming your fare": presses the customer's button again for them. */
    public function fareCheck()
    {
        $check = session('fareCheck');
        $route = is_array($check) ? ['card' => 'flights.payment.gateway.process', 'wallet' => 'flights.payment.wallet', 'accept' => 'flights.price-change.accept'][$check['action']] ?? null : null;

        // Nothing to check, or a try was refused (two tabs, say): say so on the
        // payment page rather than going round again.
        if ($route === null || $check['at'] <= now()->subMinutes(2)->timestamp || session()->has('errors')) {
            session()->forget('fareCheck');

            return redirect()->route('flights.payment.gateway')->withErrors(session('errors')?->getBag('default')->getMessages() ?? []);
        }

        return response()
            ->view('livewire.pages.flight.flight-fare-check', ['action' => route($route), 'attempt' => (int) $check['attempt']])
            ->header('Cache-Control', 'no-store');
    }

    /** The fare couldn't be refreshed as held, and nothing has been charged. */
    private function _stopBeforePayment(FlightBooking $booking, array $refreshed): \Illuminate\Http\RedirectResponse
    {
        if ($refreshed['reason'] === 'still_searching') {
            // The page the next request needs to find this booking again.
            session(['flightBookingDbId' => $booking->id, 'bookingRef' => $booking->booking_ref]);

            return redirect()->route('flights.fare-check');
        }

        if ($refreshed['reason'] === 'price_increased' && isset($refreshed['current_price'])) {
            return $this->_askToAcceptNewPrice($booking, (float) $refreshed['current_price']);
        }

        if ($refreshed['reason'] === 'fare_differs' && isset($refreshed['flight'])) {
            return $this->_askToAcceptNewPrice($booking, (float) $refreshed['current_price'], $refreshed['flight']);
        }

        return $refreshed['reason'] === 'unconfirmed'
            ? redirect()->route('flights.payment.gateway')->withErrors(['error' => $refreshed['message']])
            : redirect()->route('air.flight-s')->with('fareUnavailable', ['message' => $refreshed['message'], 'alternate' => null]);
    }

    /**
     * The fare has fallen since the customer saw it, by more than currency
     * rounding: they pay the lower one. Back to the payment page first, so
     * nobody is sent to pay an amount they haven't seen.
     */
    private function _passOnLowerFare(FlightBooking $booking, array $fresh): ?\Illuminate\Http\RedirectResponse
    {
        $old = (float) data_get($booking->flight_snapshot, 'price', 0);
        $new = (float) ($fresh['price'] ?? 0);

        if ($new <= 0 || $old - $new <= (float) config('flights.platform_hold.price_tolerance', 50)) {
            return null;
        }

        // A card attempt at the old price may have gone through.
        if ($stopped = $this->_stopIfCardAlreadyUsed($booking)) {
            return $stopped;
        }

        app(FlightPlatformHold::class)->adoptAcceptedPrice($booking, $fresh);
        $booking->refresh();
        $this->_logForCustomer('flight_lower_fare_applied', 'The fare fell before payment, and '.$booking->booking_ref.' was lowered to match', $booking, [
            'old_fare' => $old,
            'fare' => $new,
            'total' => (float) $booking->total_price,
        ]);

        session(['bookingFlight' => $booking->flight_snapshot, 'flightBookingDbId' => $booking->id, 'bookingRef' => $booking->booking_ref]);

        return redirect()->route('flights.payment.gateway')->with('status', sprintf(
            'Good news: the fare has dropped from ₦%s to ₦%s. Your new total is ₦%s. Nothing has been charged yet, so please pay when you are ready.',
            number_format($old, 2),
            number_format($new, 2),
            number_format($this->_fullPayableAmount($booking), 2),
        ));
    }

    /**
     * $otherFare: the fare being offered instead, when the customer's own has
     * gone. Kept in the session, so the browser can't change what is agreed.
     */
    private function _askToAcceptNewPrice(FlightBooking $booking, float $newFare, ?array $otherFare = null): \Illuminate\Http\RedirectResponse
    {
        // flightBookingDbId too: a public booking made moments ago at Pay
        // isn't in the session yet, and _priceChangeBooking() checks it.
        session([
            'corporatePriceChange' => ['booking_id' => $booking->id, 'new_fare' => $newFare, 'other_fare' => $otherFare],
            'flightBookingDbId' => $booking->id,
            'bookingRef' => $booking->booking_ref,
        ]);

        return redirect()->route('flights.price-change');
    }

    /**
     * The booking waiting on a decision, if it belongs to whoever is asking:
     * a company's to its people; a public booking to the session checking it
     * out (the one that holds it as flightBookingDbId).
     */
    private function _priceChangeBooking(): ?FlightBooking
    {
        $change = session('corporatePriceChange');
        $company = app(CorporateContext::class)->company();

        if (! is_array($change)) {
            return null;
        }

        $query = FlightBooking::query()
            ->whereKey($change['booking_id'] ?? 0)
            ->where('payment_status', 'pending');

        if ($company !== null) {
            $query->where('company_id', $company->id);
        } else {
            $query->whereNull('company_id')->whereKey((int) session('flightBookingDbId'));
        }

        $booking = $query->first();

        return app(FlightPlatformHold::class)->payLaterExpired($booking) ? null : $booking;
    }

    public function priceChange()
    {
        $booking = $this->_priceChangeBooking();

        if (! $booking) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'There is no fare change waiting for you.']);
        }

        $oldFare = (float) data_get($booking->flight_snapshot, 'price', 0);
        $newFare = (float) session('corporatePriceChange.new_fare');
        $otherFare = session('corporatePriceChange.other_fare');
        $held = (array) $booking->flight_snapshot;

        return view('livewire.pages.flight.flight-price-change', [
            'booking' => $booking,
            'otherFare' => $otherFare ? [
                'before' => FareConditions::describe($held),
                'after' => FareConditions::describe($otherFare),
                'differences' => FareConditions::differences($held, $otherFare),
                'brands' => [$held['fareBrand'] ?? null, $otherFare['fareBrand'] ?? null],
            ] : null,
            'isPayLater' => app(FlightPlatformHold::class)->isPayLater($booking),
            // Someone back from an email on another device has no results to
            // return to.
            'backUrl' => session('searchParamsStore') ? route('air.flight-s') : route('air'),
            'oldFare' => $oldFare,
            'newFare' => $newFare,
            'newTotal' => (float) $booking->total_price + $newFare - $oldFare,
        ]);
    }

    /**
     * Prices the fare again, because SkyLink's token only lasts minutes. The
     * booker agreed to a specific price, so a further rise asks them again
     * rather than going ahead. Nothing is charged here.
     */
    public function acceptPriceChange(Request $request)
    {
        $booking = $this->_priceChangeBooking();

        if (! $booking) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'There is no fare change waiting for you.']);
        }

        $accepted = (float) session('corporatePriceChange.new_fare');
        $otherFare = session('corporatePriceChange.other_fare');
        $before = (array) $booking->flight_snapshot;
        $result = $this->_refreshBeforePayment($booking, 'accept', $accepted, $otherFare);

        if (! $result['ok']) {
            if ($result['reason'] === 'price_increased' && isset($result['current_price'])) {
                return $this->_askToAcceptNewPrice($booking, (float) $result['current_price'], $otherFare ? $result['flight'] : null)
                    ->with('priceRoseAgain', true);
            }

            return $result['reason'] === 'unconfirmed'
                ? redirect()->route('flights.price-change')->withErrors(['error' => $result['message']])
                : $this->_stopBeforePayment($booking, $result);
        }

        $booking->refresh();

        if ($otherFare) {
            $this->_logOtherFareAccepted($booking, $before);
        } elseif ($companyUser = app(CorporateContext::class)->user()) {
            ActivityLog::recordForCompanyUser(
                $companyUser,
                'company_fare_change_accepted',
                'Accepted a new fare on '.$booking->booking_ref,
                $booking,
                ['accepted_fare' => $accepted, 'fare' => data_get($booking->flight_snapshot, 'price')],
            );
        }

        session()->forget('corporatePriceChange');
        session(['bookingFlight' => $booking->flight_snapshot, 'flightBookingDbId' => $booking->id]);

        return redirect()->route('flights.payment.gateway')->with('status', 'The new fare has been applied. Nothing has been charged yet.');
    }

    /** What the customer gave up and got, on the booking's history. */
    private function _logOtherFareAccepted(FlightBooking $booking, array $before): void
    {
        $after = (array) $booking->flight_snapshot;
        $description = 'Accepted another fare on the same flight for '.$booking->booking_ref;
        $details = [
            'before' => ['fare' => $before['price'] ?? null] + FareConditions::describe($before),
            'after' => ['fare' => $after['price'] ?? null] + FareConditions::describe($after),
        ];

        $this->_logForCustomer('flight_other_fare_accepted', $description, $booking, $details);
    }

    /** On the booking's history, under the company user if one is booking. */
    private function _logForCustomer(string $action, string $description, FlightBooking $booking, array $details = []): void
    {
        if ($companyUser = app(CorporateContext::class)->user()) {
            ActivityLog::recordForCompanyUser($companyUser, $action, $description, $booking, $details);

            return;
        }

        // Written directly: record() would credit a member of staff who is
        // signed in to the same browser with the customer's choice.
        ActivityLog::query()->create([
            'action' => $action,
            'description' => $description,
            'subject_type' => $booking->getMorphClass(),
            'subject_id' => $booking->getKey(),
            'properties' => $details,
        ]);
    }

    // =========================================================================
    //  A card payment on a reference the booking has since replaced
    // =========================================================================

    /**
     * A booking holds one payment reference, and a new amount needs a new one.
     * The customer can still have the old payment page open, so the old
     * reference is kept for _latePayment() to recognise.
     */
    private function _rememberReplacedReference(FlightBooking $booking, string $flow): void
    {
        // A paid reference is replaced when the next TravelFlex payment starts;
        // that one is finished with, not left open in a tab.
        if (blank($booking->payment_reference) || $booking->payment_gateway !== 'seerbit'
            || ! in_array($booking->payment_status, ['pending', 'failed'], true) || $booking->payment_flow !== $flow) {
            return;
        }

        ActivityLog::query()->create([
            'action' => 'flight_payment_reference_replaced',
            'description' => $booking->payment_reference,
            'subject_type' => $booking->getMorphClass(),
            'subject_id' => $booking->getKey(),
            'properties' => ['amount' => (float) $booking->payment_amount],
        ]);
    }

    /**
     * If this reference was replaced and the customer has paid on it anyway,
     * support is told and the booking stops taking payments. Nothing is booked
     * automatically: the amount paid isn't the one agreed. The callback and
     * the webhook both come here, so it acts once.
     *
     * Returns what to tell the customer, or null when it isn't a late payment.
     */
    private function _latePayment(string $reference, SeerbitPaymentService $seerbit): ?string
    {
        $booking = ActivityLog::query()
            ->where('action', 'flight_payment_reference_replaced')
            ->where('description', $reference)
            ->latest('id')
            ->first()
            ?->subject;

        if (! $booking instanceof FlightBooking) {
            return null;
        }

        try {
            $verification = $seerbit->verifyPayment($reference);
        } catch (\Throwable $exception) {
            report($exception);
            $verification = ['ok' => false, 'query_succeeded' => false];
        }

        if (! ($verification['ok'] ?? false)) {
            if ($verification['query_succeeded'] ?? true) {
                return null;
            }

            // SeerBit may not tell us again, so a person has to look.
            if (Cache::add('flight-late-payment-unchecked:'.$reference, true, now()->addDay())) {
                $this->_sendTicketingFailureAlert($booking, 'The customer may have paid on an old payment page, after the price had changed (SeerBit reference '.$reference.'). SeerBit could not be reached to check. Look the reference up there, then rebook or refund if it was paid.');
            }

            return 'We could not check your payment for '.$booking->booking_ref.' yet. Our team has been alerted and will contact you if you were charged. Please do not pay again.';
        }

        $message = 'We received your payment for '.$booking->booking_ref.', but the price had changed since you opened that payment page. Our team has been alerted and will contact you shortly. Please do not pay again.';
        $lock = Cache::lock('flight-late-payment:'.$reference, 60);

        if (! $lock->get()) {
            return $message;
        }

        try {
            if (ActivityLog::query()->where('action', 'flight_late_payment')->where('description', $reference)->exists()) {
                return $message;
            }

            $booking->refresh();
            $unpaid = in_array($booking->payment_status, ['pending', 'failed'], true);

            ActivityLog::query()->create([
                'action' => 'flight_late_payment',
                'description' => $reference,
                'subject_type' => $booking->getMorphClass(),
                'subject_id' => $booking->getKey(),
                'properties' => ['booking_was_unpaid' => $unpaid],
            ]);

            if ($unpaid) {
                $booking->update(['payment_status' => 'paid', 'booking_status' => 'failed']);
            }

            $this->_sendTicketingFailureAlert($booking->fresh(), $unpaid
                ? 'Paid on an old payment page, after the price had changed (SeerBit reference '.$reference.'). Nothing was reserved. Check the amount received, then rebook or refund.'
                : 'A second card payment arrived for this booking, on an old payment page (SeerBit reference '.$reference.'). Refund it.');

            return $message;
        } finally {
            $lock->release();
        }
    }

    // =========================================================================
    //  booking() — show Livewire booking form
    // =========================================================================
    public function booking()
    {
        if (! session()->has('bookingFlight')) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'No flight selected.']);
        }

        return view('livewire.pages.flight.flight-booking');
    }

    // =========================================================================
    //  book() — "Confirm & Pay" clicked on review step
    //  WebFare  → save to session → redirect to gateway page
    //  Public/Private → call book API (hold) → redirect to payment options
    // =========================================================================
    public function book(Request $request)
    {
        $validated = $request->validate([
            'fare_source_code' => 'required|string',
            // Same reason select() takes this as nullable: SkyLink has no
            // session id at all, so bookingSessionId is legitimately '' for
            // every SkyLink fare. Requiring it here rejected the booking at
            // the final step with "The session id field is required.", bounced
            // the customer back to step 1 and lost everything they had typed.
            // Nothing in book() reads this value — the TravelNext calls that
            // genuinely need it take it from session('bookingSessionId') — so
            // it was only ever acting as a gate against one supplier.
            'session_id' => 'nullable|string',
            'contact.email' => 'required|email',
            'contact.phone' => 'required|string|min:7',
            'contact.area_code' => 'required|string',
            'contact.country_code' => 'required|string',
            'passengers' => 'required|array|min:1',
            'passengers.*.type' => 'required|in:ADT,CHD,INF',
            'passengers.*.title' => 'required|in:Mr,Mrs,Ms,Miss,Dr,Master',
            'passengers.*.first_name' => 'required|string|max:100',
            'passengers.*.last_name' => 'required|string|max:100',
            'passengers.*.gender' => 'required|in:M,F',
            'passengers.*.dob' => 'required|date',
            'passengers.*.nationality' => 'required|string|size:2',
            'passengers.*.passport_no' => 'nullable|string|max:20',
            'passengers.*.passport_issue_country' => 'nullable|string|size:2',
            'passengers.*.passport_issue_date' => 'nullable|date',
            'passengers.*.passport_exp' => 'nullable|date|after:today',
            'passengers.*.frequent_flyer_number' => 'nullable|string|max:30',
            'passengers.*.saved_traveller_id' => 'nullable|integer',
            'passengers.*.save_traveller' => 'nullable',
            'cost_code' => 'nullable|string|max:100',
            'extra_baggage' => 'nullable|array',
            'extra_meal' => 'nullable|array',
            'intent' => 'nullable|in:booking,travelflex',
            'pay_later' => 'nullable|boolean',
        ]);

        // Saved travellers' passports join the booking here, on the server.
        $companyUser = app(CorporateContext::class)->user();
        $travellers = app(CompanyTravellers::class);
        $validated = $travellers->fillBooking($validated, $companyUser);

        $this->_validateBookingPassengers($validated);
        $this->_validatePassengerCountsAgainstSearch($validated['passengers']);

        if ($companyUser) {
            $validated = $travellers->saveTicked($validated, $companyUser);
            session(['bookingCostCode' => filled($validated['cost_code'] ?? null) ? trim($validated['cost_code']) : null]);
        }

        // Persist passenger + contact to session for downstream payment steps
        session([
            'bookingContact' => $validated['contact'],
            'bookingPassengers' => $validated['passengers'],
            'extraBaggage' => $request->input('extra_baggage', []),
            'extraMeal' => $request->input('extra_meal', []),
        ]);

        // ── Collect selected extra services ────────────────────────────────
        $selectedExtras = $this->_collectSelectedExtras($request);
        session(['selectedExtras' => $selectedExtras]);

        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;
        $dbBooking = session('flightBookingDbId')
            ? FlightBooking::find(session('flightBookingDbId'))
            : null;
        if (empty($mappedFlight) && $dbBooking) {
            $mappedFlight = $dbBooking->flight_snapshot ?? [];
        }
        if (empty($mappedFlight)) {
            return redirect()->route('air.flight-s')->withErrors([
                'error' => 'Your selected flight has expired. Please search again.',
            ]);
        }

        // Checked before a hold is placed or a pay-first checkout continues.
        if ($refused = $this->_refuseIfSupplierOff($mappedFlight, $dbBooking)) {
            return $refused;
        }

        $fareType = strtolower($mappedFlight['fareType'] ?? 'public');
        $checkoutIntent = $validated['intent'] ?? session('bookingIntent', 'booking');
        $travelFlexIneligibleReason = null;

        if ($checkoutIntent === 'travelflex') {
            session(['bookingIntent' => 'travelflex']);

            // (A WebFare is never eligible — _travelFlexEligibility() says so —
            // which is why there is no WebFare branch here.)
            $travelFlexEligibility = $this->_travelFlexEligibility($mappedFlight);
            if (! $travelFlexEligibility['eligible']) {
                $travelFlexIneligibleReason = $travelFlexEligibility['reason'];
                session()->forget('bookingIntent');
            } elseif (app(FlightPlatformHold::class)->applies($mappedFlight)) {
                return $this->_placePlatformHold($mappedFlight, $validated);
            }
        }

        // ── Hold and pay later, on our side: an API that can't hold seats
        // gets nothing until the customer pays. (TravelNext holds with the
        // airline in the Public/Private flow below, so the choice is moot.)
        if ($request->boolean('pay_later') && $checkoutIntent !== 'travelflex') {
            $platformHold = app(FlightPlatformHold::class);

            if ($platformHold->isPayLater($dbBooking) || $platformHold->offersPayLater($mappedFlight)) {
                return $this->_placePayLaterHold($mappedFlight, $validated, $dbBooking);
            }

            // The limit passed while the form was open.
            if ($platformHold->tooSoonToPayLater($mappedFlight)) {
                return redirect()->route('flights.payment.gateway')->withErrors(['error' => FlightPlatformHold::TOO_SOON]);
            }
        }

        // ── SkyLink: always gateway-only, pay first — /reserve creates an
        // instant, unconditional, billable PNR with no hold concept, unlike
        // TravelNext's Public/Private "hold now, pay later" flow below. A
        // TravelFlex booking was held on our side above; anything reaching
        // here is a straight card purchase.
        if (($mappedFlight['source'] ?? null) === 'skylink') {
            if ($travelFlexIneligibleReason) {
                return redirect()->route('flights.payment.gateway')
                    ->withErrors(['error' => $travelFlexIneligibleReason]);
            }

            return redirect()->route('flights.payment.gateway');
        }

        // ── WebFare: go to payment FIRST, then book ───────────────────────────
        if ($fareType === 'webfare') {
            return redirect()->route('flights.payment.gateway');
        }

        // ── Public / Private: book now (hold), then collect payment ───────────
        $result = $this->_callBookApi($validated, $request);

        if ($result['error']) {
            return back()->withErrors(['error' => $result['message']]);
        }

        $apiResponse = $result['data'];
        $bookResult = $apiResponse['BookFlightResponse']['BookFlightResult'] ?? [];
        $success = filter_var($bookResult['Success'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $uniqueId = $bookResult['UniqueID'] ?? '';
        $tktTimeLimit = $bookResult['TktTimeLimit'] ?? '';

        if (! $success || empty($uniqueId)) {
            $errMsg = $this->_extractApiErrorMessage($bookResult, 'Booking failed. Please try again.');

            return back()->withErrors(['error' => $errMsg]);
        }

        $dbBooking = $this->_persistBooking($mappedFlight, $validated, $apiResponse, [
            'unique_id' => $uniqueId,
            'booking_status' => 'on_hold',
            'payment_status' => 'pending',
            'tkt_time_limit' => $tktTimeLimit ?: null,
            'extra_services_snapshot' => session('selectedExtras', []),
        ]);

        session([
            'bookingConfirmation' => $apiResponse,
            'bookingUniqueId' => $uniqueId,           // API hold/ticket ref — NOT shown as booking ref
            'bookingRef' => $dbBooking->booking_ref, // OUR internal booking reference
            'bookingTktTimeLimit' => $tktTimeLimit,
            'bookingStatus' => $bookResult['Status'] ?? '',
            'flightBookingDbId' => $dbBooking->id,
        ]);

        $this->_sendPendingEmail($dbBooking, 'hold');

        if ($travelFlexIneligibleReason) {
            return redirect()->route('flights.payment.options')
                ->withErrors(['flex_error' => $travelFlexIneligibleReason]);
        }

        if (session('bookingIntent') === 'travelflex') {
            $travelFlexEligibility = $this->_travelFlexEligibility($mappedFlight);
            if ($travelFlexEligibility['eligible']) {
                session(['travelFlexRedirectTarget' => 'plan']);

                return redirect()->route('flights.travelflex.fastcredit');
            }

            session()->forget('bookingIntent');

            return redirect()->route('flights.payment.options')
                ->withErrors(['flex_error' => $travelFlexEligibility['reason']]);
        }

        return redirect()->route('flights.payment.options');
    }

    // =========================================================================
    //  paymentGateway() - WebFare payment page
    // =========================================================================
    public function paymentGateway()
    {
        if (! session()->has('bookingFlight')) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Session expired.']);
        }

        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;

        // Don't show a pay page for an API that can no longer take the booking.
        if ($refused = $this->_refuseIfSupplierOff($mappedFlight, $this->_sessionBooking())) {
            return $refused;
        }

        $sessionBooking = $this->_sessionBooking();

        if ($refused = $this->_refuseIfPayLaterExpired($sessionBooking)) {
            return $refused;
        }

        $extraServices = session('extraServices', []);
        $selectedExtras = session('selectedExtras', []);

        // Calculate extras total for display
        $extrasTotal = 0.0;
        if (! empty($selectedExtras)) {
            foreach ($selectedExtras as $category) {
                if (is_array($category)) {
                    foreach ($category as $item) {
                        if (isset($item['line_total'])) {
                            $extrasTotal += (float) $item['line_total'];
                        } elseif (isset($item['unit_price'])) {
                            $extrasTotal += (float) $item['unit_price'];
                        }
                    }
                }
            }
        }

        return view('livewire.pages.flight.flight-payment-gateway', [
            'flight' => $mappedFlight,
            'contact' => session('bookingContact', []),
            // The page states who is being ticketed; it previously showed the
            // contact email alone, with no way to check the names one last time.
            'passengers' => session('bookingPassengers', []),
            'selectedExtras' => $selectedExtras,
            'extraServices' => $extraServices,
            'extrasTotal' => $extrasTotal,
            'payLaterUntil' => app(FlightPlatformHold::class)->isPayLater($sessionBooking) && $sessionBooking->payment_status === 'pending'
                ? $sessionBooking->tkt_time_limit
                : null,
        ]);
    }

    // =========================================================================
    //  processGatewayPayment() — WebFare: simulate payment → call book API
    // =========================================================================
    public function processGatewayPayment(Request $request)
    {
        $contact = session('bookingContact', []);
        $passengers = session('bookingPassengers', []);

        if (empty($contact) || empty($passengers)) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Session expired. Please start over.']);
        }

        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;

        if (($mappedFlight['source'] ?? null) === 'skylink') {
            return $this->_startSeerbitPayment('skylink_reserve_full');
        }

        return $this->_startSeerbitPayment('webfare_full');
    }

    // =========================================================================
    //  paymentOptions() — Non-LCC: 3-option payment page (booking already on hold)
    // =========================================================================
    public function paymentOptions()
    {
        if (! session()->has('bookingUniqueId')) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'No booking found.']);
        }

        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;
        $bookingRef = session('bookingRef', '');
        $dbBooking = session('flightBookingDbId') ? FlightBooking::find(session('flightBookingDbId')) : null;
        if ($dbBooking && $dbBooking->tkt_time_limit && $dbBooking->tkt_time_limit->isPast()) {
            return redirect()->route('air.flight-s')->withErrors([
                'error' => 'This airline hold has expired. Please search again for a current fare.',
            ]);
        }
        $selectedExtras = session('selectedExtras', []);
        $extrasTotal = $this->_selectedExtrasTotal($selectedExtras);

        return view('livewire.pages.flight.flight-payment-options', [
            'flight' => $mappedFlight,
            'uniqueId' => session('bookingUniqueId'),
            'bookingRef' => $bookingRef,
            'tktTimeLimit' => session('bookingTktTimeLimit'),
            'contact' => session('bookingContact', []),
            'passengers' => session('bookingPassengers', []),
            'dbId' => session('flightBookingDbId'),
            'selectedExtras' => $selectedExtras,
            'extrasTotal' => $extrasTotal,
        ]);
    }

    // =========================================================================
    //  resumePaymentOptions() - Restore a held booking from email and reopen payment options
    // =========================================================================
    public function resumePaymentOptions(Request $request, string $bookingRef)
    {
        $booking = FlightBooking::where('booking_ref', $bookingRef)->firstOrFail();

        if (! $request->hasValidSignature()) {
            abort(403);
        }

        if (empty($booking->unique_id)) {
            return redirect()->route('air.flight-s')->withErrors([
                'error' => 'This booking cannot be resumed because no hold reference was found.',
            ]);
        }

        if ($booking->ticket_ordered || $booking->booking_status === 'ticketed') {
            $this->_primeBookingSession($booking);
            session([
                'paymentMethod' => $booking->payment_method,
                'bookingStatus' => strtoupper((string) $booking->booking_status),
            ]);

            return redirect()->route('flights.confirmation');
        }

        if ($booking->tkt_time_limit && now()->greaterThan($booking->tkt_time_limit)) {
            return redirect()->route('air.flight-s')->withErrors([
                'error' => 'This booking hold has already expired. Please search again for a fresh fare.',
            ]);
        }

        $this->_primeBookingSession($booking);

        return redirect()->route('flights.payment.options');
    }

    // =========================================================================
    //  bankTransferNotify() — User clicks "I have made payment"
    // =========================================================================
    public function bankTransferNotify(Request $request)
    {
        abort_if(config('travelwheel.travelflex_bank_accounts', []) === [], 503, 'Bank transfer is unavailable.');

        $request->validate([
            'payment_reference' => 'required|string|min:3|max:100',
        ]);

        $dbId = session('flightBookingDbId');
        $uniqueId = session('bookingUniqueId');

        if (! $uniqueId) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Session expired.']);
        }

        if ($dbId && $dbBooking = FlightBooking::find($dbId)) {
            if ($refused = $this->_refuseIfCompanyNotActive($dbBooking)) {
                return $refused;
            }

            if ($dbBooking->payment_method === 'wallet') {
                return $this->_redirectAfterWalletAlreadyUsed($dbBooking);
            }

            $this->_assertHeldBookingPayable($dbBooking, 0);
            $dbBooking->update([
                'payment_method' => 'bank_transfer',
                'payment_status' => 'awaiting_bank_transfer',
                'bank_transfer_reference' => $request->input('payment_reference'),
                'bank_transfer_notified_at' => now(),
            ]);
            $this->_sendPendingEmail($dbBooking, 'bank_transfer');
            $this->_clearCheckoutSession($dbBooking->fresh(), [
                'paymentMethod' => 'bank_transfer',
            ]);
        }

        session(['paymentMethod' => 'bank_transfer']);

        return redirect()->route('flights.pending');
    }

    // =========================================================================
    //  processTicketPayment() - Gateway payment for a held booking
    // =========================================================================
    public function processTicketPayment(Request $request)
    {
        $uniqueId = session('bookingUniqueId');
        $dbId = session('flightBookingDbId');

        if (! $uniqueId) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Session expired.']);
        }

        $booking = $dbId ? FlightBooking::find($dbId) : null;
        if (! $booking) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Booking record not found.']);
        }

        $this->_assertHeldBookingPayable($booking);

        return $this->_startSeerbitPayment('held_ticket_full');
    }

    public function seerbitCallback(Request $request, SeerbitPaymentService $seerbit)
    {
        $reference = $request->input('paymentReference')
            ?? $request->input('reference')
            ?? $request->input('trxref')
            ?? session('seerbitPaymentReference');

        if (! $reference) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Payment reference missing.']);
        }

        $booking = FlightBooking::where('payment_reference', $reference)->first();
        if (! $booking && ($late = $this->_latePayment((string) $reference, $seerbit))) {
            return redirect()->route('air.flight-s')->withErrors(['error' => $late]);
        }
        if (! $booking) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Payment record not found.']);
        }

        $lock = Cache::lock('flight-payment-processing:'.$booking->id, 300);
        if (! $lock->get()) {
            $booking = $booking->fresh();
            $this->_prepareSeerbitStatusSession($booking, $reference);

            if ($this->_seerbitPublicStatus($booking)['state'] === 'complete') {
                return $this->_redirectAfterSeerbitFlow($booking);
            }

            return redirect()->route('payments.seerbit.processing');
        }

        try {
            return $this->_processSeerbitCallback($request, $seerbit, $booking->fresh(), $reference);
        } finally {
            $lock->release();
        }
    }

    public function seerbitProcessing()
    {
        $booking = $this->_seerbitSessionBooking();
        if (! $booking) {
            return redirect()->route('air.flight-s')->withErrors([
                'error' => 'We could not find the payment being processed. Please contact support if you were debited.',
            ]);
        }

        $this->_prepareSeerbitStatusSession($booking, (string) $booking->payment_reference);
        $status = $this->_seerbitPublicStatus($booking);

        if ($status['state'] === 'complete') {
            return $this->_redirectAfterSeerbitFlow($booking);
        }

        return view('livewire.pages.flight.flight-payment-processing', [
            'booking' => $booking,
            'paymentStatus' => $status,
        ]);
    }

    public function seerbitStatus()
    {
        $booking = $this->_seerbitSessionBooking();
        if (! $booking) {
            return response()->json([
                'state' => 'missing',
                'headline' => 'Payment status unavailable',
                'message' => 'We could not find this payment in your current session. Please contact support if you were debited.',
            ], 404);
        }

        $this->_prepareSeerbitStatusSession($booking, (string) $booking->payment_reference);
        $status = $this->_seerbitPublicStatus($booking);

        if ($status['state'] === 'complete') {
            $status['redirect_url'] = $this->_seerbitRedirectUrl($booking);
        }

        return response()
            ->json($status)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    private function _processSeerbitCallback(
        Request $request,
        SeerbitPaymentService $seerbit,
        FlightBooking $booking,
        string $reference,
    ) {
        if ($booking->payment_method === 'wallet') {
            return $this->_handleCardPaymentOnWalletBooking($booking, $seerbit, $reference);
        }

        if ($booking->payment_verified_at && in_array($booking->booking_status, ['confirmed', 'ticketed', 'ticketing_failed', 'failed'], true)) {
            $this->_sendPaymentReceipt($booking);
            $this->_primeBookingSession($booking);
            session(['paymentMethod' => $booking->payment_method]);

            return $this->_redirectAfterSeerbitFlow($booking);
        }

        try {
            $verification = $seerbit->verifyPayment($reference);
        } catch (\Throwable $exception) {
            Log::error('SeerBit payment verification could not start', [
                'booking_ref' => $booking->booking_ref,
                'payment_reference' => $reference,
                'error' => $exception->getMessage(),
            ]);

            return $this->_redirectAfterSeerbitFailure(
                $booking,
                'We could not confirm the payment yet. Please retry shortly. Your booking remains pending.'
            );
        }
        $expectedAmount = round((float) $booking->payment_amount, 2);
        $verifiedAmount = $verification['amount'] === null ? null : round((float) $verification['amount'], 2);
        $amountMatches = $verifiedAmount !== null && $verifiedAmount >= $expectedAmount;
        $currencyMatches = empty($verification['currency'])
            || strtoupper((string) $verification['currency']) === strtoupper((string) $booking->payment_currency);

        if (! ($verification['query_succeeded'] ?? true)) {
            Log::warning('SeerBit payment verification temporarily unavailable', [
                'booking_ref' => $booking->booking_ref,
                'payment_reference' => $reference,
            ]);

            return $this->_redirectAfterSeerbitFailure(
                $booking,
                'We could not confirm the payment yet. Please retry shortly. Your booking remains pending.'
            );
        }

        if (! $verification['ok'] || ! $amountMatches || ! $currencyMatches) {
            $booking->update([
                'payment_status' => 'failed',
                'payment_gateway_response' => $verification['raw'] ?? [],
            ]);

            Log::warning('SeerBit payment verification rejected', [
                'booking_ref' => $booking->booking_ref,
                'payment_reference' => $reference,
                'expected_amount' => $expectedAmount,
                'verified_amount' => $verifiedAmount,
                'expected_currency' => $booking->payment_currency,
                'verified_currency' => $verification['currency'] ?? null,
            ]);

            return $this->_redirectAfterSeerbitFailure($booking, 'Payment could not be verified. Please contact support if you were debited.');
        }

        $booking->update([
            'payment_verified_at' => now(),
            'payment_charged_amount' => $verifiedAmount,
            'payment_gateway_response' => $verification['raw'] ?? [],
        ]);

        $booking = $booking->fresh();

        $this->_primeBookingSession($booking);
        session([
            'seerbitPaymentReference' => $reference,
            'paymentMethod' => $booking->payment_method,
        ]);

        $response = match ($booking->payment_flow) {
            'webfare_full' => $this->_completeWebfarePayment($booking, $request),
            'skylink_reserve_full' => $this->_completeSkylinkReservation($booking),
            'held_ticket_full' => $this->_completeHeldTicketPayment($booking),
            'travelflex_down_payment' => $this->_completeTravelFlexPayment($booking, $request),
            'travelflex_fees_payment' => $this->_completeTravelFlexFeesPayment($booking, $request),
            default => redirect()->route('air.flight-s')->withErrors(['error' => 'Unknown payment flow.']),
        };

        $this->_sendPaymentReceipt($booking->fresh());

        return $response;
    }

    public function seerbitWebhook(Request $request, SeerbitPaymentService $seerbit)
    {
        $reference = $request->input('paymentReference')
            ?? $request->input('data.paymentReference')
            ?? $request->input('data.payments.paymentReference')
            ?? $request->input('reference');

        $status = 'received';

        // SeerBit has one webhook address, so wallet top-ups arrive here too.
        if ($reference && $topUp = CompanyWalletTopUp::where('reference', $reference)->first()) {
            return response()->json([
                'ackReference' => $request->header('ackReference', $reference),
                'status' => app(CompanyWalletTopUps::class)->settleCard($topUp),
            ]);
        }

        if ($reference && $booking = FlightBooking::where('payment_reference', $reference)->first()) {
            $lock = Cache::lock('flight-payment-processing:'.$booking->id, 300);

            if ($lock->get()) {
                try {
                    $this->_processSeerbitCallback($request, $seerbit, $booking->fresh(), $reference);
                    $status = 'processed';
                } catch (\Throwable $exception) {
                    $status = 'deferred';
                    Log::warning('SeerBit webhook completion deferred', [
                        'booking_id' => $booking->id,
                        'error_type' => $exception::class,
                    ]);
                } finally {
                    $lock->release();
                }
            } else {
                $status = 'processing';
            }
        } elseif ($reference) {
            $this->_latePayment((string) $reference, $seerbit);
        }

        return response()->json([
            'ackReference' => $request->header('ackReference', $reference ?: Str::uuid()->toString()),
            'status' => $status,
        ]);
    }

    // =========================================================================
    //  travelFlexBankTransfer() — User clicks "I have made payment" on TravelFlex
    // =========================================================================
    public function travelFlexBankTransfer(Request $request)
    {
        abort_if(config('travelwheel.travelflex_bank_accounts', []) === [], 503, 'Bank transfer is unavailable.');

        $request->validate([
            'payment_reference' => 'required|string|min:3|max:100',
        ]);

        $currentPlan = session('travelFlexPlan', []);
        if (empty($currentPlan)) {
            return redirect()->route('flights.travelflex')
                ->withErrors(['error' => 'TravelFlex plan missing. Please choose your repayment plan again.']);
        }

        if ($this->_isPlatformHeld($this->_sessionBooking())) {
            return redirect()->route('flights.travelflex')->withErrors(['error' => self::CARD_ONLY]);
        }

        $application = TravelFlexApplication::with('booking')->findOrFail((int) session('travelFlexApplicationId'));
        app(TravelFlexFlowService::class)->assertApprovedForDeposit($application);

        $tfPlan = $this->_normalizeTravelFlexPlan(
            (int) data_get($currentPlan, 'down_percent', 30),
            (string) data_get($currentPlan, 'repayment_plan', ''),
            'bank_transfer',
        );
        session(['travelFlexPlan' => $tfPlan]);

        // Two separate transfers: the deposit (equity) reference comes first, then
        // the admin + insurance fees reference, submitted back-to-back in one visit.
        $feesOwed = round((float) ($tfPlan['administration_fee'] ?? 0) + (float) ($tfPlan['insurance_fee'] ?? 0), 2);
        $downPaymentOwed = round((float) ($tfPlan['down_payment'] ?? 0), 2);
        $bookingFlight = session('bookingFlight', []);
        $paymentCurrency = strtoupper((string) data_get($bookingFlight, 'flight.currency', data_get($bookingFlight, 'currency', 'NGN')));
        // Approval may leave a legacy application in `pending` before the customer
        // has submitted anything. A reference (or a paid status), rather than the
        // status alone, is the reliable signal that the deposit step is complete.
        $isDepositStage = $application->deposit_status !== 'paid'
            && blank($application->deposit_reference);
        $reference = (string) $request->input('payment_reference');

        $application->update($isDepositStage
            ? ['deposit_status' => 'pending', 'deposit_reference' => $reference]
            : ['fees_status' => 'pending', 'fees_reference' => $reference]);

        // ── Update DB record if it exists (from the hold booking) ─────────────
        $dbId = session('flightBookingDbId');
        if ($dbId && $dbBooking = \App\Models\FlightBooking::find($dbId)) {
            $bookingPaymentUpdates = [
                'payment_method' => 'flex_bank_transfer',
                'payment_status' => 'awaiting_bank_transfer',
                'bank_transfer_notified_at' => now(),
                'extra_services_snapshot' => session('selectedExtras', []),
            ];
            if ($isDepositStage) {
                $bookingPaymentUpdates['bank_transfer_reference'] = $reference;
                $bookingPaymentUpdates['payment_amount'] = $downPaymentOwed;
                $bookingPaymentUpdates['payment_currency'] = $paymentCurrency;
            }
            $dbBooking->update($bookingPaymentUpdates);
            $this->_syncTravelFlexApplicationBooking($dbBooking);
            if ($isDepositStage) {
                $this->_sendPendingEmail($dbBooking, 'bank_transfer');
            }
        } else {
            // No existing DB record yet (booking hasn't been called yet for non-LCC)
            // Persist a new one
            $bookingFlight = session('bookingFlight', []);
            $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;
            $contact = session('bookingContact', []);
            $passengers = session('bookingPassengers', []);

            $dbBooking = $this->_persistBooking($mappedFlight, [
                'contact' => $contact,
                'passengers' => $passengers,
            ], [], [
                'unique_id' => session('bookingUniqueId', ''),
                'booking_status' => 'on_hold',
                'payment_method' => 'flex_bank_transfer',
                'payment_status' => 'awaiting_bank_transfer',
                'bank_transfer_reference' => $reference,
                'payment_amount' => $downPaymentOwed,
                'payment_currency' => $paymentCurrency,
                'bank_transfer_notified_at' => now(),
                'tkt_time_limit' => session('bookingTktTimeLimit'),
                'extra_services_snapshot' => session('selectedExtras', []),
            ]);

            session(['flightBookingDbId' => $dbBooking->id, 'bookingRef' => $dbBooking->booking_ref]);
            $this->_syncTravelFlexApplicationBooking($dbBooking);
            $this->_sendPendingEmail($dbBooking, 'bank_transfer');
        }

        session(['paymentMethod' => 'flex_bank_transfer']);

        if ($isDepositStage && $feesOwed > 0) {
            return redirect()->route('flights.travelflex.bank-transfer-form');
        }

        return redirect()->route('flights.travelflex.pending');
    }

    // =========================================================================
    //  travelFlexGateway() — Simulate payment → book API → TravelFlex confirmation
    // =========================================================================
    public function travelFlexGateway(Request $request)
    {
        $request->validate([
            'down_percent' => 'required|integer|between:30,90',
            'repayment_plan' => 'required|string',
        ]);

        $tfPlan = $this->_normalizeTravelFlexPlan(
            (int) $request->input('down_percent'),
            (string) $request->input('repayment_plan'),
            'gateway',
        );

        session(['travelFlexPlan' => $tfPlan]);

        $contact = session('bookingContact', []);
        $passengers = session('bookingPassengers', []);

        if (empty($contact) || empty($passengers)) {
            return redirect()->route('flights.travelflex')->withErrors(['error' => 'Session expired. Please start over.']);
        }

        $validatedData = [
            'fare_source_code' => session('bookingFlight.flight.fareSourceCode', session('bookingFlight.fareSourceCode', '')),
            'session_id' => session('bookingSessionId', ''),
            'contact' => $contact,
            'passengers' => $passengers,
        ];

        // ── Check if already booked on hold (Public/Private) ─────────────────
        $existingUniqueId = session('bookingUniqueId', '');
        $dbId = session('flightBookingDbId');

        if ($existingUniqueId) {
            // Already on hold — call ticket_order instead of book
            $dbBooking = $dbId ? FlightBooking::find($dbId) : null;
            $ticketResult = $dbBooking
                ? app(AdminTicketingService::class)->ticketOrder($dbBooking)
                : ['ok' => false, 'message' => 'Booking record not found.', 'response' => []];
            $ticketResponse = $ticketResult['response'] ?? [];
            $ticketSuccess = (bool) ($ticketResult['ok'] ?? false);

            if ($dbBooking) {
                $dbBooking->update([
                    'payment_method' => 'flex_gateway',
                    'payment_status' => 'paid',
                ]);
                if ($ticketSuccess) {
                    $this->_sendConfirmedEmail($dbBooking);
                } else {
                    $this->_sendTicketingFailureAlert($dbBooking->fresh(), $ticketResult['message'] ?: $this->_extractTicketOrderErrorMessage($ticketResponse), $ticketResponse);
                }
            }

            if (! $ticketSuccess) {
                return redirect()->route('flights.travelflex.confirmation')->withErrors([
                    'error' => 'Payment received, but ticket issuance needs manual processing. Our team has been notified.',
                ]);
            }

        } else {
            // WebFare — call book API now
            $result = $this->_callBookApi($validatedData, $request);

            if ($result['error']) {
                return redirect()->route('flights.travelflex')->withErrors(['error' => $result['message']]);
            }

            $apiResponse = $result['data'];
            $bookResult = $apiResponse['BookFlightResponse']['BookFlightResult'] ?? [];
            $success = filter_var($bookResult['Success'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $uniqueId = $bookResult['UniqueID'] ?? '';

            if (! $success || empty($uniqueId)) {
                $errMsg = $this->_extractApiErrorMessage($bookResult, 'Booking failed. Please contact support.');

                return redirect()->route('flights.travelflex')->withErrors(['error' => $errMsg]);
            }

            $bookingFlight = session('bookingFlight', []);
            $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;

            $dbBooking = $this->_persistBooking($mappedFlight, $validatedData, $apiResponse, [
                'unique_id' => $uniqueId,
                'booking_status' => 'confirmed',
                'payment_status' => 'paid',
                'payment_method' => 'flex_gateway',
                'extra_services_snapshot' => session('selectedExtras', []),
            ]);

            $this->_sendConfirmedEmail($dbBooking);

            session([
                'bookingConfirmation' => $apiResponse,
                'bookingUniqueId' => $uniqueId,           // API ref
                'bookingRef' => $dbBooking->booking_ref, // OUR ref
                'bookingStatus' => $bookResult['Status'] ?? 'CONFIRMED',
                'flightBookingDbId' => $dbBooking->id,
            ]);
        }

        session(['paymentMethod' => 'flex_gateway']);

        return redirect()->route('flights.travelflex.confirmation');
    }

    // =========================================================================
    //  travelFlexPending() — Bank transfer pending page (TravelFlex version)
    // =========================================================================
    public function travelFlexPending()
    {
        if (! session()->has('travelFlexPlan')) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'No TravelFlex plan found.']);
        }

        $dbId = session('flightBookingDbId');
        $dbBooking = $dbId ? \App\Models\FlightBooking::find($dbId) : null;
        $application = session('travelFlexApplicationId')
            ? TravelFlexApplication::find(session('travelFlexApplicationId'))
            : null;

        return view('livewire.pages.flight.flight-travelflex-pending', [
            'bookingRef' => session('bookingRef', $dbBooking?->booking_ref ?? ''),
            'application' => $application,
            'dbBooking' => $dbBooking,
        ]);
    }

    // =========================================================================
    //  travelFlexConfirmation() — Gateway paid + booked confirmation (TravelFlex)
    // =========================================================================
    public function travelFlexConfirmation()
    {
        if (! session()->has('travelFlexPlan')) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'No TravelFlex plan found.']);
        }

        $uniqueId = session('bookingUniqueId', '');
        $dbId = session('flightBookingDbId');
        $dbBooking = $dbId ? \App\Models\FlightBooking::find($dbId) : null;

        // ── Fetch live trip details after successful gateway payment ──────────
        $tripDetails = [];
        if ($uniqueId && $this->_usesTripDetailsApi($dbBooking)) {
            $tripDetails = $this->_callTripDetailsApi($uniqueId);
        }

        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;

        return view('livewire.pages.flight.flight-travelflex-confirmation', [
            'flight' => $mappedFlight,
            'dbBooking' => $dbBooking,
            'tripDetails' => $tripDetails,   // ← live API data
            'uniqueId' => $uniqueId ?: $dbBooking?->unique_id,      // API e-ticket ref
            'bookingRef' => session('bookingRef', $dbBooking?->booking_ref ?? ''), // OUR ref
            'contact' => session('bookingContact', ['email' => $dbBooking?->contact_email, 'phone' => $dbBooking?->contact_phone]),
            'passengers' => session('bookingPassengers', $dbBooking?->passengers_snapshot ?? []),
        ]);
    }

    // =========================================================================
    //  pending() — Bank transfer: awaiting manual confirmation
    // =========================================================================
    public function pending()
    {
        $dbId = session('flightBookingDbId');
        $dbBooking = $dbId ? FlightBooking::find($dbId) : null;

        if (! $dbBooking && ! session()->has('bookingUniqueId')) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'No booking found.']);
        }

        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;

        return view('livewire.pages.flight.flight-pending', [
            'flight' => $mappedFlight,
            'dbBooking' => $dbBooking,
            'uniqueId' => session('bookingUniqueId'),     // API hold ref
            'bookingRef' => session('bookingRef', $dbBooking?->booking_ref ?? ''), // OUR ref
            'tktTimeLimit' => session('bookingTktTimeLimit'),
            'contact' => session('bookingContact', []),
            'passengers' => session('bookingPassengers', []),
        ]);
    }

    // =========================================================================
    //  PRIVATE HELPERS
    // =========================================================================

    private function _startSeerbitPayment(string $flow)
    {
        $paymentScope = session('flightBookingDbId')
            ? 'booking:'.session('flightBookingDbId')
            : 'session:'.session()->getId();
        $lock = Cache::lock('flight-payment-initialize:'.sha1($paymentScope.':'.$flow), 45);

        if (! $lock->get()) {
            return back()->withErrors([
                'error' => 'Payment setup is already in progress. Please wait a moment and try again.',
            ]);
        }

        try {
            $sessionBooking = $this->_sessionBooking();

            if ($sessionBooking?->payment_method === 'wallet') {
                return $this->_redirectAfterWalletAlreadyUsed($sessionBooking);
            }

            // Paid, but the booking needs a person: never charge them twice.
            if ($flow === 'skylink_reserve_full' && $sessionBooking?->payment_status === 'paid') {
                return filled($sessionBooking->unique_id)
                    ? redirect()->route('flights.confirmation')
                    : redirect()->route('flights.payment.gateway')->withErrors([
                        'error' => 'We already have your payment for '.$sessionBooking->booking_ref.'. Our team is completing it with the airline and will contact you, so please do not pay again.',
                    ]);
            }

            // The last check before money moves, for the flows that start a
            // purchase. Never for a fees payment or a held ticket: by then a
            // deposit has been paid or a hold exists, and those always go on.
            if (in_array($flow, self::PURCHASE_STARTING_FLOWS, true)) {
                $bookingFlight = session('bookingFlight', []);

                if ($refused = $this->_refuseIfSupplierOff($bookingFlight['flight'] ?? $bookingFlight, $this->_sessionBooking())) {
                    return $refused;
                }
            }

            $booking = $this->_prepareSeerbitBooking($flow);

            // A signed link can reach here with no session, so this looks at
            // the booking's company rather than whoever is signed in.
            if ($refused = $this->_refuseIfCompanyNotActive($booking)) {
                return $refused;
            }

            // Refresh the SkyLink fare token before the card is charged, so it
            // is still live when the customer comes back from SeerBit. Only a
            // fare that is gone or dearer stops here, before money moves.
            if ($flow === 'skylink_reserve_full') {
                if ($refused = $this->_refuseIfPayLaterExpired($booking)) {
                    return $refused;
                }

                $refreshed = $this->_refreshBeforePayment($booking, 'card');

                if (! $refreshed['ok']) {
                    return $this->_stopBeforePayment($booking, $refreshed);
                }

                if ($lower = $this->_passOnLowerFare($booking->fresh(), $refreshed['flight'])) {
                    return $lower;
                }

                $booking = $booking->fresh();
            }

            $amount = $this->_paymentAmountForFlow($flow, $booking);
            $currency = $booking->currency ?: 'NGN';
            $existingRedirect = $this->_seerbitRedirectLink($booking->payment_gateway_response ?? []);
            $samePendingPayment = $booking->payment_status === 'pending'
                && $booking->payment_flow === $flow
                && filled($booking->payment_reference)
                && round((float) $booking->payment_amount, 2) === round($amount, 2)
                && strtoupper((string) $booking->payment_currency) === strtoupper($currency);

            if ($samePendingPayment && $existingRedirect) {
                session([
                    'flightBookingDbId' => $booking->id,
                    'bookingRef' => $booking->booking_ref,
                    'seerbitPaymentReference' => $booking->payment_reference,
                    'seerbitPaymentFlow' => $flow,
                ]);

                return redirect()->away($existingRedirect);
            }

            $reference = $samePendingPayment
                ? (string) $booking->payment_reference
                : $this->_generatePaymentReference();

            if (! $samePendingPayment) {
                $this->_rememberReplacedReference($booking, $flow);
            }

            $booking->update([
                'payment_reference' => $reference,
                'payment_gateway' => 'seerbit',
                'payment_flow' => $flow,
                'payment_amount' => $amount,
                'payment_currency' => $currency,
                'payment_method' => in_array($flow, ['travelflex_down_payment', 'travelflex_fees_payment'], true) ? 'flex_gateway' : 'gateway',
                'payment_status' => 'pending',
                'payment_initializing_at' => now(),
            ]);

            session([
                'flightBookingDbId' => $booking->id,
                'bookingRef' => $booking->booking_ref,
                'seerbitPaymentReference' => $reference,
                'seerbitPaymentFlow' => $flow,
            ]);

            $contact = session('bookingContact', []);
            $passengers = session('bookingPassengers', []);
            $lead = $passengers[0] ?? [];
            $fullName = trim(($lead['first_name'] ?? '').' '.($lead['last_name'] ?? '')) ?: ($contact['email'] ?? 'Travelwheel Customer');

            $seerbit = app(SeerbitPaymentService::class);
            $checkout = $seerbit->initializePayment([
                'amount' => number_format($amount, 2, '.', ''),
                'currency' => $currency,
                'paymentReference' => $reference,
                'email' => $contact['email'] ?? $booking->contact_email,
                'fullName' => $fullName,
                'mobileNumber' => $contact['phone'] ?? $booking->contact_phone,
                'callbackUrl' => route('payments.seerbit.callback', ['paymentReference' => $reference]),
                'productDescription' => $this->_paymentDescription($flow, $booking),
            ]);

            $booking->update([
                'payment_gateway_response' => $checkout['raw'],
                'payment_initializing_at' => null,
            ]);

            return redirect()->away($checkout['redirect_link']);
        } catch (\Throwable $e) {
            Log::error('Unable to start SeerBit payment', [
                'flow' => $flow,
                'error' => $e->getMessage(),
            ]);

            return $this->_redirectAfterSeerbitFailure(
                isset($booking) ? $booking : null,
                $e->getMessage() ?: 'Unable to start payment. Please try again.'
            );
        } finally {
            $lock->release();
        }
    }

    private function _seerbitRedirectLink(array $response): ?string
    {
        return data_get($response, 'data.payments.redirectLink')
            ?? data_get($response, 'data.redirectLink')
            ?? data_get($response, 'payments.redirectLink')
            ?? data_get($response, 'redirect_link');
    }

    private function _prepareSeerbitBooking(string $flow): FlightBooking
    {
        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;
        $contact = session('bookingContact', []);
        $passengers = session('bookingPassengers', []);
        $validatedData = [
            'fare_source_code' => session('bookingFlight.flight.fareSourceCode', session('bookingFlight.fareSourceCode', '')),
            'session_id' => session('bookingSessionId', ''),
            'contact' => $contact,
            'passengers' => $passengers,
        ];

        $dbId = session('flightBookingDbId');
        $booking = $dbId ? FlightBooking::find($dbId) : null;

        if (! $booking) {
            $booking = $this->_persistBooking($mappedFlight, $validatedData, [], [
                'unique_id' => session('bookingUniqueId', ''),
                'booking_status' => 'pending_payment',
                'payment_status' => 'pending',
                'payment_method' => in_array($flow, ['travelflex_down_payment', 'travelflex_fees_payment'], true) ? 'flex_gateway' : 'gateway',
                'extra_services_snapshot' => session('selectedExtras', []),
            ]);
        } else {
            if ($flow === 'held_ticket_full') {
                $this->_assertHeldBookingPayable($booking);
            }
            $booking->update([
                'payment_method' => in_array($flow, ['travelflex_down_payment', 'travelflex_fees_payment'], true) ? 'flex_gateway' : 'gateway',
                'extra_services_snapshot' => session('selectedExtras', $booking->extra_services_snapshot ?? []),
            ]);
        }

        if (in_array($flow, ['travelflex_down_payment', 'travelflex_fees_payment'], true)) {
            $this->_syncTravelFlexApplicationBooking($booking);
        }

        return $booking->fresh();
    }

    private function _assertHeldBookingPayable(FlightBooking $booking, int $minimumMinutes = 10): void
    {
        if ($booking->ticket_ordered || $booking->booking_status === 'ticketed') {
            throw ValidationException::withMessages([
                'payment' => 'This booking has already been ticketed.',
            ]);
        }

        if (! $booking->unique_id) {
            throw ValidationException::withMessages([
                'payment' => 'The airline hold reference is missing. Please restart checkout.',
            ]);
        }

        if ($booking->tkt_time_limit && $booking->tkt_time_limit->lte(now()->addMinutes($minimumMinutes))) {
            throw ValidationException::withMessages([
                'payment' => 'The airline hold no longer leaves enough time to verify payment and issue the ticket. Please search again.',
            ]);
        }
    }

    private function _completeWebfarePayment(FlightBooking $booking, Request $request)
    {
        $validatedData = [
            'fare_source_code' => $booking->fare_source_code,
            'session_id' => $booking->session_id,
            'contact' => session('bookingContact', []),
            'passengers' => session('bookingPassengers', []),
        ];

        $paidBy = $booking->payment_method === 'wallet' ? 'wallet' : 'gateway';

        $result = $this->_callBookApi($validatedData, $request);
        if ($result['error']) {
            if ($paidBy === 'wallet' && ($result['outcome'] ?? 'unclear') === 'refused') {
                return $this->_returnWalletMoney($booking, $result['message']);
            }

            $booking->update(['payment_status' => 'paid', 'booking_status' => 'failed']);

            if ($paidBy === 'wallet') {
                return $this->_holdWalletMoneyForReview($booking, $result['message']);
            }

            return redirect()->route('flights.payment.gateway')->withErrors(['error' => $result['message']]);
        }

        $apiResponse = $result['data'];
        $bookResult = $apiResponse['BookFlightResponse']['BookFlightResult'] ?? [];
        $success = filter_var($bookResult['Success'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $uniqueId = $bookResult['UniqueID'] ?? '';

        if (! $success || empty($uniqueId)) {
            $errMsg = $this->_extractApiErrorMessage($bookResult, 'Booking failed after payment. Please contact support.');

            // Told "no" by the supplier. A "yes" with no reference is unclear.
            if ($paidBy === 'wallet' && ! $success) {
                $booking->update(['booking_api_response' => $apiResponse]);

                return $this->_returnWalletMoney($booking, $errMsg);
            }

            $booking->update(['payment_status' => 'paid', 'booking_status' => 'failed', 'booking_api_response' => $apiResponse]);

            if ($paidBy === 'wallet') {
                return $this->_holdWalletMoneyForReview($booking, $errMsg);
            }

            return redirect()->route('flights.payment.gateway')->withErrors(['error' => $errMsg]);
        }

        $booking->update([
            'unique_id' => $uniqueId,
            'booking_status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => $paidBy,
            'booking_api_response' => $apiResponse,
        ]);

        $this->_sendConfirmedEmail($booking->fresh());

        session([
            'bookingConfirmation' => $apiResponse,
            'bookingUniqueId' => $uniqueId,
            'bookingRef' => $booking->booking_ref,
            'bookingStatus' => $bookResult['Status'] ?? 'CONFIRMED',
            'flightBookingDbId' => $booking->id,
            'paymentMethod' => $paidBy,
        ]);

        $this->_clearCheckoutSession($booking->fresh(), [
            'bookingStatus' => $bookResult['Status'] ?? 'CONFIRMED',
        ]);

        return redirect()->route('flights.confirmation');
    }

    // =========================================================================
    //  _completeSkylinkReservation() — mirrors _completeWebfarePayment() above,
    //  but calls SkylinkFlightService::reserve() instead of TravelNext's book
    //  API. Payment is already captured by this point (SeerBit verified in
    //  _processSeerbitCallback() before dispatching here), so a reserve()
    //  failure is a "money taken, nothing issued" situation — same category
    //  as a TravelNext ticketing failure — and gets the same ops alert.
    // =========================================================================
    /**
     * Reserves a paid booking with SkyLink and records the outcome on it:
     * confirmed with its PNR, or failed with support alerted. Payment has
     * already been taken either way.
     *
     * @return array{ok: bool, message: string, pnr: string, data: array}
     */
    private function _reserveSkylink(FlightBooking $booking, string $paymentMethod = 'gateway'): array
    {
        $result = app(SkylinkFlightService::class)->reserve(
            $booking->fare_source_code,
            $this->_buildSkylinkTravellers((array) ($booking->passengers_snapshot ?? []), [
                'email' => $booking->contact_email,
                'phone' => $booking->contact_phone,
                'country_code' => $booking->contact_country_code,
            ]),
            [
                'adults' => $booking->adult_count,
                'children' => $booking->child_count,
                'infants' => $booking->infant_count,
            ],
            ['context' => [
                'route' => $booking->route,
                'cabin' => $booking->cabin,
                'trip_type' => $booking->trip_type,
            ]],
        );

        $pnr = $result['data']['pnr'] ?? $result['data']['bookingReference'] ?? '';

        // The caller returns the wallet money, so there's no failure to record.
        if ($paymentMethod === 'wallet' && $result['error'] && ($result['outcome'] ?? 'unclear') === 'refused') {
            return ['ok' => false, 'refused' => true, 'message' => (string) $result['message'], 'pnr' => '', 'data' => []];
        }

        if ($result['error'] || empty($pnr)) {
            $message = $result['error']
                ? ($result['message'] ?: 'SkyLink reservation failed after payment.')
                : 'SkyLink reservation succeeded but returned no PNR.';

            $booking->update([
                'payment_status' => 'paid',
                'booking_status' => 'failed',
                'booking_api_response' => $result['data'] ?? [],
            ]);
            // A wallet payment raises its own alert, with what to do about the money.
            if ($paymentMethod !== 'wallet') {
                $this->_sendTicketingFailureAlert($booking->fresh(), $message, $result['data'] ?? []);
            }

            return ['ok' => false, 'message' => $message, 'pnr' => '', 'data' => $result['data'] ?? []];
        }

        $booking->update([
            'unique_id' => $pnr,
            'booking_status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => $paymentMethod,
            // SkyLink's reserve holds the seat until this deadline unless a
            // ticket is issued first. Stored where TravelNext's hold deadline
            // lives, so the admin deadline column, the expired-hold filter and
            // the system health check all see SkyLink bookings too.
            'tkt_time_limit' => filled($result['data']['ticketDeadlineAt'] ?? null)
                ? Carbon::parse($result['data']['ticketDeadlineAt'])->setTimezone(config('app.timezone'))
                : null,
            'booking_api_response' => $result['data'],
        ]);

        $this->_sendConfirmedEmail($booking->fresh());

        return ['ok' => true, 'message' => '', 'pnr' => (string) $pnr, 'data' => $result['data']];
    }

    private function _completeSkylinkReservation(FlightBooking $booking, bool $fareJustRefreshed = false)
    {
        // SkyLink wants pricing within five minutes of reserve, with the token
        // that pricing returns. Payment has been taken by now, so a fare that
        // can't be refreshed goes to support (rebook or refund), like any
        // reservation that fails after payment. A wallet payment re-priced a
        // moment ago, with no trip to a gateway in between.
        $refreshed = $fareJustRefreshed ? ['ok' => true] : app(SkylinkFareRefresh::class)->refresh($booking, askTwice: true);

        if (! $refreshed['ok']) {
            $booking->update(['payment_status' => 'paid', 'booking_status' => 'failed']);
            $this->_sendTicketingFailureAlert(
                $booking->fresh(),
                'Payment received, but the SkyLink fare could not be re-priced before reserving ('.$refreshed['reason'].': '.$refreshed['detail'].'). Nothing was reserved. Rebook or refund.',
            );

            return redirect()->route('flights.payment.gateway')->withErrors([
                'error' => 'Your payment was received, but we could not confirm your seat automatically. TravelWheel has been alerted and will contact you shortly.',
            ]);
        }

        $paidBy = $booking->payment_method === 'wallet' ? 'wallet' : 'gateway';
        $reserved = $this->_reserveSkylink($booking->fresh(), $paidBy);
        $result = ['data' => $reserved['data']];
        $pnr = $reserved['pnr'];

        if (! $reserved['ok'] && $paidBy === 'wallet') {
            return ($reserved['refused'] ?? false)
                ? $this->_returnWalletMoney($booking, $reserved['message'])
                : $this->_holdWalletMoneyForReview($booking, $reserved['message']);
        }

        if (! $reserved['ok']) {
            return redirect()->route('flights.payment.gateway')->withErrors(['error' => $reserved['message']]);
        }

        session([
            'bookingConfirmation' => $result['data'],
            'bookingUniqueId' => $pnr,
            'bookingRef' => $booking->booking_ref,
            'bookingStatus' => $result['data']['status'] ?? 'CONFIRMED',
            'flightBookingDbId' => $booking->id,
            'paymentMethod' => $paidBy,
        ]);

        $this->_clearCheckoutSession($booking->fresh(), [
            'bookingStatus' => $result['data']['status'] ?? 'CONFIRMED',
        ]);

        return redirect()->route('flights.confirmation');
    }

    // =========================================================================
    //  _buildSkylinkTravellers() — this app's passenger data is a flat list
    //  (one row per passenger, `type` = ADT/CHD/INF), but SkyLink's
    //  /api/flights/reserve wants a nested { primary_guest, travelers: {
    //  adult_0, adult_1, child_0, ... } } object (see their docs §7.1) — this
    //  was never built at all before; every field on $travellers in
    //  reserve()'s payload was simply the flat list itself, a shape SkyLink's
    //  API doesn't recognize. Found while fixing the passenger-count bug.
    //
    //  primary_guest is the first ADT passenger (SkyLink requires email/phone
    //  there, which our form only collects once, as the overall booking
    //  contact — not per passenger). Per their docs, adult_0 always mirrors
    //  primary_guest and must still be included, not omitted.
    // =========================================================================
    private function _buildSkylinkTravellers(array $passengers, array $contact): array
    {
        $typePrefixes = ['ADT' => 'adult', 'CHD' => 'child', 'INF' => 'infant'];
        $counters = ['ADT' => 0, 'CHD' => 0, 'INF' => 0];
        $travelers = [];
        $primaryGuest = null;

        foreach ($passengers as $passenger) {
            $type = $passenger['type'] ?? 'ADT';
            $prefix = $typePrefixes[$type] ?? 'adult';
            $index = $counters[$type] ?? 0;
            $counters[$type] = $index + 1;

            $mapped = $this->_mapSkylinkTraveller($passenger);
            $travelers["{$prefix}_{$index}"] = $mapped;

            if ($primaryGuest === null && $type === 'ADT') {
                $primaryGuest = $mapped;
            }
        }

        // Defensive fallback only — _validatePassengerCountsAgainstSearch()
        // already requires at least one adult on every booking (infants must
        // have an accompanying adult), so $passengers being empty or
        // ADT-less here should be unreachable in practice.
        if ($primaryGuest === null) {
            $primaryGuest = $this->_mapSkylinkTraveller($passengers[0] ?? []);
        }

        // area_code has no equivalent field in SkyLink's traveller object (only
        // phone + country_code) — TravelNext's own book() call likewise sends
        // $contact['phone'] alone for customerPhone, un-prefixed with it.
        $primaryGuest['email'] = $contact['email'] ?? '';
        $primaryGuest['phone'] = preg_replace('/\D+/', '', (string) ($contact['phone'] ?? ''));
        $primaryGuest['country_code'] = preg_replace('/\D+/', '', (string) ($contact['country_code'] ?? ''));

        return [
            'primary_guest' => $primaryGuest,
            'travelers' => $travelers,
        ];
    }

    private function _mapSkylinkTraveller(array $passenger): array
    {
        return [
            'title' => $passenger['title'] ?? '',
            'first_name' => $passenger['first_name'] ?? '',
            'last_name' => $passenger['last_name'] ?? '',
            'dob' => $passenger['dob'] ?? '',
            'gender' => ($passenger['gender'] ?? 'M') === 'F' ? 'female' : 'male',
            'passport_number' => $passenger['passport_no'] ?? '',
            'passport_expiry' => $passenger['passport_exp'] ?? '',
            'passport_issue_date' => $passenger['passport_issue_date'] ?? '',
            'nationality' => $passenger['nationality'] ?? '',
        ];
    }

    private function _completeHeldTicketPayment(FlightBooking $booking)
    {
        if (! $booking->unique_id) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Booking hold reference missing.']);
        }

        $ticketResult = app(AdminTicketingService::class)->ticketOrder($booking);
        $ticketResponse = $ticketResult['response'] ?? [];
        $ticketSuccess = (bool) ($ticketResult['ok'] ?? false);
        $paidBy = $booking->payment_method === 'wallet' ? 'wallet' : 'gateway';

        $booking->update([
            'payment_method' => $paidBy,
            'payment_status' => 'paid',
        ]);

        if ($ticketSuccess) {
            $this->_sendConfirmedEmail($booking->fresh());
        } else {
            $this->_sendTicketingFailureAlert($booking->fresh(), $ticketResult['message'] ?: $this->_extractTicketOrderErrorMessage($ticketResponse), $ticketResponse);
        }

        session([
            'ticketOrderResult' => $ticketResponse,
            'ticketSuccess' => $ticketSuccess,
            'paymentMethod' => $paidBy,
            'bookingUniqueId' => $ticketSuccess
                ? (data_get($ticketResponse, 'AirOrderTicketRS.TicketOrderResult.UniqueID', $booking->unique_id) ?: $booking->unique_id)
                : $booking->unique_id,
        ]);

        if (! $ticketSuccess) {
            $this->_clearCheckoutSession($booking->fresh(), [
                'ticketOrderResult' => $ticketResponse,
                'ticketSuccess' => false,
                'bookingStatus' => 'TICKETING_FAILED',
            ]);

            return redirect()->route('flights.confirmation')->withErrors([
                'error' => 'Payment received, but ticket issuance needs manual processing. Our team has been notified.',
            ]);
        }

        $this->_clearCheckoutSession($booking->fresh(), [
            'ticketOrderResult' => $ticketResponse,
            'ticketSuccess' => true,
        ]);

        return redirect()->route('flights.confirmation');
    }

    // Leg 1 of 2: the equity/down payment. Clearing this does NOT ticket the booking —
    // it immediately starts the second SeerBit charge for the admin + insurance fees.
    // Ticketing only happens once _completeTravelFlexFeesPayment() sees both legs paid.
    private function _completeTravelFlexPayment(FlightBooking $booking, Request $request)
    {
        $tfPlan = session('travelFlexPlan', []);

        if (empty($tfPlan)) {
            return redirect()->route('flights.travelflex')->withErrors(['error' => 'TravelFlex plan missing.']);
        }

        $application = app(TravelFlexFlowService::class)->applicationForBooking($booking);
        if (! $application) {
            return redirect()->route('flights.travelflex.pending')->withErrors(['error' => 'Payment was received, but the TravelFlex application could not be matched. Ticketing has been stopped for manual review.']);
        }

        if ($booking->ticket_ordered || $booking->booking_status === 'ticketed') {
            return redirect()->route('flights.travelflex.confirmation');
        }

        if ($application->deposit_status === 'paid') {
            // Duplicate/retried callback for a deposit already recorded — resume at the fees leg.
            return $application->fees_status === 'paid'
                ? redirect()->route('flights.travelflex.confirmation')
                : $this->_startSeerbitPayment('travelflex_fees_payment');
        }

        try {
            app(TravelFlexFlowService::class)->assertApprovedForDeposit($application->load('booking'));
        } catch (ValidationException $exception) {
            $application->update([
                'deposit_status' => 'refund_pending',
                'payment_status' => 'paid',
                'deposit_reference' => $booking->payment_reference,
                'deposit_paid_at' => now(),
            ]);
            $booking->update(['payment_status' => 'partially_paid']);

            return redirect()->route('flights.travelflex.pending')->withErrors([
                'error' => 'The down payment was received, but ticketing was stopped because the approval or airline hold is no longer valid. TravelWheel will review the payment immediately.',
            ]);
        }

        $application->update([
            'deposit_status' => 'paid',
            'payment_status' => 'partially_paid',
            'deposit_reference' => $booking->payment_reference,
            'deposit_paid_at' => now(),
        ]);

        $booking->update([
            'payment_method' => 'flex_gateway',
            'payment_status' => 'partially_paid',
        ]);

        $this->_syncTravelFlexApplicationBooking($booking->fresh(), [
            'deposit_status' => 'paid',
            'payment_status' => 'partially_paid',
            'deposit_reference' => $booking->payment_reference,
            'deposit_paid_at' => now(),
        ]);

        session(['paymentMethod' => 'flex_gateway', 'travelFlexPlan' => $tfPlan]);

        // Same-visit, back-to-back: immediately send the customer to pay the
        // administration + insurance fees before anything gets ticketed.
        return $this->_startSeerbitPayment('travelflex_fees_payment');
    }

    // Leg 2 of 2: administration + insurance fees. Only once this clears (with the
    // deposit already paid) does the booking actually get ticketed.
    private function _completeTravelFlexFeesPayment(FlightBooking $booking, Request $request)
    {
        $tfPlan = session('travelFlexPlan', []);

        if (empty($tfPlan)) {
            return redirect()->route('flights.travelflex')->withErrors(['error' => 'TravelFlex plan missing.']);
        }

        $application = app(TravelFlexFlowService::class)->applicationForBooking($booking);
        if (! $application) {
            return redirect()->route('flights.travelflex.pending')->withErrors(['error' => 'Payment was received, but the TravelFlex application could not be matched. Ticketing has been stopped for manual review.']);
        }

        if ($booking->ticket_ordered || $booking->booking_status === 'ticketed') {
            return redirect()->route('flights.travelflex.confirmation');
        }

        if ($application->fees_status !== 'paid') {
            $application->update([
                'fees_status' => 'paid',
                'fees_reference' => $booking->payment_reference,
                'fees_paid_at' => now(),
            ]);
        }

        if ($application->fresh()->deposit_status !== 'paid') {
            // Fees cleared before the deposit was recorded — hold ticketing until both legs are confirmed.
            return redirect()->route('flights.travelflex.pending')->withErrors([
                'error' => 'The administration and insurance fees were received, but the down payment is still outstanding. Please complete the down payment to continue.',
            ]);
        }

        try {
            app(TravelFlexFlowService::class)->assertApprovedForDeposit($application->load('booking'));
        } catch (ValidationException $exception) {
            return redirect()->route('flights.travelflex.pending')->withErrors([
                'error' => 'Both payments were received, but ticketing was stopped because the approval or airline hold is no longer valid. TravelWheel will review the payment immediately.',
            ]);
        }

        if ($booking->unique_id) {
            // Both legs are paid. Ticketing is no longer automatic here — an admin
            // must trigger "Order ticket" in Filament (same as the bank transfer
            // path) once they've reviewed the booking.
            $booking->update([
                'payment_method' => 'flex_gateway',
                'payment_status' => 'paid',
                'booking_status' => 'awaiting_ticketing',
            ]);
        } elseif ($this->_isPlatformHeld($booking)) {
            if ($message = $this->_reservePlatformHeldBooking($booking)) {
                return redirect()->route('flights.travelflex.pending')->withErrors(['error' => $message]);
            }
        } else {
            if ($message = $this->_completeTravelFlexWebfareBooking($booking, $request)) {
                return redirect()->route('flights.travelflex')->withErrors(['error' => $message]);
            }
        }

        $application = $application->fresh();
        $this->_syncTravelFlexApplicationBooking($booking->fresh(), [
            'deposit_status' => 'paid',
            'fees_status' => 'paid',
            'payment_status' => 'paid',
            'deposit_reference' => $application->deposit_reference,
            'deposit_paid_at' => $application->deposit_paid_at,
        ]);

        session(['paymentMethod' => 'flex_gateway']);

        $this->_clearCheckoutSession($booking->fresh(), [
            'ticketSuccess' => false,
            'travelFlexPlan' => $tfPlan,
        ]);

        return redirect()->route('flights.travelflex.confirmation');
    }

    /**
     * Both TravelFlex payments are in for a fare held on our side: make the
     * booking with the supplier now. Null on success, else the customer
     * message.
     *
     * The fare was re-priced just before the deposit, but the supplier's
     * quote lasts minutes and two payments can take longer, so it is found
     * and re-priced once more. Money has been taken by now, so a fare that
     * is gone or dearer here can't simply be declined — it goes to support
     * for manual review (rebook or refund), like any reservation that fails
     * after payment.
     */
    private function _reservePlatformHeldBooking(FlightBooking $booking): ?string
    {
        $hold = app(FlightPlatformHold::class);
        $reconfirmed = $hold->reconfirm($booking, askTwice: true);

        if (! $reconfirmed['ok']) {
            $booking->update(['payment_status' => 'paid', 'booking_status' => 'failed']);
            $this->_sendTicketingFailureAlert(
                $booking->fresh(),
                'TravelFlex payments received, but the held fare could not be reconfirmed ('.$reconfirmed['reason'].': '.$reconfirmed['detail'].'). Nothing was reserved. Rebook or refund.',
            );

            return 'Both payments were received, but we could not confirm your seat automatically. TravelWheel has been alerted and will contact you shortly.';
        }

        $hold->adopt($booking, $reconfirmed['flight']);

        $reserved = match ($booking->supplier) {
            SkylinkFlightService::KEY => $this->_reserveSkylink($booking->fresh(), 'flex_gateway'),
            default => ['ok' => false, 'message' => "No post-payment reservation is set up for [{$booking->supplier}]."],
        };

        if (! $reserved['ok']) {
            if ($booking->supplier !== SkylinkFlightService::KEY) {
                $booking->update(['payment_status' => 'paid', 'booking_status' => 'failed']);
                $this->_sendTicketingFailureAlert($booking->fresh(), $reserved['message']);
            }

            return 'Both payments were received, but we could not confirm your seat automatically. TravelWheel has been alerted and will contact you shortly.';
        }

        session([
            'bookingUniqueId' => $reserved['pnr'],
            'bookingRef' => $booking->booking_ref,
            'bookingStatus' => $reserved['data']['status'] ?? 'CONFIRMED',
            'flightBookingDbId' => $booking->id,
        ]);

        return null;
    }

    private function _completeTravelFlexWebfareBooking(FlightBooking $booking, Request $request): ?string
    {
        $validatedData = [
            'fare_source_code' => $booking->fare_source_code,
            'session_id' => $booking->session_id,
            'contact' => session('bookingContact', []),
            'passengers' => session('bookingPassengers', []),
        ];

        $result = $this->_callBookApi($validatedData, $request);
        if ($result['error']) {
            $booking->update(['payment_status' => 'paid', 'booking_status' => 'failed']);

            return $result['message'];
        }

        $apiResponse = $result['data'];
        $bookResult = $apiResponse['BookFlightResponse']['BookFlightResult'] ?? [];
        $success = filter_var($bookResult['Success'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $uniqueId = $bookResult['UniqueID'] ?? '';

        if (! $success || empty($uniqueId)) {
            $booking->update(['payment_status' => 'paid', 'booking_status' => 'failed', 'booking_api_response' => $apiResponse]);

            return $this->_extractApiErrorMessage($bookResult, 'Booking failed after payment. Please contact support.');
        }

        $booking->update([
            'unique_id' => $uniqueId,
            'booking_status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'flex_gateway',
            'booking_api_response' => $apiResponse,
        ]);

        $this->_sendConfirmedEmail($booking->fresh());

        session([
            'bookingConfirmation' => $apiResponse,
            'bookingUniqueId' => $uniqueId,
            'bookingRef' => $booking->booking_ref,
            'bookingStatus' => $bookResult['Status'] ?? 'CONFIRMED',
            'flightBookingDbId' => $booking->id,
        ]);

        return null;
    }

    private function _paymentAmountForFlow(string $flow, FlightBooking $booking): float
    {
        if (in_array($flow, ['travelflex_down_payment', 'travelflex_fees_payment'], true)) {
            $tfPlan = session('travelFlexPlan', []);
            $tfPlan = $this->_normalizeTravelFlexPlan(
                (int) data_get($tfPlan, 'down_percent', 30),
                (string) data_get($tfPlan, 'repayment_plan', '1 month'),
                (string) data_get($tfPlan, 'payment_method', 'gateway'),
            );
            session(['travelFlexPlan' => $tfPlan]);

            if ($flow === 'travelflex_fees_payment') {
                return round(
                    (float) data_get($tfPlan, 'administration_fee', 0) + (float) data_get($tfPlan, 'insurance_fee', 0),
                    2,
                );
            }

            return round((float) data_get($tfPlan, 'down_payment', 0), 2);
        }

        return $this->_fullPayableAmount($booking);
    }

    private function _fullPayableAmount(FlightBooking $booking): float
    {
        $flight = $booking->flight_snapshot ?? session('bookingFlight.flight', session('bookingFlight', []));
        $extras = $booking->extra_services_snapshot ?? session('selectedExtras', []);

        return round(((float) ($flight['price'] ?? $booking->total_price ?? 0)) + $this->_selectedExtrasTotal($extras), 2);
    }

    private function _selectedExtrasTotal(array $selectedExtras = []): float
    {
        $total = 0.0;

        foreach ($selectedExtras as $category) {
            if (! is_array($category)) {
                continue;
            }

            foreach ($category as $item) {
                if (! is_array($item)) {
                    continue;
                }

                if (isset($item['line_total'])) {
                    $total += (float) $item['line_total'];

                    continue;
                }

                $quantity = max(1, (int) ($item['quantity'] ?? 1));
                $total += ((float) ($item['unit_price'] ?? 0)) * $quantity;
            }
        }

        return round($total, 2);
    }

    private function _normalizeTravelFlexPlan(int $downPercent, string $repaymentPlan, string $paymentMethod): array
    {
        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;
        $eligibility = $this->_travelFlexEligibility($mappedFlight);

        if (! $eligibility['eligible']) {
            throw ValidationException::withMessages([
                'travelflex' => $eligibility['reason'],
            ]);
        }

        $riskAssessment = app(TravelFlexRiskAssessmentService::class)->assess(
            $mappedFlight,
            session('selectedExtras', []),
        );
        $minimumDownPercent = (int) $riskAssessment['minimum_down_percent'];
        $maximumDownPercent = (int) $riskAssessment['maximum_down_percent'];

        if ($downPercent < $minimumDownPercent) {
            throw ValidationException::withMessages([
                'down_percent' => "This fare requires a minimum {$minimumDownPercent}% down payment to cover its estimated cancellation cost.",
            ]);
        }

        $downPercent = min($maximumDownPercent, $downPercent);
        $repaymentPlan = trim($repaymentPlan);
        $paymentMethod = in_array($paymentMethod, ['bank_transfer', 'gateway'], true) ? $paymentMethod : 'gateway';
        $ticketCost = round(((float) ($mappedFlight['price'] ?? 0)) + $this->_selectedExtrasTotal(session('selectedExtras', [])), 2);

        if ($ticketCost <= 0) {
            throw ValidationException::withMessages([
                'travelflex' => 'Unable to calculate the TravelFlex ticket cost. Please restart checkout.',
            ]);
        }

        $parsed = $this->_parseTravelFlexRepaymentPlan($repaymentPlan);
        $departureDate = $this->_travelFlexDepartureDate($mappedFlight);
        $daysToDepart = $departureDate ? Carbon::today()->diffInDays($departureDate->copy()->startOfDay(), false) : null;
        $safeDays = $daysToDepart === null ? null : max(0, $daysToDepart - 14);

        $repaymentDurationDays = $parsed['unit_days'] * $parsed['count'];

        if ($safeDays !== null && $repaymentDurationDays > $safeDays) {
            throw ValidationException::withMessages([
                'repayment_plan' => 'Selected repayment plan does not fit within the TravelFlex eligibility window.',
            ]);
        }

        $downPayment = round($ticketCost * ($downPercent / 100), 2);
        $remainingBalance = round($ticketCost - $downPayment, 2);
        $rate = (float) config('travelwheel.travelflex_interest_rate', 0.04);
        $administrationFeeRate = (float) config('travelwheel.travelflex_administration_fee_rate', 0.01);
        $insuranceFeeRate = (float) config('travelwheel.travelflex_insurance_fee_rate', 0.015);
        $administrationFee = round($remainingBalance * $administrationFeeRate, 2);
        $insuranceFee = round($remainingBalance * $insuranceFeeRate, 2);
        $upfrontFeeTotal = round($administrationFee + $insuranceFee, 2);
        $upfrontPaymentTotal = round($downPayment + $upfrontFeeTotal, 2);
        $instalmentPlanCount = max(1, min(12, $parsed['count']));
        $proportions = [
            1 => [1.0],
            2 => [0.5, 0.5],
            3 => [0.4, 0.3, 0.3],
            4 => [0.25, 0.25, 0.25, 0.25],
            5 => [0.2, 0.2, 0.2, 0.2, 0.2],
        ][$instalmentPlanCount] ?? array_fill(0, $instalmentPlanCount, 1 / $instalmentPlanCount);

        $dueDate = Carbon::today()->addDays($parsed['unit_days']);
        $ordinals = ['1st', '2nd', '3rd', '4th', '5th'];
        $totalInterest = 0.0;
        $principalAllocated = 0.0;
        $schedule = [];
        $instalmentCount = count($proportions);

        foreach ($proportions as $index => $portion) {
            if ($index > 0) {
                $dueDate->addDays($parsed['unit_days']);
            }

            $interest = round($remainingBalance * $rate, 2);
            $isLastInstalment = $index === $instalmentCount - 1;
            $principal = $isLastInstalment
                ? round($remainingBalance - $principalAllocated, 2)
                : round($remainingBalance * $portion, 2);
            $principalAllocated = round($principalAllocated + $principal, 2);
            $total = round($principal + $interest, 2);
            $totalInterest = round($totalInterest + $interest, 2);

            $schedule[] = [
                'label' => ($ordinals[$index] ?? (($index + 1).'th')).' Payment',
                'dueDate' => $dueDate->toFormattedDateString(),
                'due_date' => $dueDate->toDateString(),
                'principal' => $principal,
                'interest' => $interest,
                'total' => $total,
            ];
        }

        return [
            'ticket_cost' => $ticketCost,
            'down_payment' => $downPayment,
            'administration_fee' => $administrationFee,
            'administration_fee_rate' => $administrationFeeRate,
            'administration_fee_percent' => round($administrationFeeRate * 100, 2),
            'insurance_fee' => $insuranceFee,
            'insurance_fee_rate' => $insuranceFeeRate,
            'insurance_fee_percent' => round($insuranceFeeRate * 100, 2),
            'upfront_fee_total' => $upfrontFeeTotal,
            'upfront_payment_total' => $upfrontPaymentTotal,
            'down_percent' => $downPercent,
            'minimum_down_percent' => $minimumDownPercent,
            'minimum_down_payment' => $riskAssessment['minimum_down_payment'],
            'loan_amount' => $remainingBalance,
            'remaining_balance' => $remainingBalance,
            'repayment_plan' => $repaymentPlan,
            'repayment_interval_days' => $parsed['unit_days'],
            'repayment_duration_days' => $repaymentDurationDays,
            'repayment_count' => count($schedule),
            'grand_total' => round($ticketCost + $totalInterest + $upfrontFeeTotal, 2),
            'total_interest' => $totalInterest,
            'interest_rate' => $rate,
            'interest_rate_percent' => round($rate * 100, 2),
            'schedule' => $schedule,
            'payment_method' => $paymentMethod,
            'risk_assessment' => $riskAssessment,
            'normalized_at' => now()->toIso8601String(),
        ];
    }

    private function _parseTravelFlexRepaymentPlan(string $label): array
    {
        $normalized = strtolower(trim($label));

        if (preg_match('/(\d+)\s*month/', $normalized, $matches)) {
            $count = max(1, (int) $matches[1]);

            if ($count > 12) {
                throw ValidationException::withMessages([
                    'repayment_plan' => 'TravelFlex repayment plans are limited to a maximum of 12 months.',
                ]);
            }

            return ['count' => $count, 'unit_days' => 30];
        }

        if (preg_match('/(\d+)\s*week/', $normalized, $matches)) {
            return ['count' => max(1, (int) $matches[1]), 'unit_days' => 7];
        }

        if (preg_match('/(\d+)\s*hour/', $normalized, $matches)) {
            return ['count' => 1, 'unit_days' => max(1, (int) ceil(((int) $matches[1]) / 24))];
        }

        if (str_contains($normalized, 'month')) {
            return ['count' => 1, 'unit_days' => 30];
        }

        if (str_contains($normalized, 'week')) {
            return ['count' => 1, 'unit_days' => 7];
        }

        if (str_contains($normalized, 'hour')) {
            return ['count' => 1, 'unit_days' => 1];
        }

        throw ValidationException::withMessages([
            'repayment_plan' => 'Please select a valid repayment plan.',
        ]);
    }

    private function _generatePaymentReference(): string
    {
        do {
            $reference = 'TW-SEER-'.Str::upper(Str::random(14));
        } while (FlightBooking::where('payment_reference', $reference)->exists());

        return $reference;
    }

    private function _paymentDescription(string $flow, FlightBooking $booking): string
    {
        return match ($flow) {
            'travelflex_down_payment' => 'TravelFlex down payment for booking '.$booking->booking_ref,
            'travelflex_fees_payment' => 'TravelFlex administration & insurance fees for booking '.$booking->booking_ref,
            'held_ticket_full' => 'Flight ticket payment for booking '.$booking->booking_ref,
            default => 'Flight payment for booking '.$booking->booking_ref,
        };
    }

    private function _redirectAfterSeerbitFailure(?FlightBooking $booking, string $message)
    {
        return match ($booking?->payment_flow) {
            'held_ticket_full' => redirect()->route('flights.payment.options')->withErrors(['error' => $message]),
            'travelflex_down_payment' => redirect()->route('flights.travelflex')->withErrors(['error' => $message]),
            'travelflex_fees_payment' => redirect()->route('flights.travelflex.pending')->withErrors(['error' => $message]),
            default => redirect()->route('flights.payment.gateway')->withErrors(['error' => $message]),
        };
    }

    private function _redirectAfterSeerbitFlow(FlightBooking $booking)
    {
        return redirect()->to($this->_seerbitRedirectUrl($booking));
    }

    private function _seerbitRedirectUrl(FlightBooking $booking): string
    {
        return in_array($booking->payment_flow, ['travelflex_down_payment', 'travelflex_fees_payment'], true)
            ? route('flights.travelflex.confirmation')
            : route('flights.confirmation');
    }

    private function _seerbitSessionBooking(): ?FlightBooking
    {
        $bookingId = session('flightBookingDbId');
        $reference = session('seerbitPaymentReference');

        if (! $bookingId || ! $reference) {
            return null;
        }

        return FlightBooking::query()
            ->whereKey($bookingId)
            ->where('payment_reference', $reference)
            ->first();
    }

    private function _prepareSeerbitStatusSession(FlightBooking $booking, string $reference): void
    {
        $this->_primeBookingSession($booking);

        session([
            'seerbitPaymentReference' => $reference,
            'seerbitPaymentFlow' => $booking->payment_flow,
            'paymentMethod' => $booking->payment_method ?: (
                in_array($booking->payment_flow, ['travelflex_down_payment', 'travelflex_fees_payment'], true) ? 'flex_gateway' : 'gateway'
            ),
            'bookingConfirmation' => $booking->booking_api_response ?? session('bookingConfirmation', []),
            'ticketOrderResult' => $booking->ticket_api_response ?? session('ticketOrderResult', []),
            'ticketSuccess' => $booking->ticket_ordered || $booking->booking_status === 'ticketed',
        ]);
    }

    private function _seerbitPublicStatus(FlightBooking $booking): array
    {
        $booking = $booking->fresh();
        $bookingStatus = strtolower((string) $booking->booking_status);
        $paymentStatus = strtolower((string) $booking->payment_status);
        $paymentConfirmed = $booking->payment_verified_at !== null
            || in_array($paymentStatus, ['paid', 'partially_paid'], true);

        if (
            $booking->ticket_ordered
            || $bookingStatus === 'ticketed'
            || ($paymentConfirmed && $bookingStatus === 'confirmed')
        ) {
            return [
                'state' => 'complete',
                'headline' => $bookingStatus === 'ticketed' || $booking->ticket_ordered
                    ? 'Payment confirmed and ticket issued'
                    : 'Payment and booking confirmed',
                'message' => $bookingStatus === 'ticketed' || $booking->ticket_ordered
                    ? 'Your booking is ticketed. We are taking you to your confirmation now.'
                    : 'Your booking is confirmed. We are taking you to your confirmation now.',
                'booking_reference' => $booking->booking_ref,
            ];
        }

        if ($paymentConfirmed && in_array($bookingStatus, [
            'failed',
            'ticketing_failed',
            'hold_expired_review',
        ], true)) {
            return [
                'state' => 'attention',
                'headline' => 'Payment received — ticketing needs attention',
                'message' => 'Your payment is confirmed, but the ticket could not be issued automatically. Our team has been notified and your payment record is safe.',
                'booking_reference' => $booking->booking_ref,
            ];
        }

        if ($paymentStatus === 'failed' && ! $paymentConfirmed) {
            return [
                'state' => 'failed',
                'headline' => 'Payment could not be verified',
                'message' => 'We could not verify this payment. If your account was debited, please contact support with your booking reference before trying again.',
                'booking_reference' => $booking->booking_ref,
            ];
        }

        if ($paymentConfirmed || $bookingStatus === 'ticketing_in_progress') {
            return [
                'state' => 'ticketing',
                'headline' => 'Payment confirmed — issuing your ticket',
                'message' => 'Your payment is successful. We are waiting for the airline to finish issuing your ticket.',
                'booking_reference' => $booking->booking_ref,
            ];
        }

        return [
            'state' => 'verifying',
            'headline' => 'Confirming your payment',
            'message' => 'SeerBit has returned your payment to TravelWheel. We are verifying it securely before issuing your ticket.',
            'booking_reference' => $booking->booking_ref,
        ];
    }

    private function _extractTicketOrderErrorMessage(array $response, string $fallback = 'Ticket order failed.'): string
    {
        $result = data_get($response, 'AirOrderTicketRS.TicketOrderResult', $response);

        return is_array($result)
            ? $this->_extractApiErrorMessage($result, $fallback)
            : $fallback;
    }

    private function _extractApiErrorMessage(array $payload, string $fallback): string
    {
        $paths = [
            'Errors.0.Errors.ErrorMessage',
            'Errors.Errors.ErrorMessage',
            'Errors.Error.ErrorMessage',
            'Errors.ErrorMessage',
            'Error.ErrorMessage',
            'ErrorMessage',
            'BookFlightResponse.BookFlightResult.Errors.0.Errors.ErrorMessage',
            'BookFlightResponse.BookFlightResult.Errors.Errors.ErrorMessage',
            'BookFlightResponse.BookFlightResult.Errors.ErrorMessage',
            'AirOrderTicketRS.TicketOrderResult.Errors.Error.ErrorMessage',
            'AirOrderTicketRS.TicketOrderResult.Errors.ErrorMessage',
        ];

        foreach ($paths as $path) {
            $message = data_get($payload, $path);
            if (is_scalar($message) && trim((string) $message) !== '') {
                return trim((string) $message);
            }
        }

        return $this->_findFirstApiErrorMessage($payload) ?? $fallback;
    }

    private function _findFirstApiErrorMessage(mixed $value): ?string
    {
        if (! is_array($value)) {
            return null;
        }

        foreach ($value as $key => $child) {
            if ($key === 'ErrorMessage' && is_scalar($child) && trim((string) $child) !== '') {
                return trim((string) $child);
            }

            $message = $this->_findFirstApiErrorMessage($child);
            if ($message !== null) {
                return $message;
            }
        }

        return null;
    }

    private function _validateBookingPassengers(array $validated): void
    {
        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;

        app(FlightPassengerRules::class)->validate($validated['passengers'] ?? [], $mappedFlight, $this->_bookingTravelDate());
    }

    private function _validatePassengerCountsAgainstSearch(array $passengers): void
    {
        $searchParams = session('bookingSearchParams', []);
        $expected = [
            'ADT' => (int) ($searchParams['adults'] ?? 1),
            'CHD' => (int) ($searchParams['childs'] ?? 0),
            'INF' => (int) ($searchParams['kids'] ?? 0),
        ];

        $actual = collect($passengers)->countBy('type');
        $messages = [];

        foreach ($expected as $type => $count) {
            if ((int) ($actual[$type] ?? 0) !== $count) {
                $messages['passengers'] = "Passenger count mismatch. Please refresh the booking page and enter details for {$expected['ADT']} adult(s), {$expected['CHD']} child(ren), and {$expected['INF']} infant(s).";
                break;
            }
        }

        if (! empty($messages)) {
            throw ValidationException::withMessages($messages);
        }
    }

    private function _bookingTravelDate(): Carbon
    {
        $bookingFlight = session('bookingFlight', []);

        return app(FlightPassengerRules::class)->travelDate($bookingFlight['flight'] ?? $bookingFlight, session('bookingSearchParams.depart'));
    }

    private function _callBookApi(array $validated, Request $request): array
    {
        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;

        return app(TravelnextFlightService::class)->book(
            $mappedFlight,
            $validated,
            $validated['session_id'] ?? session('bookingSessionId'),
            [
                'outbound' => session('extraBaggage.outbound', []),
                'inbound' => session('extraBaggage.inbound', []),
            ],
        );
    }

    private function _persistBooking(array $mappedFlight, array $validated, array $apiResponse, array $overrides = []): FlightBooking
    {
        $corporate = app(CorporateContext::class);

        return app(FlightBookingRecorder::class)->record(
            $mappedFlight,
            $validated['contact'] ?? session('bookingContact', []),
            $validated['passengers'] ?? session('bookingPassengers', []),
            $apiResponse,
            [
                'session_id' => session('bookingSessionId', ''),
                'trip_type' => session('tripType', ''),
                'extras_total' => $this->_selectedExtrasTotal($overrides['extra_services_snapshot'] ?? session('selectedExtras', [])),
                'company_user' => $corporate->user(),
                'booked_by' => $corporate->actingStaff(),
                'cost_code' => session('bookingCostCode'),
            ],
            $overrides,
        );
    }

    private function _sendConfirmedEmail(FlightBooking $booking, array $tripDetails = []): void
    {
        if ($booking->confirmation_email_sent) {
            Log::info('_sendConfirmedEmail: skipped (already sent)', [
                'booking_id' => $booking->id,
                'booking_ref' => $booking->booking_ref,
            ]);

            return;
        }

        if (empty($booking->contact_email)) {
            Log::warning('_sendConfirmedEmail: skipped (missing contact_email)', [
                'booking_id' => $booking->id,
                'booking_ref' => $booking->booking_ref,
            ]);

            return;
        }

        Log::info('_sendConfirmedEmail: start', [
            'booking_id' => $booking->id,
            'booking_ref' => $booking->booking_ref,
            'has_trip_details' => ! empty($tripDetails),
            'has_unique_id' => ! empty($booking->unique_id),
        ]);

        // Fetch trip details from the API if the caller didn't supply them.
        // _callTripDetailsApi() already handles errors gracefully (returns []).
        if (empty($tripDetails) && ! empty($booking->unique_id) && $this->_usesTripDetailsApi($booking)) {
            Log::info('_sendConfirmedEmail: fetching trip details', [
                'booking_ref' => $booking->booking_ref,
                'unique_id' => $booking->unique_id,
            ]);
            $tripDetails = $this->_callTripDetailsApi($booking->unique_id);

            Log::info('_sendConfirmedEmail: trip details fetched', [
                'booking_ref' => $booking->booking_ref,
                'trip_details_keys' => array_keys($tripDetails),
            ]);
        }

        if (! empty($tripDetails)) {
            $booking->update(['itinerary_snapshot' => $tripDetails]);
        }

        try {
            Log::info('_sendConfirmedEmail: sending ETicketMail', [
                'booking_ref' => $booking->booking_ref,
            ]);

            // dd($tripDetails['ItineraryInfo']['ReservationItems'][0]['ReservationItem']['AirlinePNR']);

            $sent = app(DurableMailService::class)->sendNowOrStore(
                DurableMailService::FLIGHT_ETICKET,
                (string) $booking->contact_email,
                $booking,
                ['trip_details' => $tripDetails],
                'flight-eticket:'.$booking->id,
            );

            if ($sent) {
                $booking->update(['confirmation_email_sent' => true]);
            }

            Log::info($sent ? '_sendConfirmedEmail: delivered' : '_sendConfirmedEmail: saved for retry', [
                'booking_id' => $booking->id,
                'booking_ref' => $booking->booking_ref,
            ]);
        } catch (\Throwable $e) {
            Log::error('_sendConfirmedEmail: failed to send ETicketMail', [
                'booking_id' => $booking->id,
                'booking_ref' => $booking->booking_ref,
                'error_type' => $e::class,
            ]);
        }
    }

    private function _sendPaymentReceipt(FlightBooking $booking): void
    {
        if ($booking->payment_receipt_sent) {
            Log::info('_sendPaymentReceipt: skipped (already sent)', [
                'booking_id' => $booking->id,
                'booking_ref' => $booking->booking_ref,
            ]);

            return;
        }

        if (empty($booking->contact_email)) {
            Log::warning('_sendPaymentReceipt: skipped (missing contact_email)', [
                'booking_id' => $booking->id,
                'booking_ref' => $booking->booking_ref,
            ]);

            return;
        }

        try {
            $sent = app(DurableMailService::class)->sendNowOrStore(
                DurableMailService::FLIGHT_RECEIPT,
                (string) $booking->contact_email,
                $booking,
                [],
                'flight-payment-receipt:'.$booking->id,
            );
            if ($sent) {
                $booking->update(['payment_receipt_sent' => true]);
            }

            Log::info($sent ? '_sendPaymentReceipt: delivered' : '_sendPaymentReceipt: saved for retry', [
                'booking_id' => $booking->id,
                'booking_ref' => $booking->booking_ref,
            ]);
        } catch (\Throwable $e) {
            Log::error('_sendPaymentReceipt: failed', [
                'booking_id' => $booking->id,
                'booking_ref' => $booking->booking_ref,
                'error_type' => $e::class,
            ]);
        }
    }

    /** One per booking and method; $newAddress sends it once more, to a corrected address. */
    private function _sendPendingEmail(FlightBooking $booking, string $method = 'bank_transfer', ?string $newAddress = null): void
    {
        if ($booking->pending_email_sent && $method === 'hold') {
            return;
        }

        try {
            \Log::info('Attempting to send pending email', [
                'booking_id' => $booking->id,
                'method' => $method,
            ]);

            $sent = app(DurableMailService::class)->sendNowOrStore(
                DurableMailService::FLIGHT_PENDING,
                (string) $booking->contact_email,
                $booking,
                compact('method'),
                "flight-pending:{$booking->id}:{$method}".($newAddress ? ':'.sha1($newAddress) : ''),
            );
            if ($sent) {
                $booking->update(['pending_email_sent' => true]);
            }

            \Log::info($sent ? 'Pending email delivered' : 'Pending email saved for retry', [
                'booking_id' => $booking->id,
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to send pending email', [
                'booking_id' => $booking->id,
                'error_type' => $e::class,
            ]);
        }
    }

    private function _sendTicketingFailureAlert(FlightBooking $booking, string $message, array $ticketResponse = []): void
    {
        try {
            app(AdminTicketingService::class)->sendFailureAlert($booking, $message, $ticketResponse);
        } catch (\Throwable $e) {
            Log::error('Ticketing failure alert failed', [
                'booking_ref' => $booking->booking_ref,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function _primeBookingSession(FlightBooking $booking): void
    {
        $flight = $booking->flight_snapshot ?? [];
        $contact = array_merge(session('bookingContact', []), [
            'email' => $booking->contact_email,
            'phone' => $booking->contact_phone,
        ]);
        $passengers = session('bookingPassengers', $booking->passengers_snapshot ?? []);

        session([
            'bookingFlight' => ['flight' => $flight],
            'bookingContact' => $contact,
            'bookingPassengers' => $passengers,
            'bookingUniqueId' => $booking->unique_id,
            'bookingRef' => $booking->booking_ref,
            'bookingTktTimeLimit' => optional($booking->tkt_time_limit)->toIso8601String(),
            'bookingStatus' => strtoupper((string) $booking->booking_status),
            'flightBookingDbId' => $booking->id,
            'tripType' => $booking->trip_type,
            'selectedExtras' => $booking->extra_services_snapshot ?? [],
        ]);
    }

    private function _forgetStaleCheckoutSession(): void
    {
        session()->forget([
            'bookingFlight',
            'bookingSearchParams',
            'bookingSessionId',
            'bookingContact',
            'bookingPassengers',
            'bookingCostCode',
            'bookingUniqueId',
            'bookingRef',
            'bookingStatus',
            'bookingConfirmation',
            'bookingTktTimeLimit',
            'flightBookingDbId',
            'selectedExtras',
            'extraBaggage',
            'extraMeal',
            'extraServices',
            'fareRules',
            'paymentMethod',
            'bookingIntent',
            'seerbitPaymentReference',
            'seerbitPaymentFlow',
            'ticketOrderResult',
            'ticketSuccess',
            'travelFlexPlan',
            'travelFlexApplicationId',
            'travelFlexApplicant',
            'travelFlexDocPaths',
        ]);
    }

    private function _clearCheckoutSession(FlightBooking $booking, array $keep = []): void
    {
        $preserved = array_merge([
            'flightBookingDbId' => $booking->id,
            'bookingRef' => $booking->booking_ref,
            'bookingUniqueId' => $booking->unique_id,
            'bookingStatus' => strtoupper((string) $booking->booking_status),
            'paymentMethod' => $booking->payment_method,
            'ticketSuccess' => $booking->ticket_ordered || $booking->booking_status === 'ticketed',
        ], $keep);

        session()->forget([
            'bookingFlight',
            'bookingSearchParams',
            'bookingSessionId',
            'bookingContact',
            'bookingPassengers',
            'selectedExtras',
            'extraBaggage',
            'extraMeal',
            'extraServices',
            'fareRules',
            'bookingConfirmation',
            'bookingTktTimeLimit',
            'bookingIntent',
            'seerbitPaymentReference',
            'seerbitPaymentFlow',
            'travelFlexPlan',
            'travelFlexApplicationId',
            'travelFlexApplicant',
            'travelFlexDocPaths',
        ]);

        session($preserved);
    }

    /**
     * Whether this booking's reference means anything to TravelNext.
     *
     * trip_details is a TravelNext endpoint and only recognises TravelNext
     * booking references. A SkyLink booking's unique_id is its SkyLink PNR, so
     * sending it there is a request that can only fail — and it fails silently,
     * because _callTripDetailsApi() turns every failure into an empty array.
     * Nothing visibly breaks; it is just real cross-supplier traffic on every
     * SkyLink confirmation, latency the customer waits through, and misleading
     * entries in TravelNext's logs.
     *
     * All three call sites used to gate on the reference merely being present,
     * which is true of every booking whoever issued it. Gate on the supplier
     * instead. SkyLink needs nothing from this endpoint: reserve() already
     * returns PNR, carrier, status and ticket deadline, and
     * _completeSkylinkReservation() stores that whole payload on the booking.
     *
     * Falls back to the session's flight when the booking row cannot be loaded,
     * and to travelnext when neither is known — every booking that predates the
     * supplier column is a TravelNext one, so that keeps old references working.
     */
    private function _usesTripDetailsApi(?FlightBooking $booking = null): bool
    {
        $bookingFlight = session('bookingFlight', []);

        $supplier = $booking?->supplier
            ?: data_get($bookingFlight, 'flight.source')
            ?: data_get($bookingFlight, 'source')
            ?: 'travelnext';

        return $supplier === 'travelnext';
    }

    private function _callTripDetailsApi(string $uniqueId): array
    {
        try {
            $response = app(TravelnextFlightService::class)->post('trip_details', ['UniqueID' => $uniqueId], 30);
            if ($response->failed()) {
                return [];
            }
            $data = $response->json();
            $result = $data['TripDetailsResponse']['TripDetailsResult'] ?? [];
            $success = filter_var($result['Success'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if (! $success) {
                return [];
            }

            $tripData = $result['TravelItinerary'] ?? [];
            $bookingStatus = $tripData['BookingStatus'] ?? '';
            $ticketStatus = $tripData['TicketStatus'] ?? '';

            // ── Handle CONFIRMED (not ticketed) case ─────────────────────────────
            if (strtoupper($bookingStatus) === 'CONFIRMED' && strtoupper($ticketStatus) !== 'TICKETED') {
                // Send alert email to support about untickleted confirmed booking
                $this->_sendUnTicketedConfirmationAlert($tripData, $uniqueId);
            }

            return $tripData;
        } catch (\Throwable $e) {
            Log::error('TripDetails API error', ['message' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Send alert to support when booking is CONFIRMED but not yet TICKETED
     * This indicates a potential issue that needs manual follow-up
     */
    private function _sendUnTicketedConfirmationAlert(array $tripData, string $uniqueId): void
    {
        try {
            $booking = FlightBooking::query()->where('unique_id', $uniqueId)->latest()->first();
            if (! $booking) {
                Log::warning('Unticketed supplier result has no local booking', ['unique_id' => $uniqueId]);

                return;
            }

            app(AdminTicketingService::class)->sendFailureAlert(
                $booking,
                'Supplier status is '.($tripData['TicketStatus'] ?? 'UNKNOWN').' while booking status is '.($tripData['BookingStatus'] ?? 'UNKNOWN').'.',
            );
        } catch (\Throwable $e) {
            Log::error('UnTicketedConfirmationAlert failed', [
                'unique_id' => $uniqueId,
                'error_type' => $e::class,
            ]);
        }
    }

    // =========================================================================
    //  Updated confirmation() — now also fetches trip details for ticketed bookings
    // =========================================================================
    public function confirmation()
    {
        $dbId = session('flightBookingDbId');
        $dbBooking = $dbId ? \App\Models\FlightBooking::find($dbId) : null;

        if (! session()->has('bookingConfirmation') && ! session()->has('bookingUniqueId') && ! $dbBooking) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'No booking found.']);
        }

        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;
        if (empty($mappedFlight) && $dbBooking) {
            $mappedFlight = $dbBooking->flight_snapshot ?? [];
        }

        $uniqueId = session('bookingUniqueId', $dbBooking?->unique_id ?? '');
        $paymentMethod = session('paymentMethod', $dbBooking?->payment_method ?? 'gateway');

        // ── Fetch live trip details if booking is ticketed ────────────────────
        $tripDetails = [];
        $isTicketed = $dbBooking?->isTicketed()
            || in_array($paymentMethod, ['gateway', 'flex_gateway'])
            || (session('ticketSuccess') === true);

        if ($isTicketed && $uniqueId && $this->_usesTripDetailsApi($dbBooking)) {
            $tripDetails = $this->_callTripDetailsApi($uniqueId);
        }

        return view('livewire.pages.flight.flight-confirmation', [
            'flight' => $mappedFlight,
            'bookingResult' => session('bookingConfirmation', []),
            'ticketOrderResult' => session('ticketOrderResult', []),
            'ticketSuccess' => session('ticketSuccess', false),
            'uniqueId' => $uniqueId,                         // API e-ticket / hold ref
            'bookingRef' => session('bookingRef', $dbBooking?->booking_ref ?? ''), // OUR ref
            'tktTimeLimit' => session('bookingTktTimeLimit'),
            'bookingStatus' => session('bookingStatus', 'CONFIRMED'),
            'paymentMethod' => $paymentMethod,
            'dbBooking' => $dbBooking,
            'contact' => session('bookingContact', ['email' => $dbBooking?->contact_email, 'phone' => $dbBooking?->contact_phone]),
            'passengers' => session('bookingPassengers', $dbBooking?->passengers_snapshot ?? []),
            'tripDetails' => $tripDetails,   // ← NEW: live trip details from API
        ]);
    }

    // =========================================================================
    //  TravelFlex eligibility helpers
    // =========================================================================
    /**
     * The same conditions whichever API the fare came from. An API that can
     * hold seats holds it with the airline while Fast Credit reviews; one that
     * can't (SkyLink) is held on our side instead — see FlightPlatformHold.
     *
     * TravelNext's WebFares stay out: they are pay-first fares from an API
     * that does hold, and re-pricing one days later would need a TravelNext
     * search session that has long expired.
     */
    private function _travelFlexEligibility(array $flight): array
    {
        if (app(CorporateContext::class)->user()) {
            return [
                'eligible' => false,
                'reason' => 'TravelFlex is not available on corporate accounts.',
            ];
        }

        if (strtolower((string) ($flight['fareType'] ?? $flight['fare_type'] ?? '')) === 'webfare') {
            return [
                'eligible' => false,
                'reason' => 'TravelFlex is only available on fares that can be held while Fast Credit reviews the application.',
            ];
        }

        $refundableValue = $flight['isRefundable'] ?? false;
        $isRefundable = is_bool($refundableValue)
            ? $refundableValue
            : in_array(strtolower((string) $refundableValue), ['1', 'true', 'yes', 'y', 'refundable'], true);

        if (! $isRefundable) {
            return [
                'eligible' => false,
                'reason' => 'TravelFlex is only available for refundable fares.',
            ];
        }

        $departureDate = $this->_travelFlexDepartureDate($flight);
        if ($departureDate && Carbon::today()->diffInDays($departureDate->copy()->startOfDay(), false) < 14) {
            return [
                'eligible' => false,
                'reason' => 'TravelFlex is available when departure is at least 14 days away.',
            ];
        }

        $riskAssessment = app(TravelFlexRiskAssessmentService::class)->assess(
            $flight,
            session('selectedExtras', []),
        );

        if (! $riskAssessment['eligible']) {
            return [
                'eligible' => false,
                'reason' => $riskAssessment['reason'],
            ];
        }

        return [
            'eligible' => true,
            'reason' => '',
        ];
    }

    private function _travelFlexDepartureDate(array $flight): ?Carbon
    {
        $candidates = [
            data_get($flight, 'departDT'),
            data_get($flight, 'segments.0.departDT'),
            data_get($flight, 'multiLegs.0.departDT'),
            data_get($flight, 'multiLegs.0.segments.0.departDT'),
            data_get($flight, 'departDate'),
            data_get($flight, 'segments.0.departDate'),
            data_get($flight, 'multiLegs.0.segments.0.departDate'),
        ];

        foreach ($candidates as $candidate) {
            if (! $candidate) {
                continue;
            }

            try {
                return Carbon::parse($candidate);
            } catch (\Throwable $e) {
                continue;
            }
        }

        return null;
    }

    // =========================================================================
    //  travelFlex() - block unavailable TravelFlex fares before application
    // =========================================================================
    public function travelFlex()
    {
        if (! session()->has('bookingFlight')) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Session expired.']);
        }

        $bookingFlight = session('bookingFlight', []);
        $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;

        // ── Refundable check ──────────────────────────────────────────────────
        $travelFlexEligibility = $this->_travelFlexEligibility($mappedFlight);
        if (! $travelFlexEligibility['eligible']) {
            session()->forget('bookingIntent');

            return redirect()->route('flights.payment.options')
                ->withErrors(['flex_error' => $travelFlexEligibility['reason']]);
        }

        return view('livewire.pages.flight.flight-travelflex');
    }

    // =========================================================================
    //  travelFlexApplication() — Show the loan application form
    //  Called from the TravelFlex calculator page after plan is selected and
    //  before payment is made.
    // =========================================================================
    public function travelFlexApplication(Request $request)
    {
        // Store plan data from the calculator POST before showing the form
        if ($request->isMethod('POST')) {
            $request->validate([
                'down_percent' => 'required|integer|between:30,90',
                'repayment_plan' => 'required|string',
            ]);

            $bookingFlight = session('bookingFlight', []);
            $mappedFlight = $bookingFlight['flight'] ?? $bookingFlight;
            $travelFlexEligibility = $this->_travelFlexEligibility($mappedFlight);

            if (! $travelFlexEligibility['eligible']) {
                session()->forget(['travelFlexPlan', 'bookingIntent']);

                return redirect()->route('flights.payment.options')
                    ->withErrors(['flex_error' => $travelFlexEligibility['reason']]);
            }

            session(['travelFlexPlan' => $this->_normalizeTravelFlexPlan(
                (int) $request->input('down_percent'),
                (string) $request->input('repayment_plan'),
                (string) data_get(session('travelFlexPlan', []), 'payment_method', 'gateway'),
            )]);
            session(['travelFlexRedirectTarget' => 'application']);

            return redirect()->route('flights.travelflex.fastcredit');
        }

        if (! session()->has('travelFlexPlan')) {
            return redirect()->route('flights.travelflex');
        }

        return view('livewire.pages.flight.flight-travelflex-application');
    }

    public function travelFlexFastCreditRedirect()
    {
        $target = session('travelFlexRedirectTarget', session()->has('travelFlexPlan') ? 'application' : 'plan');

        if ($target === 'application' && ! session()->has('travelFlexPlan')) {
            return redirect()->route('flights.travelflex');
        }

        if (! session()->has('bookingFlight')) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Session expired.']);
        }

        return view('livewire.pages.flight.flight-travelflex-fastcredit', [
            'target' => $target,
        ]);
    }

    // =========================================================================
    //  travelFlexSubmitApplication() — Validate + upload docs + send emails + pay
    // =========================================================================
    public function travelFlexSubmitApplication(Request $request)
    {
        $validated = $request->validate([
            'applicant_type' => 'required|in:individual,company',
            'home_address' => 'required|string|max:500',
            'email' => 'required|email',
            'phone_primary' => 'required|string|max:30',
            'phone_secondary' => 'nullable|string|max:30',
            'home_address_place_id' => 'nullable|string|max:255',
            'employer_address_place_id' => 'nullable|string|max:255',
            'next_of_kin_address_place_id' => 'nullable|string|max:255',
            'bvn' => 'required|string|size:11|regex:/^\d{11}$/',
            'nin' => 'required|string|size:11|regex:/^\d{11}$/',
            'title' => 'required|string|max:30',
            'surname' => 'required|string|max:100',
            'first_name' => 'required|string|max:100',
            'other_name' => 'nullable|string|max:120',
            'marital_status' => 'required|in:single,married,divorced,separated',
            'gender' => 'required|in:female,male',
            'date_of_birth' => 'required|date|before:today',
            'passport_number' => 'required|string|max:50',
            'passport_expiry_date' => 'required|date|after:today',
            'government_id_type' => 'required|string|max:80',
            'employer_name' => 'required|string|max:200',
            'employer_address' => 'required|string|max:500',
            'occupation' => 'required|string|max:150',
            'job_description' => 'required|string|max:1000',
            'office_id' => 'required|string|max:80',
            'sector' => 'required|in:private,public',
            'ippis_number' => 'required_if:sector,public|nullable|string|max:80',
            'monthly_salary' => 'required|numeric|min:0',
            'salary_account_number' => 'required|string|max:30',
            'bank_name' => 'required|string|max:150',
            'social_media_platform' => 'nullable|in:facebook,instagram,x',
            'social_media_handle' => 'nullable|string|max:150',
            'next_of_kin_surname' => 'required|string|max:100',
            'next_of_kin_first_name' => 'required|string|max:100',
            'next_of_kin_other_names' => 'nullable|string|max:150',
            'next_of_kin_relationship' => 'required|string|max:80',
            'next_of_kin_date_of_birth' => 'required|date|before:today',
            'next_of_kin_gender' => 'required|in:female,male',
            'next_of_kin_title' => 'required|string|max:30',
            'next_of_kin_address' => 'required|string|max:500',
            'next_of_kin_phone_primary' => 'required|string|max:30',
            'next_of_kin_phone_secondary' => 'nullable|string|max:30',
            'next_of_kin_email' => 'required|email',
            'fast_credit_agreement' => 'accepted',
            'digital_signature' => 'required|string|max:200',
            'digital_signature_image' => ['required', 'string', 'regex:/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/'],
            'witness_full_name' => 'required|string|max:200',
            'witness_signature_image' => ['required', 'string', 'regex:/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/'],
            'witness_declaration' => 'accepted',
            'valid_id' => 'required_if:applicant_type,individual|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'passport_photo' => 'required_if:applicant_type,individual|file|mimes:jpg,jpeg,png|max:5120',
            'work_id_card' => 'required_if:applicant_type,individual|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'employment_letter' => 'required_if:applicant_type,individual|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'bank_statements' => 'required_if:applicant_type,individual|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'representative_valid_id' => 'required_if:applicant_type,company|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'cac_status_report' => 'required_if:applicant_type,company|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'share_certificate' => 'required_if:applicant_type,company|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'memart' => 'required_if:applicant_type,company|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'register_of_members' => 'required_if:applicant_type,company|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'shareholders_agreement' => 'required_if:applicant_type,company|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'return_of_allotment' => 'required_if:applicant_type,company|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'certificate_of_incorporation' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'board_resolution' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'company_bank_statement' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'tin_certificate' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ], [
            'bvn.size' => 'BVN must be exactly 11 digits.',
            'bvn.regex' => 'BVN must contain only numbers.',
            'nin.size' => 'NIN must be exactly 11 digits.',
            'nin.regex' => 'NIN must contain only numbers.',
            'fast_credit_agreement.accepted' => 'You must accept the Fast Credit loan agreement before submitting.',
            'witness_declaration.accepted' => 'The witness must confirm their signature before submission.',
        ]);

        if ($validated['applicant_type'] === 'company') {
            $validated['sector'] = 'private';
        }

        $currentPlan = session('travelFlexPlan', []);
        if (empty($currentPlan)) {
            return redirect()->route('flights.travelflex')
                ->withErrors(['error' => 'TravelFlex plan missing. Please choose your repayment plan again.']);
        }

        // ── Store uploaded documents ──────────────────────────────────────────
        $fullName = $this->_travelFlexFullName($validated);

        $docKeys = $validated['applicant_type'] === 'company'
            ? ['representative_valid_id', 'cac_status_report', 'share_certificate', 'memart', 'register_of_members', 'shareholders_agreement', 'return_of_allotment', 'certificate_of_incorporation', 'board_resolution', 'company_bank_statement', 'tin_certificate']
            : ['valid_id', 'passport_photo', 'work_id_card', 'employment_letter', 'bank_statements'];
        $uploadPaths = [];
        $storagePaths = [];

        foreach ($docKeys as $key) {
            if ($request->hasFile($key)) {
                $path = $request->file($key)->store('travelflex_docs', 'local');
                $storagePaths[$key] = $path;
                $uploadPaths[$key] = storage_path('app/'.$path);
            }
        }

        // ── Update plan in session ────────────────────────────────────────────
        $tfPlan = $this->_normalizeTravelFlexPlan(
            (int) data_get($currentPlan, 'down_percent', 30),
            (string) data_get($currentPlan, 'repayment_plan', ''),
            'gateway',
        );
        $tfPlan['payment_method'] = null;
        session(['travelFlexPlan' => $tfPlan]);

        $applicant = [
            'applicant_type' => $validated['applicant_type'],
            'full_name' => $fullName,
            'email' => $validated['email'],
            'home_address' => $validated['home_address'],
            'phone_primary' => $validated['phone_primary'],
            'phone_secondary' => $validated['phone_secondary'] ?? null,
            'home_address_place_id' => $validated['home_address_place_id'] ?? null,
            'bvn' => $validated['bvn'] ?? null,
            'nin' => $validated['nin'] ?? null,
            'title' => $validated['title'] ?? null,
            'surname' => $validated['surname'] ?? null,
            'first_name' => $validated['first_name'] ?? null,
            'other_name' => $validated['other_name'] ?? null,
            'marital_status' => $validated['marital_status'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'passport_number' => $validated['passport_number'] ?? null,
            'passport_expiry_date' => $validated['passport_expiry_date'] ?? null,
            'employer_name' => $validated['employer_name'] ?? null,
            'employer_address' => $validated['employer_address'] ?? null,
            'occupation' => $validated['occupation'] ?? null,
            'job_description' => $validated['job_description'] ?? null,
            'office_id' => $validated['office_id'],
        ];

        $fastCredit = $this->_fastCreditApplicationPayload($validated, $request);

        session(['travelFlexApplicant' => $applicant, 'travelFlexDocPaths' => $storagePaths]);
        $travelFlexApplication = $this->_persistTravelFlexApplication($applicant, $tfPlan, $storagePaths, $fastCredit);

        try {
            $travelFlexApplication = app(TravelFlexApplicationPdfService::class)->generateAndStore(
                $travelFlexApplication->fresh(['booking']),
                ['bvn' => $validated['bvn']],
            );
        } catch (\Throwable $exception) {
            $travelFlexApplication->update([
                'provider_status' => 'failed',
                'provider_email_error' => 'Fast Credit PDF generation failed: '.$exception->getMessage(),
            ]);
            Log::error('TravelFlex Fast Credit PDF generation failed', [
                'application_id' => $travelFlexApplication->id,
                'error' => $exception->getMessage(),
            ]);

            return redirect()->route('flights.travelflex.pending')->withErrors([
                'error' => 'Your application was saved, but its Fast Credit form could not be prepared. TravelWheel will review it before provider handoff.',
            ]);
        }

        // ── Now branch on payment method ──────────────────────────────────────
        if ($booking = $travelFlexApplication->booking) {
            $booking->update([
                'booking_status' => 'awaiting_approval',
                'payment_status' => 'pending',
                'payment_method' => null,
            ]);
        }

        // Provider handoff and the customer confirmation email both attach a
        // dompdf-rendered itinerary/Fast Credit PDF, which can be slow (remote
        // airline-logo fetches, font rendering) and has previously exceeded
        // PHP's max_execution_time — a fatal that a try/catch cannot stop, since
        // it kills the request before any catch block runs. Deferring both to
        // run after the response has already reached the browser means a slow
        // or failing render can no longer block or crash the form submission.
        dispatch(function () use ($travelFlexApplication): void {
            try {
                app(TravelFlexApplicationService::class)->sendProviderEmail($travelFlexApplication->fresh(['booking']));
            } catch (\Throwable $exception) {
                $travelFlexApplication->update([
                    'provider_status' => 'failed',
                    'provider_email_error' => $exception->getMessage(),
                ]);
                Log::error('TravelFlex provider handoff failed', ['application_id' => $travelFlexApplication->id, 'error' => $exception->getMessage()]);
            }

            try {
                app(TravelFlexApplicationService::class)->notifyCustomerStatus(
                    $travelFlexApplication->fresh(['booking']),
                    'submitted',
                    'Fast Credit will contact you and provide a decision within 24 hours.',
                );
            } catch (\Throwable $exception) {
                Log::error('TravelFlex submission email failed', ['application_id' => $travelFlexApplication->id, 'error' => $exception->getMessage()]);
            }
        })->afterResponse();

        return redirect()->route('flights.travelflex.pending');
    }

    // =========================================================================
    public function travelFlexApproved(TravelFlexApplication $application, TravelFlexFlowService $flow)
    {
        try {
            $booking = $flow->revalidateHold($application->load('booking'));
        } catch (ValidationException $exception) {
            return redirect()->route('air.flight-s')->withErrors($exception->errors());
        }

        $flow->primeSession($application);

        return view('livewire.pages.flight.flight-travelflex-approved', [
            'application' => $application,
            'booking' => $booking,
            'paymentDeadline' => $flow->approvalDeadline($application),
            // Held on our side: card payment, and the fare is booked with
            // the supplier the moment it clears.
            'platformHeld' => $this->_isPlatformHeld($booking),
        ]);
    }

    public function travelFlexApprovedPayment(Request $request, TravelFlexFlowService $flow)
    {
        $validated = $request->validate(['pay_method' => 'required|in:gateway,bank_transfer']);
        $application = TravelFlexApplication::with('booking')->findOrFail((int) session('travelFlexApplicationId'));

        // A fare held on our side is only booked with the supplier once
        // payment is confirmed; a transfer that takes hours to verify would
        // leave the fare exposed for that long. Card only.
        if ($validated['pay_method'] === 'bank_transfer' && $this->_isPlatformHeld($application->booking)) {
            return back()->withErrors(['travelflex' => self::CARD_ONLY]);
        }

        $booking = ! $application->pricing_revalidated_at || $application->pricing_revalidated_at->lt(now()->subMinutes(10))
            ? $flow->revalidateHold($application)
            : $flow->assertApprovedForDeposit($application);
        $plan = $this->_normalizeTravelFlexPlan(
            (int) data_get($application->repayment_plan, 'down_percent', 30),
            (string) data_get($application->repayment_plan, 'repayment_plan', ''),
            $validated['pay_method'],
        );
        session(['travelFlexPlan' => $plan]);
        $application->update([
            'repayment_plan' => $plan,
            'payment_method' => $validated['pay_method'],
            // Gateway payment is about to start immediately; bank transfer deposit_status
            // stays 'not_due' until the customer actually submits a transfer reference,
            // so the bank-transfer step can tell "not started" apart from "reference submitted".
            'deposit_status' => $validated['pay_method'] === 'gateway' ? 'pending' : $application->deposit_status,
            'pricing_revalidated_at' => now(),
        ]);
        $booking->update(['booking_status' => 'awaiting_deposit']);

        return $validated['pay_method'] === 'gateway'
            ? $this->travelFlexGatewayProcess($request)
            : redirect()->route('flights.travelflex.bank-transfer-form');
    }

    //  travelFlexBankTransferForm() — Show bank details after application approval
    // =========================================================================
    public function travelFlexBankTransferForm()
    {
        $tfPlan = session('travelFlexPlan', []);
        $applicant = session('travelFlexApplicant', []);

        if (empty($tfPlan) || empty($applicant)) {
            return redirect()->route('flights.travelflex')
                ->withErrors(['error' => 'TravelFlex application session expired. Please continue again.']);
        }

        $application = TravelFlexApplication::with('booking')->findOrFail((int) session('travelFlexApplicationId'));
        app(TravelFlexFlowService::class)->assertApprovedForDeposit($application);

        if ($this->_isPlatformHeld($application->booking)) {
            return redirect()->route('flights.travelflex.approved', ['application' => $application->id])
                ->withErrors(['travelflex' => self::CARD_ONLY]);
        }

        $tfPlan = $this->_normalizeTravelFlexPlan(
            (int) data_get($tfPlan, 'down_percent', 30),
            (string) data_get($tfPlan, 'repayment_plan', ''),
            'bank_transfer',
        );
        session(['travelFlexPlan' => $tfPlan]);

        $bankAccounts = config('travelwheel.travelflex_bank_accounts', []);
        if ($bankAccounts === []) {
            Log::critical('TravelFlex bank transfer requested without configured bank accounts');

            return back()->withErrors([
                'error' => 'Bank transfer is temporarily unavailable. Please choose online payment or contact support.',
            ]);
        }

        $feesOwed = round((float) ($tfPlan['administration_fee'] ?? 0) + (float) ($tfPlan['insurance_fee'] ?? 0), 2);
        $depositSubmitted = $application->deposit_status === 'paid'
            || filled($application->deposit_reference);
        $feesSubmitted = $application->fees_status === 'paid'
            || filled($application->fees_reference);

        if ($depositSubmitted && ($feesSubmitted || $feesOwed <= 0)) {
            return redirect()->route('flights.travelflex.pending');
        }

        $stage = $depositSubmitted ? 'fees' : 'deposit';

        return view('livewire.pages.flight.flight-travelflex-bank-transfer', compact('bankAccounts', 'stage'));
    }

    // =========================================================================
    //  travelFlexGatewayProcess() — Process gateway payment + book + email + confirm
    // =========================================================================
    public function travelFlexGatewayProcess(Request $request)
    {
        $contact = session('bookingContact', []);
        $passengers = session('bookingPassengers', []);
        $tfPlan = session('travelFlexPlan', []);

        if (empty($contact) || empty($passengers) || empty($tfPlan)) {
            return redirect()->route('air.flight-s')->withErrors(['error' => 'Session expired.']);
        }

        $application = TravelFlexApplication::with('booking')->findOrFail((int) session('travelFlexApplicationId'));
        app(TravelFlexFlowService::class)->assertApprovedForDeposit($application);

        $tfPlan = $this->_normalizeTravelFlexPlan(
            (int) data_get($tfPlan, 'down_percent', 30),
            (string) data_get($tfPlan, 'repayment_plan', ''),
            'gateway',
        );
        session(['travelFlexPlan' => $tfPlan]);

        return $this->_startSeerbitPayment('travelflex_down_payment');
    }

    private function _travelFlexFullName(array $validated): string
    {
        return trim(collect([
            $validated['title'] ?? null,
            $validated['surname'] ?? null,
            $validated['first_name'] ?? null,
            $validated['other_name'] ?? null,
        ])->filter(fn ($value) => filled($value))->implode(' '));
    }

    private function _fastCreditApplicationPayload(array $validated, Request $request): array
    {
        $applicantType = $validated['applicant_type'];
        $fullName = $this->_travelFlexFullName($validated);

        return [
            'applicant_type' => $applicantType,
            'identity_details' => [
                'nin' => $validated['nin'] ?? null,
                'title' => $validated['title'] ?? null,
                'surname' => $validated['surname'] ?? null,
                'first_name' => $validated['first_name'] ?? null,
                'other_name' => $validated['other_name'] ?? null,
                'marital_status' => $validated['marital_status'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'date_of_birth' => $validated['date_of_birth'] ?? null,
                'phone_primary' => $validated['phone_primary'],
                'phone_secondary' => $validated['phone_secondary'] ?? null,
                'passport_number' => $validated['passport_number'] ?? null,
                'passport_expiry_date' => $validated['passport_expiry_date'] ?? null,
                'government_id_type' => $validated['government_id_type'] ?? null,
                'social_media_platform' => $validated['social_media_platform'] ?? null,
                'social_media_handle' => $validated['social_media_handle'] ?? null,
            ],
            'employment_details' => [
                'employer_name' => $validated['employer_name'] ?? null,
                'employer_address' => $validated['employer_address'] ?? null,
                'occupation' => $validated['occupation'] ?? null,
                'job_description' => $validated['job_description'] ?? null,
                'office_id' => $validated['office_id'] ?? null,
                'sector' => $validated['sector'] ?? null,
                'ippis_number' => $validated['ippis_number'] ?? null,
                'employer_address_place_id' => $validated['employer_address_place_id'] ?? null,
            ],
            'bank_details' => [
                'monthly_salary' => $validated['monthly_salary'] ?? null,
                'salary_account_number' => $validated['salary_account_number'] ?? null,
                'bank_name' => $validated['bank_name'] ?? null,
            ],
            'next_of_kin_details' => [
                'surname' => $validated['next_of_kin_surname'] ?? null,
                'first_name' => $validated['next_of_kin_first_name'] ?? null,
                'other_names' => $validated['next_of_kin_other_names'] ?? null,
                'relationship' => $validated['next_of_kin_relationship'] ?? null,
                'date_of_birth' => $validated['next_of_kin_date_of_birth'] ?? null,
                'gender' => $validated['next_of_kin_gender'] ?? null,
                'title' => $validated['next_of_kin_title'] ?? null,
                'residential_address' => $validated['next_of_kin_address'] ?? null,
                'residential_address_place_id' => $validated['next_of_kin_address_place_id'] ?? null,
                'phone_primary' => $validated['next_of_kin_phone_primary'] ?? null,
                'phone_secondary' => $validated['next_of_kin_phone_secondary'] ?? null,
                'email' => $validated['next_of_kin_email'] ?? null,
            ],
            'company_details' => $applicantType === 'company' ? [
                'company_name' => $validated['employer_name'],
                'email' => $validated['email'],
                'phone' => $validated['phone_primary'],
                'registered_address' => $validated['employer_address'],
                'registered_address_place_id' => $validated['employer_address_place_id'] ?? null,
                'sector' => 'private',
                'bank_name' => $validated['bank_name'],
                'account_number' => $validated['salary_account_number'],
            ] : null,
            'representative_details' => [
                'full_name' => $fullName,
                'email' => $validated['email'],
                'phone_primary' => $validated['phone_primary'],
                'phone_secondary' => $validated['phone_secondary'] ?? null,
                'role' => $validated['occupation'],
                'residential_address' => $validated['home_address'],
                'residential_address_place_id' => $validated['home_address_place_id'] ?? null,
            ],
            'agreement_acceptance' => [
                'agreement' => 'fast_credit_loan_agreement',
                'version' => '2026-07-22',
                'accepted' => $request->boolean('fast_credit_agreement'),
                'digital_signature' => $validated['digital_signature'],
                'signature_image' => $validated['digital_signature_image'],
                'signature_format' => 'image/png',
                'accepted_at' => now()->toIso8601String(),
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 500),
                'witness' => [
                    'full_name' => $validated['witness_full_name'],
                    'signature_image' => $validated['witness_signature_image'],
                    'signature_format' => 'image/png',
                    'confirmed' => $request->boolean('witness_declaration'),
                    'signed_at' => now()->toIso8601String(),
                    'ip_address' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 500),
                ],
            ],
        ];
    }

    private function _persistTravelFlexApplication(array $applicant, array $tfPlan, array $documentPaths, array $fastCredit = []): TravelFlexApplication
    {
        $booking = ($dbId = session('flightBookingDbId')) ? FlightBooking::find($dbId) : null;
        $bvn = (string) ($applicant['bvn'] ?? '');

        $application = TravelFlexApplication::updateOrCreate(
            ['id' => session('travelFlexApplicationId')],
            [
                'flight_booking_id' => $booking?->id,
                'booking_ref' => $booking?->booking_ref ?? session('bookingRef'),
                'unique_id' => $booking?->unique_id ?? session('bookingUniqueId'),
                'applicant_type' => $fastCredit['applicant_type'] ?? $applicant['applicant_type'] ?? 'individual',
                'applicant_details' => [
                    'full_name' => $applicant['full_name'] ?? null,
                    'email' => $applicant['email'] ?? null,
                    'home_address' => $applicant['home_address'] ?? null,
                    'phone_primary' => $applicant['phone_primary'] ?? null,
                    'phone_secondary' => $applicant['phone_secondary'] ?? null,
                    'applicant_type' => $applicant['applicant_type'] ?? 'individual',
                ],
                'bvn_metadata' => [
                    'last_four' => $bvn !== '' ? substr($bvn, -4) : null,
                    'hash' => $bvn !== '' ? hash('sha256', $bvn.config('app.key')) : null,
                    'captured_at' => now()->toIso8601String(),
                ],
                'identity_details' => $fastCredit['identity_details'] ?? null,
                'employment_details' => $fastCredit['employment_details'] ?? [
                    'employer_name' => $applicant['employer_name'] ?? null,
                    'employer_address' => $applicant['employer_address'] ?? null,
                    'occupation' => $applicant['occupation'] ?? null,
                    'job_description' => $applicant['job_description'] ?? null,
                    'office_id' => $applicant['office_id'] ?? null,
                ],
                'bank_details' => $fastCredit['bank_details'] ?? null,
                'next_of_kin_details' => $fastCredit['next_of_kin_details'] ?? null,
                'company_details' => $fastCredit['company_details'] ?? null,
                'representative_details' => $fastCredit['representative_details'] ?? null,
                'document_paths' => $documentPaths,
                'agreement_acceptance' => $fastCredit['agreement_acceptance'] ?? null,
                'repayment_plan' => $tfPlan,
                'down_payment' => $tfPlan['down_payment'] ?? null,
                'down_percent' => $tfPlan['down_percent'] ?? null,
                'grand_total' => $tfPlan['grand_total'] ?? null,
                'total_interest' => $tfPlan['total_interest'] ?? null,
                'payment_method' => $tfPlan['payment_method'] ?? null,
                'payment_status' => 'not_due',
                'application_status' => 'submitted',
                'financing_status' => 'pending',
                'deposit_status' => 'not_due',
                'fees_status' => 'not_due',
            ],
        );

        session(['travelFlexApplicationId' => $application->id]);

        return $application;
    }

    private function _syncTravelFlexApplicationBooking(FlightBooking $booking, array $overrides = []): void
    {
        $applicationId = session('travelFlexApplicationId');

        if (! $applicationId) {
            return;
        }

        TravelFlexApplication::whereKey($applicationId)->update(array_merge([
            'flight_booking_id' => $booking->id,
            'booking_ref' => $booking->booking_ref,
            'unique_id' => $booking->unique_id,
            'payment_status' => $booking->payment_status,
            'payment_method' => $booking->payment_method,
        ], $overrides));
    }

    // ── Private: send TravelFlex application emails ───────────────────────────
    /**
     * Collect and structure the selected extra services (baggage, meals) from the request
     * Returns a formatted array containing all selected services with their details
     */
    private function _collectSelectedExtras(Request $request): array
    {
        $extraServices = session('extraServices', []);
        $extraBaggage = $request->input('extra_baggage', []);
        $extraMeal = $request->input('extra_meal', []);

        // Parse extra services API response
        $esResult = $extraServices['ExtraServicesResponse']['ExtraServicesResult']['ExtraServicesData'] ?? [];
        $dynBaggage = $esResult['DynamicBaggage'] ?? [];
        $dynMeal = $esResult['DynamicMeal'] ?? [];
        $flight = session('bookingFlight.flight', session('bookingFlight', []));
        $bookingCurrency = strtoupper((string) ($flight['currency'] ?? 'NGN'));

        $collected = [
            'baggage' => [],
            'meal' => [],
            'total_amount' => 0,
            'currency' => $bookingCurrency,
        ];

        // ── Process selected baggage ──────────────────────────────────────
        foreach ($extraBaggage as $direction => $items) {
            foreach ($items as $serviceId => $quantity) {
                $quantity = min(9, max(0, (int) $quantity));
                if ($quantity <= 0) {
                    continue;
                }

                // Find matching baggage service from API data
                foreach ($dynBaggage as $bag) {
                    $bagDir = str_contains(strtoupper($bag['Behavior'] ?? ''), 'OUTBOUND') ? 'outbound' : 'inbound';
                    if ($bagDir === $direction) {
                        foreach (($bag['Services'][0] ?? []) as $svc) {
                            if ((string) $svc['ServiceId'] === (string) $serviceId) {
                                $price = (float) ($svc['ServiceCost']['Amount'] ?? 0);
                                $currency = strtoupper((string) ($svc['ServiceCost']['CurrencyCode'] ?? $bookingCurrency));
                                if ($currency !== $bookingCurrency) {
                                    throw ValidationException::withMessages([
                                        'extra_baggage' => 'The selected baggage price uses a different currency. Please refresh the booking before continuing.',
                                    ]);
                                }
                                $collected['currency'] = $currency;
                                $collected['total_amount'] += $price * $quantity;
                                $collected['baggage'][] = [
                                    'service_id' => $serviceId,
                                    'description' => $svc['Description'] ?? 'Baggage',
                                    'direction' => $direction,
                                    'quantity' => $quantity,
                                    'unit_price' => $price,
                                    'currency' => $currency,
                                    'line_total' => $price * $quantity,
                                ];
                                break 2;
                            }
                        }
                    }
                }
            }
        }

        // ── Process selected meals ───────────────────────────────────────
        foreach ($extraMeal as $direction => $segments) {
            foreach ($segments as $segmentIndex => $items) {
                foreach ($items as $serviceId => $checked) {
                    if (! $checked) {
                        continue;
                    }

                    // Find matching meal service from API data
                    foreach ($dynMeal as $meal) {
                        $mealDir = str_contains(strtoupper($meal['Behavior'] ?? ''), 'OUTBOUND') ? 'outbound' : 'inbound';
                        if ($mealDir === $direction) {
                            foreach (($meal['Services'][$segmentIndex] ?? []) as $svc) {
                                if ((string) $svc['ServiceId'] === (string) $serviceId) {
                                    $price = (float) ($svc['ServiceCost']['Amount'] ?? 0);
                                    $currency = strtoupper((string) ($svc['ServiceCost']['CurrencyCode'] ?? $bookingCurrency));
                                    if ($currency !== $bookingCurrency) {
                                        throw ValidationException::withMessages([
                                            'extra_meal' => 'The selected meal price uses a different currency. Please refresh the booking before continuing.',
                                        ]);
                                    }
                                    $collected['currency'] = $currency;
                                    $collected['total_amount'] += $price;
                                    $collected['meal'][] = [
                                        'service_id' => $serviceId,
                                        'description' => $svc['Description'] ?? 'Meal',
                                        'direction' => $direction,
                                        'segment' => $segmentIndex,
                                        'unit_price' => $price,
                                        'currency' => $currency,
                                    ];
                                    break 2;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $collected;
    }
}
