<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Une mission refusee (ou annulee) ne doit plus bloquer la transaction :
 * l'unicité par transaction devient partielle et ne couvre que les missions
 * non terminales par refus/annulation. L'historique des missions refusées est
 * conservé et l'admin peut recréer une mission `proposee` pour la même transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('livraisons', function (Blueprint $table): void {
            $table->dropUnique(['transaction_ref']);
        });

        DB::statement("CREATE UNIQUE INDEX livraisons_transaction_ref_active_unique ON livraisons (transaction_ref) WHERE statut NOT IN ('refusee','annulee')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS livraisons_transaction_ref_active_unique');

        // Retour à l'unicité stricte : échoue volontairement s'il existe plusieurs
        // lignes pour une même transaction (aucune donnée n'est supprimée).
        Schema::table('livraisons', function (Blueprint $table): void {
            $table->unique('transaction_ref');
        });
    }
};
