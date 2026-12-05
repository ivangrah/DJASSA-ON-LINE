<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Limite des tentatives de livraison (Lot 9) : compteur de reprises
 * echec → en_cours, plafonné à 3. Au-delà, la mission est annulée avec motif.
 * Index (livreur_id, statut) pour compter les missions actives à l'attribution.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('livraisons', function (Blueprint $table): void {
            $table->unsignedSmallInteger('tentatives')->default(1)->after('statut');
        });

        DB::statement('ALTER TABLE livraisons ADD CONSTRAINT livraisons_tentatives_check CHECK (tentatives BETWEEN 1 AND 3)');
        DB::statement('CREATE INDEX livraisons_livreur_statut_index ON livraisons (livreur_id, statut)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS livraisons_livreur_statut_index');
        DB::statement('ALTER TABLE livraisons DROP CONSTRAINT IF EXISTS livraisons_tentatives_check');

        Schema::table('livraisons', function (Blueprint $table): void {
            $table->dropColumn('tentatives');
        });
    }
};
