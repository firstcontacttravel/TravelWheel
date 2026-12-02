<?php

namespace App\Services\Flights;

use App\Models\FlightBooking;
use App\Support\FareConditions;
use App\Support\FlightMarkup;
use App\Support\FlightMatch;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Holding a booking on our side, for an API that can't hold seats
 * (FlightSupplier::supportsHold() false — SkyLink today): a TravelFlex
 * booking while Fast Credit reviews it, or an ordinary "hold and pay later"
 * booking (hold_type PAY_LATER), see payLaterUntil().
 *
 * The booking waits here while Fast Credit reviews it; nothing exists at the
 * supplier and no seat is reserved. When the approved customer comes to pay,
 * reconfirm() finds the same flight again with a fresh search — the price
 * quote from the original search expired within minutes — and re-prices it.
 * If it is gone, or now costs more than was approved, nothing is charged.
 * The supplier booking itself is only made after payment.
 */
class FlightPlatformHold
{
    /** FlightBooking::hold_type for a booking held at an ordinary checkout. */
    public const PAY_LATER = 'pay_later';

    public const PAY_LATER_EXPIRED = 'This booking was held until its payment deadline, which has passed. Nothing was charged. Please search again for a current fare.';

    public const TOO_SOON = 'This flight leaves too soon to hold, so nothing was saved or charged. You can still book it by paying now.';

    public const UNAVAILABLE = 'This flight is no longer available at the approved fare, so no payment was taken. Please contact TravelWheel to choose another flight.';

    public const PRICE_INCREASED = 'The fare for this flight has gone up since your application was approved, so no payment was taken. Please choose the flight again or contact TravelWheel.';

    public const UNCONFIRMED = 'We could not confirm this fare right now, so no payment was taken. Please try again in a few minutes.';

    public function __construct(
        private readonly FlightSupplierRegistry $registry,
        private readonly FlightSupplierControl $control,
    ) {}

    /** The booking's supplier can't hold seats, so any hold is ours. */
    public function applies(FlightBooking|array $bookingOrFlight): bool
    {
        $key = $bookingOrFlight instanceof FlightBooking
            ? ($bookingOrFlight->supplier ?: 'travelnext')
            : (string) ($bookingOrFlight['source'] ?? 'travelnext');

        return $this->registry->has($key) && ! $this->registry->get($key)->supportsHold();
    }

    public function holdUntil(): CarbonInterface
    {
        return now()->addHours(max(1, (int) config('flights.platform_hold.hold_hours', 72)));
    }

    /**
     * "Hold and pay later" is offered for this flight. Only for an API that
     * can't hold seats: one that can (TravelNext) holds with the airline
     * already. And only with enough time left before departure; $byStaff
     * allows less, see payLaterUntil().
     */
    public function offersPayLater(array $flight, bool $byStaff = false): bool
    {
        return $this->allowsPayLater($flight) && $this->payLaterUntil($flight, $byStaff) !== null;
    }

    /** It would be offered, but the flight leaves too soon. */
    public function tooSoonToPayLater(array $flight, bool $byStaff = false): bool
    {
        return $this->allowsPayLater($flight)
            && $this->departure($flight) !== null
            && $this->payLaterUntil($flight, $byStaff) === null;
    }

    /**
     * When a hold placed now on this flight runs out, or null if it can't be
     * held: it leaves too soon, or its departure can't be read. Staff have no
     * other way to book these fares, so close to departure they can still
     * send a payment link, with a short life.
     */
    public function payLaterUntil(array $flight, bool $byStaff = false): ?CarbonInterface
    {
        $departure = $this->departure($flight);

        if ($departure === null) {
            return null;
        }

        $setting = fn (string $key, int $default): int => max(1, (int) config("flights.platform_hold.{$key}", $default));

        $hours = match (true) {
            now()->addHours($setting('pay_later_min_hours_before_departure', 48))->lte($departure) => $setting('pay_later_hours', 24),
            $byStaff && now()->addHours($setting('staff_late_link_min_hours_before_departure', 6))->lte($departure) => $setting('staff_late_link_hours', 2),
            default => null,
        };

        // A longer hold set in config still never outlasts the flight.
        return $hours === null ? null : now()->addHours($hours)->min($departure);
    }

    private function allowsPayLater(array $flight): bool
    {
        return (bool) config('flights.platform_hold.pay_later_enabled', true) && $this->applies($flight);
    }

    /**
     * When the first flight leaves. Suppliers give the airport's local time
     * with no usable zone (SkyLink's is marked UTC but isn't), so it is read
     * as Lagos time: close enough for limits measured in hours.
     */
    private function departure(array $flight): ?CarbonInterface
    {
        $value = (string) (FlightMatch::segments($flight)[0]['departDT'] ?? $flight['departDT'] ?? '');

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse(substr($value, 0, 16), 'Africa/Lagos');
        } catch (Throwable) {
            return null;
        }
    }

    public function isPayLater(?FlightBooking $booking): bool
    {
        return $booking !== null && $booking->hold_type === self::PAY_LATER;
    }

    /** A pay-later hold whose time is up: no payment may start on it. */
    public function payLaterExpired(?FlightBooking $booking): bool
    {
        return $this->isPayLater($booking)
            && ($booking->booking_status === 'cancelled' || ($booking->tkt_time_limit !== null && $booking->tkt_time_limit->isPast()));
    }

    /**
     * Finds the held fare again and re-prices it.
     *
     * Only an offer with the same flights, cabin, bags and refund rules will
     * do (FareConditions): one flight is sold at several fares, and the
     * cheapest is often a lesser one than the customer chose.
     *
     * ok: the fresh flight (marked up) — its fareSourceCode is a live token
     * for the supplier's next call. Otherwise reason is unavailable,
     * fare_differs (the flight is there, but only at other fares),
     * price_increased or unconfirmed, with the customer-facing message and a
     * detail line for support.
     *
     * $acceptedPrice replaces the held price as the limit, for a customer who
     * has agreed to a higher fare. $chosen replaces the held fare itself, for
     * one who has agreed to another fare on the flight.
     *
     * With $offerOther, fare_differs also carries the other fare to offer
     * (marked up and priced, as `flight`): the cheapest that gives everything
     * the held one did, or failing that the cheapest. Only for a customer who
     * can be asked — never after payment.
     *
     * A search can outlast our time limit; the API finishes it meanwhile and
     * the next ask is quick. $canRetry: the caller can ask again in another
     * request, so that timeout is refused as still_searching and isn't held
     * against the API. $askTwice: ask again here, once. That can take twice as
     * long, so it is only for after payment, where giving up costs more.
     *
     * @return array{ok: bool, reason?: string, message?: string, detail?: string, flight?: array, approved_price?: float, current_price?: float}
     */
    public function reconfirm(
        FlightBooking $booking,
        ?float $acceptedPrice = null,
        bool $offerOther = false,
        ?array $chosen = null,
        bool $canRetry = false,
        bool $askTwice = false,
    ): array
    {
        $key = $booking->supplier ?: 'travelnext';
        $held = $chosen ?? (array) ($booking->flight_snapshot ?? []);

        try {
            if (! $this->control->isEnabled($key)) {
                return $this->refuse('unconfirmed', $booking, 'API switched off');
            }

            $supplier = $this->registry->get($key);
            $criteria = $this->criteriaFor($booking, $held);
            $search = $supplier->search($criteria, ['final_attempt' => ! $canRetry && ! $askTwice]);

            if (($search['retry'] ?? false) && $askTwice) {
                $search = $supplier->search($criteria, ['final_attempt' => ! $canRetry]);
            }

            if ($search['retry'] ?? false) {
                return $this->refuse('still_searching', $booking, 'the search was still running when we stopped waiting');
            }

            if ($search['error'] ?? true) {
                return $this->refuse('unconfirmed', $booking, 'search failed: '.($search['message'] ?? ''));
            }

            $matchKey = FlightMatch::key($held);
            $sameFlight = collect((array) ($search['data']['flights'] ?? []))
                ->filter(fn ($flight): bool => is_array($flight) && FlightMatch::key($flight) === $matchKey);

            if ($sameFlight->isEmpty()) {
                return $this->refuse('unavailable', $booking, 'flight not found in a fresh search');
            }

            $candidate = $sameFlight
                ->filter(fn (array $flight): bool => FareConditions::same($held, $flight))
                ->sortBy(fn (array $flight): float => (float) ($flight['price'] ?? INF))
                ->first();

            $price = function (array $offer) use ($supplier, $criteria, $booking): array {
                $selected = $supplier->select((string) $offer['fareSourceCode'], FlightMarkup::apply($offer, $booking->company), $criteria);

                return ($selected['error'] ?? true)
                    ? [null, (string) ($selected['message'] ?? '')]
                    : [FlightMarkup::apply($selected['data']['flight'], $booking->company), ''];
            };

            if ($candidate === null) {
                $other = $offerOther ? $sameFlight
                    ->sortBy([
                        fn (array $a, array $b): int => FareConditions::atLeastAsGood($held, $b) <=> FareConditions::atLeastAsGood($held, $a),
                        fn (array $a, array $b): int => (float) ($a['price'] ?? INF) <=> (float) ($b['price'] ?? INF),
                    ])
                    ->first() : null;
                [$otherFare] = $other === null ? [null] : $price($other);

                return $this->refuse(
                    'fare_differs',
                    $booking,
                    'the flight is still on sale, but not at a fare with the same bags and refund rules',
                    $otherFare === null ? [] : ['flight' => $otherFare, 'current_price' => (float) ($otherFare['price'] ?? 0)],
                );
            }

            [$fresh, $problem] = $price($candidate);

            if ($fresh === null) {
                return $this->refuse('unavailable', $booking, 'fare could not be verified: '.$problem);
            }

            $approved = $acceptedPrice ?? (float) ($held['price'] ?? 0);
            $current = (float) ($fresh['price'] ?? 0);
            $tolerance = (float) config('flights.platform_hold.price_tolerance', 50);

            if ($current > $approved + $tolerance) {
                return $this->refuse('price_increased', $booking, "fare rose from {$approved} to {$current}", [
                    'approved_price' => $approved,
                    'current_price' => $current,
                    'flight' => $fresh,
                ]);
            }

            return ['ok' => true, 'flight' => $fresh, 'approved_price' => $approved, 'current_price' => $current];
        } catch (Throwable $exception) {
            return $this->refuse('unconfirmed', $booking, $exception->getMessage());
        }
    }

    /**
     * Records the fresh fare on the booking so the next supplier call uses a
     * live token. The customer's price stays the approved one; what the fare
     * costs us now is kept alongside it.
     */
    public function adopt(FlightBooking $booking, array $fresh): void
    {
        $snapshot = (array) ($booking->flight_snapshot ?? []);

        foreach (['fareSourceCode', 'skylinkBookingToken'] as $field) {
            if (array_key_exists($field, $fresh)) {
                $snapshot[$field] = $fresh[$field];
            }
        }

        $booking->update([
            'fare_source_code' => (string) ($fresh['fareSourceCode'] ?? $booking->fare_source_code),
            'flight_snapshot' => $snapshot,
            'supplier_price' => $fresh['supplierPrice'] ?? $booking->supplier_price,
        ]);
    }

    /**
     * Moves the booking to a new price the customer has agreed to. Extras are
     * kept: only the difference in the fare changes the total.
     */
    public function adoptAcceptedPrice(FlightBooking $booking, array $fresh): void
    {
        $this->adopt($booking, $fresh);
        $booking->refresh();

        $snapshot = (array) ($booking->flight_snapshot ?? []);
        $oldFare = (float) ($snapshot['price'] ?? 0);
        $newFare = (float) ($fresh['price'] ?? 0);

        foreach (['price', 'supplierPrice', 'markupAmount', 'markupRatePerPassenger', 'markupPassengerCount', 'baseFare', 'totalTax', 'fareBreakdown'] as $field) {
            if (array_key_exists($field, $fresh)) {
                $snapshot[$field] = $fresh[$field];
            }
        }

        $booking->update([
            'flight_snapshot' => $snapshot,
            'markup_amount' => $fresh['markupAmount'] ?? $booking->markup_amount,
            'markup_details' => array_merge((array) $booking->markup_details, [
                'supplier_price' => $fresh['supplierPrice'] ?? null,
                'markup_amount' => $fresh['markupAmount'] ?? null,
                'customer_price' => $newFare,
            ]),
            'total_price' => round((float) $booking->total_price + $newFare - $oldFare, 2),
        ]);
    }

    /**
     * Moves the booking to another fare on the same flight that the customer
     * has agreed to: its price, and its bags and rules, which emails, the
     * e-ticket and the admin all read from the snapshot.
     */
    public function adoptOtherFare(FlightBooking $booking, array $fresh): void
    {
        $this->adoptAcceptedPrice($booking, $fresh);
        $booking->refresh();

        $booking->update([
            'flight_snapshot' => array_merge((array) $booking->flight_snapshot, $fresh),
            'fare_type' => $fresh['fareType'] ?? $booking->fare_type,
        ]);
    }

    /**
     * The search form, rebuilt from the held flight: same airports, dates,
     * cabin and travellers.
     */
    public function criteriaFor(FlightBooking $booking, array $held): array
    {
        $date = fn (?string $value): string => $value ? Carbon::parse($value)->format('d/m/Y') : '';
        $segments = (array) ($held['segments'] ?? []);
        $return = (array) ($held['returnSegments'] ?? []);
        $legs = (array) ($held['multiLegs'] ?? []);

        $trip = match (true) {
            $legs !== [] => 'multi',
            $return !== [] => 'return',
            default => 'oneway',
        };

        $criteria = [
            'trip' => $trip,
            'adults' => max(1, (int) $booking->adult_count),
            'childs' => (int) $booking->child_count,
            'kids' => (int) $booking->infant_count,
            'flight_type' => match (FlightMatch::cabin($held)) {
                'premium_economy' => 'S',
                'business' => 'C',
                'first' => 'F',
                default => 'Y',
            },
        ];

        if ($trip === 'multi') {
            $criteria['multi_legs'] = array_map(fn (array $leg): array => [
                'from' => (string) ($leg['from'] ?? ($leg['segments'][0]['from'] ?? '')),
                'to' => (string) ($leg['to'] ?? (end($leg['segments'])['to'] ?? '')),
                'depart' => $date($leg['departDT'] ?? ($leg['segments'][0]['departDT'] ?? null)),
            ], $legs);

            return $criteria;
        }

        $criteria['from'] = (string) ($segments[0]['from'] ?? '');
        $criteria['to'] = (string) (end($segments)['to'] ?? '');
        $criteria['depart'] = $date($segments[0]['departDT'] ?? null);

        if ($trip === 'return') {
            $criteria['returning'] = $date($return[0]['departDT'] ?? null);
        }

        return $criteria;
    }

    private function refuse(string $reason, FlightBooking $booking, string $detail, array $extra = []): array
    {
        Log::info('Platform-held fare not reconfirmed', [
            'booking_id' => $booking->id,
            'supplier' => $booking->supplier,
            'reason' => $reason,
            'detail' => $detail,
        ]);

        return [
            'ok' => false,
            'reason' => $reason,
            'detail' => $detail,
            'message' => match ($reason) {
                'unavailable', 'fare_differs' => self::UNAVAILABLE,
                'price_increased' => self::PRICE_INCREASED,
                default => self::UNCONFIRMED,
            },
        ] + $extra;
    }
}
