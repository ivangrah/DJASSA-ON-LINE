<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Candidatures livreur, historique des transitions et statut dérivé sur users.
 *
 * - Une seule candidature active par utilisateur (pending/approved/suspended).
 * - Une candidature rejected est terminale : une nouvelle candidature est possible.
 * - Le statut métier (`candidatures_livreur.statut` / `users.statut_livreur`) est
 *   distinct du statut global du compte (`users.statut` = actif|suspendu).
 * - Aucune transition ne supprime de mission ; la suspension annule les missions
 *   non terminales avec motif (table `livraisons`, créée à l'étape 7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('statut_livreur', 20)->nullable();
        });
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_statut_livreur_check CHECK (statut_livreur IS NULL OR statut_livreur IN ('pending','approved','rejected','suspended'))");

        Schema::create('candidatures_livreur', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('user_id');
            $table->string('statut', 20)->default('pending');
            $table->string('ville', 100)->default('Abidjan');
            $table->string('zone', 150);
            $table->string('photo', 255)->nullable();
            $table->text('motif_rejet')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->string('statut_precedent', 20)->nullable();
            $table->text('motif_annulation')->nullable();
            $table->timestampsTz();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['statut', 'created_at'], 'candidatures_statut_created_idx');
        });
        DB::statement("CREATE UNIQUE INDEX candidatures_livreur_active_user_uniq ON candidatures_livreur (user_id) WHERE statut IN ('pending','approved','suspended')");

        Schema::create('candidatures_livreur_historique', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('candidature_id');
            $table->string('statut_precedent', 20)->nullable();
            $table->string('statut_nouveau', 20);
            $table->text('motif')->nullable();
            $table->text('motif_annulation')->nullable();
            $table->uuid('admin_id')->nullable();
            $table->timestampsTz();

            $table->foreign('candidature_id')->references('id')->on('candidatures_livreur')->cascadeOnDelete();
            $table->foreign('admin_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['candidature_id', 'created_at'], 'candidatures_hist_lookup_idx');
        });
    }

    public function down(): void
    {
        // Cohérent avec la migration 1/4 : ne pas détruire de comptes livreur.
        $livreurs = DB::table('users')->where('role', 'livreur')->count();
        if ($livreurs > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$livreurs.' compte(s) avec le rôle « livreur » existe(nt). '
                .'Migration manuelle requise : dépromouvoir ces comptes avant le rollback.'
            );
        }

        Schema::dropIfExists('candidatures_livreur_historique');
        Schema::dropIfExists('candidatures_livreur');
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_statut_livreur_check');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('statut_livreur'));
    }
};
