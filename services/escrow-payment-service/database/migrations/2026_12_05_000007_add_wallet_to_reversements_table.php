<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schéma wallet gelé (revue DBA) côté escrow : le reversement devient la
 * trace de la saga wallet → payout.
 *
 *  - `wallet_entry_ref` : UUID logique de l'écriture ledger auth (débit) ;
 *  - `wallet_debite_at` / `wallet_compense_at` : horodatages des deux temps
 *    de la saga (la compensation n'est jamais rejouée une fois datée) ;
 *  - `compensation_key` unique partielle : une seule compensation possible ;
 *  - CHECK statut élargi ('compense' autorisé pour la compensation ;
 *    le statut principal d'un échec compensé reste 'echoue') ;
 *  - `payout_ref` unique partielle : jamais deux reversements réussis sur
 *    la même référence GeniusPay ;
 *  - index (statut, created_at) pour balayer les reversements 'inconnu'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reversements', function (Blueprint $table) {
            $table->uuid('wallet_entry_ref')->nullable();
            $table->timestampTz('wallet_debite_at')->nullable();
            $table->timestampTz('wallet_compense_at')->nullable();
            $table->string('compensation_key', 191)->nullable();
        });

        DB::statement('ALTER TABLE reversements DROP CONSTRAINT IF EXISTS reversements_statut_check');
        DB::statement("ALTER TABLE reversements ADD CONSTRAINT reversements_statut_check CHECK (statut IN ('demande', 'reussi', 'echoue', 'inconnu', 'compense'))");
        DB::statement('CREATE UNIQUE INDEX uniq_reversements_compensation ON reversements (compensation_key) WHERE compensation_key IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX uniq_reversements_payout_ref ON reversements (payout_ref) WHERE payout_ref IS NOT NULL');
        DB::statement('CREATE INDEX idx_reversements_statut_created ON reversements (statut, created_at)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_reversements_statut_created');
        DB::statement('DROP INDEX IF EXISTS uniq_reversements_payout_ref');
        DB::statement('DROP INDEX IF EXISTS uniq_reversements_compensation');
        DB::statement('ALTER TABLE reversements DROP CONSTRAINT IF EXISTS reversements_statut_check');
        DB::statement("ALTER TABLE reversements ADD CONSTRAINT reversements_statut_check CHECK (statut IN ('demande', 'reussi', 'echoue', 'inconnu'))");

        Schema::table('reversements', function (Blueprint $table) {
            $table->dropColumn(['wallet_entry_ref', 'wallet_debite_at', 'wallet_compense_at', 'compensation_key']);
        });
    }
};
