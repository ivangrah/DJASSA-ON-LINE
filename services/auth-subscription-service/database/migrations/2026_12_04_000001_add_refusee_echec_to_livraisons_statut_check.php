<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Machine d'états complète des missions de livraison (V1.3) :
 * ajout des statuts `refusee` (refus livreur) et `echec` (échec de livraison,
 * repris possible) à la contrainte CHECK.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE livraisons DROP CONSTRAINT livraisons_statut_check');
        DB::statement("ALTER TABLE livraisons ADD CONSTRAINT livraisons_statut_check CHECK (statut IN ('proposee','acceptee','en_cours','annulee','livree','refusee','echec'))");
    }

    public function down(): void
    {
        // Les statuts refusee/echec n'existaient pas avant : on les ramène à annulee
        // pour rester compatible avec l'ancienne contrainte.
        DB::table('livraisons')->whereIn('statut', ['refusee', 'echec'])->update(['statut' => 'annulee']);
        DB::statement('ALTER TABLE livraisons DROP CONSTRAINT livraisons_statut_check');
        DB::statement("ALTER TABLE livraisons ADD CONSTRAINT livraisons_statut_check CHECK (statut IN ('proposee','acceptee','en_cours','annulee','livree'))");
    }
};
