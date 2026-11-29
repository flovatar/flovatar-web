<?php

namespace App\Services\Crm;

use App\Models\Crm\Campaign;

/**
 * Deliverability safety breaker: once a campaign has min_sends emails accepted by the provider, it is paused when the
 * hard-bounce rate or the complaint rate exceeds the configured limits (defaults 4 % / 0.1 %). Protects the sending
 * domain's reputation (it also carries transactional mail).
 */
class SafetyBreaker
{
    /** Reason to pause, or null when the campaign may continue. */
    public function check(Campaign $campaign): ?string
    {
        if (! $campaign->breaker_enabled) {
            return null;
        }
        $s = $campaign->stats(fresh: true);
        $accepted = $s['accepted'];
        if ($accepted < max(1, (int) config('crm.breaker.min_sends', 100))) {
            return null;
        }
        $bounce = $s['bounced'] / $accepted;
        $complaint = $s['complained'] / $accepted;
        if ($bounce > (float) config('crm.breaker.bounce_rate', 0.04)) {
            return sprintf('Safety breaker: bounce rate %.1f%% (%d of %d) is above %.1f%%.', $bounce * 100, $s['bounced'], $accepted, config('crm.breaker.bounce_rate') * 100);
        }
        if ($complaint > (float) config('crm.breaker.complaint_rate', 0.001)) {
            return sprintf('Safety breaker: complaint rate %.2f%% (%d of %d) is above %.2f%%.', $complaint * 100, $s['complained'], $accepted, config('crm.breaker.complaint_rate') * 100);
        }

        return null;
    }
}
