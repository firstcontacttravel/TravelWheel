{{-- The fare rose before payment: nothing is charged until the customer (or a company's booker) decides. --}}
@component('layouts.app', ['title' => 'The fare has changed'])
    <div style="max-width:560px;margin:0 auto;padding:150px 16px 60px;">
        <div style="background:#fff;border:1px solid #e6e8ee;border-radius:12px;padding:24px;">
            <h1 style="font-size:24px;font-weight:700;color:#111827;margin:0 0 6px;">{{ $otherFare ? 'Your fare is no longer available' : 'The fare has changed' }}</h1>
            <p style="color:#667085;margin:0 0 18px;">
                @if ($otherFare)
                    Your flight still has seats, but at a different fare. Please compare the two before you decide. Nothing has been charged.
                @else
                    The airline's price for this flight went up after you selected it. Nothing has been charged. Accept the new fare or go back to choose another flight.
                @endif
            </p>

            @if (session('priceRoseAgain'))
                <div role="status" style="padding:10px 14px;border-radius:8px;background:#fffaf0;color:#92400e;font-size:14px;margin-bottom:14px;">
                    The fare went up again while you were deciding. Please check the new amount.
                </div>
            @endif

            @error('error')
                <div role="alert" style="padding:10px 14px;border-radius:8px;background:#fef3f2;color:#b42318;font-size:14px;margin-bottom:14px;">{{ $message }}</div>
            @enderror

            @if ($otherFare)
                <table style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:16px;">
                    <caption style="caption-side:top;text-align:left;padding:0 0 8px;color:#111827;font-weight:600;">{{ $booking->route }}</caption>
                    <thead>
                        <tr style="border-bottom:1px solid #e6e8ee;text-align:left;">
                            <td></td>
                            <th scope="col" style="padding:8px 8px 8px 0;color:#667085;font-weight:600;">Your fare</th>
                            <th scope="col" style="padding:8px 0;color:#303191;font-weight:700;">Available now</th>
                        </tr>
                    </thead>
                    <tbody>
                        @if (array_filter($otherFare['brands']))
                            <tr style="border-bottom:1px solid #f1f2f6;vertical-align:top;">
                                <th scope="row" style="padding:9px 8px 9px 0;color:#667085;font-weight:400;text-align:left;">Fare type</th>
                                <td style="padding:9px 8px 9px 0;color:#344054;">{{ $otherFare['brands'][0] ?: 'Not stated' }}</td>
                                <td style="padding:9px 0;font-weight:600;color:#344054;">{{ $otherFare['brands'][1] ?: 'Not stated' }}</td>
                            </tr>
                        @endif
                        @foreach (['checked' => 'Checked bags', 'cabin' => 'Cabin bag', 'refund' => 'Refunds', 'change' => 'Date changes'] as $key => $label)
                            @php $difference = $otherFare['differences'][$key] ?? null; @endphp
                            <tr style="border-bottom:1px solid #f1f2f6;vertical-align:top;">
                                <th scope="row" style="padding:9px 8px 9px 0;color:#667085;font-weight:400;text-align:left;">{{ $label }}</th>
                                <td style="padding:9px 8px 9px 0;color:#344054;">{{ $otherFare['before'][$key] }}</td>
                                <td style="padding:9px 0;font-weight:600;color:{{ ['less' => '#b42318', 'more' => '#04713f'][$difference] ?? '#344054' }};">
                                    {{ $otherFare['after'][$key] }}
                                    @if ($difference)
                                        <span style="display:block;font-size:12px;font-weight:500;">{{ $difference === 'less' ? 'Less than your fare' : 'Better than your fare' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        <tr style="vertical-align:top;">
                            <th scope="row" style="padding:9px 8px 9px 0;color:#667085;font-weight:400;text-align:left;">Fare</th>
                            <td style="padding:9px 8px 9px 0;color:#344054;">₦{{ number_format($oldFare, 2) }}</td>
                            <td style="padding:9px 0;font-weight:700;color:#111827;">₦{{ number_format($newFare, 2) }}</td>
                        </tr>
                    </tbody>
                </table>
            @endif

            <table style="width:100%;border-collapse:collapse;font-size:15px;margin-bottom:20px;">
                @unless ($otherFare)
                <tr>
                    <td style="padding:8px 0;color:#667085;">Flight</td>
                    <td style="padding:8px 0;text-align:right;font-weight:600;">{{ $booking->route }}</td>
                </tr>
                <tr>
                    <td style="padding:8px 0;color:#667085;">Fare you selected</td>
                    <td style="padding:8px 0;text-align:right;">₦{{ number_format($oldFare, 2) }}</td>
                </tr>
                <tr>
                    <td style="padding:8px 0;color:#667085;">New fare</td>
                    <td style="padding:8px 0;text-align:right;font-weight:600;">₦{{ number_format($newFare, 2) }}</td>
                </tr>
                @endunless
                <tr style="border-top:1px solid #e6e8ee;">
                    <td style="padding:10px 0;font-weight:700;color:#111827;">New total to pay</td>
                    <td style="padding:10px 0;text-align:right;font-weight:700;color:#111827;">₦{{ number_format($newTotal, 2) }}</td>
                </tr>
            </table>

            <form method="POST" action="{{ route('flights.price-change.accept') }}">
                @csrf
                <button type="submit" style="width:100%;min-height:44px;border:0;border-radius:8px;background:#303191;color:#fff;font-weight:600;cursor:pointer;">{{ $otherFare ? 'Continue with this fare' : 'Accept the new fare' }}</button>
            </form>
            <a href="{{ $backUrl }}" style="display:flex;align-items:center;justify-content:center;min-height:44px;margin-top:8px;color:#303191;font-weight:600;">{{ $backUrl === route('air') ? 'Search for another flight' : 'Go back to results' }}</a>
            @if ($isPayLater)
                <p style="margin:4px 0 0;text-align:center;font-size:13px;color:#667085;">Going back keeps your saved booking as it is until {{ $booking->tkt_time_limit->timezone('Africa/Lagos')->format('H:i, D d M') }}.</p>
            @endif
        </div>
    </div>
@endcomponent
