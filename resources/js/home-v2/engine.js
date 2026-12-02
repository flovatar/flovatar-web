/* Stage Transmitter engine (site v2 homepage): SVG raster -> particle samples, two raw WebGL2 programs (particles +
   warp beam / light ring / pad flash). No library, no DOM knowledge beyond the canvas it is given.
   Everything the shaders animate is a pure function of one clock (uT): the CPU does nothing per particle. */
export const clamp = (v, a = 0, b = 1) => Math.min(b, Math.max(a, v));

export const SMALL = matchMedia('(max-width: 760px)').matches || (navigator.maxTouchPoints > 0 && Math.min(screen.width, screen.height) < 820);
export const CFG = {
  N: SMALL ? 14000 : 34000,        // target particle count per Flovatar
  dprCap: SMALL ? 1.5 : 1.75,      // canvas DPR cap
  tex: SMALL ? 512 : 720,          // raster size of the SVG used as the particle texture; measure() sets it to the stage size in canvas px
  AX: .445, PY: .894,              // beam axis x / pad y inside the 3000×3000 Flovatar box (centre of the ground shadow)
};
CFG.cap = Math.ceil(CFG.N * 1.45);
/* Particle clock: uT runs 0→1 over PH.dur ms. in0 = first particles of the incoming Flovatar leave the top of the beam,
   x0 = the settled cloud shatters (that is the moment B's layer burst starts). Departure spans are baked into the shader. */
export const PH = { dur: 1500, in0: .36, x0: .84 };
export const GLT = { ring: PH.in0 * PH.dur, th: PH.x0 * PH.dur - 40, tb: PH.x0 * PH.dur, glEnd: PH.dur };
export const DOMT = { ring: 400, th: 400, tb: 840, glEnd: -1 };          // no-WebGL teleport: beam squeeze, white silhouette, same burst
export const BURST = 560, AFTER = 520;

const scratch = document.createElement('canvas'), sctx = scratch.getContext('2d', { willReadFrequently: true });
function down(cv, R) { scratch.width = scratch.height = R; sctx.clearRect(0, 0, R, R); sctx.imageSmoothingEnabled = true; sctx.imageSmoothingQuality = 'high'; sctx.drawImage(cv, 0, 0, R, R); return sctx.getImageData(0, 0, R, R).data; }
export function sample(cv, N) {                         // one particle per opaque cell; grid picked from coverage so every Flovatar lands on ≈N
  const TH = 14; let d = down(cv, 96), n = 0, i;
  for (i = 3; i < d.length; i += 4) if (d[i] > TH) n++;
  let R = Math.round(clamp(Math.sqrt(N / Math.max(n / 9216, .04)), 72, 420)), tries = 0, cnt;
  for (;;) { d = down(cv, R); cnt = 0; for (i = 3; i < d.length; i += 4) if (d[i] > TH) cnt++; if (cnt <= CFG.cap || tries++ > 4) break; R = Math.floor(R * .93); }
  const pos = new Float32Array(CFG.cap * 2), col = new Uint8Array(CFG.cap * 4); let k = 0;
  for (let y = 0; y < R; y++) for (let x = 0; x < R; x++) { const o = (y * R + x) * 4;
    if (d[o + 3] > TH && k < CFG.cap) { pos[k * 2] = (x + .5) / R; pos[k * 2 + 1] = (y + .5) / R; col[k * 4] = d[o]; col[k * 4 + 1] = d[o + 1]; col[k * 4 + 2] = d[o + 2]; col[k * 4 + 3] = d[o + 3]; k++; } }
  return { pos, col, count: k, cell: 1 / R };
}

/* ─────────────────────────── WebGL2 (raw, no library) ─────────────────────────── */
const NOISE = 'vec3 m289(vec3 x){return x-floor(x*(1./289.))*289.;}vec2 m289(vec2 x){return x-floor(x*(1./289.))*289.;}vec3 perm(vec3 x){return m289(((x*34.)+1.)*x);}' +
'float snoise(vec2 v){const vec4 C=vec4(.211324865405187,.366025403784439,-.577350269189626,.024390243902439);vec2 i=floor(v+dot(v,C.yy));vec2 x0=v-i+dot(i,C.xx);vec2 i1=(x0.x>x0.y)?vec2(1.,0.):vec2(0.,1.);vec4 x12=x0.xyxy+C.xxzz;x12.xy-=i1;i=m289(i);' +
'vec3 p=perm(perm(i.y+vec3(0.,i1.y,1.))+i.x+vec3(0.,i1.x,1.));vec3 m=max(.5-vec3(dot(x0,x0),dot(x12.xy,x12.xy),dot(x12.zw,x12.zw)),0.);m=m*m;m=m*m;vec3 x=2.*fract(p*C.www)-1.;vec3 h=abs(x)-.5;vec3 ox=floor(x+.5);vec3 a0=x-ox;' +
'm*=1.79284291400159-.85373472095314*(a0*a0+h*h);vec3 g;g.x=a0.x*x0.x+h.x*x0.y;g.yz=a0.yz*x12.xz+h.yz*x12.yw;return 130.*dot(m,g);}' +
'vec2 curl(vec2 p){const float e=.09;return vec2(snoise(p+vec2(0.,e))-snoise(p-vec2(0.,e)),snoise(p-vec2(e,0.))-snoise(p+vec2(e,0.)))/(2.*e);}';
const COLS = 'const vec3 PINK=vec3(.937,.165,.757);const vec3 CYAN=vec3(.137,.929,.988);const vec3 YEL=vec3(1.,.933,.314);';

/* Particles. Every animation parameter is a pure function of uT, so the CPU does nothing per particle.
   uPh = (in0, x0, hologram amount, white-hot amount). Three acts per particle:
   A  leave home head-first, ride a helix up the beam           (outgoing Flovatar)
   B  fall down the reversed helix feet-first and settle at home (incoming Flovatar, drawn as a hologram)
   X  the settled cloud shatters outward in fake 3D and fades    (the DOM layers take over underneath) */
const P_VS = `#version 300 es
precision highp float;
layout(location=0) in vec2 aPosA;layout(location=1) in vec4 aColA;layout(location=2) in vec2 aPosB;layout(location=3) in vec4 aColB;layout(location=4) in vec4 aSeed;
uniform vec2 uRes;uniform float uDpr;uniform vec3 uBox;uniform vec2 uAxis;uniform float uT;uniform float uTime;uniform float uSpin;uniform vec2 uCell;uniform vec4 uPh;
out vec4 vCol;out vec2 vUv;out float vFly;out float vPix;out float vWhich;out float vA;out float vFlash;out float vS;out float vHalf;out float vCell;out float vHolo;out float vAura;
const float PI=3.14159265;const float TAU=6.2831853;
${COLS}${NOISE}
void main(){
  float yA=clamp((aPosA.y-.06)/.86,0.,1.);float yB=clamp((aPosB.y-.06)/.86,0.,1.);
  float dA=.015+.20*yA+.04*aSeed.x;
  float dB=max(uPh.x+.19*(1.-yB)+.04*aSeed.y,(dA+.19)*step(.004,aColA.a));
  float useB=step(dB,uT);
  float p=clamp((uT-dA)/.20,0.,1.);float q=clamp((uT-dB)/.21,0.,1.);
  float s=mix(p,1.-q,useB);
  float xs=clamp((uT-uPh.y)/(1.-uPh.y),0.,1.)*useB;
  vec2 home=mix(aPosA,aPosB,useB);vec4 own=mix(aColA,aColB,useB);float cell=mix(uCell.x,uCell.y,useB);
  float S=uBox.z;vec2 h=vec2((home.x-uAxis.x)*S,(uAxis.y-home.y)*S);
  float padY=uBox.y+uAxis.y*S;float top=(padY+.12*S)*(.9+.3*aSeed.x);
  float yUp=mix(h.y,top,pow(s,2.3));float hN=clamp(yUp/top,0.,1.);
  float k=fract(aSeed.w*7.31);float strand=step(aSeed.z,.7);
  float rH=S*mix(.006+.05*k*k,.062+.022*k,strand)*(1.+.55*hN);
  float ang=floor(aSeed.w*3.)*TAU/3.+(k-.5)*mix(6.28,.95,strand)+yUp/S*6.2-uSpin;
  float pull=smoothstep(0.,.6,s);
  float x=mix(h.x,rH*cos(ang),pull);float z=rH*sin(ang)*pull;
  float persp=1./(1.-z/(S*.75));
  vec2 c=curl(home*3.2+aSeed.xy*1.7+vec2(0.,uTime*.35))*S*.03*sin(s*PI);
  vec2 px=vec2(uBox.x+uAxis.x*S+x*persp+c.x,padY-yUp+c.y);
  float e=1.-pow(1.-xs,3.);
  vec3 dir=normalize(vec3((home-vec2(uAxis.x,.56))*vec2(1.,.85)+(aSeed.xy-.5)*.22,(aSeed.z-.5)*.8)+1e-4);
  float pz=1./(1.-dir.z*e*.52);
  px+=dir.xy*S*(.08+.42*aSeed.w*aSeed.w)*e*pz+vec2(0.,S*.05*xs*xs);
  float gone=step(1e-5,xs);
  float fly=max(smoothstep(0.,.16,s),smoothstep(0.,.24,xs));
  vec3 beamCol=mix(PINK,CYAN,smoothstep(.05,.8,hN));
  vec3 colr=mix(own.rgb,mix(own.rgb,beamCol,.68)*1.25,smoothstep(0.,.16,s));
  colr=mix(colr,mix(own.rgb,mix(mix(CYAN,YEL,step(.55,aSeed.x)),vec3(1.),.4),.62)*1.25,gone);
  float land=useB*smoothstep(.34,.04,s)*smoothstep(0.,.03,s);
  float a=(1.-smoothstep(.78,1.,s))*pow(1.-xs,1.5);
  float depth=mix(1.,.55+.75*(.5+.5*sin(ang)),pull);
  float homePx=cell*S*uDpr;float tw=1.+.4*sin(uTime*17.+aSeed.x*90.);
  float aura=useB*(1.-step(1e-5,s+xs))*step(.9,aSeed.z)*uPh.z;
  float size=mix(homePx+1.,(homePx*1.2+(1.2+3.2*aSeed.y)*uDpr)*persp*pz*tw,fly);
  size=mix(size,homePx*7.,aura);
  if(a*own.a<=.004){gl_Position=vec4(2.,2.,2.,1.);gl_PointSize=0.;return;}
  gl_Position=vec4(px.x/uRes.x*2.-1.,1.-px.y/uRes.y*2.,0.,1.);gl_PointSize=size;
  vCol=vec4(colr,own.a*a*mix(1.,(.34+.3*aSeed.z)*depth,fly)*mix(1.,1.7,gone));
  vUv=home;vFly=fly;vPix=size/(S*uDpr);vWhich=useB;vA=a;vFlash=land;vS=s+xs;vHalf=.5*homePx/size;vCell=cell;vHolo=useB*uPh.z;vAura=aura;
}`;
/* At rest every screen pixel is owned by exactly one particle (cell index derived from gl_FragCoord), so the settled
   cloud IS the rasterised SVG, translucent shadow included: it fully covers the DOM layers when they switch on under it.
   The incoming cloud is tinted into a scan-lined hologram (uPh.z) and goes white-hot (uPh.w) right before it shatters. */
const P_FS = `#version 300 es
precision highp float;
uniform sampler2D uTexA;uniform sampler2D uTexB;uniform vec2 uRes;uniform vec2 uCan;uniform vec3 uBox;uniform float uTime;uniform vec4 uPh;
in vec4 vCol;in vec2 vUv;in float vFly;in float vPix;in float vWhich;in float vA;in float vFlash;in float vS;in float vHalf;in float vCell;in float vHolo;in float vAura;out vec4 o;
${COLS}
vec4 tx(vec2 uv){return mix(textureLod(uTexA,uv,0.),textureLod(uTexB,uv,0.),step(.5,vWhich));}
void main(){
  vec2 d=gl_PointCoord-.5;vec4 hm;
  vec2 fp=vec2(gl_FragCoord.x*uRes.x/uCan.x,(uCan.y-gl_FragCoord.y)*uRes.y/uCan.y);
  vec2 uvF=(fp-uBox.xy)/uBox.z;
  if(vS<=0.){
    vec2 dd=abs((floor(uvF/vCell)+.5)*vCell-vUv);
    hm=tx(uvF)*step(dd.x,vCell*.3)*step(dd.y,vCell*.3);
  }else{
    float m=step(abs(d.x),vHalf)*step(abs(d.y),vHalf);
    hm=tx(vUv+d*vPix)*mix(m,1.,vFly);
  }
  float lum=dot(hm.rgb,vec3(.3,.59,.11));
  float scan=.8+.2*sin(fp.y*2.1-uTime*34.);
  vec3 hc=mix(mix(PINK,CYAN,smoothstep(.98,.3,uvF.y)),vec3(1.),.26);
  vec3 holo=hc*(hm.a*.3+lum*1.1)*scan+hm.rgb*.2;
  hm.rgb=mix(hm.rgb,mix(holo,vec3(hm.a),uPh.w),vHolo);
  hm*=vA;hm.rgb+=vec3(.75,.95,1.)*vFlash*hm.a;
  float rr=length(d)*2.;float soft=smoothstep(1.,0.,rr);soft*=soft;float core=smoothstep(.5,.1,rr);
  float ad=vCol.a*(soft*.8+core*.55);
  vec4 fl=vec4((vCol.rgb+vec3(.6,.8,1.)*vFlash)*ad,ad*.1);
  o=mix(hm,fl,vFly);
  o.rgb+=hc*soft*(.07+.1*uPh.w)*vAura;
}`;
/* warp beam + hard light ring + pad flash on one fullscreen triangle (scissored to the beam column when there is no ring) */
const F_VS = '#version 300 es\nvoid main(){vec2 p=vec2(float((gl_VertexID<<1)&2),float(gl_VertexID&2));gl_Position=vec4(p*2.-1.,0.,1.);}';
const F_FS = `#version 300 es
precision highp float;
uniform vec2 uRes;uniform vec2 uCan;uniform vec3 uPad;uniform float uTime;uniform float uSpin;uniform float uBeam;uniform float uRing;uniform float uFlash;out vec4 o;
${COLS}
float hash(vec2 p){return fract(sin(dot(p,vec2(127.1,311.7)))*43758.5453);}
float vn(vec2 p){vec2 i=floor(p),f=fract(p);f=f*f*(3.-2.*f);return mix(mix(hash(i),hash(i+vec2(1.,0.)),f.x),mix(hash(i+vec2(0.,1.)),hash(i+vec2(1.,1.)),f.x),f.y);}
void main(){
  vec2 p=vec2(gl_FragCoord.x*uRes.x/uCan.x,(uCan.y-gl_FragCoord.y)*uRes.y/uCan.y);float S=uPad.z;
  float dx=p.x-uPad.x;float up=uPad.y-p.y;float h=clamp(up/(uPad.y+1.),0.,1.);
  vec3 col=vec3(0.);
  float w=S*.05*(1.+.22*sin(h*7.-uTime*2.4))*mix(1.5,.8,h);float x=dx/w;
  float tws=sin(h*24.-uSpin*1.6+x*2.2);
  float strands=.5+.5*sin(x*5.+tws*1.8);
  float n=vn(vec2(x*2.+tws*.5,up*.022-uSpin*1.2));
  float core=exp(-x*x*2.4);float halo=exp(-abs(x)*.85)*.2;
  float beam=(core*(.3+1.1*strands*n)+halo)*smoothstep(-.03*S,.05*S,up)*(1.-.75*smoothstep(.78,1.,h));
  beam*=mix(smoothstep(.62*S,.98*S,up),1.,smoothstep(.22,.5,uBeam));
  vec3 bc=mix(PINK,CYAN,smoothstep(.02,.75,h));
  col+=bc*beam*uBeam+vec3(1.)*core*core*strands*uBeam*uBeam*.26*smoothstep(0.,.05*S,up)*(1.-smoothstep(.7,1.,h));
  if(uRing>0.){
    vec2 e=vec2(dx,(p.y-uPad.y)/.26);float d=length(e)+.0001;
    float R=S*.16+pow(uRing,.62)*max(uRes.x,uRes.y)*1.05;
    float sc=length(vec2(e.x/d,e.y/d*.26));float dist=(d-R)*sc;
    float fade=pow(1.-uRing,1.6);
    float line=smoothstep(3.2,.6,abs(dist));
    float trail=exp(dist/(S*.11))*step(dist,0.)*.55;
    float lead=exp(-dist/(S*.012))*step(0.,dist)*.5;
    col+=(vec3(1.)*line*1.3+mix(CYAN,PINK,clamp(-dist/(S*.25),0.,1.))*(trail+lead))*fade;
  }
  float fd=length(vec2(dx,(p.y-uPad.y)*2.2))/S;
  col+=mix(CYAN,vec3(1.),.65)*(exp(-fd*fd*11.)+.24*exp(-fd*fd*2.))*uFlash;
  o=vec4(col,0.);
}`;

export function createGL(glc, box, view, onLost, onShaderError) {
  const gl = glc.getContext('webgl2', { alpha: true, premultipliedAlpha: true, antialias: false, depth: false, stencil: false, powerPreference: 'high-performance' });
  if (!gl) return null;
  const sh = (type, src) => { const s = gl.createShader(type); gl.shaderSource(s, src); gl.compileShader(s); if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) throw new Error(gl.getShaderInfoLog(s)); return s; };
  const prog = (vs, fs, names) => { const p = gl.createProgram(); gl.attachShader(p, sh(gl.VERTEX_SHADER, vs)); gl.attachShader(p, sh(gl.FRAGMENT_SHADER, fs)); gl.linkProgram(p);
    if (!gl.getProgramParameter(p, gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(p)); const u = {}; for (const n of names) u[n] = gl.getUniformLocation(p, n); return { p, u }; };
  let P, F;
  try {
    P = prog(P_VS, P_FS, ['uRes', 'uCan', 'uDpr', 'uBox', 'uAxis', 'uT', 'uTime', 'uSpin', 'uCell', 'uPh', 'uTexA', 'uTexB']);
    F = prog(F_VS, F_FS, ['uRes', 'uCan', 'uPad', 'uTime', 'uSpin', 'uBeam', 'uRing', 'uFlash']);
  } catch (e) { onShaderError(e); return null; }

  const seeds = new Float32Array(CFG.cap * 4); let st = 0x9e3779b9;       // deterministic seeds
  const rnd = () => { st |= 0; st = st + 0x6D2B79F5 | 0; let t = Math.imul(st ^ st >>> 15, 1 | st); t = t + Math.imul(t ^ t >>> 7, 61 | t) ^ t; return ((t ^ t >>> 14) >>> 0) / 4294967296; };
  for (let i = 0; i < seeds.length; i++) seeds[i] = rnd();
  const seedBuf = gl.createBuffer(); gl.bindBuffer(gl.ARRAY_BUFFER, seedBuf); gl.bufferData(gl.ARRAY_BUFFER, seeds, gl.STATIC_DRAW);
  const one = document.createElement('canvas'); one.width = one.height = 1;
  const EMPTY = { pos: new Float32Array(CFG.cap * 2), col: new Uint8Array(CFG.cap * 4), count: 0, cell: .004, canvas: one, id: null, key: null };
  const slot = () => { const s = { pos: gl.createBuffer(), col: gl.createBuffer(), tex: gl.createTexture(), count: 0, cell: .004, id: null, key: null };
    gl.bindBuffer(gl.ARRAY_BUFFER, s.pos); gl.bufferData(gl.ARRAY_BUFFER, CFG.cap * 8, gl.DYNAMIC_DRAW);
    gl.bindBuffer(gl.ARRAY_BUFFER, s.col); gl.bufferData(gl.ARRAY_BUFFER, CFG.cap * 4, gl.DYNAMIC_DRAW);
    gl.bindTexture(gl.TEXTURE_2D, s.tex); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array(4)); return s; };
  const slots = [slot(), slot()]; let front = 0, upMs = 0, lost = false;
  const upload = (s, d) => {
    if (s.key === d.key && d.key != null) return;
    gl.bindBuffer(gl.ARRAY_BUFFER, s.pos); gl.bufferSubData(gl.ARRAY_BUFFER, 0, d.pos);
    gl.bindBuffer(gl.ARRAY_BUFFER, s.col); gl.bufferSubData(gl.ARRAY_BUFFER, 0, d.col);
    gl.pixelStorei(gl.UNPACK_PREMULTIPLY_ALPHA_WEBGL, true);
    gl.bindTexture(gl.TEXTURE_2D, s.tex); gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, d.canvas);
    s.count = d.count; s.cell = d.cell; s.id = d.id; s.key = d.key;
  };
  const vaoP = gl.createVertexArray(), vaoF = gl.createVertexArray();
  const bindPair = () => { const a = slots[front], b = slots[1 - front]; gl.bindVertexArray(vaoP);
    gl.bindBuffer(gl.ARRAY_BUFFER, a.pos); gl.enableVertexAttribArray(0); gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 0, 0);
    gl.bindBuffer(gl.ARRAY_BUFFER, a.col); gl.enableVertexAttribArray(1); gl.vertexAttribPointer(1, 4, gl.UNSIGNED_BYTE, true, 0, 0);
    gl.bindBuffer(gl.ARRAY_BUFFER, b.pos); gl.enableVertexAttribArray(2); gl.vertexAttribPointer(2, 2, gl.FLOAT, false, 0, 0);
    gl.bindBuffer(gl.ARRAY_BUFFER, b.col); gl.enableVertexAttribArray(3); gl.vertexAttribPointer(3, 4, gl.UNSIGNED_BYTE, true, 0, 0);
    gl.bindBuffer(gl.ARRAY_BUFFER, seedBuf); gl.enableVertexAttribArray(4); gl.vertexAttribPointer(4, 4, gl.FLOAT, false, 0, 0);
    gl.bindVertexArray(null); };
  gl.disable(gl.DEPTH_TEST); gl.enable(gl.BLEND); gl.blendFunc(gl.ONE, gl.ONE_MINUS_SRC_ALPHA); gl.clearColor(0, 0, 0, 0);
  glc.addEventListener('webglcontextlost', e => { e.preventDefault(); lost = true; onLost(); });

  return {
    gl,
    get lost() { return lost; },
    ids: () => [slots[front].id, slots[1 - front].id],
    counts: () => [slots[front].count, slots[1 - front].count],
    uploadMs: () => upMs,
    setPair(dOut, dIn) { const t0 = performance.now(); upload(slots[front], dOut || EMPTY); upload(slots[1 - front], dIn); bindPair(); upMs = +(performance.now() - t0).toFixed(2); },
    swap() { front = 1 - front; },
    resize() { const w = Math.max(1, Math.round(view.w * view.dpr)), h = Math.max(1, Math.round(view.h * view.dpr)); if (glc.width !== w || glc.height !== h) { glc.width = w; glc.height = h; } },
    clear() { if (lost) return; gl.viewport(0, 0, glc.width, glc.height); gl.disable(gl.SCISSOR_TEST); gl.clear(gl.COLOR_BUFFER_BIT); },
    draw(s) {
      if (lost) return;
      const W = glc.width, H = glc.height, S = box.s, px = box.x + CFG.AX * S, py = box.y + CFG.PY * S, a = slots[front], b = slots[1 - front];
      gl.viewport(0, 0, W, H); gl.disable(gl.SCISSOR_TEST); gl.clear(gl.COLOR_BUFFER_BIT);
      gl.useProgram(F.p); gl.uniform2f(F.u.uRes, view.w, view.h); gl.uniform2f(F.u.uCan, W, H); gl.uniform3f(F.u.uPad, px, py, S);
      gl.uniform1f(F.u.uSpin, s.spin); gl.uniform1f(F.u.uTime, s.time); gl.uniform1f(F.u.uBeam, s.beam); gl.uniform1f(F.u.uRing, s.ring); gl.uniform1f(F.u.uFlash, s.flash);
      if (s.ring <= 0 && s.flash < .01) { const hw = S * .62; gl.enable(gl.SCISSOR_TEST); gl.scissor(Math.max(0, Math.floor((px - hw) * view.dpr)), 0, Math.ceil(hw * 2 * view.dpr), H); }
      gl.bindVertexArray(vaoF); gl.drawArrays(gl.TRIANGLES, 0, 3); gl.disable(gl.SCISSOR_TEST);
      if (s.t < 1) {
        gl.useProgram(P.p); gl.uniform2f(P.u.uRes, view.w, view.h); gl.uniform2f(P.u.uCan, W, H); gl.uniform1f(P.u.uSpin, s.spin); gl.uniform1f(P.u.uDpr, W / view.w);
        gl.uniform3f(P.u.uBox, box.x, box.y, S); gl.uniform2f(P.u.uAxis, CFG.AX, CFG.PY); gl.uniform1f(P.u.uT, s.t); gl.uniform1f(P.u.uTime, s.time);
        gl.uniform2f(P.u.uCell, a.cell, b.cell); gl.uniform4f(P.u.uPh, PH.in0, PH.x0, s.holo, s.white);
        gl.activeTexture(gl.TEXTURE0); gl.bindTexture(gl.TEXTURE_2D, a.tex); gl.uniform1i(P.u.uTexA, 0);
        gl.activeTexture(gl.TEXTURE1); gl.bindTexture(gl.TEXTURE_2D, b.tex); gl.uniform1i(P.u.uTexB, 1);
        gl.bindVertexArray(vaoP); gl.drawArrays(gl.POINTS, 0, Math.max(a.count, b.count));
      }
      gl.bindVertexArray(null);
    },
  };
}

/* everything the shaders need is a pure function of the teleport clock (ms) */
const sstep = (a, b, x) => { const t = clamp((x - a) / (b - a)); return t * t * (3 - 2 * t); };
const gauss = (t, c, w) => Math.exp(-(((t - c) / w) ** 2));
export const GS = { t: 0, time: 0, spin: 0, beam: 0, ring: 0, flash: 0, holo: .9, white: 0 };
export function glState(t, from = 0) {
  const sec = t / 1000, r0 = GLT.ring;
  GS.t = clamp(t / PH.dur); GS.time = sec;
  GS.spin = (t < r0 ? sec : 2 * r0 / 1000 - sec) * 6.2;                       // the helix unwinds once the signal turns round
  GS.beam = 1.1 * sstep(from, from + 170, t) * (1 - sstep(GLT.tb - 60, GLT.tb + 170, t));
  GS.ring = t > r0 && t < r0 + 620 ? (t - r0) / 620 : 0;
  GS.flash = (from ? 0 : .25 * gauss(t, 30, 45)) + .9 * gauss(t, r0 + 25, 60) + .8 * gauss(t, GLT.tb + 15, 60);
  GS.white = gauss(Math.min(t, GLT.tb + 10), GLT.tb + 10, 60);
  return GS;
}
