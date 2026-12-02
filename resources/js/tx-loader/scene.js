/* Site v2 transaction loader, concept A "The Transtator": the picture.
 * The Flovatar on the pod is turned into "a swirling mass of molecules in a regulation-size sphere", leaps the Meta
 * Highway and is put back together on seal. Raw WebGL2, no library: one fullscreen pass (beam, sphere glass, warp
 * streaks, porthole, flash) + one point pass (the Flovatar's own pixels). All motion is in the shaders and every frame
 * is a pure function of (previous state, state, ms in state), so the toast and the overlay always show the same moment.
 * Two sizes: the full scene of the overlay and the tiny live one inside the toast (o.mini).
 * Fallback (reduced motion, no WebGL2, context lost, picture that cannot be sampled): the still Flovatar in a CSS ring.
 */
const clamp = (x, a = 0, b = 1) => Math.min(b, Math.max(a, x));
const mix = (a, b, k) => a + (b - a) * k;
const ease = (k) => k * k * (3 - 2 * k);
const out = (k) => 1 - Math.pow(1 - k, 3);

const VS_BG = `#version 300 es
void main(){vec2 p=vec2(float((gl_VertexID<<1)&2),float(gl_VertexID&2));gl_Position=vec4(p*2.-1.,0.,1.);}`;
const FS_BG = `#version 300 es
precision highp float;
uniform vec2 uRes,uC,uPad;uniform float uR,uT,uWarp,uPort,uPass,uBeam,uFlash,uErr,uSph,uDpr,uSeg;
out vec4 o;
float h1(float n){return fract(sin(n*127.1)*43758.5453);}
const vec3 PINK=vec3(.937,.165,.757),CYAN=vec3(.137,.929,.988),YEL=vec3(1.,.933,.314);
void main(){
  vec2 p=vec2(gl_FragCoord.x,uRes.y-gl_FragCoord.y);vec2 d=p-uC;float r=length(d);float m=min(uRes.x,uRes.y);
  vec3 col=vec3(0.);
  float ang=atan(d.y,d.x);
  if(uWarp>.003){
    float a=ang/6.28318+.5;float far=length(uRes)*.62;
    for(int L=0;L<2;L++){
      float K=(L==0?110.:67.)*uSeg;float seg=floor(a*K),fr=fract(a*K);
      float hh=h1(seg+float(L)*31.7);
      float ph=fract(hh*9.7+uT*(.22+hh*.8)*(.16+.6*uWarp));
      float head=uR*1.15+ph*ph*far;
      float len=(10.+300.*uWarp*ph)*m/900.;
      float s=smoothstep(head-len,head,r)*step(r,head)*smoothstep(.16,.02,abs(fr-.5));
      col+=mix(PINK,CYAN,h1(seg*3.3+1.))*s*(.2+.8*ph)*uWarp;
    }
    col+=mix(PINK,CYAN,.5)*exp(-max(r-uR,0.)/(uR*.9))*.10*uWarp;
  }
  if(uSph>.003){
    float sd=r-uR;vec2 nd=d/uR;
    float lit=clamp(dot(normalize(nd+1e-5),normalize(vec2(-.6,-.8))),0.,1.);
    float rim=smoothstep(2.4*uDpr,0.,abs(sd));
    float halo=exp(-max(sd,0.)/(uR*.2))*.22*step(0.,sd);
    float body=step(sd,0.)*(.10+.22*pow(clamp(r/uR,0.,1.),3.));
    float spec=step(sd,0.)*smoothstep(.34,.0,length(nd-vec2(-.42,-.5)))*.28;
    col+=(mix(CYAN,PINK,clamp(nd.y*.5+.5,0.,1.))*(rim*(.45+1.1*lit)+halo)+vec3(.30,.16,.62)*body+vec3(spec))*uSph;
  }
  if(uPort>.003){
    float pr=mix(uR*1.22,uR*1.62,uPort);pr=mix(pr,length(uRes)*.8,uPass*uPass);
    float w=(2.5+4.5*uPort)*m/900.*(1.+6.*uPass)+uDpr*.6;
    float ring=smoothstep(w,0.,abs(r-pr));
    float dash=.5+.5*step(.5,fract(ang*14./6.28318+uT*.22));
    float halo=exp(-abs(r-pr)/(uR*.2))*.3;
    col+=(YEL*ring*dash+mix(PINK,YEL,.45)*halo)*uPort*(1.-uPass);
  }
  if(uBeam>.003){
    float bx=abs(p.x-uC.x)/(uR*.95);float core=exp(-bx*bx*3.2);
    float fl=.78+.22*sin(p.y*.05/uDpr-uT*22.);
    float top=smoothstep(uPad.y,uPad.y-uR*.3,p.y);
    col+=mix(mix(PINK,CYAN,clamp(p.y/uPad.y,0.,1.)),vec3(1.),core*core)*core*top*fl*uBeam;
  }
  col+=vec3(1.,.97,.85)*uFlash*exp(-r/(m*.3))*.85;
  col+=vec3(.97,.31,.39)*uErr*(smoothstep(m*.25,m*1.,r)*.3+exp(-r/(uR*1.2))*.18);
  o=vec4(col,0.);
}`;
const VS_P = `#version 300 es
in vec2 aHome;in vec3 aCol;in vec4 aSeed;
uniform vec2 uRes,uC;uniform vec3 uBox;uniform float uR,uT,uDis,uRev,uGrey,uPx,uDpr,uPs,uWarp;
out vec3 vCol;out float vK;out float vA;
void main(){
  float order=mix(aHome.y,1.-aHome.y,uRev);
  float k=clamp(uDis*1.9-(order*.8+aSeed.w*.2)*.9,0.,1.);k=k*k*(3.-2.*k);
  vec2 hp=uBox.xy+aHome*uBox.z;
  float u=aSeed.x*2.-1.,sr=sqrt(max(0.,1.-u*u));
  float th=aSeed.y*6.28318+uT*(.5+aSeed.z*1.3)*(1.+uWarp*1.7);
  vec3 sp=vec3(sr*cos(th),u,sr*sin(th));
  sp=vec3(sp.x,sp.y*.94-sp.z*.34,sp.y*.34+sp.z*.94);
  float rad=uR*(.26+.64*sqrt(aSeed.z));
  float pz=1./(1.-sp.z*.24);
  vec2 pos=mix(hp,uC+sp.xy*rad*pz,k);
  float arc=sin(k*3.14159);
  pos+=vec2(cos(th*1.7+aSeed.w*6.),sin(th*1.3))*arc*uR*.42*(aSeed.w-.25);
  pos.y-=arc*uR*.22;
  gl_Position=vec4(pos.x/uRes.x*2.-1.,1.-pos.y/uRes.y*2.,0.,1.);
  float big=step(.93,aSeed.y);
  gl_PointSize=mix(uPx,(1.5+2.8*aSeed.w)*(1.+2.2*big)*uDpr*uPs*pz,k);
  float g=dot(aCol,vec3(.3,.59,.11));
  vec3 c=mix(aCol,vec3(g*.8+.06),uGrey);
  vec3 tint=mix(vec3(.937,.165,.757),vec3(.137,.929,.988),aSeed.x);
  vCol=mix(c,mix(c,tint,.42)+.1,k);vK=k;vA=mix(1.,(.5+.5*(sp.z*.5+.5))*(1.-.5*big),k);
}`;
const FS_P = `#version 300 es
precision mediump float;in vec3 vCol;in float vK;in float vA;out vec4 o;
void main(){float d=length(gl_PointCoord-.5);float a=mix(1.,smoothstep(.5,.1,d),smoothstep(0.,.2,vK))*vA;o=vec4(vCol*a,a);}`;

// dis, sph, warp, port at rest in each state
const REST = { idle: [0, 0, 0, 0], sign: [0, 0, 0, 0], pending: [1, 1, .1, 0], finalized: [1, 1, 1, 0], executed: [1, 1, .42, 1], sealed: [0, 0, 0, 0], error: [0, 0, 0, 0] };

/* One request per Flovatar: the SVG text feeds both the <img> (blob URL) and the particle sampling. */
const svgs = new Map();
function loadSvg(url) {
    if (!svgs.has(url)) {
        svgs.set(url, fetch(url, { credentials: 'same-origin' }).then((r) => { if (!r.ok) { throw new Error('svg ' + r.status); } return r.text(); }).then((txt) => {
            if (!/<svg[\s>]/i.test(txt)) { throw new Error('not an svg'); }
            return { txt, blob: URL.createObjectURL(new Blob([txt], { type: 'image/svg+xml' })) };
        }));
        if (svgs.size > 6) { svgs.delete(svgs.keys().next().value); }
    }
    return svgs.get(url);
}
const samples = new Map();
function sample(url, target) {            // SVG → particles: home (0..1), colour, seed
    const key = url + '|' + target;
    if (samples.has(key)) { return samples.get(key); }
    const p = loadSvg(url).then(({ txt }) => new Promise((res, rej) => {
        const S = 220, img = new Image();
        const sized = /<svg[^>]*\swidth="100%"/.test(txt) ? txt.replace('width="100%" height="100%"', `width="${S}" height="${S}"`) : txt.replace(/<svg/i, `<svg width="${S}" height="${S}"`);
        const u = URL.createObjectURL(new Blob([sized], { type: 'image/svg+xml' }));
        img.onload = () => {
            try {
                const cv = document.createElement('canvas'); cv.width = cv.height = S;
                const cx = cv.getContext('2d', { willReadFrequently: true }); cx.drawImage(img, 0, 0, S, S); URL.revokeObjectURL(u);
                const px = cx.getImageData(0, 0, S, S).data; let cov = 0;
                for (let i = 3; i < px.length; i += 4) { if (px[i] > 40) { cov++; } }
                if (!cov) { return rej(new Error('empty picture')); }
                const G = Math.max(target < 4000 ? 44 : 60, Math.min(S, Math.round(Math.sqrt(target / Math.max(.05, cov / (S * S))))));
                const home = [], col = [], seed = [];
                for (let y = 0; y < G; y++) {
                    for (let x = 0; x < G; x++) {
                        const sx = Math.min(S - 1, Math.floor((x + .5) / G * S)), sy = Math.min(S - 1, Math.floor((y + .5) / G * S)), i = (sy * S + sx) * 4;
                        if (px[i + 3] <= 40) { continue; }
                        home.push((x + .5) / G, (y + .5) / G); col.push(px[i], px[i + 1], px[i + 2]);
                        seed.push(Math.random(), Math.random(), Math.random(), Math.random());
                    }
                }
                res({ n: home.length / 2, G, home: new Float32Array(home), col: new Uint8Array(col), seed: new Float32Array(seed) });
            } catch (e) { rej(e); }
        };
        img.onerror = () => { URL.revokeObjectURL(u); rej(new Error('picture failed')); };
        img.src = u;
    }));
    samples.set(key, p);
    if (samples.size > 8) { samples.delete(samples.keys().next().value); }
    return p;
}

/**
 * root: the element the canvas covers (the overlay, or the toast's mini window); box: where the pod is built.
 * o: { mini, reduce(): bool }.  Returns { setUrl, frame, stop, destroy, info }.
 */
export function createScene(root, box, o = {}) {
    const mini = !!o.mini;
    box.insertAdjacentHTML('beforeend', '<div class="txa__box"><div class="txa__cone"></div><div class="txa__floor"></div><div class="txa__ring"></div><img class="txa__fv" alt="" decoding="async"></div>');
    const sq = box.querySelector('.txa__box'), fv = box.querySelector('.txa__fv');
    const cv = document.createElement('canvas'); cv.className = 'txa__gl'; cv.setAttribute('aria-hidden', 'true');
    if (mini) { box.appendChild(cv); } else { root.insertBefore(cv, root.firstChild); }
    let gl = null, pb, pp, ub = {}, up = {}, vao = null, bufs = [], n = 0, G = 100, dead = false, geo = null, dpr = 1, last = {}, url = '', wanted = '', inited = false, parked = false;
    const setStatic = () => { dead = true; root.classList.add('txa--static'); fv.classList.add('is-on'); };
    const noImg = (b) => root.classList.toggle('txa--noimg', b);
    noImg(true);
    fv.addEventListener('error', () => noImg(true));
    fv.addEventListener('load', () => noImg(false));

    function prog(vs, fs) {
        const p = gl.createProgram();
        for (const [t, s] of [[gl.VERTEX_SHADER, vs], [gl.FRAGMENT_SHADER, fs]]) {
            const sh = gl.createShader(t); gl.shaderSource(sh, s); gl.compileShader(sh);
            if (!gl.getShaderParameter(sh, gl.COMPILE_STATUS)) { throw new Error(gl.getShaderInfoLog(sh)); }
            gl.attachShader(p, sh);
        }
        gl.linkProgram(p); if (!gl.getProgramParameter(p, gl.LINK_STATUS)) { throw new Error(gl.getProgramInfoLog(p)); }
        const u = {}; for (let i = 0, c = gl.getProgramParameter(p, gl.ACTIVE_UNIFORMS); i < c; i++) { const nm = gl.getActiveUniform(p, i).name; u[nm] = gl.getUniformLocation(p, nm); }
        return [p, u];
    }
    function upload() {                     // particles of the wanted Flovatar
        if (!gl || dead || !wanted) { return; }
        const want = wanted;
        const small = mini || root.clientWidth < 700;
        sample(want, mini ? 1500 : small ? 6000 : 13000).then((s) => {
            if (dead || want !== wanted) { return; }
            if (vao) { gl.deleteVertexArray(vao); bufs.forEach((b) => gl.deleteBuffer(b)); bufs = []; }
            vao = gl.createVertexArray(); gl.bindVertexArray(vao);
            const buf = (data, name, size, type, norm) => { const loc = gl.getAttribLocation(pp, name); const b = gl.createBuffer(); bufs.push(b); gl.bindBuffer(gl.ARRAY_BUFFER, b); gl.bufferData(gl.ARRAY_BUFFER, data, gl.STATIC_DRAW); gl.enableVertexAttribArray(loc); gl.vertexAttribPointer(loc, size, type, norm, 0, 0); };
            buf(s.home, 'aHome', 2, gl.FLOAT, false); buf(s.col, 'aCol', 3, gl.UNSIGNED_BYTE, true); buf(s.seed, 'aSeed', 4, gl.FLOAT, false);
            gl.bindVertexArray(null); n = s.n; G = s.G; url = want; parked = false;
        }).catch(() => { if (want === wanted) { n = 0; url = ''; fv.classList.add('is-on'); root.classList.add('txa--still'); } });
    }
    function init() {
        if (o.reduce && o.reduce()) { return setStatic(); }
        try {
            gl = cv.getContext('webgl2', { alpha: true, premultipliedAlpha: true, antialias: false, powerPreference: 'low-power' });
            if (!gl) { return setStatic(); }
            [pb, ub] = prog(VS_BG, FS_BG); [pp, up] = prog(VS_P, FS_P);
            gl.enable(gl.BLEND); gl.blendFunc(gl.ONE, gl.ONE_MINUS_SRC_ALPHA); gl.clearColor(0, 0, 0, 0);
            cv.addEventListener('webglcontextlost', (e) => { e.preventDefault(); setStatic(); });
            upload();
        } catch (e) { gl = null; setStatic(); }
    }
    function layout() {                      // one layout read per resize, never in the frame loop
        const host = mini ? box : root;
        const w = host.clientWidth, h = host.clientHeight; if (!w || !h) { return; }
        dpr = Math.min(window.devicePixelRatio || 1, mini ? 2 : 1.5);
        const W = Math.round(w * dpr), H = Math.round(h * dpr);
        if (cv.width !== W || cv.height !== H) { cv.width = W; cv.height = H; }
        let x = 0, y = 0, e = sq; while (e && e !== host) { x += e.offsetLeft; y += e.offsetTop; e = e.offsetParent; }
        const s = sq.offsetWidth;
        geo = { W, H, box: [(x + s * .055) * dpr, y * dpr, s * dpr], c: [(x + s * .5) * dpr, (y + s * .47) * dpr], R: s * .36 * dpr, pad: [(x + s * .5) * dpr, (y + s * .894) * dpr] };
        parked = false;
    }
    const ro = typeof ResizeObserver === 'function' ? new ResizeObserver(layout) : null;
    if (ro) { ro.observe(root); ro.observe(sq); }

    function params(f) {
        const a = REST[f.prev] || REST.idle, b = REST[f.state] || REST.idle, t = f.t;
        const leaving = a[0] < b[0], arriving = a[0] > b[0], isErr = f.state === 'error';
        const t0 = isErr ? 100 : 250, D = isErr ? 1000 : 1150;
        let dis = b[0], beam = 0, flash = 0, sph = b[1];
        if (leaving) { dis = ease(clamp((t - 140) / 1350)); beam = clamp(t / 120) * (1 - ease(clamp((t - 650) / 750))); flash = t < 140 ? 0 : Math.exp(-(t - 140) / 170); sph = ease(clamp((t - 420) / 800)); }
        else if (arriving) { dis = 1 - ease(clamp((t - t0) / D)); sph = 1 - ease(clamp((t - t0) / 420)); if (!isErr) { flash = t < t0 + D ? 0 : .9 * Math.exp(-(t - t0 - D) / 220); beam = clamp((t - t0) / 200) * (1 - ease(clamp((t - t0 - D + 250) / 400))) * .7; } }
        const sealed = f.state === 'sealed';
        return {
            dis, beam, flash, sph, imgOn: b[0] === 1 ? leaving && t < 140 : !(arriving && t < t0 + D),
            warp: mix(a[2], b[2], ease(clamp(t / 900))),
            port: sealed ? (t < 720 ? 1 : 0) : mix(a[3], b[3], out(clamp(t / 900))),
            pass: sealed ? clamp(t / 720) : 0,
            err: isErr && !f.declined ? .3 + .7 * Math.exp(-t / 500) : 0,
            grey: isErr && !f.declined ? clamp(t / 350) : 0,
        };
    }
    function draw(f) {
        const p = params(f);
        const on = p.imgOn || !n;                                   // no particles (yet): the picture itself stays
        if (last.on !== on) { last.on = on; fv.classList.toggle('is-on', on); }
        const grey = p.grey > .5; if (last.grey !== grey) { last.grey = grey; fv.classList.toggle('is-grey', grey); }
        if (!gl || !geo) { return; }
        const T = f.T / 1000, g = geo, cy = g.c[1] + Math.sin(T * 1.9) * g.R * .035 * p.sph;
        gl.viewport(0, 0, g.W, g.H); gl.clear(gl.COLOR_BUFFER_BIT);
        gl.useProgram(pb);
        gl.uniform2f(ub.uRes, g.W, g.H); gl.uniform2f(ub.uC, g.c[0], cy); gl.uniform2f(ub.uPad, g.pad[0], g.pad[1]);
        gl.uniform1f(ub.uR, g.R); gl.uniform1f(ub.uT, T); gl.uniform1f(ub.uDpr, dpr); gl.uniform1f(ub.uSeg, mini ? .3 : 1);
        gl.uniform1f(ub.uWarp, p.warp); gl.uniform1f(ub.uPort, p.port); gl.uniform1f(ub.uPass, p.pass); gl.uniform1f(ub.uBeam, p.beam);
        gl.uniform1f(ub.uFlash, p.flash); gl.uniform1f(ub.uErr, p.err); gl.uniform1f(ub.uSph, p.sph);
        gl.drawArrays(gl.TRIANGLES, 0, 3);
        if (n && !p.imgOn) {
            gl.useProgram(pp); gl.bindVertexArray(vao);
            gl.uniform2f(up.uRes, g.W, g.H); gl.uniform2f(up.uC, g.c[0], cy); gl.uniform3f(up.uBox, g.box[0], g.box[1], g.box[2]);
            gl.uniform1f(up.uR, g.R); gl.uniform1f(up.uT, T); gl.uniform1f(up.uDis, p.dis); gl.uniform1f(up.uRev, 0); gl.uniform1f(up.uGrey, p.grey);
            gl.uniform1f(up.uPx, g.box[2] / G + .75); gl.uniform1f(up.uDpr, dpr);
            gl.uniform1f(up.uPs, mini ? .42 : clamp(g.R / (230 * dpr), .5, 1.3)); gl.uniform1f(up.uWarp, p.warp);
            gl.drawArrays(gl.POINTS, 0, n); gl.bindVertexArray(null);
        }
    }
    return {
        /** Which Flovatar is on the pod ('' = none: the CSS sphere stays). */
        setUrl(u) {
            u = u || '';
            if (u === wanted) { return; }
            wanted = u; n = 0; url = ''; parked = false; last = {};
            root.classList.remove('txa--still');
            if (!u) { fv.removeAttribute('src'); noImg(true); return; }
            loadSvg(u).then(({ blob }) => { if (wanted === u) { fv.src = blob; } }).catch(() => { if (wanted === u) { fv.removeAttribute('src'); noImg(true); } });
            if (inited) { upload(); }
        },
        frame(f) {
            if (!inited) { inited = true; init(); }
            if (dead) { return; }
            if (!geo) { layout(); }
            // at rest (the Flovatar stands on the pod, nothing moves in the canvas): one last frame, then no GPU work
            const rest = (f.state === 'sign' || f.state === 'error' || f.state === 'sealed') && f.t > 2600;
            if (rest && parked) { return; }
            parked = rest;
            draw(f);
        },
        /** Still picture for the reduced-motion path. */
        still() { if (!inited) { inited = true; init(); } },
        stop() { parked = false; if (gl && geo) { gl.viewport(0, 0, geo.W, geo.H); gl.clear(gl.COLOR_BUFFER_BIT); } },
        info() { return { particles: n, grid: G, canvas: geo ? [geo.W, geo.H] : null, dpr, webgl: !!gl && !dead, url }; },
        destroy() { dead = true; if (ro) { ro.disconnect(); } const x = gl && gl.getExtension('WEBGL_lose_context'); if (x) { x.loseContext(); } },
    };
}
