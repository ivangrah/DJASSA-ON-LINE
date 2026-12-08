<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demandes de réinitialisation de mot de passe (Auth uniquement).
 *
 * Table dédiée volontairement distincte de `password_reset_tokens` du broker
 * Laravel standard (inutilisé dans ce service) : le jeton n'est jamais stocké
 * en clair, seulement son HMAC-SHA256, avec expiration et consommation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_reset_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('user_id');
            $table->string('email', 255);
            $table->string('token_hash', 64)->unique(); // HMAC-SHA256 : jamais le jeton en clair
            $table->timestampTz('expires_at');
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampsTz();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'consumed_at'], 'password_reset_user_open_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_requests');
    }
};
