{{-- Lists/cards (showroom, collection): the Portal lock addresses for the "On Solana" badge (App\Support\PortalLocks). --}}
<script>window.portalLocks = @json(\App\Support\PortalLocks::addresses()); window.isPortalLocked = function (a) { return !!a && window.portalLocks.indexOf(String(a).toLowerCase()) !== -1; };</script>
