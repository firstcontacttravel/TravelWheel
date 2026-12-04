<?php

namespace App\Support;

/**
 * Which decoration (snow, ribbons) the public website shows today, Lagos time.
 * Dates and the off switch are in config/travelwheel.php.
 */
class SeasonalEffect
{
    public static function today(): ?string
    {
        if (! config('travelwheel.seasonal_effects.enabled')) {
            return null;
        }

        $today = now('Africa/Lagos')->format('m-d');

        foreach (config('travelwheel.seasonal_effects.dates', []) as $effect => $dates) {
            if ($today >= $dates['from'] && $today <= $dates['until']) {
                return $effect;
            }
        }

        return null;
    }
}
