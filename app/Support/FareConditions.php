<?php

namespace App\Support;

/**
 * What a fare gives the customer beyond the flight itself: bags, whether it
 * can be refunded or changed, and the airline's name for it.
 *
 * FlightMatch says two offers are the same flight in the same cabin. One
 * flight is usually sold at several fares, so finding a customer's fare again
 * needs this as well, or a refundable fare with bags is replaced by the
 * cheapest one on the plane.
 *
 * SkyLink merges several sources that word the same thing differently ("2 PC"
 * and "2P", "7 kg" and "Upto 7Kg", "Eco Fly" and "ECOFLY"), so values are
 * normalised first. Penalty amounts are left out: they move with the exchange
 * rate, so the same fare a day later can carry a different figure.
 */
class FareConditions
{
    public static function same(array $held, array $offer): bool
    {
        return self::bags($held) === self::bags($offer)
            && self::refundable($held) === self::refundable($offer)
            && self::changesMatch(self::changeable($held), self::changeable($offer))
            && self::brandsMatch(self::brand($held), self::brand($offer));
    }

    /** Everything the held fare gave, the offer gives too. */
    public static function atLeastAsGood(array $held, array $offer): bool
    {
        return ! in_array('less', self::differences($held, $offer), true);
    }

    /**
     * What the offer gives more or less of than the held fare. Bags are
     * compared by weight, counting a piece as 23 kg.
     *
     * @return array<string, 'less'|'more'> keyed as describe() is
     */
    public static function differences(array $held, array $offer): array
    {
        $rank = fn (array $flight): array => [
            'checked' => self::weakest($flight, 'baggage', 23)['kg'] ?? 0,
            'cabin' => self::weakest($flight, 'cabinBaggage', 7)['kg'] ?? 0,
            'refund' => (int) self::refundable($flight),
            'change' => match (self::changeable($flight)) {
                true => 2, null => 1, false => 0
            },
        ];
        $before = $rank($held);
        $differences = [];

        foreach ($rank($offer) as $key => $value) {
            if ($value !== $before[$key]) {
                $differences[$key] = $value < $before[$key] ? 'less' : 'more';
            }
        }

        return $differences;
    }

    /**
     * In words, for a customer choosing between two fares.
     *
     * @return array{checked: string, cabin: string, refund: string, change: string}
     */
    public static function describe(array $flight): array
    {
        return [
            'checked' => self::weakest($flight, 'baggage', 23)['label'] ?? 'Not stated',
            'cabin' => self::weakest($flight, 'cabinBaggage', 7)['label'] ?? 'Not stated',
            'refund' => self::refundable($flight) ? 'Allowed' : 'Not allowed',
            'change' => match (self::changeable($flight)) {
                true => 'Allowed', false => 'Not allowed', null => 'Not stated'
            },
        ];
    }

    /**
     * What the results page needs to tell a better fare on the same flight
     * from a dearer copy of the same one. Cabin bags are left out: sources
     * differ by a kilo on identical fares.
     *
     * @return array{checked: int, refund: int, change: int}
     */
    public static function features(array $flight): array
    {
        return [
            'checked' => self::weakest($flight, 'baggage', 23)['kg'] ?? 0,
            'refund' => (int) self::refundable($flight),
            'change' => (int) (self::changeable($flight) === true),
        ];
    }

    /**
     * The smallest allowance on any leg, which is what a connecting passenger
     * can actually take. Null when no leg states one.
     *
     * @return array{kg: int, label: string}|null
     */
    private static function weakest(array $flight, string $field, int $kgPerPiece): ?array
    {
        $values = [$flight['fareBreakdown'][0][$field][0] ?? null];

        foreach (FlightMatch::segments($flight) as $segment) {
            $values[] = $segment[$field] ?? null;
        }

        $allowances = [];

        foreach (array_unique(array_map(self::allowance(...), $values)) as $value) {
            if (! preg_match('/\d/', $value)) {
                continue;
            }

            $pieces = preg_match('/(\d+)pc/', $value, $match) ? (int) $match[1] : null;
            $kg = preg_match('/(\d+)kg/', $value, $match) ? (int) $match[1] : null;
            $total = $pieces === null ? (int) $kg : $pieces * ($kg ?? $kgPerPiece);

            $allowances[$total] = match (true) {
                $total === 0 => 'None',
                $pieces === null => $kg.' kg',
                default => $pieces.' '.($pieces === 1 ? 'piece' : 'pieces').($kg ? ' of '.$kg.' kg' : ''),
            };
        }

        if ($allowances === []) {
            return null;
        }

        ksort($allowances);
        $kg = array_key_first($allowances);

        return ['kg' => $kg, 'label' => $allowances[$kg].(count($allowances) > 1 ? ' on some flights' : '')];
    }

    /**
     * Checked and cabin allowance, overall and for each leg: some itineraries
     * allow less on one leg than the headline figure.
     *
     * @return list<string>
     */
    private static function bags(array $flight): array
    {
        $fare = (array) ($flight['fareBreakdown'][0] ?? []);

        $bags = [
            self::allowance($fare['baggage'][0] ?? null),
            self::allowance($fare['cabinBaggage'][0] ?? null),
        ];

        foreach (FlightMatch::segments($flight) as $segment) {
            $bags[] = self::allowance($segment['baggage'] ?? null);
            $bags[] = self::allowance($segment['cabinBaggage'] ?? null);
        }

        return $bags;
    }

    /** "2 PC" and "2P" are 2pc; "Upto 7Kg" and "7 kg" are 7kg. */
    private static function allowance(mixed $value): string
    {
        $value = strtolower(trim((string) $value));

        if (preg_match_all('/(\d+)\s*(kg|k|p)/', $value, $matches, PREG_SET_ORDER) > 0) {
            return implode('+', array_map(
                fn (array $match): string => (int) $match[1].($match[2] === 'p' ? 'pc' : 'kg'),
                $matches,
            ));
        }

        return (string) preg_replace('/\s+/', '', $value);
    }

    private static function refundable(array $flight): bool
    {
        return filter_var($flight['fareBreakdown'][0]['refundAllowed'] ?? $flight['isRefundable'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private static function changeable(array $flight): ?bool
    {
        $value = $flight['fareBreakdown'][0]['changeAllowed'] ?? null;

        // TravelNext says "Yes" and "No".
        return $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A customer shown no change policy was promised nothing, so anything but
     * a clear "no changes" will do. Bookings saved before SkyLink sent these
     * rules on every offer are all like that.
     */
    private static function changesMatch(?bool $held, ?bool $offer): bool
    {
        return $held === null ? $offer !== false : $held === $offer;
    }

    /** Some sources name no brand, and bookings saved before 2026-12 have none. */
    private static function brandsMatch(string $held, string $offer): bool
    {
        return $held === '' || $offer === '' || $held === $offer;
    }

    private static function brand(array $flight): string
    {
        $brand = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($flight['fareBrand'] ?? '')));

        return str_replace(['ECONOMY', 'BUSINESS'], ['ECO', 'BUS'], $brand);
    }
}
