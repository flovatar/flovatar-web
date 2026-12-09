@if(! \App\Support\SiteV2::active())
{{-- Site v2: this band is part of the v2 footer (partials/v2/footer.blade.php) --}}
<div class="powered-by">
    <div class="container">
        <h2><img src="/images/text-powered-by.svg" width="157" alt="powered by"></h2>
        <ul class="company-list">
            <li>
                <a href="https://flow.com" target="_blank" class="max-w-200 mx-auto sm:max-w-none">
                    <img src="/images/logo-flow.svg" width="131" alt="flow">
                </a>
            </li>
            <li>
                <a href="https://www.ecdao.org" target="_blank" class="max-w-200 mx-auto sm:max-w-none">
                    <img src="/images/logo-emerald-city.svg" width="110" alt="flow">
                </a>
            </li>
            <li>
                <a href="https://find.xyz" target="_blank" class="max-w-200 mx-auto sm:max-w-none">
                    <img src="/images/logo-find.svg" width="75" alt="flow">
                </a>
            </li>
        </ul>
    </div>
</div>
@endif
