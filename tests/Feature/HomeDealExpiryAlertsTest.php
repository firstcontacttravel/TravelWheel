<?php

namespace Tests\Feature;

use App\Mail\HomeDealExpiringMail;
use App\Models\Department;
use App\Models\HomeDeal;
use App\Models\NotificationOutbox;
use App\Models\User;
use App\Services\DurableMailService;
use App\Services\HomeDealExpiryAlerts;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class HomeDealExpiryAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->travelTo(now()->setTime(8, 0));
        HomeDeal::query()->delete();
        $this->ceo = User::factory()->create(['is_admin' => true, 'email' => 'ceo@travelwheel.test']);
    }

    private function deal(int $daysLeft, array $extra = []): HomeDeal
    {
        return HomeDeal::create(['kind' => 'Flight', 'title' => 'Lagos - Dubai', 'image' => 'deals/d.jpg', 'ends_on' => today()->addDays($daysLeft)] + $extra);
    }

    private function alertNow(): int
    {
        return app(HomeDealExpiryAlerts::class)->run();
    }

    private function emails(): int
    {
        return NotificationOutbox::query()->where('kind', DurableMailService::HOME_DEAL_EXPIRING)->count();
    }

    public function test_the_admins_are_alerted_at_seven_three_and_one_days_and_only_once_each(): void
    {
        $deal = $this->deal(9);

        foreach ([9 => 0, 8 => 0, 7 => 1, 6 => 0, 5 => 0, 4 => 0, 3 => 1, 2 => 0, 1 => 1, 0 => 0] as $daysLeft => $expected) {
            $this->travelTo($deal->ends_on->copy()->subDays($daysLeft)->setTime(8, 0));
            $this->assertSame($expected, $this->alertNow(), "With {$daysLeft} days left");
        }

        $this->assertSame(3, $this->ceo->notifications()->count());
        $this->assertSame(3, $this->emails());
        $this->assertStringContainsString('Deal ends tomorrow: Lagos - Dubai', $this->ceo->notifications()->latest()->first()->data['title']);
    }

    public function test_a_missed_run_catches_up_with_the_latest_alert_only(): void
    {
        $deal = $this->deal(2);

        $this->assertSame(1, $this->alertNow());
        $this->assertSame(3, $deal->fresh()->expiry_alerted_days);
        $this->assertSame(0, $this->alertNow(), 'Not sent again the same day');

        $this->travelTo(now()->addDay());
        $this->assertSame(1, $this->alertNow(), 'The 1 day alert');
        $this->assertSame(2, $this->emails());
    }

    public function test_a_new_end_date_gets_its_own_alerts(): void
    {
        $deal = $this->deal(1);
        $this->alertNow();

        $deal->update(['ends_on' => today()->addDays(7)]);
        $this->assertNull($deal->fresh()->expiry_alerted_days);
        $this->assertSame(1, $this->alertNow());
    }

    public function test_hidden_ended_and_far_off_deals_are_left_alone(): void
    {
        $this->deal(3, ['is_active' => false]);
        $this->deal(-1);
        $this->deal(8);
        HomeDeal::create(['kind' => 'Hotel', 'title' => 'No end', 'image' => 'deals/n.jpg']);

        $this->assertSame(0, $this->alertNow());
    }

    public function test_only_admins_hear_about_it(): void
    {
        $listed = User::factory()->create(['email' => 'boss@travelwheel.test']);
        config(['travelwheel.admin_emails' => ['boss@travelwheel.test']]);
        $staff = User::factory()->create(['department_id' => Department::where('slug', 'operations')->value('id')]);
        User::factory()->create(['is_admin' => true, 'deactivated_at' => now()]);

        $this->deal(7);
        $this->alertNow();

        $this->assertEqualsCanonicalizing([$this->ceo->id, $listed->id], app(HomeDealExpiryAlerts::class)->admins()->pluck('id')->all());
        $this->assertSame(0, $staff->notifications()->count());
        $this->assertEqualsCanonicalizing(['ceo@travelwheel.test', 'boss@travelwheel.test'], NotificationOutbox::query()->pluck('recipient')->all());
    }

    public function test_the_email_says_when_and_links_to_the_deal(): void
    {
        $deal = $this->deal(3, ['price' => 950000]);

        $html = (new HomeDealExpiringMail($deal))->render();

        $this->assertStringContainsString('Lagos - Dubai ends in 3 days', $html);
        $this->assertStringContainsString('950,000', $html);
        $this->assertStringContainsString('/home-deals/'.$deal->id.'/edit', $html);

        Mail::fake();
        $this->alertNow();
        $this->artisan('notifications:process-outbox --limit=5')->assertSuccessful();
        Mail::assertSent(HomeDealExpiringMail::class, fn ($mail) => $mail->hasTo('ceo@travelwheel.test'));
    }

    public function test_the_command_runs(): void
    {
        $this->deal(1);

        $this->artisan('deals:alert-expiring')->expectsOutputToContain('admins alerted: 1')->assertSuccessful();
    }
}
