<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 4ter — révocabilité des JWT d'authentification.
 *
 * - users.jwt_epoch : entier NOT NULL DEFAULT 0, claim `tev` de chaque JWT
 *   émis ; incrémenté sur reset de mot de passe, changement de rôle/
 *   suspension admin et désactivation MFA — tous les JWT antérieurs sont
 *   alors refusés (validation gateway ET garde du service).
 * - jwt_revoked_tokens : denylist par jti (logout d'une session précise),
 *   expires_at = exp du jeton révoqué, nettoyage opportuniste à l'écriture.
 *
 * Additif uniquement. Le down() refuse si un epoch > 0 ou une ligne de
 * denylist existe : restaurer l'ancien schéma perdrait ces révocations.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        if (! Schema::hasColumn('users', 'jwt_epoch')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->integer('jwt_epoch')->default(0);
            });
        }

        if (! Schema::hasTable('jwt_revoked_tokens')) {
            Schema::create('jwt_revoked_tokens', function (Blueprint $table): void {
                $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $table->string('jti', 64)->unique();
                $table->uuid('utilisateur_id');
                $table->timestampTz('expires_at');
                $table->timestampTz('created_at')->useCurrent();

                $table->foreign('utilisateur_id')->references('id')->on('users')->cascadeOnDelete();
            });
            DB::statement('CREATE INDEX idx_jwt_revoked_expires_at ON jwt_revoked_tokens (expires_at)');
        }
    }

    public function down(): void
    {
        $epochs = (int) DB::table('users')->where('jwt_epoch', '>', 0)->count();
        $revokes = Schema::hasTable('jwt_revoked_tokens')
            ? (int) DB::table('jwt_revoked_tokens')->count() : 0;

        if ($epochs > 0 || $revokes > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$epochs.' utilisateur(s) avec jwt_epoch > 0, '
                .$revokes.' ligne(s) jwt_revoked_tokens. Restaurer l ancien schéma '
                .'perdrait des révocations JWT. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        Schema::dropIfExists('jwt_revoked_tokens');
        if (Schema::hasColumn('users', 'jwt_epoch')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('jwt_epoch');
            });
        }
    }
};
