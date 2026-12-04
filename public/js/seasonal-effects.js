/*
 * Seasonal decoration falling over the public website: snow for Christmas,
 * ribbons for the New Year. The layout only loads this file in season, with
 * data-effect naming the one to show (see App\Support\SeasonalEffect).
 * Clicks pass straight through, and it stays off for visitors whose device
 * asks for reduced motion.
 */
(function () {
    const name = document.currentScript.dataset.effect;
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    canvas.id = 'seasonal-effect';
    canvas.setAttribute('aria-hidden', 'true');
    // Below Bootstrap modals (1050+) and the search dropdowns.
    canvas.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;pointer-events:none;z-index:1035;';

    let width = 0, height = 0, pieces = [], frame = null, last = 0;

    const random = (min, max) => min + Math.random() * (max - min);

    // Icy blue with a white core, so flakes show on both white and dark sections.
    const EDGE = '#8fbfe8';
    const snow = {
        count: () => Math.max(18, Math.min(60, Math.round(width / 24))),

        create() {
            const size = random(2, 8);
            return {
                size,
                length: size * 2,
                speed: 18 + size * 6,          // px per second: bigger looks nearer, so falls faster
                sway: random(8, 24),
                phase: random(0, Math.PI * 2),
                spin: random(-0.6, 0.6),
                alpha: random(0.45, 0.85),
            };
        },

        draw(flake, time) {
            ctx.save();
            ctx.globalAlpha = flake.alpha;
            ctx.translate(flake.x + Math.sin(time * 0.6 + flake.phase) * flake.sway, flake.y);
            ctx.strokeStyle = EDGE;

            if (flake.size < 4.5) {
                ctx.beginPath();
                ctx.arc(0, 0, flake.size * 0.6, 0, Math.PI * 2);
                ctx.fillStyle = '#fff';
                ctx.fill();
                ctx.lineWidth = 1;
                ctx.stroke();
            } else {
                const r = flake.size;
                ctx.rotate(time * flake.spin + flake.phase);
                ctx.lineCap = 'round';
                ctx.beginPath();
                for (let arm = 0; arm < 6; arm++) {
                    ctx.moveTo(0, 0);
                    ctx.lineTo(0, -r);
                    ctx.moveTo(-r * 0.28, -r * 0.88);
                    ctx.lineTo(0, -r * 0.58);
                    ctx.lineTo(r * 0.28, -r * 0.88);
                    ctx.rotate(Math.PI / 3);
                }
                ctx.lineWidth = 2.2;
                ctx.stroke();
                ctx.strokeStyle = '#fff';
                ctx.lineWidth = 0.7;
                ctx.stroke();
            }
            ctx.restore();
        }
    };

    // Each ribbon has a front colour and a darker back, seen as it twists.
    const COLOURS = [
        ['#f5b921', '#b97f0a'], // gold
        ['#12b76a', '#0a7a46'], // green
        ['#7b7df0', '#4446b8'], // the brand blue, lighter so it shows on the banner
        ['#ef4f6b', '#a82c45'], // red
    ];
    let nextColour = 0; // dealt out in turn, so a phone's few ribbons are still a mix
    const STEP = 3; // px between the points a ribbon is drawn from
    const ribbons = {
        count: () => Math.max(8, Math.min(22, Math.round(width / 62))),

        create() {
            const broad = random(5, 9);
            return {
                broad,
                length: random(55, 120),
                speed: 22 + broad * 5,
                curl: random(6, 13),
                wave: random(0.055, 0.085),
                flow: random(1.4, 2.4),
                phase: random(0, Math.PI * 2),
                tilt: random(-0.35, 0.35),
                colours: COLOURS[nextColour++ % COLOURS.length],
                alpha: random(0.65, 0.9),
            };
        },

        draw(ribbon, time) {
            ctx.save();
            ctx.globalAlpha = ribbon.alpha;
            ctx.translate(ribbon.x + Math.sin(time * 0.5 + ribbon.phase) * 18, ribbon.y);
            ctx.rotate(ribbon.tilt + Math.sin(time * 0.7 + ribbon.phase) * 0.15);

            // The wave travels along the ribbon, which is what makes it flow.
            const point = (along) => {
                const angle = along * ribbon.wave - time * ribbon.flow + ribbon.phase;
                return { x: Math.sin(angle) * ribbon.curl, y: along - ribbon.length / 2, turn: Math.cos(angle) };
            };

            // One filled shape per side showing, so there are no seams between points.
            let from = point(0), side = [from];
            const fill = () => {
                const half = (p) => ribbon.broad * (0.25 + 0.75 * Math.abs(p.turn)) / 2;
                ctx.beginPath();
                side.forEach((p) => ctx.lineTo(p.x - half(p), p.y - half(p) * 0.6));
                side.slice().reverse().forEach((p) => ctx.lineTo(p.x + half(p), p.y + half(p) * 0.6));
                ctx.closePath();
                ctx.fillStyle = ribbon.colours[side[0].turn > 0 ? 0 : 1];
                ctx.fill();
            };
            for (let along = STEP; along <= ribbon.length; along += STEP) {
                const to = point(along);
                side.push(to);
                if ((to.turn > 0) !== (from.turn > 0)) {
                    fill();
                    side = [to];
                }
                from = to;
            }
            if (side.length > 1) fill();
            ctx.restore();
        },
    };

    const effect = { snow, ribbons }[name];
    if (!effect) return;

    function newPiece(anywhere) {
        const piece = effect.create();
        piece.x = random(0, width);
        piece.y = anywhere ? random(0, height) : -piece.length;
        return piece;
    }

    function resize() {
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        width = window.innerWidth;
        height = window.innerHeight;
        canvas.width = width * ratio;
        canvas.height = height * ratio;
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);

        const count = effect.count();
        while (pieces.length < count) pieces.push(newPiece(true));
        pieces.length = count;
    }

    function tick(now) {
        const seconds = Math.min((now - last) / 1000, 0.05);
        last = now;
        ctx.clearRect(0, 0, width, height);
        pieces.forEach((piece, i) => {
            piece.y += piece.speed * seconds;
            if (piece.y > height + piece.length) pieces[i] = newPiece(false);
            effect.draw(pieces[i], now / 1000);
        });
        frame = requestAnimationFrame(tick);
    }

    function update() {
        cancelAnimationFrame(frame);
        canvas.style.display = motion.matches ? 'none' : '';
        if (motion.matches || document.hidden) return;
        last = performance.now();
        frame = requestAnimationFrame(tick);
    }

    document.body.appendChild(canvas);
    resize();
    window.addEventListener('resize', resize);
    window.addEventListener('beforeprint', () => { canvas.style.display = 'none'; });
    window.addEventListener('afterprint', update);
    document.addEventListener('visibilitychange', update);
    if (motion.addEventListener) motion.addEventListener('change', update);
    update();
})();
