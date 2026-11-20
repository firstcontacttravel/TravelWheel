<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A card in the Deals section of the home page. */
class HomeDeal extends Model
{
    public const KINDS = ['Flight', 'Hotel', 'Holiday', 'Visa', 'Car Hire', 'Lounge', 'Tour'];

    protected $fillable = ['kind', 'title', 'image', 'price', 'note', 'link', 'ends_on', 'is_active', 'sort_order', 'created_by'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Removes a photo staff uploaded once it's replaced or its deal deleted; the original pictures are left alone. */
    protected static function booted(): void
    {
        $forget = function (?string $path): void {
            if ($path && str_starts_with($path, 'deals/')) {
                Storage::disk('fleet_assets')->delete($path);
            }
        };

        // A new end date gets its own 7, 3 and 1 day alerts. Written directly: a copy
        // loaded before an alert went out still thinks none was sent, so wouldn't save it.
        static::saved(function (self $deal): void {
            if ($deal->wasChanged('ends_on')) {
                static::query()->whereKey($deal->getKey())->update(['expiry_alerted_days' => null]);
                $deal->setAttribute('expiry_alerted_days', null)->syncOriginalAttribute('expiry_alerted_days');
            }
        });

        static::updated(function (self $deal) use ($forget): void {
            if ($deal->wasChanged('image')) {
                $forget($deal->getOriginal('image'));
            }
        });

        static::deleted(fn (self $deal) => $forget($deal->image));
    }

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'ends_on' => 'date',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'expiry_alerted_days' => 'integer',
        ];
    }

    /** Switched on, and not past its last day. */
    public function scopeShowing(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()))
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function imageUrl(): string
    {
        return asset('assets/'.ltrim($this->image, '/'));
    }

    public function hasEnded(): bool
    {
        return $this->ends_on !== null && $this->ends_on->lt(today());
    }

    /** Whole days until its last day: 0 on the last day, null with no end date. */
    public function daysLeft(): ?int
    {
        return $this->ends_on ? (int) today()->diffInDays($this->ends_on, false) : null;
    }

    /** "ends today", "ends tomorrow", "ends in 3 days". */
    public function endsInWords(): string
    {
        return match ($days = $this->daysLeft()) {
            null => 'has no end date',
            0 => 'ends today',
            1 => 'ends tomorrow',
            default => $days < 0 ? 'has ended' : "ends in {$days} days",
        };
    }
}
