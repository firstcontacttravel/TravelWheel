<?php

namespace App\Livewire\Pages;

use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use App\Models\CompanyTraveller;
use App\Services\Corporate\CompanyTravellers;
use App\Services\Corporate\CorporateContext;
use Carbon\CarbonInterface;
use Livewire\Attributes\Locked;
use Livewire\Component;

class FlightBooking extends Component
{
    // ── Flight data ───────────────────────────────────────────────────────────
    public string $sessionId    = '';
    public array  $searchParams = [];

    public array  $bookingFlight   = [];
    public string $searchSessionId = '';

    public string $bookingSessionId = '';
    public array  $bookingSearchParams = [];    
    public array  $extraServices = [];
    public array  $fareRules = [];
    public string $tripType = '';

    // The fare moved between the results page and here: ['old' => , 'new' => ].
    // Kept on the component because the flashed value is gone by the first update.
    #[Locked]
    public ?array $fareChange = null;

    // ── Contact ───────────────────────────────────────────────────────────────
    public string $contactEmail        = '';
    public string $contactEmailConfirm = '';
    public string $contactPhoneFull    = '';
    public string $contactPhone        = '';
    public string $contactAreaCode     = '';   // e.g. 080 (required by booking API)
    public string $costCode            = '';   // Companies only: their own reference
    public string $contactCountryCode  = '';   // e.g. 234 (required by booking API)

    // ── Passengers ────────────────────────────────────────────────────────────
    public array $passengers = [];

    // ── Passenger counts ──────────────────────────────────────────────────────
    public int $adultCount  = 1;
    public int $childCount  = 0;
    public int $infantCount = 0;

    // ── UI state ──────────────────────────────────────────────────────────────
    public int  $step       = 1;
    public bool $submitting = false;

    // ── Public properties (add to your class) ───────────────────────────────────
    public array $selectedBaggage = [];   // ['outbound' => ['svcId' => qty, ...], 'inbound' => [...]]
    public array $selectedMeals   = [];   // ['outbound' => [segIdx => ['svcId' => 1, ...]], 'inbound' => [...]]
    public float $extrasTotal     = 0.0;  // live running total
    

    // ── Nationalities (country code → name) ───────────────────────────────────
    public array $nationalities = [
        'NG' => 'Nigerian',      'GB' => 'British',       'US' => 'American',
        'GH' => 'Ghanaian',      'ZA' => 'South African', 'KE' => 'Kenyan',
        'CM' => 'Cameroonian',   'CI' => 'Ivorian',       'SN' => 'Senegalese',
        'ET' => 'Ethiopian',     'EG' => 'Egyptian',      'MA' => 'Moroccan',
        'FR' => 'French',        'DE' => 'German',        'IT' => 'Italian',
        'ES' => 'Spanish',       'PT' => 'Portuguese',    'NL' => 'Dutch',
        'AE' => 'Emirati',       'SA' => 'Saudi Arabian', 'QA' => 'Qatari',
        'IN' => 'Indian',        'CN' => 'Chinese',       'JP' => 'Japanese',
        'CA' => 'Canadian',      'AU' => 'Australian',    'BR' => 'Brazilian',
        'MX' => 'Mexican',       'RU' => 'Russian',       'TR' => 'Turkish',
        'ZW' => 'Zimbabwean',    'TZ' => 'Tanzanian',     'UG' => 'Ugandan',
    ];

    // ── Tax code labels ───────────────────────────────────────────────────────
    public array $taxLabels = [
        'QT'         => 'Airport Tax',
        'TE5'        => 'Ticket Levy',
        'W3'         => 'Security Surcharge',
        'W32'        => 'Security Surcharge',
        'MA'         => 'Miscellaneous Fee',
        'MAC'        => 'Miscellaneous Fee',
        'NG3'        => 'Nigeria Passenger Levy',
        'YQF'        => 'Fuel Surcharge',
        'YQI'        => 'Fuel Surcharge',
        'YRI'        => 'Carrier Surcharge',
        'YRF'        => 'Carrier Surcharge',
        'GB'         => 'Air Passenger Duty',
        'UB'         => 'Passenger Service Charge',
        'DE'         => 'Departure Tax',
        'BE'         => 'Booking Fee',
        'RA2'        => 'Regulatory Fee',
        'W42'        => 'Passenger Facility Charge',
        'CH'         => 'Customs & Immigration',
        'CJ'         => 'Customs Fee',
        'EQ'         => 'Equipment Fee',
        'F62'        => 'Facility Charge',
        'F7'         => 'Facility Charge',
        'FR7'        => 'Facility Charge',
        'G4'         => 'Government Tax',
        'L3'         => 'Landing Fee',
        'M6'         => 'Miscellaneous Tax',
        'O2'         => 'Airport Operations Fee',
        'O9'         => 'Other Charge',
        'PZ2'        => 'Passenger Zone Charge',
        'QA'         => 'Passenger Service Fee',
        'QX'         => 'Airport Development Fee',
        'R9'         => 'Revenue Tax',
        'RN'         => 'Regional Tax',
        'S2'         => 'Safety Charge',
        'S4'         => 'Security Fee',
        'S42'        => 'Security Fee',
        'TR'         => 'Ticket Tax',
        'ZR2'        => 'Zone Charge',
        'OtherTaxes' => 'Taxes & Fees',
    ];

    // ─────────────────────────────────────────────────────────────────────────
    public function mount(): void
    {
        $this->sessionId    = session('bookingSessionId', '');
        $this->searchParams = session('bookingSearchParams', []);
        $savedPassengers    = session('bookingPassengers', []);
        $savedContact       = session('bookingContact', []);
        $expectedAdultCount  = (int) ($this->searchParams['adults'] ?? 1);
        $expectedChildCount  = (int) ($this->searchParams['childs'] ?? 0);
        $expectedInfantCount = (int) ($this->searchParams['kids']   ?? 0);
        $savedPassengerCountsMatch = ! empty($savedPassengers)
            && collect($savedPassengers)->where('type', 'ADT')->count() === $expectedAdultCount
            && collect($savedPassengers)->where('type', 'CHD')->count() === $expectedChildCount
            && collect($savedPassengers)->where('type', 'INF')->count() === $expectedInfantCount;

        if ($savedPassengerCountsMatch) {
            $this->adultCount  = collect($savedPassengers)->where('type', 'ADT')->count();
            $this->childCount  = collect($savedPassengers)->where('type', 'CHD')->count();
            $this->infantCount = collect($savedPassengers)->where('type', 'INF')->count();
            // A passport added from a saved profile stays on the server.
            $this->passengers  = array_map(
                fn (array $passenger): array => $this->withoutSavedPassport($passenger),
                array_values($savedPassengers),
            );
        } else {
            $this->adultCount  = $expectedAdultCount;
            $this->childCount  = $expectedChildCount;
            $this->infantCount = $expectedInfantCount;
            $savedContact = [];
            if (! empty($savedPassengers)) {
                session()->forget(['bookingPassengers', 'bookingContact']);
            }
        }

        $this->bookingFlight        = session('bookingFlight', []);
        $this->bookingSearchParams  = session('bookingSearchParams', []);
        $this->bookingSessionId     = session('bookingSessionId', '');
        $this->extraServices        = session('extraServices', []);
        $this->fareRules            = session('fareRules', []);
        $this->tripType             = session('tripType', '');
        $this->fareChange           = session('fareChange');

        // A booker gets the booking emails unless they change it for this booking.
        // Staff booking for a company start from the company's contact.
        $companyUser = app(\App\Services\Corporate\CorporateContext::class)->user();
        $defaultEmail = (string) ($companyUser?->is_system ? $companyUser->company->contact_email : $companyUser?->email);

        $this->costCode            = (string) session('bookingCostCode', '');
        $this->contactEmail        = $savedContact['email'] ?? $defaultEmail;
        $this->contactEmailConfirm = $savedContact['email'] ?? $defaultEmail;
        $this->contactPhone        = $savedContact['phone'] ?? '';
        $this->contactAreaCode     = $savedContact['area_code'] ?? '080';
        $this->contactCountryCode  = $savedContact['country_code'] ?? '234';
        $this->contactPhoneFull    = $savedContact['phone_full'] ?? $this->formatContactPhoneFull();
        $this->syncPhonePartsFromFull();

        $this->_rebuildPassengers();

        // ── Initialize extras total on mount ──────────────────────────────────
        $this->recalcExtrasTotal();
    }    private function getFlight(): array
    {
        $bookingFlight = session('bookingFlight', []);
        $mappedFlight  = $bookingFlight['flight'] ?? [];

        if (! empty($mappedFlight)) {
            return array_merge($mappedFlight, [
                'fareBreakdown' => $bookingFlight['fareBreakdown'] ?? ($mappedFlight['fareBreakdown'] ?? []),
                'segments'      => $bookingFlight['segments'] ?? ($mappedFlight['segments'] ?? []),
                'revalidate'    => $bookingFlight['revalidate'] ?? [],
            ]);
        }

        return $bookingFlight;
    }
 
    private function _rebuildPassengers(): void
    {
        $existing = collect($this->passengers)->groupBy('type');
        $this->passengers = [];
 
        for ($i = 0; $i < $this->adultCount; $i++) {
            $prev = $existing->get('ADT', collect([]))->values()->get($i);
            $this->passengers[] = $prev
                ? array_merge($this->_emptyPassenger('ADT', $i === 0), (array) $prev)
                : $this->_emptyPassenger('ADT', $i === 0);
        }
        for ($i = 0; $i < $this->childCount; $i++) {
            $prev = $existing->get('CHD', collect([]))->values()->get($i);
            $this->passengers[] = $prev
                ? array_merge($this->_emptyPassenger('CHD'), (array) $prev)
                : $this->_emptyPassenger('CHD');
        }
        for ($i = 0; $i < $this->infantCount; $i++) {
            $prev = $existing->get('INF', collect([]))->values()->get($i);
            $this->passengers[] = $prev
                ? array_merge($this->_emptyPassenger('INF'), (array) $prev)
                : $this->_emptyPassenger('INF');
        }

        $this->normalizePassengerTitles();
    }
 
    // ─────────────────────────────────────────────────────────────────────────
    // Saved travellers (companies only)
    // ─────────────────────────────────────────────────────────────────────────
    public function isCompanyBooking(): bool
    {
        return app(CorporateContext::class)->user() !== null;
    }

    /** @return list<array{id: int, label: string}> */
    public function savedTravellers(): array
    {
        $company = app(CorporateContext::class)->company();

        if (! $company) {
            return [];
        }

        return $company->travellers()->orderBy('last_name')->orderBy('first_name')->limit(500)->get()
            ->map(fn (CompanyTraveller $traveller): array => [
                'id' => $traveller->id,
                'label' => $traveller->fullName().($traveller->hasPassport() ? ' (passport '.$traveller->maskedPassport().')' : ''),
            ])
            ->all();
    }

    public function useSavedTraveller(int $index, mixed $travellerId): void
    {
        if (! isset($this->passengers[$index])) {
            return;
        }

        $base = $this->_emptyPassenger($this->passengers[$index]['type'], (bool) ($this->passengers[$index]['is_primary'] ?? false));

        if (blank($travellerId)) {
            $this->passengers[$index] = $base;
            $this->normalizePassengerTitles();

            return;
        }

        $traveller = app(CorporateContext::class)->company()?->travellers()->find((int) $travellerId);

        if (! $traveller) {
            return;
        }

        $this->passengers[$index] = array_merge($base, app(CompanyTravellers::class)->checkoutFields($traveller));
        $this->normalizePassengerTitles();
    }

    /** Shows or hides the passport boxes. Hiding them goes back to the saved passport. */
    public function useDifferentPassport(int $index, bool $different): void
    {
        if (! isset($this->passengers[$index])) {
            return;
        }

        $this->passengers[$index] = array_merge($this->passengers[$index], [
            'use_different_passport' => $different,
            'passport_no' => '',
            'passport_issue_country' => $different ? 'NG' : '',
            'passport_issue_date' => '',
            'passport_exp' => '',
        ]);
    }

    /**
     * What to show of a saved passport. The number itself never comes to this
     * form: it's added on the server when the booking is submitted.
     *
     * @return array{ending: string, country: ?string, expires: ?string}|null
     */
    public function savedPassport(mixed $travellerId): ?array
    {
        $traveller = app(CorporateContext::class)->company()?->travellers()->find((int) $travellerId);

        if (! $traveller?->hasPassport()) {
            return null;
        }

        $country = ((array) $traveller->passport)['passport_issue_country'] ?? null;

        return [
            'ending' => (string) $traveller->passport_last4,
            'country' => $this->nationalities[$country] ?? null,
            'expires' => $traveller->passport_expires_on?->format('j M Y'),
        ];
    }

    public function passportWarningFor(mixed $travellerId): ?string
    {
        $traveller = app(CorporateContext::class)->company()?->travellers()->find((int) $travellerId);

        return $traveller?->passportWarning($this->travelDate());
    }

    private function travelDate(): CarbonInterface
    {
        $flight = session('bookingFlight', []);
        $mapped = $flight['flight'] ?? $flight;
        $depart = $mapped['departDT'] ?? data_get($mapped, 'segments.0.departDT');

        return $depart ? Carbon::parse($depart)->startOfDay() : now()->startOfDay();
    }

    private function withoutSavedPassport(array $passenger): array
    {
        $travellerId = $passenger['saved_traveller_id'] ?? null;

        if (blank($travellerId)) {
            return $passenger;
        }

        $traveller = app(CorporateContext::class)->company()?->travellers()->find((int) $travellerId);
        $typed = (string) ($passenger['passport_no'] ?? '');

        // A different passport the booker typed for this trip is theirs to see
        // again. Without this, coming back would silently swap in the saved one.
        if ($traveller && $typed !== '' && $typed !== (string) (((array) $traveller->passport)['passport_no'] ?? '')) {
            return array_merge($passenger, [
                'passport_masked' => (string) $traveller->maskedPassport(),
                'use_different_passport' => true,
            ]);
        }

        // The saved number comes out, whatever else happens: this form reaches
        // the browser.
        $passenger = array_merge($passenger, [
            'passport_no' => '',
            'passport_issue_country' => '',
            'passport_issue_date' => '',
            'passport_exp' => '',
            'passport_masked' => '',
            'use_different_passport' => false,
        ]);

        return array_merge($passenger, $traveller
            ? ['passport_masked' => (string) $traveller->maskedPassport()]
            : ['saved_traveller_id' => null]);
    }

    private function _emptyPassenger(string $type, bool $isPrimary = false): array
    {
        return [
            'type'                   => $type,
            'title'                  => '',
            'first_name'             => '',
            'middle_name'            => '',
            'last_name'              => '',
            'gender'                 => '',
            'dob'                    => '',
            'nationality'            => 'NG',
            // Passport
            'passport_no'            => '',
            'passport_issue_country' => 'NG',
            'passport_issue_date'    => '',
            'passport_exp'           => '',
            // ── NEW: Frequent Flyer ───────────────────────────────────────────
            'frequent_flyer_number'  => '',   // optional — airline loyalty number
            // Companies only. The number itself never comes to this form.
            'saved_traveller_id'     => null,
            'passport_masked'        => '',
            'use_different_passport' => false,
            'save_traveller'         => false,
            // UI helpers
            'is_primary'             => $isPrimary,
        ];
    }
 
    // ─────────────────────────────────────────────────────────────────────────
    // Passenger count controls
    // ─────────────────────────────────────────────────────────────────────────
    public function incrementPassenger(string $type): void
    {
        if ($this->getTotalPassengers() >= 9) return;
        match ($type) {
            'ADT'   => $this->adultCount++,
            'CHD'   => $this->childCount++,
            'INF'   => $this->infantCount++,
            default => null,
        };
        $this->_rebuildPassengers();
    }
 
    public function decrementPassenger(string $type): void
    {
        match ($type) {
            'ADT'   => $this->adultCount  = max(1, $this->adultCount - 1),
            'CHD'   => $this->childCount  = max(0, $this->childCount  - 1),
            'INF'   => $this->infantCount = max(0, $this->infantCount - 1),
            default => null,
        };
        $this->_rebuildPassengers();
    }
 
    public function getTotalPassengers(): int
    {
        return $this->adultCount + $this->childCount + $this->infantCount;
    }
 
    // ─────────────────────────────────────────────────────────────────────────
    // Computed fare
    // ─────────────────────────────────────────────────────────────────────────
    public function getComputedFare(): array
    {
        $flight    = $this->getFlight();
        $breakdown = $flight['fareBreakdown'] ?? [];
        $currency  = $flight['currency'] ?? data_get($flight, 'revalidate.AirRevalidateResponse.AirRevalidateResult.FareItineraries.FareItinerary.AirItineraryFareInfo.ItinTotalFares.TotalFare.CurrencyCode', 'NGN');
 
        $rates = [];
        foreach ($breakdown as $fb) {
            $baseFare = (float) ($fb['baseFare'] ?? 0);
            $rawTotalFare = (float) ($fb['totalFare'] ?? 0);
            $taxes = $fb['taxes'] ?? [];
            $serviceTax = (float) ($fb['serviceTax'] ?? 0);
            $surcharges = (float) ($fb['surcharges'] ?? 0);
            $rawTaxSum = collect($taxes)->sum(fn($tax) => (float) ($tax['Amount'] ?? 0));
            $hasNegativeTaxLine = collect($taxes)->contains(fn($tax) => (float) ($tax['Amount'] ?? 0) < 0);
            $preferredTaxTotal = $serviceTax > 0
                ? $serviceTax + $surcharges
                : ($hasNegativeTaxLine ? 0.0 : max($rawTaxSum + $surcharges, 0));

            if ($rawTotalFare <= 0) {
                $effectiveTotalFare = $baseFare + $preferredTaxTotal;
            } elseif ($rawTotalFare < $baseFare) {
                // Some responses expose passenger totalFare as the tax portion only.
                $effectiveTotalFare = $baseFare + $rawTotalFare;
            } else {
                $effectiveTotalFare = $rawTotalFare;
            }

            $type = $fb['passengerType'] ?? 'ADT';
            $rates[$type] = [
                'baseFare'      => $baseFare,
                'totalFare'     => $effectiveTotalFare,
                'taxes'         => $taxes,
                'baggage'       => $fb['baggage']       ?? [],
                'cabinBaggage'  => $fb['cabinBaggage']  ?? [],
                'changeAllowed' => $fb['changeAllowed'] ?? false,
                'changePenalty' => $fb['changePenalty'] ?? '0.00',
                'refundAllowed' => $fb['refundAllowed'] ?? false,
                'refundPenalty' => $fb['refundPenalty'] ?? '0.00',
            ];
        }
 
        $adultRate = $rates['ADT'] ?? [
            'baseFare' => 0, 'totalFare' => 0, 'taxes' => [],
            'baggage' => [], 'cabinBaggage' => [], 'changeAllowed' => false,
            'changePenalty' => '0.00', 'refundAllowed' => false, 'refundPenalty' => '0.00',
        ];
 
        $rows = []; $grand = 0.0;
 
        foreach (['ADT' => $this->adultCount, 'CHD' => $this->childCount, 'INF' => $this->infantCount] as $type => $qty) {
            if ($qty <= 0) continue;
            $rate    = $rates[$type] ?? $adultRate;
            $perPax  = (float) $rate['totalFare'];
            $perBase = (float) $rate['baseFare'];
            $perTax  = $perPax - $perBase;
            $sub     = $perPax * $qty;
            $grand  += $sub;
 
            $rows[] = [
                'passengerType' => $type,
                'label'         => match($type) { 'ADT' => 'Adult', 'CHD' => 'Child', 'INF' => 'Infant', default => 'Passenger' },
                'qty'           => $qty,
                'perBase'       => $perBase,
                'perTax'        => $perTax,
                'perTotal'      => $perPax,
                'subtotalBase'  => $perBase * $qty,
                'subtotalTax'   => $perTax  * $qty,
                'subtotal'      => $sub,
                'taxes'         => $rate['taxes'],
                'baggage'       => $rate['baggage'],
                'cabinBaggage'  => $rate['cabinBaggage'],
                'changeAllowed' => $rate['changeAllowed'],
                'changePenalty' => $rate['changePenalty'],
                'refundAllowed' => $rate['refundAllowed'],
                'refundPenalty' => $rate['refundPenalty'],
            ];
        }
 
        return ['rows' => $rows, 'total' => $grand, 'currency' => $currency];
    }
 
    public function getTotalPrice1(): float
    {
        return $this->getComputedFare()['total'];
    }

    // ── Helper: grand total for pay button ─────────────────────────────────────
    public function getTotalPrice(): float
    {
        $flight      = session('bookingFlight', []);
        $mappedFlight = $flight['flight'] ?? $flight;
        return (float) ($mappedFlight['price'] ?? 0) + $this->extrasTotal;
    }
 
    // ─────────────────────────────────────────────────────────────────────────
    // Validation
    // ─────────────────────────────────────────────────────────────────────────
    protected function rules(): array
    {
        $rules = [
            'contactEmail'        => 'required|email',
            'contactEmailConfirm' => 'required|same:contactEmail',
            'contactPhoneFull'    => 'required|string|min:7|max:30',
            'contactPhone'        => 'required|string|min:7|max:20',
            'contactAreaCode'     => 'required|string|max:10',
            'contactCountryCode'  => 'required|string|max:10',
            'costCode'            => 'nullable|string|max:100',
        ];
 
        foreach ($this->passengers as $i => $_) {
            $allowedTitles = in_array($this->passengers[$i]['type'] ?? '', ['CHD', 'INF'], true)
                ? 'Master,Miss'
                : 'Mr,Mrs,Ms,Miss,Dr,Master';

            $rules["passengers.{$i}.title"]                  = 'required|in:' . $allowedTitles;
            $rules["passengers.{$i}.first_name"]             = 'required|string|min:2|max:100';
            $rules["passengers.{$i}.last_name"]              = 'required|string|min:2|max:100';
            $rules["passengers.{$i}.gender"]                 = 'required|in:M,F';
            $rules["passengers.{$i}.dob"]                    = 'required|date|before:today';
            $rules["passengers.{$i}.nationality"]            = 'required|string|size:2';
            $rules["passengers.{$i}.passport_no"]            = 'nullable|string|max:20';
            $rules["passengers.{$i}.passport_issue_country"] = 'nullable|string|size:2';
            $rules["passengers.{$i}.passport_issue_date"]    = 'nullable|date|before:today';
            $rules["passengers.{$i}.passport_exp"]           = 'nullable|date|after:today';
            $rules["passengers.{$i}.frequent_flyer_number"]  = 'nullable|string|max:30';
        }
 
        return $rules;
    }
 
    protected function messages(): array
    {
        return [
            'contactPhoneFull.required'                 => 'Please enter a mobile number.',
            'contactPhoneFull.min'                      => 'Please enter a valid mobile number.',
            'contactEmailConfirm.same'                 => 'Email addresses do not match.',
            'passengers.*.title.required'              => 'Please select a title.',
            'passengers.*.title.in'                    => 'Child and infant passenger titles must be Master or Miss.',
            'passengers.*.first_name.required'         => 'First name is required.',
            'passengers.*.last_name.required'          => 'Last name is required.',
            'passengers.*.gender.required'             => 'Please select a gender.',
            'passengers.*.dob.required'                => 'Date of birth is required.',
            'passengers.*.dob.before'                  => 'Date of birth must be in the past.',
            'passengers.*.passport_exp.after'          => 'Passport must not be expired.',
            'passengers.*.passport_issue_date.before'  => 'Passport issue date must be in the past.',
        ];
    }
 
    public function proceed(): void
    {
        if ($this->step === 1) {
            $this->normalizePassengerTitles();
            $this->syncPhonePartsFromFull();
            $this->validate();
            $this->validatePassengerAges();
            $this->step = 2;
        } elseif ($this->step === 2) {
            $this->recalcExtrasTotal();
            $this->step = 3;
        }

        $this->dispatch('scrollTop');
    }

    public function updatedContactPhoneFull(): void
    {
        $this->syncPhonePartsFromFull();
    }

    private function syncPhonePartsFromFull(): void
    {
        $digits = preg_replace('/\D+/', '', $this->contactPhoneFull) ?? '';

        if ($digits === '') {
            $this->contactPhone = '';
            return;
        }

        $explicitInternational = str_starts_with(trim($this->contactPhoneFull), '+') || str_starts_with($digits, '00');

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        $country = '234';
        $local = $digits;

        if ($explicitInternational) {
            $knownCountryCodes = [
                '234', '233', '237', '225', '221', '212', '251', '254', '27',
                '971', '966', '974', '91', '86', '81', '44', '49', '33', '39',
                '34', '31', '61', '55', '90', '20', '1',
            ];

            foreach ($knownCountryCodes as $code) {
                if (str_starts_with($digits, $code) && strlen($digits) > strlen($code)) {
                    $country = $code;
                    $local = substr($digits, strlen($code));
                    break;
                }
            }
        } elseif (str_starts_with($digits, '234')) {
            $local = substr($digits, 3);
        }

        if (str_starts_with($local, '0')) {
            $local = substr($local, 1);
        }

        $this->contactCountryCode = $country;
        $this->contactPhone = $local;
        $this->contactAreaCode = $local !== '' ? '0' . substr($local, 0, min(3, strlen($local))) : '';
        $this->contactPhoneFull = $local !== '' ? '+' . $country . ' ' . $local : '';
    }

    private function formatContactPhoneFull(): string
    {
        $phone = preg_replace('/\D+/', '', $this->contactPhone) ?? '';

        if ($phone === '') {
            return '';
        }

        $country = preg_replace('/\D+/', '', $this->contactCountryCode) ?: '234';

        return '+' . $country . ' ' . ltrim($phone, '0');
    }

    private function normalizePassengerTitles(): void
    {
        foreach ($this->passengers as $i => $passenger) {
            if (
                in_array($passenger['type'] ?? '', ['CHD', 'INF'], true)
                && ! in_array($passenger['title'] ?? '', ['', 'Master', 'Miss'], true)
            ) {
                $this->passengers[$i]['title'] = '';
            }
        }
    }

    private function validatePassengerAges(): void
    {
        $messages = [];

        if ($this->getTotalPassengers() > 9) {
            $messages['passengers'] = 'The total number of passengers must not exceed 9 per booking.';
        }

        $travelDate = $this->getTravelDate();

        foreach ($this->passengers as $i => $pax) {
            if (empty($pax['dob']) || empty($pax['type'])) {
                continue;
            }

            try {
                $age = Carbon::parse($pax['dob'])->diffInYears($travelDate);
            } catch (\Throwable) {
                continue;
            }

            $messages = array_merge($messages, $this->ageValidationMessage((string) $pax['type'], (int) $age, $i));
        }

        if (! empty($messages)) {
            throw ValidationException::withMessages($messages);
        }
    }

    private function ageValidationMessage(string $type, int $age, int $index): array
    {
        return match ($type) {
            'ADT' => $age >= 18 ? [] : ["passengers.{$index}.dob" => 'Adult passengers must be at least 18 years old on the travel date.'],
            'CHD' => ($age >= 2 && $age <= 12) ? [] : ["passengers.{$index}.dob" => 'Child passengers must be between 2 and 12 years old on the travel date.'],
            'INF' => $age < 2 ? [] : ["passengers.{$index}.dob" => 'Infant passengers must be under 2 years old on the travel date.'],
            default => [],
        };
    }

    private function getTravelDate(): Carbon
    {
        $flight = $this->getFlight();
        $date = $flight['departDT'] ?? data_get($flight, 'segments.0.departDT');

        if (! $date && ! empty($this->bookingSearchParams['depart'])) {
            return Carbon::createFromFormat('d/m/Y', $this->bookingSearchParams['depart'])->startOfDay();
        }

        return $date ? Carbon::parse($date)->startOfDay() : now()->startOfDay();
    }
 
    public function back(): void
    {
        $this->step = max(1, $this->step - 1);
        $this->dispatch('scrollTop');
    }

    public function recalcExtrasTotal(): void
    {
        $extraServices = session('extraServices', []);
        $esResult      = $extraServices['ExtraServicesResponse']['ExtraServicesResult']['ExtraServicesData'] ?? [];
        $dynBaggage    = $esResult['DynamicBaggage'] ?? [];
        $dynMeal       = $esResult['DynamicMeal']    ?? [];
    
        // Build lookup: serviceId => amount (always in USD or AED — keep raw for display)
        $bagLookup  = [];
        foreach ($dynBaggage as $bag) {
            $dir      = str_contains(strtoupper($bag['Behavior'] ?? ''), 'OUTBOUND') ? 'outbound' : 'inbound';
            $services = $bag['Services'][0] ?? [];
            foreach ($services as $svc) {
                $bagLookup[$dir][$svc['ServiceId']] = (float) ($svc['ServiceCost']['Amount'] ?? 0);
            }
        }
    
        $mealLookup = [];
        foreach ($dynMeal as $meal) {
            $dir      = str_contains(strtoupper($meal['Behavior'] ?? ''), 'OUTBOUND') ? 'outbound' : 'inbound';
            $services = $meal['Services'] ?? [];
            foreach ($services as $si => $segMeals) {
                foreach ($segMeals as $svc) {
                    $mealLookup[$dir][$si][$svc['ServiceId']] = (float) ($svc['ServiceCost']['Amount'] ?? 0);
                }
            }
        }
    
        $total = 0.0;
    
        // Sum baggage
        foreach ($this->selectedBaggage as $dir => $items) {
            foreach ($items as $svcId => $qty) {
                $price  = $bagLookup[$dir][$svcId] ?? 0.0;
                $total += $price * max(0, (int) $qty);
            }
        }
    
        // Sum meals
        foreach ($this->selectedMeals as $dir => $segments) {
            foreach ($segments as $si => $items) {
                foreach ($items as $svcId => $checked) {
                    if ($checked) {
                        $total += $mealLookup[$dir][$si][$svcId] ?? 0.0;
                    }
                }
            }
        }
    
        $this->extrasTotal = $total;
    }
 
    // ── Livewire lifecycle hooks (add to your class) ────────────────────────────
    public function updatedSelectedBaggage(): void { $this->recalcExtrasTotal(); }
    public function updatedSelectedMeals(): void   { $this->recalcExtrasTotal(); }
    

 
 
    public function render()
    {
        return view('livewire.pages.flight.flight-booking', [
            'bookingFlight'       => $this->bookingFlight,
            'bookingSessionId'    => $this->bookingSessionId,
            'bookingSearchParams' => $this->bookingSearchParams,
            'extraServices'       => $this->extraServices,
            'fareRules'           => $this->fareRules,
            'tripType'            => $this->tripType,
        ])->layout('layouts.app', ['title' => 'Complete Your Booking']);
    }
}
