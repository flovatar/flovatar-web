<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FUB on Solana draft-tool grants (docs/SOLFUB-GRANTS.md): the draft owner lets the design assistant (Desiglicious)
 * edit ONE draft. Only the sha256 of the grant is stored; the secret is shown to the owner once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sol_fub_tool_grants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sol_fub_draft_id')->index();
            $t->string('owner', 44);                     // base58 wallet that minted it, compared exactly
            $t->char('token_hash', 64)->unique();         // sha256 of the grant secret
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sol_fub_tool_grants');
    }
};
