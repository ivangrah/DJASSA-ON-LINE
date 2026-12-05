<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Preuve de remise (Lot 7, partie 2) : une transaction avec mission livreur
 * n'est libérable qu'après confirmation de la remise. Aucune FK cross-domaine (D2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->boolean('remise_requise')->default(false);          // remise obligatoire avant libération
            $table->timestampTz('remise_confirmee_at')->nullable();     // preuve de remise enregistrée
        });

        // Index partiel : seules les remises encore en attente sont indexées.
        DB::statement('CREATE INDEX idx_transactions_remise_en_attente ON transactions (remise_requise) WHERE remise_requise AND remise_confirmee_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_transactions_remise_en_attente');

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['remise_requise', 'remise_confirmee_at']);
        });
    }
};
