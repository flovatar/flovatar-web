{{-- v2 homepage: closing line (the mockup's footer opener; the site footer itself follows from the layout). --}}
<section class="hv-outro" id="hv-outro">
    <div class="hv-wrap">
        <p class="hv-outro__line"><span>Your creativity</span><span class="hv-o">powers the</span><span>Megaverse. <i class="hv-p">Again.</i></span></p>
        <div class="hv-outro__cta">
@if($hvPortal ?? false)
            <a class="hv-btn" href="/portal" data-portal-cta="outro">Open the Portal</a>
@else
            <a class="hv-btn" href="{{ route('builder') }}">Create your Flovatar</a>
@endif
            <a class="hv-btn hv-btn--ghost" href="#hv-hero">Back to the stage<svg class="hv-ico"><use href="#hv-i-up"/></svg></a>
        </div>
    </div>
</section>
