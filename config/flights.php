<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Flight suppliers
    |--------------------------------------------------------------------------
    |
    | Every flight API the site can search or book through, keyed by the value
    | stored in flight_bookings.supplier. Adding an API means implementing
    | App\Contracts\FlightSupplier and registering it here. Credentials and
    | timeouts stay in config/services.php.
    |
    */

    'suppliers' => [
        'travelnext' => App\Services\TravelnextFlightService::class,
        'skylink' => App\Services\SkylinkFlightService::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Parallel search
    |--------------------------------------------------------------------------
    |
    | On: Search opens the results page at once and every switched-on API is
    | searched side by side, each in its own request, with flights appearing
    | as each answers. Off: the loading page tries the APIs one after another
    | in priority order, and the rest load once the results page is up.
    |
    | Each search remembers which way it ran, so switching this never breaks
    | a results page a customer already has open. Before turning it on, check
    | the host allows enough PHP workers: every search holds one per
    | switched-on API for as long as that API takes to answer.
    |
    */

    'parallel_search' => (bool) env('FLIGHTS_PARALLEL_SEARCH', false),

    // How long a search can be reopened (reload, back button) before it has
    // to be run again, and how long one API's answer is reused before a
    // reload asks that API afresh. Fares go stale well within the latter.
    'search_minutes' => (int) env('FLIGHTS_SEARCH_MINUTES', 120),
    'result_minutes' => (int) env('FLIGHTS_RESULT_MINUTES', 20),

    /*
    |--------------------------------------------------------------------------
    | Automatic cut-off
    |--------------------------------------------------------------------------
    |
    | Defaults for pausing a failing API on its own. Each API can override
    | the first four on the Flight APIs screen.
    |
    | An API is paused for `pause_minutes` once, within the last
    | `window_minutes`, it has had at least `min_calls` searches or price
    | checks and `failure_percent` or more of them failed. Errors and
    | timeouts are failures; finding no flights is not. After the pause,
    | traffic is let back through: `trial_successes` successes in a row
    | resume it, and a single failure pauses it again.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Holding a booking on our side
    |--------------------------------------------------------------------------
    |
    | For an API that can't hold seats (supportsHold() false — SkyLink), a
    | TravelFlex booking is held here instead: no PNR exists until the
    | customer pays. `hold_hours` is how long Fast Credit and the customer
    | have. At payment the same flight is found again and re-priced; if it now
    | costs more than was approved, nothing is charged and the customer
    | chooses again. `price_tolerance` (NGN) only absorbs currency-conversion
    | rounding — it is not a margin for real fare rises.
    |
    */

    'platform_hold' => [
        'hold_hours' => (int) env('FLIGHTS_PLATFORM_HOLD_HOURS', 72),
        'price_tolerance' => 50,

        // "Hold and pay later" at an ordinary checkout, for the same APIs.
        // Shorter than TravelFlex's hold: the seat and price are not held with
        // the airline, so the longer the wait the likelier the fare has gone.
        'pay_later_enabled' => (bool) env('FLIGHTS_PAY_LATER_ENABLED', true),
        'pay_later_hours' => (int) env('FLIGHTS_PAY_LATER_HOURS', 24),
        // Not offered closer to departure than this: fares move fast and there
        // is little time left to rebook if this one has gone.
        'pay_later_min_hours_before_departure' => (int) env('FLIGHTS_PAY_LATER_MIN_HOURS_BEFORE_DEPARTURE', 48),
        // Staff can only book these fares by sending a payment link, so inside
        // that limit their link still works, but briefly and not at the last.
        'staff_late_link_hours' => 2,
        'staff_late_link_min_hours_before_departure' => 6,
        // One reminder this long before the hold lapses.
        'pay_later_reminder_hours' => 3,
    ],

    'cutoff' => [
        'min_calls' => 10,
        'failure_percent' => 50,
        'window_minutes' => 5,
        'pause_minutes' => 10,
        'trial_successes' => 3,
    ],
];
