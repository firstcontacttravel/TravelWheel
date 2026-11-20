<?php

namespace App\Services;

use App\Filament\Resources\HomeDeals\HomeDealResource;
use App\Models\HomeDeal;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Tells the admins and whoever added the deal, in the admin's bell and by email, that a home page deal is
 * about to leave the page: 7, 3 and 1 days before its last day. Each alert
 * goes out once; a run that was missed catches up with the latest one only.
 */
class HomeDealExpiryAlerts
{
    /** Days before the last day, largest first. */
    public const DAYS = [7, 3, 1];

    public function __construct(private readonly DurableMailService $mail) {}

    /** @return int how many deals were alerted */
    public function run(): int
    {
        $admins = $this->admins();
        $sent = 0;

        HomeDeal::query()->showing()->whereNotNull('ends_on')->with('creator')->get()
            ->each(function (HomeDeal $deal) use ($admins, &$sent): void {
                $step = $this->stepDue($deal);
                if ($step === null) {
                    return;
                }

                // Recorded first, so a failure to tell people is never repeated as a flood
                $deal->forceFill(['expiry_alerted_days' => $step])->saveQuietly();
                $sent++;

                $people = $this->recipients($deal, $admins);
                if ($people->isNotEmpty()) {
                    $this->alert($deal, $people);
                }
            });

        return $sent;
    }

    /** The 7, 3 or 1 day alert now due for this deal, or null. */
    public function stepDue(HomeDeal $deal): ?int
    {
        $days = $deal->daysLeft();
        if ($days === null || $days < 0) {
            return null;
        }

        $step = collect(self::DAYS)->sort()->first(fn (int $limit): bool => $days <= $limit);

        return $step !== null && ($deal->expiry_alerted_days === null || $step < $deal->expiry_alerted_days) ? $step : null;
    }

    /** @return Collection<int, User> */
    public function admins(): Collection
    {
        return User::query()
            ->whereNull('deactivated_at')
            ->where(fn ($query) => $query->where('is_admin', true)->orWhereIn('email', config('travelwheel.admin_emails', [])))
            ->get();
    }

    /**
     * The admins, and the member of staff who added the deal, once each.
     *
     * @return Collection<int, User>
     */
    public function recipients(HomeDeal $deal, ?Collection $admins = null): Collection
    {
        $people = ($admins ?? $this->admins())->values();

        if ($deal->creator && ! $deal->creator->isDeactivated()) {
            $people->push($deal->creator);
        }

        return $people->unique('id')->values();
    }

    private function alert(HomeDeal $deal, Collection $admins): void
    {
        try {
            Notification::make()
                ->title("Deal {$deal->endsInWords()}: {$deal->title}")
                ->body('It leaves the home page after '.$deal->ends_on->format('j M Y').'. Change its end date to keep it, or add a new deal.')
                ->icon('heroicon-o-fire')
                ->{$deal->daysLeft() <= 1 ? 'danger' : 'warning'}()
                ->actions([Action::make('open')->label('Open deal')->url(HomeDealResource::getUrl('edit', ['record' => $deal], panel: 'admin'))->markAsRead()])
                ->sendToDatabase($admins);

            foreach ($admins as $admin) {
                $this->mail->store(
                    DurableMailService::HOME_DEAL_EXPIRING,
                    (string) $admin->email,
                    $deal,
                    ['days' => $deal->daysLeft()],
                    "home-deal:{$deal->getKey()}:{$deal->ends_on->toDateString()}:{$deal->expiry_alerted_days}:{$admin->getKey()}",
                );
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
