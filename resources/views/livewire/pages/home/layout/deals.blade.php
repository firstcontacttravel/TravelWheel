<style>
    .tw-deals{background:var(--tw-surface,#fff);padding:18px 20px 48px}
    .tw-deals-panel{max-width:1561px;margin:0 auto;background:var(--tw-surface,#fff);border:1px solid var(--tw-line,#eef0f4);border-radius:var(--tw-radius-panel,22px);padding:36px 42px 38px;box-shadow:var(--tw-shadow-md,0 12px 34px rgba(17,24,39,.05))}
    .tw-deals-title{margin:0 0 22px;color:var(--tw-brand,#303191)!important;font-family:var(--tw-font-sans,var(--font-primary));font-size:var(--tw-text-3xl);font-weight:800;line-height:var(--tw-leading-tight,1.15)}
    .tw-deals-head{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:0 0 22px}
    .tw-deals-head .tw-deals-title{margin:0}
    .tw-deals-arrows{display:flex;gap:10px}
    .tw-deals-arrow{width:42px;height:42px;border-radius:999px;border:1px solid var(--tw-line,#e6e8ee);background:var(--tw-surface,#fff);color:var(--tw-brand,#303191);display:inline-flex;align-items:center;justify-content:center;cursor:pointer;transition:background .15s,border-color .15s,color .15s}
    .tw-deals-arrow:hover{background:var(--tw-brand,#303191);border-color:var(--tw-brand,#303191);color:#fff}
    .tw-deals-arrow:focus-visible{outline:2px solid var(--tw-brand,#303191);outline-offset:2px}
    .tw-deals-arrow svg{width:18px;height:18px;display:block}
    .tw-deal-grid{--tw-deal-gap:24px;--tw-deal-per:3;display:flex;gap:var(--tw-deal-gap);overflow-x:auto;scroll-snap-type:x mandatory;scroll-behavior:smooth;overscroll-behavior-x:contain;scrollbar-width:none;padding:4px 2px 10px;margin:-4px -2px -10px}
    .tw-deal-grid::-webkit-scrollbar{display:none}
    .tw-deal-grid:focus-visible{outline:2px solid var(--tw-brand,#303191);outline-offset:4px;border-radius:14px}
    .tw-deal-grid>.tw-deal-card{flex:0 0 calc((100% - (var(--tw-deal-per) - 1) * var(--tw-deal-gap)) / var(--tw-deal-per));scroll-snap-align:start;min-width:0}
    .tw-deals-dots{display:flex;justify-content:center;gap:8px;margin-top:20px}
    .tw-deals-dot{width:8px;height:8px;padding:0;border:0;border-radius:999px;background:#d5d9e2;cursor:pointer;transition:width .2s,background .2s}
    .tw-deals-dot.on{width:24px;background:var(--tw-brand,#303191)}
    .tw-deals-dot:focus-visible{outline:2px solid var(--tw-brand,#303191);outline-offset:2px}
    .tw-deals [hidden]{display:none!important}
    @media(prefers-reduced-motion:reduce){.tw-deal-grid{scroll-behavior:auto}}
    a.tw-deal-card{display:block;text-decoration:none;color:inherit}
    .tw-deal-card{background:var(--tw-surface,#fff);border:1px solid var(--tw-line,#eef0f4);border-radius:var(--tw-radius-lg,14px);overflow:hidden;min-height:342px;padding:14px 14px 18px;box-shadow:var(--tw-shadow-sm,0 8px 24px rgba(17,24,39,.05));transition:transform .18s,box-shadow .18s,border-color .18s}
    .tw-deal-card:hover{transform:translateY(-2px);box-shadow:0 14px 34px rgba(17,24,39,.08);border-color:#e1e5ee}
    .tw-deal-image{height:210px;border-radius:10px;overflow:hidden;background:#f3f4f6}
    .tw-deal-image img{width:100%;height:100%;object-fit:cover;display:block}
    .tw-deal-kind{margin:14px 0 4px;color:var(--tw-accent,#009933)!important;font-size:var(--tw-text-sm);font-weight:600;line-height:1}
    .tw-deal-name{margin:0;color:var(--tw-brand,#303191)!important;font-family:var(--tw-font-sans,var(--font-primary));font-size:var(--tw-text-xl);font-weight:700;line-height:var(--tw-leading-snug,1.3)}
    .tw-deal-name.hotel{font-size:var(--tw-text-lg)}
    .tw-deal-meta{margin-top:8px;display:flex;align-items:baseline;gap:6px;color:var(--tw-muted,#676767)!important;font-size:var(--tw-text-sm)}
    .tw-deal-meta span,.tw-deal-meta strong{color:inherit}
    .tw-deal-meta strong{color:var(--tw-ink,#000)!important;font-size:var(--tw-text-2xl);font-weight:800;line-height:1}
    .tw-deal-meta em{font-style:normal;color:#676767!important;margin-left:auto}
    @media(max-width:1050px){.tw-deals-panel{padding:30px 24px}.tw-deal-grid{--tw-deal-gap:18px;--tw-deal-per:2}}
    @media(max-width:760px){.tw-deal-grid{--tw-deal-gap:14px;--tw-deal-per:1.15}.tw-deals-arrow{width:38px;height:38px}.tw-deals-panel{border-radius:18px;padding:24px 16px}.tw-deal-card{min-height:auto}}
</style>

@php
    $deals = \App\Models\HomeDeal::query()->showing()->get();
@endphp

{{-- Edited by staff under Website > Home page deals; hidden when none are showing --}}
@if ($deals->isNotEmpty())
<section class="tw-deals" aria-label="Deals" data-deals-slider>
    <div class="tw-deals-panel">
        <div class="tw-deals-head">
            <h2 class="tw-deals-title">Deals</h2>
            <div class="tw-deals-arrows" data-deals-arrows hidden>
                <button type="button" class="tw-deals-arrow" data-deals-prev aria-label="Previous deals">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                </button>
                <button type="button" class="tw-deals-arrow" data-deals-next aria-label="Next deals">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </button>
            </div>
        </div>
        <div class="tw-deal-grid" data-deals-track role="region" aria-roledescription="carousel" aria-label="Deals, use the arrow keys to move" tabindex="0">
            @foreach ($deals as $deal)
                @php $external = $deal->link && ! str_starts_with($deal->link, '/'); @endphp
                <{{ $deal->link ? 'a' : 'article' }} class="tw-deal-card" @if ($deal->link) href="{{ $deal->link }}" @if ($external) target="_blank" rel="noopener" @endif @endif>
                    <div class="tw-deal-image">
                        <img src="{{ $deal->imageUrl() }}" alt="{{ $deal->title }}" loading="lazy">
                    </div>
                    <div class="tw-deal-kind">{{ $deal->kind }}</div>
                    <h3 class="tw-deal-name {{ mb_strlen($deal->title) > 24 ? 'hotel' : '' }}">{{ $deal->title }}</h3>
                    @if ($deal->price !== null || $deal->note)
                        <div class="tw-deal-meta">
                            @if ($deal->price !== null)
                                <span>From</span><strong>&#8358;{{ number_format((float) $deal->price) }}</strong>
                            @endif
                            @if ($deal->note)
                                <em>{{ $deal->note }}</em>
                            @endif
                        </div>
                    @endif
                </{{ $deal->link ? 'a' : 'article' }}>
            @endforeach
        </div>
        <div class="tw-deals-dots" data-deals-dots hidden></div>
    </div>
</section>

<script>
    // One row of deals that slides: arrows, dots, swipe and arrow keys, plus a move
    // every 5 seconds that pauses while someone is looking at or using it.
    (function () {
        function start(root) {
            if (!root || root.dataset.dealsReady) return;
            root.dataset.dealsReady = '1';

            var track = root.querySelector('[data-deals-track]');
            var arrows = root.querySelector('[data-deals-arrows]');
            var dotsBox = root.querySelector('[data-deals-dots]');
            var cards = Array.prototype.slice.call(track.children);
            var still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            var timer = null, paused = false, dots = [];

            function step() { return cards.length > 1 ? cards[1].offsetLeft - cards[0].offsetLeft : track.clientWidth; }
            function maxLeft() { return track.scrollWidth - track.clientWidth; }
            function slides() { return maxLeft() > 4; }
            function pages() { return slides() ? Math.round(maxLeft() / step()) + 1 : 1; }
            function page() { return Math.min(pages() - 1, Math.round(track.scrollLeft / step())); }
            function go(i) {
                var last = pages() - 1;
                i = i > last ? 0 : (i < 0 ? last : i);
                track.scrollTo({ left: Math.min(i * step(), maxLeft()), behavior: still ? 'auto' : 'smooth' });
            }

            function mark() {
                var current = page();
                dots.forEach(function (dot, i) {
                    dot.classList.toggle('on', i === current);
                    dot.setAttribute('aria-current', i === current ? 'true' : 'false');
                });
            }

            function schedule() {
                clearInterval(timer);
                timer = null;
                if (!still && slides()) {
                    timer = setInterval(function () { if (!paused && !document.hidden) go(page() + 1); }, 5000);
                }
            }

            function build() {
                var n = pages();
                arrows.hidden = !slides();
                dotsBox.hidden = !slides();
                if (dots.length !== n) {
                    dotsBox.innerHTML = '';
                    dots = [];
                    for (var i = 0; i < n; i++) {
                        var dot = document.createElement('button');
                        dot.type = 'button';
                        dot.className = 'tw-deals-dot';
                        dot.setAttribute('aria-label', 'Show deals ' + (i + 1) + ' of ' + n);
                        dot.addEventListener('click', go.bind(null, i));
                        dotsBox.appendChild(dot);
                        dots.push(dot);
                    }
                }
                mark();
                schedule();
            }

            root.querySelector('[data-deals-prev]').addEventListener('click', function () { go(page() - 1); });
            root.querySelector('[data-deals-next]').addEventListener('click', function () { go(page() + 1); });
            track.addEventListener('keydown', function (e) {
                if (e.key === 'ArrowRight') { e.preventDefault(); go(page() + 1); }
                if (e.key === 'ArrowLeft') { e.preventDefault(); go(page() - 1); }
            });

            var settle;
            track.addEventListener('scroll', function () { clearTimeout(settle); settle = setTimeout(mark, 80); }, { passive: true });
            ['mouseenter', 'focusin', 'touchstart'].forEach(function (type) {
                root.addEventListener(type, function () { paused = true; }, { passive: true });
            });
            ['mouseleave', 'focusout', 'touchend'].forEach(function (type) {
                root.addEventListener(type, function () { paused = false; }, { passive: true });
            });

            var resized;
            window.addEventListener('resize', function () { clearTimeout(resized); resized = setTimeout(build, 150); });
            // Images can change the row's width as they load
            window.addEventListener('load', build);
            build();
        }

        function startAll() { document.querySelectorAll('[data-deals-slider]').forEach(start); }
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startAll); else startAll();
        document.addEventListener('livewire:navigated', startAll);
    })();
</script>
@endif
