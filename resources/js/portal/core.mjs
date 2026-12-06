/**
 * The Portal (one-way Flow -> Solana migration page): pure helpers, no DOM, no wallet. Unit tests: tests/js/portal.test.mjs.
 * Spec of the service API these helpers read: docs/PORTAL.md.
 */

export const MAX_ITEMS = 20;

const B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
const B58_MAP = (() => { const m = {}; for (let i = 0; i < B58.length; i++) { m[B58[i]] = i; } return m; })();

/** Base58 (Bitcoin alphabet) -> bytes, or null when a character is not base58. */
export function b58decode(str) {
    const s = String(str || '');
    if (!s) { return null; }
    const bytes = [0];
    for (let i = 0; i < s.length; i++) {
        const v = B58_MAP[s[i]];
        if (v === undefined) { return null; }
        let carry = v;
        for (let j = 0; j < bytes.length; j++) {
            carry += bytes[j] * 58;
            bytes[j] = carry & 0xff;
            carry >>= 8;
        }
        while (carry > 0) { bytes.push(carry & 0xff); carry >>= 8; }
    }
    let zeros = 0;
    while (zeros < s.length && s[zeros] === '1') { zeros++; }
    while (bytes.length > 1 && bytes[bytes.length - 1] === 0) { bytes.pop(); }
    if (bytes.length === 1 && bytes[0] === 0) { bytes.pop(); }
    const out = new Uint8Array(zeros + bytes.length);
    for (let i = 0; i < bytes.length; i++) { out[zeros + i] = bytes[bytes.length - 1 - i]; }
    return out;
}

export function b58encode(bytes) {
    const src = Array.from(bytes || []);
    let zeros = 0;
    while (zeros < src.length && src[zeros] === 0) { zeros++; }
    const digits = [];
    for (let i = zeros; i < src.length; i++) {
        let carry = src[i];
        for (let j = 0; j < digits.length; j++) {
            carry += digits[j] << 8;
            digits[j] = carry % 58;
            carry = (carry / 58) | 0;
        }
        while (carry > 0) { digits.push(carry % 58); carry = (carry / 58) | 0; }
    }
    let out = '1'.repeat(zeros);
    for (let i = digits.length - 1; i >= 0; i--) { out += B58[digits[i]]; }
    return out;
}

/** A Solana wallet address: base58, 32 to 44 characters, exactly 32 bytes. */
export function isSolanaAddress(str) {
    const s = String(str || '').trim();
    if (s.length < 32 || s.length > 44) { return false; }
    const bytes = b58decode(s);
    return !!bytes && bytes.length === 32;
}

/** Why a pasted address is not usable ('' when it is fine). Plain words, shown under the field. */
export function solanaAddressProblem(str) {
    const s = String(str || '').trim();
    if (!s) { return 'Paste your Solana wallet address first.'; }
    if (/^0x[0-9a-fA-F]+$/.test(s)) { return 'That looks like a Flow or Ethereum address. A Solana address has no 0x at the start.'; }
    if (/\.sol$/i.test(s)) { return 'Names like .sol are not supported here. Paste the full wallet address.'; }
    if (b58decode(s) === null) { return 'That address has characters a Solana address never uses. Copy it again from your wallet.'; }
    if (!isSolanaAddress(s)) { return 'That address is not the right length. Copy it again from your wallet.'; }
    return '';
}

export function isFlowAddress(str) {
    return /^0x[0-9a-f]{16}$/.test(String(str || '').toLowerCase());
}

export function isTxId(str) {
    return /^[0-9a-f]{64}$/.test(String(str || '').toLowerCase());
}

export function shortAddr(addr, head = 4, tail = 4) {
    const s = String(addr || '');
    return s.length <= head + tail + 1 ? s : s.slice(0, head) + '…' + s.slice(-tail);
}

// ---- FLOW amounts (UFix64: 8 decimals), integer math only

const UNIT = 100000000n;

/** '0.1' | 0.1 | '1' -> BigInt of 1e-8 units (null when it is not a plain non-negative decimal). */
export function toUnits(value) {
    let s = typeof value === 'number' ? value.toFixed(8) : String(value === null || value === undefined ? '' : value).trim();
    if (!/^\d+(\.\d+)?$/.test(s)) { return null; }
    const [int, frac = ''] = s.split('.');
    return BigInt(int) * UNIT + BigInt((frac + '00000000').slice(0, 8));
}

/** BigInt units -> UFix64 argument string ('0.20000000'). */
export function toUFix64(units) {
    const u = BigInt(units);
    const frac = (u % UNIT).toString().padStart(8, '0');
    return (u / UNIT).toString() + '.' + frac;
}

/** UFix64 string / units -> short human amount ('0.2', '1', '0.05'). */
export function fmtFlow(value) {
    const u = typeof value === 'bigint' ? value : toUnits(value);
    if (u === null) { return '0'; }
    const s = toUFix64(u).replace(/0+$/, '').replace(/\.$/, '');
    return s === '' ? '0' : s;
}

// ---- SOL amounts (lamports, 9 decimals)

export const LAMPORTS_PER_SOL = 1000000000;
/**
 * What the paying account must hold on top of the deposit: its own transaction fee (5,000 lamports) and the minimum
 * every Solana account keeps (890,880 lamports): Solana refuses a payment that would leave the payer below it. The
 * portal service's test-SOL faucet uses the same margin.
 */
export const SOL_TX_MARGIN = 900000;

/** Lamports -> short SOL amount, never rounded DOWN (a holder must not be told less than they pay): 4 to 6 decimals. */
export function fmtSol(lamports) {
    const l = Math.max(0, Math.round(Number(lamports) || 0));
    if (l === 0) { return '0'; }
    const digits = l < 100000 ? 6 : (l < 10000000 ? 5 : 4);
    const unit = Math.pow(10, 9 - digits);
    const up = Math.ceil(l / unit);
    const s = String(up).padStart(digits + 1, '0');
    const out = s.slice(0, s.length - digits) + '.' + s.slice(s.length - digits);
    return out.replace(/0+$/, '').replace(/\.$/, '');
}

/** Does `balance` cover the deposit plus the wallet's own transaction fee? */
export function solShortfall(balance, lamports) {
    const need = Math.round(Number(lamports) || 0) + SOL_TX_MARGIN;
    const have = Math.round(Number(balance) || 0);
    return have >= need ? 0 : need - have;
}

// ---- items

/** Service item kind (1 | 2 | 'flovatar' | 'flobit' | ...) -> 'flovatar' | 'flobit'. */
export function kindOf(kind) {
    const k = String(kind).toLowerCase();
    if (k === '1' || k === 'flovatar') { return 'flovatar'; }
    return 'flobit';
}

export const SLOTS = [
    {key: 'accessoryId', label: 'Accessory'},
    {key: 'hatId', label: 'Hat'},
    {key: 'eyeglassesId', label: 'Eyeglasses'},
    {key: 'backgroundId', label: 'Background'},
];

const RARITY = ['common', 'rare', 'epic', 'legendary'];

/** One Flovatar of the chain read (Flovatar.FlovatarData) -> the card the page shows. */
export function flovatarCard(f, imageBase = '') {
    const id = String(f.id);
    const equipped = [];
    SLOTS.forEach((slot, index) => {
        const tpl = f[slot.key];
        if (tpl !== null && tpl !== undefined && tpl !== '') {
            equipped.push({slot: slot.label, index, templateId: String(tpl), image: imageBase + '/api/image/template/' + tpl});
        }
    });
    const m = f.metadata || {};
    let rarity = 'common';
    if (Number(m.legendaryCount) > 0) { rarity = 'legendary'; } else if (Number(m.epicCount) > 0) { rarity = 'epic'; } else if (Number(m.rareCount) > 0) { rarity = 'rare'; }
    const name = String(f.name || '').trim();
    return {kind: 'flovatar', id, name: name || 'Flovatar #' + id, named: !!name, image: imageBase + '/api/image/' + id, equipped, rarity};
}

/** One loose Flobit of the chain read (FlovatarComponent.ComponentData) -> the card the page shows. */
export function flobitCard(c, imageBase = '') {
    const id = String(c.id);
    const rarity = RARITY.indexOf(String(c.rarity || '').toLowerCase()) >= 0 ? String(c.rarity).toLowerCase() : 'common';
    const category = String(c.category || '').replace(/([a-z])([A-Z])/g, '$1 $2');
    return {
        kind: 'flobit', id, templateId: String(c.templateId), name: String(c.name || '').trim() || 'Flobit #' + id,
        category: category ? category.charAt(0).toUpperCase() + category.slice(1) : 'Flobit', rarity,
        image: imageBase + '/api/image/template/' + c.templateId,
    };
}

const byNumericId = (a, b) => {
    const x = BigInt(a.id), y = BigInt(b.id);
    return x < y ? -1 : (x > y ? 1 : 0);
};

export function sortCards(cards) {
    return cards.slice().sort(byNumericId);
}

/**
 * What one crossing carries: the transaction arguments + what the page shows.
 * `count` = signed items (Flovatars + loose Flobits): the 20-per-crossing limit uses it. Equipped Flobits travel
 * inside their Flovatar: not counted, not signed, but each becomes its own item on Solana (`total`).
 */
export function planCrossing(flovatars, flobits, picked) {
    const pf = new Set((picked && picked.flovatars || []).map(String));
    const pb = new Set((picked && picked.flobits || []).map(String));
    const fl = sortCards(flovatars.filter((f) => pf.has(f.id)));
    const fb = sortCards(flobits.filter((b) => pb.has(b.id)));
    const riders = fl.reduce((n, f) => n + f.equipped.length, 0);
    return {
        flovatars: fl, flobits: fb,
        flovatarIds: fl.map((f) => f.id), flobitIds: fb.map((b) => b.id),
        count: fl.length + fb.length, riders, total: fl.length + fb.length + riders,
    };
}

/** Synthetic id of an equipped Flobit whose Flow id is not known (PORTAL-SPEC §1): 2^62 + flovatarId * 64 + slot. */
export function syntheticFlobitId(flovatarId, slotIndex) {
    return ((1n << 62n) + BigInt(flovatarId) * 64n + BigInt(slotIndex)).toString();
}

// ---- service answers

// Life of a crossing (docs/PORTAL.md): quoted (price known) -> funded (SOL deposit verified) -> [Flow transaction:
// waiting_seal while it is pending] -> minting -> refunding -> done. Side tracks: awaiting_payment (items locked on Flow,
// deposit missing: pay to complete), expired (paid, never sent within the time limit: refunded), needs_review (the
// transaction does not match the quote, or an item failed 3 times: a human looks at it), failed (a Flow tx that does
// not verify). `verifying` is accepted for older answers.
export const JOB_STATES = ['quoted', 'funded', 'waiting_seal', 'verifying', 'minting', 'refunding', 'done', 'awaiting_payment', 'expired', 'needs_review', 'failed'];

const num = (v) => (v === null || v === undefined || v === '' || isNaN(Number(v)) ? null : Number(v));

/** GET /job/:id answer -> the same job with safe defaults (items always an array, amounts numbers or null). */
export function normalizeJob(raw, id) {
    const job = raw && typeof raw === 'object' ? raw : {};
    const items = (Array.isArray(job.items) ? job.items : []).map((it, i) => {
        const kind = kindOf(it.kind);
        const flowId = String(it.flowId);
        return {
            key: kind + ':' + flowId + ':' + i, kind, flowId,
            name: it.name || (kind === 'flovatar' ? 'Flovatar #' + flowId : (it.slot ? String(it.slot).charAt(0).toUpperCase() + String(it.slot).slice(1) : 'Flobit')),
            image: it.image || '',
            equippedIn: it.equippedIn === null || it.equippedIn === undefined ? null : String(it.equippedIn),
            status: ['queued', 'minting', 'done', 'failed'].indexOf(it.status) >= 0 ? it.status : 'queued',
            asset: it.asset || '', sig: it.sig || '', error: it.error || '',
        };
    });
    const pay = job.pay && typeof job.pay === 'object' ? job.pay : {};
    return {
        id: String(job.job || job.id || id || ''),
        state: JOB_STATES.indexOf(job.state) >= 0 ? job.state : 'minting',
        txId: job.txId || '',
        sender: job.sender || '', solanaAddress: job.solanaAddress || '', error: job.error || '', review: job.review || '', items,
        // money (lamports): what was asked, paid, used and sent back
        lamports: num(pay.lamports !== undefined ? pay.lamports : job.lamports),
        deposited: num(job.deposited), depositSig: job.depositSig || '', spent: num(job.spent), refund: num(job.refund), refundSig: job.refundSig || '',
        // `pay` is present while a deposit is still possible (quoted / awaiting_payment)
        reference: pay.reference || '', relayer: pay.relayer || '',
    };
}

/** Is the Flow side of this job done (items locked), so the page belongs on the arrival step? */
export function isLocked(state) {
    return ['awaiting_payment', 'waiting_seal', 'verifying', 'minting', 'refunding', 'done', 'needs_review', 'failed'].indexOf(state) >= 0;
}

export function jobProgress(job) {
    const items = job && job.items || [];
    const done = items.filter((i) => i.status === 'done').length;
    const failed = items.filter((i) => i.status === 'failed').length;
    return {total: items.length, done, failed, percent: items.length ? Math.round((done / items.length) * 100) : 0};
}

/** Solana Explorer link of a minted item. */
export function explorerUrl(solana, address) {
    const s = solana || {};
    const cluster = String(s.cluster || 'devnet');
    const base = String(s.explorer || 'https://explorer.solana.com');
    if (base.indexOf('{address}') >= 0) { return base.replace('{address}', address); }
    const u = base.replace(/\/+$/, '').replace(/\?.*$/, '') + '/address/' + address;
    return /^mainnet/.test(cluster) ? u : u + '?cluster=' + encodeURIComponent(cluster);
}

/** Solana Explorer link of a transaction (deposit, refund). */
export function explorerTxUrl(solana, signature) {
    const s = solana || {};
    const cluster = String(s.cluster || 'devnet');
    const base = String(s.explorer || 'https://explorer.solana.com').replace('{address}', '').replace(/\/address\/?$/, '');
    const u = base.replace(/\/+$/, '').replace(/\?.*$/, '') + '/tx/' + signature;
    return /^mainnet/.test(cluster) ? u : u + '?cluster=' + encodeURIComponent(cluster);
}

/** Two history answers (by Flow address, by Solana address) -> one list, newest first, one row per crossing. */
export function mergeHistory(...lists) {
    const seen = new Map();
    lists.forEach((list) => (Array.isArray(list) ? list : []).forEach((row) => {
        if (row && row.job && !seen.has(String(row.job))) {
            seen.set(String(row.job), {job: String(row.job), txId: row.txId || '', state: row.state || 'minting', created: row.created || null, count: Number(row.count) || 0});
        }
    }));
    const time = (r) => { const t = typeof r.created === 'number' ? (r.created < 1e12 ? r.created * 1000 : r.created) : Date.parse(r.created || ''); return isNaN(t) ? 0 : t; };
    return Array.from(seen.values()).map((r) => ({...r, time: time(r)})).sort((a, b) => b.time - a.time);
}

export const STATE_LABEL = {
    quoted: 'Not started',
    funded: 'Paid, not sent yet',
    awaiting_payment: 'Waiting for payment',
    waiting_seal: 'Entering the portal',
    verifying: 'Checking the crossing',
    minting: 'Arriving on Solana',
    refunding: 'Arriving on Solana',
    done: 'Arrived',
    expired: 'Expired and refunded',
    needs_review: 'Being checked',
    failed: 'Did not cross',
};

/** POST /quote refusal (error code of the service) -> a short sentence. */
export function quoteErrorMessage(error) {
    const code = String((error && error.message) || '');
    if (/not_owned/.test(code)) { return 'One of these items is no longer in your Flow wallet. Go back to step 2 and pick again.'; }
    if (/bad_item_count/.test(code)) { return 'That is too many (or too few) items for one crossing. Go back to step 2 and pick again.'; }
    if (/duplicate_ids/.test(code)) { return 'An item was picked twice. Go back to step 2 and pick again.'; }
    return 'The portal could not price this crossing right now.';
}

/** A wallet / FCL error -> a short sentence. */
export function txErrorMessage(error) {
    const raw = String((error && (error.message || error.errorMessage)) || error || '');
    if (/declin|reject|cancel|denied|closed|halted/i.test(raw)) { return 'You cancelled in your wallet. Nothing moved.'; }
    if (/storage|capacity/i.test(raw)) { return 'Your Flow wallet needs a little more FLOW to pay for this transaction. Nothing moved.'; }
        if (/Could not borrow|missing|nil/i.test(raw)) { return 'One of the items is no longer in your wallet. Refresh your items and try again. Nothing moved.'; }
    return 'The transaction did not go through. Nothing moved.';
}

/** Loose email check (the provider does the real one). */
export function isEmail(str) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(String(str || '').trim());
}

/**
 * An error of the Face ID account (Privy sign-in) -> a short sentence.
 * @param stage email | code | passkey | signin | wallet | load
 */
export function faceErrorMessage(error, stage) {
    const raw = String((error && (error.message || error.name)) || error || '');
    const name = String((error && error.name) || '');
    if (stage === 'load' || /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module|SDK init/i.test(raw)) {
        return 'Face ID sign-in could not load. Check your connection and try again, or use a Solana wallet.';
    }
    if (/origin|app ?id|invalid app|not allowed for this app/i.test(raw) && !/NotAllowedError/.test(name + raw)) {
        return 'Face ID sign-in is not set up for this site yet. Use a Solana wallet for now.';
    }
    if (/too many|too_many|rate.?limit|429/i.test(raw)) { return 'Too many tries. Wait a minute, then try again.'; }
    if (/NotAllowedError|timed out or was not allowed|not allowed|cancel|abort|closed/i.test(name + ' ' + raw)) {
        return stage === 'signin'
            ? 'No passkey was used. If you have not created your account on this device yet, start with your email.'
            : 'The Face ID prompt was closed. Try again when you are ready.';
    }
    if (stage === 'code' && /invalid|incorrect|wrong|expired|credential|code/i.test(raw)) { return 'That code is not right, or it expired. Check the email and try again.'; }
    if (/timed out|network|fetch/i.test(raw)) { return 'That took too long. Check your connection and try again.'; }
    return {
        email: 'We could not send the code. Check your email address and try again.',
        code: 'We could not check the code. Try again.',
        passkey: 'Face ID could not be saved on this device. Try again.',
        signin: 'We could not sign you in with Face ID here. If you created your account on another device, start with your email.',
        wallet: 'We could not open your Solana account. Try again.',
    }[stage] || 'Something went wrong. Try again.';
}

/** POST /faucet refusal (error code of the service) -> a short sentence. */
export function faucetErrorMessage(error) {
    const code = String((error && error.message) || '');
    if (/already_served/.test(code)) { return 'This account already got test SOL in the last 24 hours. Get more from faucet.solana.com (paste your account address there), then check again.'; }
    if (/daily_limit/.test(code)) { return 'The test SOL for today has all been handed out. Get some from faucet.solana.com (paste your account address there), then check again.'; }
    if (/faucet_empty|faucet_disabled/.test(code)) { return 'The test SOL tap is empty right now. Get some from faucet.solana.com (paste your account address there), then check again.'; }
    if (/job_not_payable|unknown job/.test(code)) { return 'This price is no longer valid. Go back to step 2 and continue again.'; }
    if (/rate limited/.test(code)) { return 'Too many tries. Wait a minute, then try again.'; }
    return 'The test SOL could not be sent right now. Try again in a moment.';
}

/** A Solana wallet error (connect / pay) -> a short sentence. */
export function solErrorMessage(error, walletName = 'your wallet') {
    const raw = String((error && error.message) || error || '');
    if ((error && error.code === 4001) || /reject|cancel|denied|declin|closed/i.test(raw)) { return 'You cancelled in ' + walletName + '. Nothing was paid.'; }
    if (/insufficient|not enough|0x1\b/i.test(raw)) { return 'Not enough SOL in ' + walletName + '. Nothing was paid.'; }
    if (/blockhash|expired/i.test(raw)) { return 'The payment took too long and expired. Nothing was paid. Try again.'; }
    return 'The payment did not go through. Nothing was paid.';
}
