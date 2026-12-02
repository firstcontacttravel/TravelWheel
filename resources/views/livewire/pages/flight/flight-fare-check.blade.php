{{-- Finding the held fare again outlasted one request. The airline search goes on without us, so this
     asks again after a moment; see FlightBookingController::_refreshBeforePayment(). Nothing is charged here. --}}
@component('layouts.app', ['title' => 'Confirming your fare'])
    <style>
        .fc-spinner { width: 40px; height: 40px; margin: 0 auto 18px; border: 4px solid #e6e8ee; border-top-color: #303191; border-radius: 50%; animation: fc-spin 1s linear infinite; }
        @keyframes fc-spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .fc-spinner { animation-duration: 4s; } }
    </style>
    <div style="max-width:560px;margin:0 auto;padding:150px 16px 60px;">
        <div style="background:#fff;border:1px solid #e6e8ee;border-radius:12px;padding:32px 24px;text-align:center;">
            <div class="fc-spinner" aria-hidden="true"></div>
            <h1 style="font-size:22px;font-weight:700;color:#111827;margin:0 0 6px;">Confirming your fare with the airline</h1>
            <p role="status" style="color:#667085;margin:0;">
                {{ $attempt > 1 ? 'Still checking. This is taking longer than usual.' : 'This can take up to a minute.' }}
                Please keep this page open. Nothing has been charged.
            </p>

            <form method="POST" action="{{ $action }}" id="fare-check">
                @csrf
                <noscript>
                    <button type="submit" style="width:100%;min-height:44px;margin-top:18px;border:0;border-radius:8px;background:#303191;color:#fff;font-weight:600;">Check again</button>
                </noscript>
            </form>
        </div>
    </div>
    <script>
        setTimeout(() => document.getElementById('fare-check').submit(), 1500);
    </script>
@endcomponent
