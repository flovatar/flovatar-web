<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Latest 3D-printable STL per Flovatar (App\Services\Stl\FlovatarStlBuilder, KB notes/stl-service.md)
        Schema::create('flovatar_stls', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('flow_id')->unique();
            // sha1 over (version, ordered part names + part sha256, unmodelled template ids); null = legacy file of unknown loadout
            $table->string('parts_hash', 40)->nullable()->index();
            $table->json('template_ids')->nullable();
            $table->json('parts')->nullable();
            $table->json('missing')->nullable();        // worn template ids that have no 3D model yet
            $table->string('source', 16)->default('php'); // php | legacy (Docker/JSCAD file from 2022-23)
            $table->string('status', 16)->default('done'); // done | failed
            $table->unsignedInteger('triangles')->nullable();
            $table->unsignedBigInteger('bytes')->nullable();      // uncompressed STL
            $table->unsignedBigInteger('gz_bytes')->nullable();   // object size on R2 (gzip)
            $table->string('sha256', 64)->nullable();             // of the uncompressed STL
            $table->unsignedInteger('build_ms')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flovatar_stls');
    }
};
