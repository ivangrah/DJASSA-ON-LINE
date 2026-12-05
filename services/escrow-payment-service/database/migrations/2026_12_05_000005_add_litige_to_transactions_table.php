<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Litige automatique (Lot 9) : trace de l'ouverture et du motif, sans jamais
 * libérer de fonds. Aucune FK cross-domaine (D2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->timestampTz('disputed_at')->nullable();      // date d'ouverture du litige
            $table->string('motif_litige', 160)->nullable();      // motif lisible par l'administration
        });

        // Index partiel : seules les transactions encore bloquées sont balayées par escrow:delais.
        DB::statement('CREATE INDEX idx_transactions_held_delais ON transactions (held_at, remise_confirmee_at) WHERE escrow_status = \'held\'');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_transactions_held_delais');

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['disputed_at', 'motif_litige']);
        });
    }
};
