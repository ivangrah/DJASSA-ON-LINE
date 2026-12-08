<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Réinitialisation par OTP : le jeton-lien devient un code à 6 chiffres,
 * puis un reset_token à usage unique.
 *
 * - token_hash -> code_hash : l'unicité est RETIRÉE (deux utilisateurs peuvent
 *   recevoir le même code à 6 chiffres, donc le même HMAC) ;
 * - attempts : compteur d'essais, 5 codes faux invalident la demande ;
 * - reset_token_hash (+ expiration, consommation) : jeton fort remis UNE fois
 *   au client après vérification du code, stocké haché.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::table('password_reset_requests', function (Blueprint $table): void {
            $table->dropUnique('password_reset_requests_token_hash_unique');
        });
        DB::statement('ALTER TABLE password_reset_requests RENAME COLUMN token_hash TO code_hash');
        Schema::table('password_reset_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempts')->default(0)->after('code_hash');
            $table->string('reset_token_hash', 64)->nullable()->unique()->after('attempts');
            $table->timestampTz('reset_token_expires_at')->nullable()->after('reset_token_hash');
            $table->timestampTz('reset_token_consumed_at')->nullable()->after('reset_token_expires_at');
        });
    }

    public function down(): void
    {
        $doublons = DB::table('password_reset_requests')
            ->select('code_hash')->groupBy('code_hash')->havingRaw('count(*) > 1')->count();
        $donnees = (int) DB::table('password_reset_requests')
            ->where('attempts', '>', 0)
            ->orWhereNotNull('reset_token_hash')
            ->orWhereNotNull('reset_token_expires_at')
            ->orWhereNotNull('reset_token_consumed_at')
            ->count();

        if ($doublons > 0 || $donnees > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$doublons.' code_hash dupliqué(s), '.$donnees.' demande(s) avec tentatives ou reset_token. '
                .'Restaurer l’ancien schéma perdrait ces données. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        Schema::table('password_reset_requests', function (Blueprint $table): void {
            $table->dropUnique('password_reset_requests_reset_token_hash_unique');
            $table->dropColumn(['attempts', 'reset_token_hash', 'reset_token_expires_at', 'reset_token_consumed_at']);
        });
        DB::statement('ALTER TABLE password_reset_requests RENAME COLUMN code_hash TO token_hash');
        Schema::table('password_reset_requests', function (Blueprint $table): void {
            $table->unique('token_hash');
        });
    }
};
