/**
 * The Portal scene: the swirling ring between Flow and Solana (decorative, aria-hidden).
 *
 * CSS draws and spins the ring and the swirl (resources/scss/portal.scss); this module only runs the sparks canvas: small
 * dots that spiral into the portal (or out of it while items arrive). One 2D canvas, capped particle count, paused when
 * the tab is hidden or the scene is off screen, and not started at all under prefers-reduced-motion.
 */

const COLORS = ['#FCEB4F', '#91E3F9', '#EF2AC1', '#FFFFFF', '#AED7F7'];

// per phase: particles alive, inward speed, direction (1 = into the portal, -1 = out of it)
const PHASES = {
    idle: {count: 26, speed: 0.35, dir: 1},
    locked: {count: 44, speed: 0.55, dir: 1},
    ready: {count: 60, speed: 0.75, dir: 1},
    crossing: {count: 130, speed: 2.1, dir: 1},
    arriving: {count: 110, speed: 1.5, dir: -1},
    arrived: {count: 50, speed: 0.5, dir: -1},
};

export function createScene(canvas) {
    const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const ctx = canvas && canvas.getContext ? canvas.getContext('2d') : null;
    let phase = 'idle';
    if (!ctx || reduced) {
        return {setPhase(p) { phase = p; }, burst() {}, destroy() {}};
    }

    let w = 0, h = 0, dpr = 1;
    let particles = [];
    let raf = 0;
    let running = false;
    let visible = true;
    let last = 0;

    function resize() {
        const rect = canvas.getBoundingClientRect();
        dpr = Math.min(window.devicePixelRatio || 1, 2);
        w = Math.max(1, Math.round(rect.width));
        h = Math.max(1, Math.round(rect.height));
        canvas.width = Math.round(w * dpr);
        canvas.height = Math.round(h * dpr);
    }

    function spawn(cfg, fromCenter) {
        const out = cfg.dir < 0;
        return {
            a: Math.random() * Math.PI * 2,
            // radius as a fraction of the ring radius: inward sparks start outside the ring, outward ones in the core
            r: fromCenter || out ? 0.04 + Math.random() * 0.1 : 0.75 + Math.random() * 0.55,
            v: (0.16 + Math.random() * 0.2),
            spin: (0.5 + Math.random() * 0.9),
            size: 0.8 + Math.random() * 2.2,
            color: COLORS[(Math.random() * COLORS.length) | 0],
            life: 0,
        };
    }

    function frame(t) {
        raf = 0;
        if (!running) { return; }
        const dt = Math.min(0.05, (t - last) / 1000 || 0.016);
        last = t;
        const cfg = PHASES[phase] || PHASES.idle;
        while (particles.length < cfg.count) { particles.push(spawn(cfg)); }
        if (particles.length > cfg.count + 40) { particles.length = cfg.count + 40; }

        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, w, h);
        const cx = w / 2, cy = h / 2;
        const R = Math.min(w, h) * 0.36;
        ctx.globalCompositeOperation = 'lighter';
        for (let i = particles.length - 1; i >= 0; i--) {
            const p = particles[i];
            p.life += dt;
            const k = cfg.speed * dt;
            if (cfg.dir > 0) {
                p.r -= p.v * k * (0.35 + p.r);
                p.a += p.spin * k * (1.2 / Math.max(0.12, p.r));
            } else {
                p.r += p.v * k * (0.45 + p.r);
                p.a -= p.spin * k * (0.9 / Math.max(0.2, p.r));
            }
            const dead = cfg.dir > 0 ? p.r < 0.03 : p.r > 1.45;
            if (dead) {
                if (particles.length > cfg.count) { particles.splice(i, 1); } else { particles[i] = spawn(cfg); }
                continue;
            }
            const x = cx + Math.cos(p.a) * p.r * R;
            const y = cy + Math.sin(p.a) * p.r * R * 0.96;
            const fadeIn = Math.min(1, p.life * 2.5);
            const edge = cfg.dir > 0 ? Math.min(1, p.r * 4) : Math.min(1, (1.45 - p.r) * 3);
            ctx.globalAlpha = Math.max(0, Math.min(1, fadeIn * edge)) * 0.9;
            ctx.fillStyle = p.color;
            const s = p.size * (0.5 + Math.min(1, p.r));
            ctx.beginPath();
            ctx.arc(x, y, s, 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.globalAlpha = 1;
        ctx.globalCompositeOperation = 'source-over';
        raf = requestAnimationFrame(frame);
    }

    function update() {
        const should = visible && !document.hidden;
        if (should && !running) {
            running = true;
            last = performance.now();
            raf = requestAnimationFrame(frame);
        } else if (!should && running) {
            running = false;
            if (raf) { cancelAnimationFrame(raf); raf = 0; }
        }
    }

    resize();
    const onResize = () => resize();
    window.addEventListener('resize', onResize);
    document.addEventListener('visibilitychange', update);
    let io = null;
    if ('IntersectionObserver' in window) {
        io = new IntersectionObserver((entries) => { visible = entries.some((e) => e.isIntersecting); update(); });
        io.observe(canvas);
    }
    update();

    return {
        setPhase(p) { phase = PHASES[p] ? p : 'idle'; },
        /** A puff of sparks out of the core (an item arrived). */
        burst(n = 24) {
            const cfg = {dir: -1};
            for (let i = 0; i < n; i++) { particles.push(spawn(cfg, true)); }
        },
        destroy() {
            running = false;
            if (raf) { cancelAnimationFrame(raf); }
            window.removeEventListener('resize', onResize);
            document.removeEventListener('visibilitychange', update);
            if (io) { io.disconnect(); }
        },
    };
}
