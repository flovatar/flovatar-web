<x-guest-layout>
{{-- Avatar overlay tool (PFP_TOOL_MODE, App\Support\Takeover). Static shell: no user data, no DB. Texts + overlay image come
     from the runtime config (/api/v2/takeover); /fx/j.js composes the PNGs in the browser. --}}
<style>
.pfp-tool{padding:40px 0 80px;color:#fff}
.pfp-tool .container{max-width:1080px}
.pfp-hero h1{font-family:'Staatliches','Arial Narrow',sans-serif;font-size:48px;letter-spacing:.04em;margin:0 0 8px;color:#23EDFC;text-shadow:2px 0 #EF2AC1}
.pfp-hero p{max-width:62ch;color:#e9e6ff;margin:0 0 22px;font-size:17px}
.pfp-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.1fr);gap:28px;align-items:start}
.pfp-panel{background:#212741;border:2px solid #000;border-radius:16px;padding:20px;box-shadow:0 8px 0 rgba(0,0,0,.35)}
.pfp-form label{display:block;font-weight:700;margin-bottom:6px}
.pfp-row{display:flex;gap:10px}
.pfp-row input{flex:1 1 auto;min-width:0;background:#fff;color:#1A1E2D;border:2px solid #000;border-radius:10px;padding:10px 12px;font-size:18px}
.pfp-go{flex:0 0 auto;background:#EF2AC1;color:#fff;border:2px solid #000;border-radius:10px;padding:10px 16px;font:400 20px/1 'Staatliches','Arial Narrow',sans-serif;letter-spacing:.04em;cursor:pointer;box-shadow:0 4px 0 rgba(0,0,0,.35)}
.pfp-go:hover{filter:brightness(1.08)}
.pfp-status{min-height:22px;margin:10px 0 0;color:#9DA4C7}
.pfp-status.err{color:#F84F64}
.pfp-mine{margin-top:16px}
.pfp-mine p{margin:0 0 6px;color:#9DA4C7;font-size:14px}
.pfp-chip{background:#343B5A;color:#fff;border:1px solid rgba(255,255,255,.25);border-radius:999px;padding:4px 10px;margin:0 6px 6px 0;font-size:14px;cursor:pointer}
.pfp-chip:hover{border-color:#23EDFC}
.pfp-dl{display:flex;flex-wrap:wrap;gap:10px;margin-top:16px}
.pfp-dl button{background:#FFEE50;color:#1A1E2D;border:2px solid #000;border-radius:10px;padding:10px 14px;font-weight:700;cursor:pointer}
.pfp-dl button:disabled{opacity:.45;cursor:not-allowed}
.pfp-note{margin-top:12px;font-size:13px;color:#FCEB4F}
.pfp-preview canvas{width:100%;height:auto;aspect-ratio:1/1;border-radius:16px;border:2px solid #000;background:#180830;display:block}
@media (max-width:760px){.pfp-grid{grid-template-columns:1fr}.pfp-hero h1{font-size:36px}}
</style>
<section class="pfp-tool" data-pfp-tool data-config="{{ config('takeover.config_url', '/api/v2/takeover') }}">
    <div class="container">
        <header class="pfp-hero">
            <h1 data-title>Flovatar</h1>
            <p data-intro></p>
        </header>
        <div class="pfp-grid">
            <div class="pfp-panel">
                <form class="pfp-form" novalidate>
                    <label for="pfp-id">Flovatar #</label>
                    <div class="pfp-row">
                        <input id="pfp-id" name="id" type="text" inputmode="numeric" autocomplete="off" placeholder="3" maxlength="7">
                        <button type="submit" class="pfp-go">Show</button>
                    </div>
                    <p class="pfp-status" data-status role="status" aria-live="polite"></p>
                </form>
                <div class="pfp-mine" data-mine hidden>
                    <p>Your Flovatars</p>
                    <div data-mine-list></div>
                </div>
                <div class="pfp-dl">
                    <button type="button" data-dl="square" disabled>PNG 1080×1080</button>
                    <button type="button" data-dl="portrait" disabled>PNG 1080×1350</button>
                </div>
                <p class="pfp-note" data-placeholder hidden>Preview overlay (placeholder)</p>
            </div>
            <div class="pfp-preview">
                <canvas width="1080" height="1080" aria-label="Preview"></canvas>
            </div>
        </div>
    </div>
</section>
<script src="/fx/j.js?id={{ \App\Support\Stealth::assetVersion('j.js') }}" defer></script>
</x-guest-layout>
