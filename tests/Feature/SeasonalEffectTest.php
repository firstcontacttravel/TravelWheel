<?php

namespace Tests\Feature;

use App\Support\SeasonalEffect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SeasonalEffectTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('days')]
    public function test_each_effect_shows_only_on_its_dates(string $lagosTime, ?string $effect): void
    {
        $this->travelTo(Carbon::parse($lagosTime, 'Africa/Lagos'));

        $this->assertSame($effect, SeasonalEffect::today());
    }

    public static function days(): array
    {
        return [
            'day before snow' => ['2026-11-30 23:59', null],
            'snow starts' => ['2026-12-01 00:00', 'snow'],
            'christmas' => ['2026-12-25 12:00', 'snow'],
            'snow ends' => ['2026-12-31 23:59', 'snow'],
            'ribbons start' => ['2027-01-01 00:00', 'ribbons'],
            'ribbons end' => ['2027-01-06 23:59', 'ribbons'],
            'day after ribbons' => ['2027-01-07 00:00', null],
            'summer' => ['2027-07-01 12:00', null],
        ];
    }

    public function test_the_home_page_loads_the_effect_for_the_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 12:00', 'Africa/Lagos'));
        $this->get('/')->assertOk()->assertSee('data-effect="snow"', false);

        $this->travelTo(Carbon::parse('2027-01-03 12:00', 'Africa/Lagos'));
        $this->get('/')->assertOk()->assertSee('data-effect="ribbons"', false);

        config(['travelwheel.seasonal_effects.enabled' => false]);
        $this->get('/')->assertOk()->assertDontSee('js/seasonal-effects.js');

        config(['travelwheel.seasonal_effects.enabled' => true]);
        $this->travelTo(Carbon::parse('2027-02-01 12:00', 'Africa/Lagos'));
        $this->get('/')->assertOk()->assertDontSee('js/seasonal-effects.js');
    }
}
