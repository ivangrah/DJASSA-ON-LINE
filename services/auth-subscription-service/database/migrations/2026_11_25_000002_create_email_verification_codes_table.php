<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Codes OTP de vérification d'adresse e-mail (Auth uniquement).
 *
 * Le code n'est JAMAIS stocké en clair : seul un hash HMAC-SHA256 est conservé.
 * Le pepper est fourni par OTP_PEPPER (config/brevo.php) et ne doit jamais
 * apparaître dans les logs, les réponses ou le dépôt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_verification_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('user_id');
            $table->string('code_hash', 64);
            $table->string('purpose', 64)->default('email_verification');
            $table->timestampTz('expires_at');
            $table->unsignedSmallInteger('tentatives')->default(0);
            $table->timestampTz('consomme_at')->nullable();
            $table->timestampsTz();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'purpose', 'consomme_at'], 'email_codes_lookup_idx');
            $table->index(['user_id', 'purpose', 'created_at'], 'email_codes_rate_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verification_codes');
    }
};
