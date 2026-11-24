<x-filament-panels::page>
    @php
        $summary = $this->summary();
        $naira = fn (float $amount): string => '₦'.number_format($amount);
    @endphp

    <div class="tc-page">
        {{-- Where things stand --}}
        <dl class="tc-metrics" aria-label="Staff bookings at a glance">
            <div class="tc-metric tc-metric-warn">
                <dt>Awaiting payment</dt>
                <dd>{{ number_format($summary['awaiting']['count']) }}</dd>
                <small>{{ $summary['awaiting']['count'] ? $naira($summary['awaiting']['value']).' to collect' : 'Nothing waiting' }}</small>
            </div>
            <div class="tc-metric {{ $summary['runningOut'] ? 'tc-metric-bad' : 'tc-metric-good' }}">
                <dt>Running out within a day</dt>
                <dd>{{ number_format($summary['runningOut']) }}</dd>
                <small>{{ $summary['runningOut'] ? 'Held fares or visas to chase today' : 'No deadlines in the next 24 hours' }}</small>
            </div>
            <div class="tc-metric tc-metric-good">
                <dt>Paid this month</dt>
                <dd>{{ $naira($summary['paid']['value']) }}</dd>
                <small>{{ number_format($summary['paid']['count']) }} {{ \Illuminate\Support\Str::plural('booking', $summary['paid']['count']) }}</small>
            </div>
            <div class="tc-metric tc-metric-brand">
                <dt>Booked by you this month</dt>
                <dd>{{ number_format($summary['mine']) }}</dd>
                <small>{{ now()->format('F Y') }}</small>
            </div>
        </dl>

        {{-- What to book --}}
        <section class="tc-panel" aria-labelledby="tc-launch-title">
            <header class="tc-panel-head">
                <div>
                    <h2 class="tc-panel-title" id="tc-launch-title">Start a booking</h2>
                    <p class="tc-panel-note">Choose what the customer needs. Nothing is charged until they pay.</p>
                </div>
            </header>
            <div class="tc-panel-body tc-launch">
                @foreach ($this->products() as $group => $products)
                    <div class="tc-launch-group">
                        <h3 class="tc-launch-group-title">{{ $group }}</h3>
                        <div class="tc-launch-grid">
                            @foreach ($products as $product)
                                <a href="{{ $product['url'] }}" class="tc-launch-item">
                                    <span class="tc-launch-icon" aria-hidden="true">
                                        <x-filament::icon :icon="$product['icon']" />
                                    </span>
                                    <span class="tc-launch-text">
                                        <span class="tc-launch-name">{{ $product['label'] }}</span>
                                        <span class="tc-launch-note">{{ $product['note'] }}</span>
                                    </span>
                                    <x-filament::icon icon="heroicon-m-chevron-right" class="tc-launch-go" aria-hidden="true" />
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        {{ $this->table }}
    </div>
</x-filament-panels::page>
