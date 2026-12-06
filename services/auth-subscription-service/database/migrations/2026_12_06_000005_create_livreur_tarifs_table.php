<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.2 (EXPAND) — tarifs forfaitaires livreur par commune de destination.
 *
 * Un livreur publie un montant FCFA par commune desservie ; le matching par
 * zones utilise (commune, actif) et la mission fige le tarif choisi dans
 * livraisons.tarif_snapshot_fcfa (migration suivante). Montant STRICTEMENT
 * positif (CHECK > 0, tranche documentée : un tarif à 0 n'a pas de sens
 * métier et masquerait une donnée manquante). FK vers users en CASCADE,
 * convention du dépôt (candidatures_livreur.user_id, livraisons.livreur_id).
 * Le down() refuse si la table contient des lignes.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::create('livreur_tarifs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('livreur_id');
            $table->string('commune', 80);
            $table->decimal('montant_fcfa', 12, 2);
            $table->boolean('actif')->default(true);
            $table->timestampsTz();

            $table->foreign('livreur_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unique(['livreur_id', 'commune'], 'livreur_tarifs_livreur_commune_unique');
        });

        DB::statement('ALTER TABLE livreur_tarifs ADD CONSTRAINT livreur_tarifs_montant_check CHECK (montant_fcfa > 0)');

        // Matching entrant : livreurs actifs tarifant une commune donnée.
        DB::statement('CREATE INDEX idx_livreur_tarifs_commune_actif ON livreur_tarifs (commune, livreur_id) WHERE actif');
    }

    public function down(): void
    {
        $lignes = (int) DB::table('livreur_tarifs')->count();

        if ($lignes > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$lignes.' ligne(s) dans livreur_tarifs. '
                .'Les tarifs publiés par les livreurs seraient perdus. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        Schema::dropIfExists('livreur_tarifs');
    }
};
