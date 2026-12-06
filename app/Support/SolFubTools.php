<?php

namespace App\Support;

use App\Models\SolFubDraft;
use App\Models\SolFubToolGrant;

/**
 * Draft-tool access for the design assistant (Desiglicious) on the Solana FUB host (docs/SOLFUB-GRANTS.md).
 *
 * Two credentials on every tool call:
 *  - FUB_TOOL_TOKEN (config fub.tool_token, >= 32 chars, never equal to SOLANA_FUB_OPERATOR_TOKEN): server-to-server bearer.
 *  - X-Fub-Grant: a per-draft secret the signed-in draft OWNER minted. 32 random bytes; only its sha256 is stored. It names
 *    exactly one draft and the exact (case-sensitive) wallet that minted it; it expires, and revoke/refresh kill it at once.
 *
 * Only on devnet and only on SOLANA_FUB_HOST. The tools reach the SolDraftEditor and nothing else: no operator, commit,
 * publish, mint or spend.
 */
class SolFubTools
{
    public const GRANT_TTL = 43200; // 12 h

    public const PREFIX = 'sfg1_';

    public const GRANT_PATTERN = '/^sfg1_[A-Za-z0-9_-]{43}$/';

    /** Tool routes + grant minting exist only when this holds. */
    public static function enabled(): bool
    {
        return SolFub::active() && config('solfub.cluster') === 'devnet' && self::serverToken() !== null;
    }

    /** The configured server token, or null when missing, short or shared with the operator. */
    public static function serverToken(): ?string
    {
        $t = (string) config('fub.tool_token', '');
        $op = (string) config('solfub.operator_token', '');
        if (strlen($t) < 32 || ($op !== '' && hash_equals($op, $t))) {
            return null;
        }

        return $t;
    }

    public static function tokenOk(?string $bearer): bool
    {
        $t = self::serverToken();

        return $t !== null && is_string($bearer) && $bearer !== '' && hash_equals($t, $bearer);
    }

    public static function hash(string $grant): string
    {
        return hash('sha256', $grant);
    }

    /**
     * New grant for the draft; every earlier grant of the draft dies (one live grant per draft).
     *
     * @return array{grant: string, expires: int}
     */
    public static function issue(SolFubDraft $draft, string $owner): array
    {
        $grant = self::PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = now()->addSeconds(self::GRANT_TTL)->startOfSecond();
        self::revoke($draft);
        SolFubToolGrant::create(['sol_fub_draft_id' => $draft->id, 'owner' => $owner, 'token_hash' => self::hash($grant), 'expires_at' => $expires]);

        return ['grant' => $grant, 'expires' => $expires->getTimestamp()];
    }

    public static function revoke(SolFubDraft $draft): int
    {
        return SolFubToolGrant::where('sol_fub_draft_id', $draft->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** A grant row that may be refreshed (minted by this owner, not revoked; expiry does not matter). */
    public static function current(SolFubDraft $draft): ?SolFubToolGrant
    {
        return SolFubToolGrant::where('sol_fub_draft_id', $draft->id)->whereNull('revoked_at')->latest('id')->first();
    }

    /** @return array{active: bool, expires: int|null, lastUsed: int|null} no secret, no hash */
    public static function status(SolFubDraft $draft): array
    {
        $g = SolFubToolGrant::where('sol_fub_draft_id', $draft->id)->live()->latest('id')->first();

        return ['active' => $g !== null && $draft->isOwnedBy($g->owner), 'expires' => $g?->expires_at->getTimestamp(), 'lastUsed' => $g?->last_used_at?->getTimestamp()];
    }

    /**
     * The grant's draft when the grant is live and the draft still belongs to the exact wallet that minted it.
     *
     * @return array{0: SolFubToolGrant, 1: SolFubDraft}|null
     */
    public static function verify(?string $grant): ?array
    {
        if (! is_string($grant) || ! preg_match(self::GRANT_PATTERN, $grant)) {
            return null;
        }
        $g = SolFubToolGrant::where('token_hash', self::hash($grant))->live()->first();
        if (! $g || ! hash_equals($g->token_hash, self::hash($grant))) {
            return null;
        }
        $d = SolFubDraft::whereKey($g->sol_fub_draft_id)->where('status', '!=', 'abandoned')->first();
        if (! $d || ! SolFub::isAddress($g->owner) || ! $d->isOwnedBy($g->owner)) {
            return null;
        }
        if ($g->last_used_at === null || $g->last_used_at->lt(now()->subMinute())) {
            $g->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return [$g, $d];
    }
}
