/* Site v2 transaction loader, concept A "The Transtator": every word on screen (storyworld: Transtator / Spark, Meta
 * Highway, portholes). t = overlay headline, s = overlay line, w = background word, c = toast headline, cs = toast line. */
export const KICKER = 'The Transtator';
export const STEPS = ['Signed', 'Submitted', 'Finalized', 'Executed', 'Sealed'];
export const STEP_LORE = ['Boarding', 'Transtated', 'Meta Highway', 'Exit porthole', 'Arrived'];

export const COPY = {
    sign_wallet: { t: 'Check your wallet', s: 'Approve the trip. The Transtator doesn’t leave without a signature.', w: 'Boarding', cs: 'The pod is waiting for your signature.' },
    sign_passkey: { t: 'Confirm with your passkey', s: 'Face or fingerprint, no popup. The pod is already humming.', w: 'Boarding', c: 'Confirm with passkey', cs: 'Face or fingerprint. No popup.' },
    sign_work: { t: 'Preparing', s: 'Warming up the pod. Nothing to sign yet.', w: 'Stand by', cs: 'Warming up the pod.' },
    pending: { t: 'Transtating', s: 'You are now a swirling mass of molecules. Regulation size.', w: 'Spark', cs: 'Now a swirling mass of molecules.' },
    finalized: { t: 'Meta-leaping', s: 'On the Meta Highway. Third junction, left of Chalab Ku.', w: 'Meta leap', cs: 'On the Meta Highway.' },
    executed: { t: 'Exit porthole ahead', s: 'Checking it is wider than a toe.', w: 'Porthole', c: 'Porthole ahead', cs: 'Checking it is wider than a toe.' },
    sealed: { t: 'Sealed', s: 'Arrived in one piece. Every molecule accounted for.', w: 'Arrived', cs: 'Arrived in one piece.' },
    error: { t: 'Porthole closed', s: 'The trip didn’t go through and no changes were made. You are back at A, not stranded in Σ.', w: 'Returned', c: 'Trip failed', cs: 'No changes were made.' },
    declined: { t: 'Trip cancelled', s: 'No signature, no leap. Nothing was sent.', w: 'Stayed', cs: 'No signature, no leap.' },
    notice: { t: 'Not so fast', s: 'The Transtator stays on the pad for now.', w: 'Hold', cs: 'The pod stays on the pad.' },
};

export const LORE = [
    'Portholes stay open from seconds to years. This one is taking its time.',
    'Without a Transtator you would arrive in the wrong place at the wrong time.',
    'A 0.5 Flop Pindrol and a 16 Flop Mooglot fit in the same sphere.',
    'The Meta Highway reroutes itself constantly. The chain does not.',
    'Please keep all molecules inside the sphere.',
    'Early pioneers leapt without a Transtator. Nobody talks about them.',
];

export const NOTE = {
    sign: ['No popup?', 'Look for a blocked pop-up, or a wallet window hiding behind this one.'],
    wait: ['Still going', 'Taking longer than usual. Your transaction is safe and still on its way.'],
};
export const NO_POPUP = 'No popup? Look for a blocked pop-up or a hidden wallet window.';

/** Plain sentences for screen readers (role=status, polite; failures go to role=alert). */
export const SR = {
    sign_wallet: 'Check your wallet to approve the transaction.',
    sign_passkey: 'Confirm with your passkey to continue.',
    sign_work: 'Preparing. Please wait.',
    pending: 'Transaction submitted. Waiting for the Flow network.',
    finalized: 'Transaction finalized. Waiting for execution.',
    executed: 'Transaction executed. Waiting for the seal.',
    sealed: 'Transaction sealed. All done.',
    error: 'Transaction failed. No changes were made.',
    declined: 'Transaction cancelled. Nothing was sent.',
    notice: 'Heads up.',
    long: 'Still working. This is taking longer than usual.',
};

/** Step line of the toast: the last real status. */
export const RAIL = {
    sign_wallet: 'Awaiting signature', sign_passkey: 'Awaiting passkey', sign_work: 'Stand by',
    pending: 'Submitted', finalized: 'Finalized', executed: 'Executed', sealed: 'Sealed',
    error: 'Failed', declined: 'Cancelled', notice: '',
};

/** Which block of copy a snapshot of the machine reads. */
export function copyKey(s) {
    if (s.state === 'sign') { return 'sign_' + (s.kind || 'wallet'); }
    if (s.state === 'error') { return s.declined ? 'declined' : s.notice ? 'notice' : 'error'; }
    return s.state;
}
