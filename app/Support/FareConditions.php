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
        return (bool) ($flight['fareBreakdown'][0]['refundAllowed'] ?? $flight['isRefundable'] ?? false);
    }

    private static function changeable(array $flight): ?bool
    {
        $value = $flight['fareBreakdown'][0]['changeAllowed'] ?? null;

        return $value === null ? null : (bool) $value;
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
