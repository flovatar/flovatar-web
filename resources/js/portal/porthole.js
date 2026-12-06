/**
 * The Portal scene, WebGL version: the porthole between Flow and Solana (decorative, aria-hidden).
 *
 * A black core with a lilac rim light, wavy cyan and magenta rings that turn faster towards the centre, pink-white
 * lightning out of the ring field, sparks on spiral paths (sucked in, or spat out while items arrive) and the light the
 * whole thing throws around it. Raw WebGL (a WebGL2 context when there is one, else WebGL1; the shaders are GLSL ES 1.00),
 * no library. Three draw calls per frame: sparks, one full-canvas quad (core, rings, glow), lightning.
 *
 * Loaded on demand by index.js (its own chunk). `createPorthole` returns null when there is no usable context, and the
 * page then keeps the flat ring + the 2D sparks of scene.js. Same when the context is lost (opts.onLost / onRestored).
 *
 * Rules kept here: red never appears; lightning re-seeds on one 7.5 Hz clock (under 8 changes a second) and nothing
 * strobes; under prefers-reduced-motion the picture is one still frame per state (no lightning, sparks, pulses, shake).
 */

const TAU = Math.PI * 2;
const TICK = 7.5;          // lightning clock, changes per second
const R_GATE = 1;          // ring field radius at open = 1, as a fraction of the gate radius
const MAX_SPARKS = 110;
const MAX_BOLTS = 8;
const BOLT_FLOATS = 7;     // x, y, nx, ny, side, alpha, width
const MAX_BOLT_PTS = MAX_BOLTS * 24;

// What each state of the page looks like. open 0..1.25 (1 = fully open, more = dilated), spin in turns/s (the sign is the
// direction), wave = how fast the waves crawl along the rings, suck -1..1 (in / out), bolts 0..1, rim, light 0..1.
const PHASES = {
    idle: {open: 0.55, spin: 0.06, wave: 0.4, suck: 0.12, bolts: 0, rim: 0.8, light: 0.55},
    locked: {open: 0.8, spin: 0.13, wave: 0.75, suck: 0.35, bolts: 0.28, rim: 0.85, light: 0.55},
    ready: {open: 1, spin: 0.22, wave: 1, suck: 0.7, bolts: 0.5, rim: 1, light: 0.7},
    crossing: {open: 1.2, spin: 0.5, wave: 1.9, suck: 1, bolts: 1, rim: 1, light: 1},
    arriving: {open: 1.1, spin: -0.34, wave: 1.5, suck: -1, bolts: 0.7, rim: 1, light: 0.9},
    arrived: {open: 1, spin: -0.1, wave: 0.6, suck: -0.3, bolts: 0.12, rim: 0.9, light: 0.6},
};
const RATE = {open: 2.4, spin: 1.4, wave: 1.4, suck: 2.2, bolts: 2.6, rim: 2.4, light: 2};
const KEYS = Object.keys(RATE);

const COLORS = `
const float TAU = 6.2831853;
const vec3 MAG = vec3(0.788, 0.169, 0.839);
const vec3 CYAN = vec3(0.247, 0.949, 0.894);
const vec3 RIM = vec3(0.953, 0.608, 1.0);
const vec3 BOLT = vec3(0.984, 0.851, 1.0);
`;
const VS_HEAD = 'precision highp float;' + COLORS;
const FS_HEAD = `
#ifdef GL_FRAGMENT_PRECISION_HIGH
precision highp float;
#else
precision mediump float;
#endif` + COLORS;

// ------------------------------------------------------------------------------------------------ the quad
const QUAD_VS = `
attribute vec2 aP;
void main() { gl_Position = vec4(aP, 0.0, 1.0); }
`;

const QUAD_FS = FS_HEAD + `
uniform vec2 uC;        // centre, px
uniform float uR;       // ring field radius, px
uniform float uRc;      // core radius / uR
uniform float uHalf;    // half the canvas, px
uniform float uT, uFlow, uRim, uLight, uEn, uSuck, uPulse, uRings, uO, uQ, uStill;
uniform vec4 uArc[6];   // per ring: start + span of its two arcs
uniform vec4 uPh[6];    // per ring: rotation, wave phase and two more phases
uniform vec2 uPar;

float hash(vec2 p) {
    p = mod(p, 256.0);
    vec3 q = fract(vec3(p.xyx) * 0.1031);
    q += dot(q, q.yzx + 33.33);
    return fract((q.x + q.y) * q.z);
}
float noise(vec2 p) {
    vec2 i = floor(p), f = fract(p);
    f = f * f * (3.0 - 2.0 * f);
    return mix(mix(hash(i), hash(i + vec2(1.0, 0.0)), f.x), mix(hash(i + vec2(0.0, 1.0)), hash(i + vec2(1.0, 1.0)), f.x), f.y);
}
float fbm(vec2 p) {
    float s = 0.0, a = 0.5;
    for (int i = 0; i < 4; i++) { s += a * noise(p); p = p * 2.0 + vec2(19.0, 7.0); a *= 0.5; }
    return s;
}
float taper(float u) {
    return u < 0.3 ? sin(u / 0.3 * 1.5708) : (u > 0.7 ? sin((1.0 - u) / 0.3 * 1.5708) : 1.0);
}

void main() {
    vec2 q = gl_FragCoord.xy - uC;
    float lq = length(q);
    vec2 p = q / uR;
    float r = lq / uR;
    vec2 dir = p / max(r, 0.0001);
    float th = atan(p.y, p.x);
    float px = 1.0 / uR;
    float rn = lq / uHalf;
    float rr = uR / uHalf;
    float away = clamp((rn - rr) / (0.97 - rr), 0.0, 1.0);    // 0 on the ring's edge, 1 at the canvas edge
    float lit = 1.0 - away;
    float live = 1.0 - uStill;
    float flick = 1.0 - 0.1 * live * noise(vec2(uT * 5.0, 3.7));
    float kick = 1.0 + 0.45 * uPulse;

    vec3 add = vec3(0.0);
    vec3 col = vec3(0.0);
    float a = 0.0;

    if (r > 0.9) {
        // the light it throws on the page (cyan at the heart, magenta outside) + the one soft halo
        add += MAG * 0.4 * pow(lit, 2.5) * uLight * uO * kick * flick;
        add += MAG * 0.30 * pow(1.0 - smoothstep(0.96, 1.72, r), 1.5) * uRim * kick;

        if (uQ > 0.5) {
            // space behind it, shown only where the light falls: a faint grid bent towards the hole, a few stars
            float bend = 0.34 / (r * r + 0.35);
            float sw = bend * 0.9 * (uSuck >= 0.0 ? 1.0 : -1.0);
            vec2 g = mat2(cos(sw), -sin(sw), sin(sw), cos(sw)) * q * (1.0 - bend * 0.5) / uHalf;
            vec2 gc = abs(fract(g * 5.0 + uPar * 0.25) - 0.5);
            float lw = 0.9 * 5.0 / uHalf;
            float line = smoothstep(0.5 - lw * 2.0, 0.5 - lw * 0.5, max(gc.x, gc.y));
            add += RIM * line * 0.085 * pow(lit, 1.3) * (0.5 + 0.5 * uLight);
            vec2 sc = g * 23.0 + uPar * 0.6;
            vec2 id = floor(sc);
            float rnd = hash(id);
            if (rnd > 0.8) {
                vec2 sp = vec2(hash(id + 7.3), hash(id + 31.7)) * 0.7 + 0.15;
                float tw = 0.55 + 0.45 * sin(uT * (0.6 + rnd * 2.0) + rnd * 40.0) * live;
                float ds = length(fract(sc) - sp) * uHalf / 23.0;
                add += mix(vec3(1.0), CYAN, rnd * 4.0 - 3.2) * smoothstep(1.7, 0.4, ds) * tw * 0.5 * pow(lit, 0.8);
            }

            // the border: energy licking out of the ring field (in with the suction, out when it spits)
            if (r < 1.8) {
                float n = fbm(dir * 2.6 + vec2(r * 3.4 + uFlow, r * 1.3));
                float n2 = noise(dir * 6.5 + vec2(uFlow * 1.6 - r * 5.0, 4.0));
                float reach = mix(7.5, 3.2, uEn) / kick;
                float out1 = max(r - 1.0, 0.0);
                float far = 1.0 - smoothstep(1.45, 1.8, r);
                float lick = pow(n, 2.8) * 5.0 * exp(-out1 * reach) * smoothstep(0.9, 1.02, r);
                add += mix(MAG, RIM, n2) * lick * (0.4 + 0.6 * uEn) * uRim * uO * far;
                // a cyan fringe further out (the edge splits its colours), and long soft rays
                add += CYAN * exp(-abs(r - 1.2 - 0.05 * n) * 13.0) * (0.05 + 0.09 * uEn) * (0.4 + 0.6 * n2) * uRim * uO;
                float ray = pow(noise(dir * 7.0 + vec2(uPh[5].x * 0.4, uT * 0.15)), 3.0);
                add += mix(MAG, CYAN, 0.25) * ray * exp(-out1 * 2.6) * smoothstep(0.95, 1.1, r) * (0.1 + 0.4 * uEn) * uRim * uO * far;
                if (r < 1.32) {
                    // the hot band hugging the ring field
                    float crawl2 = 0.72 + 0.28 * noise(dir * 5.0 + vec2(uFlow * 2.0, uT * 0.4));
                    add += mix(RIM, MAG, smoothstep(0.0, 0.14, out1)) * exp(-out1 * 11.0) * smoothstep(0.93, 1.0, r) * (0.3 + 0.25 * uEn) * uRim * uO * crawl2 * kick;
                    // thin broken filaments crawling round the border
                    for (int k = 0; k < 2; k++) {
                        float fk = float(k);
                        float cr = uPh[5].x * (0.55 + 0.35 * fk) * (fk > 0.5 ? -1.0 : 1.0) + fk * 2.4;
                        vec2 fd = mat2(cos(cr), -sin(cr), sin(cr), cos(cr)) * dir;
                        float fr = 1.07 + 0.06 * fk + 0.1 * (fbm(fd * 2.4 + vec2(uT * 0.35, fk * 9.0)) - 0.45);
                        float seg = smoothstep(0.52, 0.7, noise(fd * (3.1 + fk * 1.3) + vec2(fk * 5.0, uT * 0.2)));
                        float fl = exp(-abs(r - fr) * min(170.0, 0.55 / px));
                        add += mix(CYAN, vec3(1.0), 0.4 + 0.3 * fk) * fl * seg * (0.2 + 0.8 * uEn) * uRim * uO * flick;
                    }
                }
            }
        }
    }

    if (r < 1.3) {
        // the dark disc under the rings
        float au = mix(0.86, 0.6, smoothstep(0.5, 0.82, r)) * (1.0 - smoothstep(0.8, 1.0, r)) * uO;
        col = mix(vec3(0.165, 0.039, 0.247), vec3(0.227, 0.051, 0.322), smoothstep(0.5, 0.9, r)) * au;
        a = au;
        add *= 1.0 - au;
        add += MAG * 0.2 * (1.0 - smoothstep(0.5, 1.05, r)) * uRim * (1.0 - au);

        for (int i = 0; i < 6; i++) {
            float fi = float(i);
            if (fi >= uRings) { break; }
            float u = fi / (uRings - 1.0);
            float rad = mix(0.51, 0.97, u);
            float w = 0.058 + 0.014 * u;
            float lob = 7.0 + 2.0 * fi;
            vec4 ph = uPh[i];
            float la = th - ph.x;
            float wb = 0.011 * (1.0 + u);
            float wo = wb * (sin(la * lob + ph.y) + 0.45 * sin(la * (lob * 2.0 + 1.0) - ph.z));
            float wi = wb * (sin(la * lob + ph.y + 0.9) + 0.45 * sin(la * (lob * 2.0 - 1.0) + ph.w));
            float warp = 0.008 * sin(la * 3.0 + ph.y * 0.31 + fi * 1.7);
            float tk = 1.0;
            if (i > 0) {
                vec4 arc = uArc[i];
                float f1 = mod(la - arc.x, TAU), f2 = mod(la - arc.z, TAU);
                tk = max(f1 < arc.y ? taper(f1 / arc.y) : 0.0, f2 < arc.w ? taper(f2 / arc.w) : 0.0);
            }
            float ro = rad + warp + (w * 0.5 + wo) * tk;
            float ri = rad + warp - (w * 0.5 - wi) * tk;
            float d = max(r - ro, ri - r);
            float on = smoothstep(0.0, 0.06, tk);
            float cov = smoothstep(px, -px, d) * on;
            vec3 c = mod(fi, 2.0) < 0.5 ? CYAN : MAG;
            // the band: flat colour, a little hotter along its middle, a slow shimmer running round
            float mid = clamp((r - ri) / max(ro - ri, 0.001), 0.0, 1.0) - 0.5;
            float run = 0.5 + 0.5 * sin(la * 2.0 - ph.y * 1.3 + fi);
            vec3 band = c * (0.9 + 0.1 * run) + (vec3(1.0) - c) * exp(-mid * mid * 16.0) * (0.16 + 0.12 * run + 0.25 * uPulse);
            col = mix(col, band, cov);
            a = mix(a, 1.0, cov);
            add *= 1.0 - cov;
            // its light: a tight bloom, a wide one, and a hot line on both edges
            float dd = max(d, 0.0);
            float glow = (exp(-dd * 70.0) * 0.3 + exp(-dd * 11.0) * 0.07) * (0.7 + 0.5 * uEn) * kick;
            add += c * glow * on * (1.0 - cov) * flick;
            add += mix(vec3(1.0), c, 0.6) * exp(-abs(d) * min(210.0, 0.6 / px)) * (0.1 + 0.12 * uEn + 0.3 * uPulse) * on;
        }

        // the core: black, with the rim light on the upper left
        float rc = uRc * (1.0 + 0.05 * uPulse);
        if (rc > 0.004) {
            vec2 L = vec2(-0.292, 0.956);
            float face = dot(dir, L) * 0.5 + 0.5;
            float core = smoothstep(rc + px, rc - px, r);
            col *= 1.0 - core;
            a = mix(a, 1.0, core);
            add *= 1.0 - core;
            float crawl = 1.0 - 0.3 * live * noise(dir * 3.0 + vec2(uT * 1.3, 0.0));
            float edge = exp(-abs(r - rc) * min(150.0, 0.6 / px));
            add += (RIM * (0.2 + 0.9 * face * face) + CYAN * 0.3 * (1.0 - face) * (1.0 - face)) * edge * uRim * crawl * kick;
            add += RIM * exp(-max(r - rc, 0.0) * 20.0) * 0.26 * (0.35 + 0.65 * face) * uRim * (1.0 - core) * kick;
            float dc = max(r - rc * 0.985, rc * 1.2 - length(p + L * rc * 0.363));
            float cres = smoothstep(px, -px, dc) * uRim;
            col = mix(col, mix(RIM, vec3(1.0), 0.45 * smoothstep(rc * 0.88, rc, r)), cres);
            add *= 1.0 - cres;
            add += RIM * exp(-max(dc, 0.0) / (rc * 0.07)) * 0.16 * uRim * core * (1.0 - cres);
        }
    }

    add *= 1.0 - smoothstep(0.62, 0.985, rn);
    add = 1.0 - exp(-add * 1.15);
    add += (hash(gl_FragCoord.xy) - 0.5) / 255.0 * step(0.004, add.r + add.g + add.b);
    gl_FragColor = vec4(col + max(add, 0.0), a);
}
`;

// ------------------------------------------------------------------------------------------------ sparks
const SPARK_VS = VS_HEAD + `
attribute vec4 aS;      // angle, period, phase, tone
attribute vec4 aQ;      // along 0..1, side -1..1, size, index 0..1
uniform vec2 uC, uRes;
uniform float uR, uClock, uSuck, uDir, uCount, uBurst, uMin;
varying vec3 vCol;
varying vec2 vUv;
varying float vA;
vec2 pol(float rad, float an) { return vec2(cos(an), sin(an)) * rad; }
void main() {
    float u, e, e2, fade, r1, r2, tw;
    if (uBurst < 0.0) {
        float s = uSuck >= 0.0 ? 1.0 : -1.0;
        u = fract(uClock / aS.y + aS.z);
        if (s < 0.0) { u = 1.0 - u; }
        e = s > 0.0 ? u * u : 1.0 - (1.0 - u) * (1.0 - u);
        e2 = clamp(e - s * (0.05 + 0.1 * e), 0.0, 1.0);
        r1 = 2.0; r2 = 0.42; tw = 1.9;
        fade = min(1.0, min(u * 5.0, (1.0 - u) * 6.0)) * 0.9;
    } else {
        u = clamp((uBurst - aS.z * 0.22) / (0.55 + aS.y * 0.5), 0.0, 1.0);
        e = 1.0 - (1.0 - u) * (1.0 - u);
        e2 = max(e - 0.1, 0.0);
        r1 = 0.4; r2 = 1.35 + aS.w * 0.9; tw = 1.1;
        fade = (1.0 - u) * min(1.0, u * 9.0);
    }
    vec2 head = pol(mix(r1, r2, e), aS.x + e * tw * uDir);
    vec2 tail = pol(mix(r1, r2, e2), aS.x + e2 * tw * uDir);
    vec2 ax = head - tail;
    float l = length(ax);
    vec2 n = l > 0.00001 ? vec2(-ax.y, ax.x) / l : vec2(0.0, 1.0);
    float hw = max(0.011 + aQ.z * 0.013, uMin);
    vec2 pos = mix(tail, head, aQ.x) + n * aQ.y * hw;
    vCol = aS.w < 0.4 ? vec3(1.0) : (aS.w < 0.7 ? RIM : CYAN);
    vUv = aQ.xy;
    vA = fade * step(aQ.w, uCount);
    gl_Position = vec4((uC + pos * uR) / uRes * 2.0 - 1.0, 0.0, 1.0);
}
`;

const SPARK_FS = FS_HEAD + `
varying vec3 vCol;
varying vec2 vUv;
varying float vA;
void main() {
    float s = 1.0 - vUv.y * vUv.y;
    gl_FragColor = vec4(vCol * s * (0.12 + 0.88 * vUv.x * vUv.x) * vA, 0.0);
}
`;

// ------------------------------------------------------------------------------------------------ lightning
const BOLT_VS = VS_HEAD + `
attribute vec2 aP, aN;
attribute vec3 aB;      // side -1..1, alpha, width
uniform vec2 uC, uRes;
uniform float uR, uWide;
varying float vSide, vA, vHw;
void main() {
    float hw = uWide * aB.z;
    vSide = aB.x;
    vA = aB.y;
    vHw = hw;
    gl_Position = vec4((uC + aP * uR + aN * aB.x * hw) / uRes * 2.0 - 1.0, 0.0, 1.0);
}
`;

// three stacked strokes in one pass: a wide lilac one, the bolt, a white core
const BOLT_FS = FS_HEAD + `
varying float vSide, vA, vHw;
void main() {
    float d = abs(vSide);
    float aa = 1.0 / vHw;
    float core = 1.0 - smoothstep(0.085 - aa, 0.085 + aa, d);
    float bolt = 1.0 - smoothstep(0.24 - aa, 0.24 + aa, d);
    float wide = 1.0 - smoothstep(0.3, 0.7, d);
    vec3 c = mix(MAG, RIM, 0.6) * (wide * 0.5 + exp(-d * d * 5.0) * 0.3) + BOLT * bolt * 0.6 + vec3(1.0) * core * 0.9;
    gl_FragColor = vec4(c * vA * (1.0 - smoothstep(0.8, 1.0, d)), 0.0);
}
`;

// ------------------------------------------------------------------------------------------------ helpers
function rng(seed) {
    let s = (seed >>> 0) || 1;
    return () => {
        s = (s + 0x6D2B79F5) >>> 0;
        let t = s;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}
const easeOut = (x) => 1 - Math.pow(1 - x, 3);
const clamp = (x, a, b) => Math.min(b, Math.max(a, x));

function program(gl, vs, fs, attribs) {
    const make = (type, src) => {
        const s = gl.createShader(type);
        gl.shaderSource(s, src);
        gl.compileShader(s);
        if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) { throw new Error(gl.getShaderInfoLog(s) || 'shader'); }
        return s;
    };
    const p = gl.createProgram();
    gl.attachShader(p, make(gl.VERTEX_SHADER, vs));
    gl.attachShader(p, make(gl.FRAGMENT_SHADER, fs));
    attribs.forEach((name, i) => gl.bindAttribLocation(p, i, name));
    gl.linkProgram(p);
    if (!gl.getProgramParameter(p, gl.LINK_STATUS)) { throw new Error(gl.getProgramInfoLog(p) || 'link'); }
    const u = {};
    const n = gl.getProgramParameter(p, gl.ACTIVE_UNIFORMS);
    for (let i = 0; i < n; i++) {
        const name = gl.getActiveUniform(p, i).name.replace(/\[0\]$/, '');
        u[name] = gl.getUniformLocation(p, name);
    }
    return {p, u};
}

/**
 * @param {HTMLCanvasElement} canvas  square, centred on the gate; its side is `span` gate diameters (portal.scss)
 * @param {{gate?: HTMLElement, span?: number, seed?: number, onLost?: Function, onRestored?: Function}} opts
 */
export function createPorthole(canvas, opts = {}) {
    if (!canvas || !canvas.getContext) { return null; }
    const attrs = {alpha: true, premultipliedAlpha: true, antialias: false, depth: false, stencil: false, preserveDrawingBuffer: false, powerPreference: 'high-performance'};
    let webgl2 = true;
    let gl = null;
    try {
        gl = canvas.getContext('webgl2', attrs);
        if (!gl) { webgl2 = false; gl = canvas.getContext('webgl', attrs) || canvas.getContext('experimental-webgl', attrs); }
    } catch (e) { gl = null; }
    if (!gl) { return null; }

    const span = opts.span || 2.5;
    const seed = opts.seed || 7;
    const gate = opts.gate || null;
    const motion = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
    let still = !!(motion && motion.matches);

    let quad, sparks, bolts, quadBuf, sparkBuf, sparkIdx, boltBuf, boltIdx;
    const boltData = new Float32Array(MAX_BOLT_PTS * 2 * BOLT_FLOATS);
    const boltIndex = new Uint16Array(MAX_BOLT_PTS * 6);
    let boltCount = 0;

    // ring arcs: the inner ring is closed, the others are two tapered arcs each
    const arcs = new Float32Array(24);
    const phases = new Float32Array(24);
    {
        const r = rng(seed * 101 + 7);
        for (let i = 0; i < 6; i++) {
            const a0 = r() * TAU, s0 = Math.PI * (1 + r() * 0.62);
            const a1 = a0 + Math.PI * (0.9 + r() * 0.3), s1 = Math.PI * (1 + r() * 0.62);
            arcs.set([a0 % TAU, s0, a1 % TAU, s1], i * 4);
        }
    }

    function build() {
        quad = program(gl, QUAD_VS, QUAD_FS, ['aP']);
        sparks = program(gl, SPARK_VS, SPARK_FS, ['aS', 'aQ']);
        bolts = program(gl, BOLT_VS, BOLT_FS, ['aP', 'aN', 'aB']);

        quadBuf = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, quadBuf);
        gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);

        const r = rng(seed * 313 + 5);
        const data = new Float32Array(MAX_SPARKS * 4 * 8);
        const idx = new Uint16Array(MAX_SPARKS * 6);
        for (let i = 0; i < MAX_SPARKS; i++) {
            const s = [r() * TAU, 0.55 + r() * 0.6, r(), r()];
            const size = r();
            for (let c = 0; c < 4; c++) {
                data.set(s, (i * 4 + c) * 8);
                data.set([c >> 1, c & 1 ? 1 : -1, size, (i + 0.5) / MAX_SPARKS], (i * 4 + c) * 8 + 4);
            }
            idx.set([i * 4, i * 4 + 1, i * 4 + 2, i * 4 + 2, i * 4 + 1, i * 4 + 3], i * 6);
        }
        sparkBuf = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, sparkBuf);
        gl.bufferData(gl.ARRAY_BUFFER, data, gl.STATIC_DRAW);
        sparkIdx = gl.createBuffer();
        gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, sparkIdx);
        gl.bufferData(gl.ELEMENT_ARRAY_BUFFER, idx, gl.STATIC_DRAW);

        boltBuf = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, boltBuf);
        gl.bufferData(gl.ARRAY_BUFFER, boltData.byteLength, gl.DYNAMIC_DRAW);
        boltIdx = gl.createBuffer();
        gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, boltIdx);
        gl.bufferData(gl.ELEMENT_ARRAY_BUFFER, boltIndex.byteLength, gl.DYNAMIC_DRAW);

        gl.disable(gl.DEPTH_TEST);
        gl.enable(gl.BLEND);
        gl.clearColor(0, 0, 0, 0);
    }

    try { build(); } catch (e) { createPorthole.error = String((e && e.message) || e); return null; }

    // ------------------------------------------------------------------ state
    let phase = 'idle';
    const T = {...PHASES.idle};                  // where the parameters are heading
    const P = {...PHASES.idle, open: 0.04};      // where they are (the porthole opens from a spark)
    let override = null;
    let time = 0, ang = 0, wave = 0, clock = 0, flow = 0;
    let pulse = 0, shake = 0;
    const due = [];                              // times (ms) at which a traveller goes in
    const bursts = [-1, -1, -1];                 // start time of each puff of sparks, -1 = free
    let par = [0, 0], parTo = [0, 0];

    let W = 0, H = 0, cssSide = 0, dpr = 1, mini = false;
    let level = 0;                               // 0 full, 1 lighter, 2 lightest
    let raf = 0, running = false, visible = true, lost = false, dead = false, frozen = null;
    let last = 0, dirty = true;
    // adaptive quality: a lighter picture when frames are slow, kept only if that really made them faster (a throttled
    // tab stays slow whatever is drawn), and the better picture is tried again after a calm while
    const meter = {n: 0, sum: 0, before: 0, test: '', skip: 150, calm: 0, ups: 0, noDown: false, noUp: false, ema: 16.7};

    const SCALE = [1, 0.75, 0.55];

    function resize() {
        const side = canvas.clientWidth;
        if (!side) { return; }
        cssSide = side;
        mini = side / span < 120;
        const cap = side <= 560 ? 2 : 1.5;
        // (the lighter picture never goes under one canvas pixel per CSS pixel; the lightest one may)
        const full = Math.min(window.devicePixelRatio || 1, cap);
        dpr = level === 1 ? Math.max(Math.min(full, 1), full * SCALE[1]) : full * SCALE[level];
        const px = Math.max(2, Math.round(side * dpr));
        if (px !== W) {
            W = H = px;
            canvas.width = W;
            canvas.height = H;
        }
        dirty = true;
    }

    function target() {
        const src = PHASES[phase] || PHASES.idle;
        KEYS.forEach((k) => { T[k] = src[k]; });
        if (mini) { T.bolts *= 0.45; T.light *= 0.45; T.suck *= 0.6; }
        if (override) { Object.assign(T, override); }
        if (still) { T.bolts = 0; T.suck = 0; }
        dirty = true;
    }

    // ------------------------------------------------------------------ lightning geometry
    let boltIdxN = 0;
    const mainPts = new Float32Array(14);
    const twig = new Float32Array(6);

    function strip(pts, n, alpha, w0, w1) {
        if (boltCount + n > MAX_BOLT_PTS) { return; }
        for (let i = 0; i < n; i++) {
            const a = Math.max(0, i - 1) * 2, b = Math.min(n - 1, i + 1) * 2;
            const dx = pts[b] - pts[a], dy = pts[b + 1] - pts[a + 1], l = Math.hypot(dx, dy) || 1;
            const w = w0 + (w1 - w0) * (i / (n - 1));
            for (let s = 0; s < 2; s++) {
                const o = ((boltCount + i) * 2 + s) * BOLT_FLOATS;
                boltData[o] = pts[i * 2];
                boltData[o + 1] = pts[i * 2 + 1];
                boltData[o + 2] = -dy / l;
                boltData[o + 3] = dx / l;
                boltData[o + 4] = s ? 1 : -1;
                boltData[o + 5] = alpha * (i === n - 1 ? 0.45 : 1);
                boltData[o + 6] = w * (i === n - 1 ? 0.7 : 1);
            }
            if (i < n - 1) {
                const v = (boltCount + i) * 2;
                boltIndex[boltIdxN++] = v; boltIndex[boltIdxN++] = v + 1; boltIndex[boltIdxN++] = v + 2;
                boltIndex[boltIdxN++] = v + 2; boltIndex[boltIdxN++] = v + 1; boltIndex[boltIdxN++] = v + 3;
            }
        }
        boltCount += n;
    }

    function buildBolts(t) {
        boltCount = 0;
        boltIdxN = 0;
        const o = Math.min(P.open, 1);
        const nb = Math.min(MAX_BOLTS, Math.round((mini ? 5 : MAX_BOLTS) * P.bolts * (0.5 + 0.5 * o) * (level > 1 ? 0.6 : 1)));
        if (nb < 1) { return 0; }
        const tick = Math.floor(t * TICK + 1e-6), frac = t * TICK - tick;
        for (let i = 0; i < nb; i++) {
            const span = 1 + (i % 2);                       // ticks a bolt lives: every change sits on the one clock
            const life = Math.floor((tick + i) / span);
            const age = (((tick + i) % span) + frac) / span;
            const r = rng(seed * 977 + i * 131 + life * 17);
            r();
            const a = ((i + 0.15 + r() * 0.7) / nb) * TAU + life * 0.37;
            const r0 = 0.62 + r() * 0.3, r1 = 1.18 + r() * 0.42, a1 = a + (r() - 0.5) * 0.5;
            const x0 = Math.cos(a) * r0, y0 = Math.sin(a) * r0, x1 = Math.cos(a1) * r1, y1 = Math.sin(a1) * r1;
            const dx = x1 - x0, dy = y1 - y0, len = Math.hypot(dx, dy) || 1, nx = -dy / len, ny = dx / len;
            const alpha = (1 - age * 0.6) * Math.min(1, age * 9 + 0.25) * clamp(P.bolts * 4, 0, 1);
            const segs = 6;
            for (let s = 0; s <= segs; s++) {
                const u = s / segs;
                const off = s === 0 || s === segs ? 0 : (r() - 0.5) * 2 * 0.17 * len * (0.4 + 0.6 * Math.sin(u * Math.PI));
                mainPts[s * 2] = x0 + dx * u + nx * off;
                mainPts[s * 2 + 1] = y0 + dy * u + ny * off;
            }
            strip(mainPts, segs + 1, alpha, 1.1, 0.62);
            const heading = Math.atan2(dy, dx);
            for (let s = 2; s <= segs; s++) {
                const tip = s === segs;
                if (r() > (tip ? 0.55 : 0.4)) { continue; }
                const twigs = tip ? 2 : 1;
                for (let k = 0; k < twigs; k++) {
                    const side = tip ? (k ? 1 : -1) : (r() < 0.5 ? -1 : 1);
                    const fa = heading + side * (0.45 + r() * 0.6), fl = len * (tip ? 0.1 + r() * 0.1 : 0.14 + r() * 0.18);
                    const px = mainPts[s * 2], py = mainPts[s * 2 + 1];
                    twig[0] = px; twig[1] = py;
                    twig[2] = px + Math.cos(fa) * fl * 0.5 + (r() - 0.5) * fl * 0.35;
                    twig[3] = py + Math.sin(fa) * fl * 0.5 + (r() - 0.5) * fl * 0.35;
                    twig[4] = px + Math.cos(fa) * fl; twig[5] = py + Math.sin(fa) * fl;
                    strip(twig, 3, alpha * 0.9, tip ? 0.7 : 0.75, 0.42);
                }
            }
        }
        return boltIdxN;
    }

    // ------------------------------------------------------------------ one frame
    function draw() {
        dirty = false;
        if (!W) { resize(); if (!W) { return; } }
        gl.viewport(0, 0, W, H);
        gl.clear(gl.COLOR_BUFFER_BIT);
        const open = P.open;
        if (open <= 0.001) { return; }
        const o = Math.min(open, 1), over = Math.max(0, open - 1);
        const half = W / 2;
        const R = (half / span) * R_GATE * (easeOut(o) + over);
        const rc = 0.44 * easeOut(clamp((o - 0.25) / 0.6, 0, 1)) * (1 + over * 0.5);
        const rings = mini ? 3 : 6;
        const dir = P.spin >= 0 ? 1 : -1;
        const q = level > 1 ? 0 : 1;

        // sparks behind the ring field
        const amount = Math.abs(P.suck) * (mini ? 0.3 : 0.6) * (level ? 0.65 : 1);
        const sparkSetup = () => {
            gl.useProgram(sparks.p);
            gl.bindBuffer(gl.ARRAY_BUFFER, sparkBuf);
            gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, sparkIdx);
            gl.enableVertexAttribArray(0);
            gl.enableVertexAttribArray(1);
            gl.vertexAttribPointer(0, 4, gl.FLOAT, false, 32, 0);
            gl.vertexAttribPointer(1, 4, gl.FLOAT, false, 32, 16);
            gl.uniform2f(sparks.u.uC, half, half);
            gl.uniform2f(sparks.u.uRes, W, H);
            gl.uniform1f(sparks.u.uR, R);
            gl.uniform1f(sparks.u.uClock, clock);
            gl.uniform1f(sparks.u.uSuck, P.suck);
            gl.uniform1f(sparks.u.uDir, dir);
            gl.uniform1f(sparks.u.uMin, 0.9 / R);
            gl.blendFunc(gl.ONE, gl.ONE);
        };
        if (amount > 0.02 && !still) {
            sparkSetup();
            gl.uniform1f(sparks.u.uBurst, -1);
            gl.uniform1f(sparks.u.uCount, amount);
            gl.drawElements(gl.TRIANGLES, MAX_SPARKS * 6, gl.UNSIGNED_SHORT, 0);
            gl.disableVertexAttribArray(1);
        }

        // core, rings, glow
        for (let i = 0; i < 6; i++) {
            const u = rings === 1 ? 0 : i / (rings - 1);
            const ph = wave * (2.2 + i * 0.5) + i;
            phases[i * 4] = (ang * (1.35 - 0.6 * u)) % TAU;
            phases[i * 4 + 1] = ph % TAU;
            phases[i * 4 + 2] = (ph * 1.7) % TAU;
            phases[i * 4 + 3] = (ph * 1.3) % TAU;
        }
        gl.useProgram(quad.p);
        gl.bindBuffer(gl.ARRAY_BUFFER, quadBuf);
        gl.enableVertexAttribArray(0);
        gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 0, 0);
        gl.uniform2f(quad.u.uC, half, half);
        gl.uniform1f(quad.u.uR, R);
        gl.uniform1f(quad.u.uRc, rc);
        gl.uniform1f(quad.u.uHalf, half);
        gl.uniform1f(quad.u.uT, time);
        gl.uniform1f(quad.u.uFlow, flow);
        gl.uniform1f(quad.u.uRim, P.rim);
        gl.uniform1f(quad.u.uLight, P.light);
        gl.uniform1f(quad.u.uEn, clamp(Math.max(P.bolts, (open - 0.3) * 0.9), 0, 1));
        gl.uniform1f(quad.u.uSuck, P.suck);
        gl.uniform1f(quad.u.uPulse, pulse);
        gl.uniform1f(quad.u.uRings, rings);
        gl.uniform1f(quad.u.uO, o);
        gl.uniform1f(quad.u.uQ, q);
        gl.uniform1f(quad.u.uStill, still ? 1 : 0);
        gl.uniform4fv(quad.u.uArc, arcs);
        gl.uniform4fv(quad.u.uPh, phases);
        gl.uniform2f(quad.u.uPar, par[0], par[1]);
        gl.blendFunc(gl.ONE, gl.ONE_MINUS_SRC_ALPHA);
        gl.drawArrays(gl.TRIANGLES, 0, 3);

        // puffs of sparks out of the core (an item arrived), over the rings
        let setup = false;
        for (let i = 0; i < bursts.length; i++) {
            if (bursts[i] < 0) { continue; }
            const age = time - bursts[i];
            if (age > 1.6 || age < 0) { bursts[i] = -1; continue; }
            if (!setup) { sparkSetup(); setup = true; }
            gl.uniform1f(sparks.u.uBurst, age);
            gl.uniform1f(sparks.u.uClock, i * 0.37);
            gl.uniform1f(sparks.u.uCount, mini ? 0.3 : (level ? 0.45 : 0.7));
            gl.drawElements(gl.TRIANGLES, MAX_SPARKS * 6, gl.UNSIGNED_SHORT, 0);
        }
        if (setup) { gl.disableVertexAttribArray(1); }

        // lightning
        const count = still ? 0 : buildBolts(time);
        if (count > 0) {
            gl.useProgram(bolts.p);
            gl.bindBuffer(gl.ARRAY_BUFFER, boltBuf);
            gl.bufferSubData(gl.ARRAY_BUFFER, 0, boltData.subarray(0, boltCount * 2 * BOLT_FLOATS));
            gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, boltIdx);
            gl.bufferSubData(gl.ELEMENT_ARRAY_BUFFER, 0, boltIndex.subarray(0, count));
            const stride = BOLT_FLOATS * 4;
            gl.enableVertexAttribArray(0);
            gl.enableVertexAttribArray(1);
            gl.enableVertexAttribArray(2);
            gl.vertexAttribPointer(0, 2, gl.FLOAT, false, stride, 0);
            gl.vertexAttribPointer(1, 2, gl.FLOAT, false, stride, 8);
            gl.vertexAttribPointer(2, 3, gl.FLOAT, false, stride, 16);
            gl.uniform2f(bolts.u.uC, half, half);
            gl.uniform2f(bolts.u.uRes, W, H);
            gl.uniform1f(bolts.u.uR, R);
            gl.uniform1f(bolts.u.uWide, Math.max(R * 0.05, 4.5 * dpr));
            gl.blendFunc(gl.ONE, gl.ONE);
            gl.drawElements(gl.TRIANGLES, count, gl.UNSIGNED_SHORT, 0);
            gl.disableVertexAttribArray(1);
            gl.disableVertexAttribArray(2);
        }
    }

    function settle() {
        KEYS.forEach((k) => { P[k] = T[k]; });
    }

    function step(dt, now) {
        if (still || frozen !== null) {
            settle();
            pulse = 0;
            shake = 0;
            due.length = 0;
            if (frozen !== null) {
                time = frozen;
                ang = time * P.spin * TAU;
                wave = time * P.wave;
                clock = time * (0.45 + 0.75 * Math.abs(P.suck));
                flow = (time * P.suck * 0.55) % 256;
            }
            return;
        }
        time += dt;
        let moving = false;
        KEYS.forEach((k) => {
            const d = T[k] - P[k];
            if (Math.abs(d) > 0.0005) { P[k] += d * (1 - Math.exp(-dt * RATE[k])); moving = true; } else { P[k] = T[k]; }
        });
        ang += dt * P.spin * TAU;
        wave += dt * P.wave;
        clock += dt * (0.45 + 0.75 * Math.abs(P.suck));
        flow = (flow + dt * P.suck * 0.55 + 256) % 256;
        pulse *= Math.exp(-dt / 0.32);
        shake *= Math.exp(-dt / 0.11);
        while (due.length && due[0] <= now) {
            if (now - due.shift() < 1500) { pulse = 1; shake = 1; }
        }
        par[0] += (parTo[0] - par[0]) * Math.min(1, dt * 3);
        par[1] += (parTo[1] - par[1]) * Math.min(1, dt * 3);
        return moving;
    }

    // the short shake belongs to the "camera": the gate element moves, the picture does not
    let shaken = false;
    function applyShake() {
        if (!gate) { return; }
        if (shake > 0.03) {
            const amp = shake * Math.max(1.5, cssSide / span * 0.016);
            const x = (Math.sin(time * 91) + 0.6 * Math.sin(time * 57 + 1.3)) * amp * 0.6;
            const y = (Math.cos(time * 83) + 0.6 * Math.sin(time * 49 + 0.4)) * amp * 0.6;
            gate.style.transform = 'translate3d(' + x.toFixed(2) + 'px,' + y.toFixed(2) + 'px,0)';
            shaken = true;
        } else if (shaken) {
            gate.style.transform = '';
            shaken = false;
        }
    }

    function measure(ms) {
        meter.ema += (ms - meter.ema) * 0.05;
        if (meter.skip > 0) { meter.skip--; return; }
        meter.n++;
        meter.sum += ms;
        if (meter.n < 60) { return; }
        const avg = meter.sum / meter.n;
        meter.n = 0;
        meter.sum = 0;
        if (meter.test === 'down') {
            // no faster with the lighter picture: the tab itself is slow. Back to the better one, for good.
            if (avg > meter.before * 0.85) { level--; meter.noDown = true; resize(); }
            meter.test = '';
            meter.calm = 0;
        } else if (meter.test === 'up') {
            // the better picture is too slow after all: stay on the lighter one
            if (avg > 24) { level++; meter.noUp = true; resize(); }
            meter.test = '';
            meter.calm = 0;
        } else if (avg > 24 && level < 2 && !meter.noDown) {
            meter.before = avg;
            meter.test = 'down';
            level++;
            resize();
        } else if (avg < 19 && level > 0 && !meter.noUp && ++meter.calm >= 8 && meter.ups < 2) {
            meter.ups++;
            meter.test = 'up';
            level--;
            resize();
        }
    }

    function frame(now) {
        raf = 0;
        if (!running) { return; }
        const ms = now - last;
        const dt = Math.min(0.05, ms / 1000 || 0.016);
        last = now;
        if (still) {
            step(dt, now);
            if (dirty) { draw(); }
            running = false;                     // a still picture: nothing more to do until something changes
            return;
        }
        if (frozen === null && ms > 0 && ms < 250) { measure(ms); }
        step(dt, now);
        applyShake();
        draw();
        raf = requestAnimationFrame(frame);
    }

    function update() {
        const should = visible && !document.hidden && !lost && !dead;
        if (should && !running) {
            running = true;
            meter.skip = Math.max(meter.skip, 30);
            meter.n = 0;
            meter.sum = 0;
            last = performance.now();
            raf = requestAnimationFrame(frame);
        } else if (!should && running) {
            running = false;
            if (raf) { cancelAnimationFrame(raf); raf = 0; }
        }
    }
    function poke() {
        dirty = true;
        if (still && !running) { update(); }
    }

    // ------------------------------------------------------------------ wiring
    const onLost = (e) => {
        e.preventDefault();
        lost = true;
        update();
        if (gate) { gate.style.transform = ''; }
        if (opts.onLost) { opts.onLost(); }
    };
    const onRestored = () => {
        try { build(); } catch (e) { return; }
        lost = false;
        W = 0;
        resize();
        update();
        poke();
        if (opts.onRestored) { opts.onRestored(); }
    };
    const onResize = () => { resize(); target(); poke(); };
    const onMove = (e) => {
        if (e.pointerType && e.pointerType !== 'mouse') { return; }
        parTo = [(e.clientX / window.innerWidth - 0.5) * 2, (0.5 - e.clientY / window.innerHeight) * 2];
    };
    const onMotion = () => {
        still = motion.matches;
        if (still && gate) { gate.style.transform = ''; }
        target();
        running = false;
        if (raf) { cancelAnimationFrame(raf); raf = 0; }
        update();
    };
    canvas.addEventListener('webglcontextlost', onLost);
    canvas.addEventListener('webglcontextrestored', onRestored);
    window.addEventListener('resize', onResize);
    window.addEventListener('pointermove', onMove, {passive: true});
    document.addEventListener('visibilitychange', update);
    if (motion && motion.addEventListener) { motion.addEventListener('change', onMotion); }
    let io = null, ro = null;
    if ('IntersectionObserver' in window) {
        io = new IntersectionObserver((entries) => { visible = entries.some((e) => e.isIntersecting); update(); });
        io.observe(gate || canvas);
    }
    if ('ResizeObserver' in window) {
        ro = new ResizeObserver(onResize);
        ro.observe(canvas);
    }
    resize();
    target();
    update();

    return {
        setPhase(p) { phase = PHASES[p] ? p : 'idle'; target(); poke(); },
        /** A puff of sparks out of the core (an item arrived). */
        burst() {
            if (still) { return; }
            let slot = bursts.indexOf(-1);
            if (slot < 0) { slot = 0; }
            bursts[slot] = time;
            pulse = Math.max(pulse, 0.8);
            shake = Math.max(shake, 0.5);
        },
        /** `n` travellers are on their way in: a pulse and a short shake as each one reaches the core. */
        swallow(n = 1) {
            if (still) { return; }
            const now = performance.now();
            for (let i = 0; i < Math.min(n, 12); i++) { due.push(now + 1450 + i * 160); }
            due.sort((a, b) => a - b);
        },
        destroy() {
            dead = true;
            update();
            if (gate) { gate.style.transform = ''; }
            canvas.removeEventListener('webglcontextlost', onLost);
            canvas.removeEventListener('webglcontextrestored', onRestored);
            window.removeEventListener('resize', onResize);
            window.removeEventListener('pointermove', onMove);
            document.removeEventListener('visibilitychange', update);
            if (motion && motion.removeEventListener) { motion.removeEventListener('change', onMotion); }
            if (io) { io.disconnect(); }
            if (ro) { ro.disconnect(); }
        },
        // for tests and screenshots
        qa: {
            /** Hold the picture at `sec` seconds (parameters settled); null = run again. */
            freeze(sec) {
                frozen = sec === null || sec === undefined ? null : Number(sec);
                if (frozen !== null) { step(0, 0); draw(); } else { last = performance.now(); }
            },
            /** Override parameters ({open, spin, wave, suck, bolts, rim, light}); null = back to the state's own. */
            set(values) { override = values || null; target(); poke(); },
            pulse(v = 1) { pulse = v; },
            info() {
                const ext = gl.getExtension('WEBGL_debug_renderer_info');
                return {webgl2, renderer: ext ? gl.getParameter(ext.UNMASKED_RENDERER_WEBGL) : '', size: W, css: cssSide, dpr, level, mini, still, running, lost, phase, frameMs: Math.round(meter.ema * 10) / 10, params: {...P}};
            },
            /** Average cost of a frame in ms, GPU included (reads a pixel back after each draw). */
            bench(n = 120) {
                const px = new Uint8Array(4);
                const keep = frozen;
                const t0 = performance.now();
                for (let i = 0; i < n; i++) {
                    frozen = null;
                    step(1 / 60, 0);
                    draw();
                    gl.readPixels(0, 0, 1, 1, gl.RGBA, gl.UNSIGNED_BYTE, px);
                }
                frozen = keep;
                return (performance.now() - t0) / n;
            },
            /** Pin the quality level (0..2) and stop adapting; null = adapt again. */
            level(n) {
                meter.noDown = meter.noUp = n !== null && n !== undefined;
                meter.test = '';
                if (meter.noDown) { level = clamp(n | 0, 0, 2); resize(); poke(); }
            },
            /** Lose the context (the page falls back to the flat ring); `back` ms later it is restored, when given. */
            lose(back) {
                const e = gl.getExtension('WEBGL_lose_context');
                if (!e) { return false; }
                e.loseContext();
                if (back) { setTimeout(() => e.restoreContext(), back); }
                return true;
            },
        },
    };
}
