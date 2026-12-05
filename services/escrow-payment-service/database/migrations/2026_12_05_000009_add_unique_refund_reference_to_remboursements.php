<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P1) — référence GeniusPay de remboursement unique.
 *
 * Ajout additif uniquement : un index unique partiel, aucune donnée modifiée.
 * Pendant de `uniq_reversements_payout_ref` (déjà créé par la migration
 * wallet `2026_12_05_000007` pour les reversements) : deux remboursements
 * ne peuvent plus porter la même référence GeniusPay non nulle.
 * Échoue sans rien modifier si un doublon existe déjà.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE UNIQUE INDEX uniq_remboursements_geniuspay_refund_ref ON remboursements (geniuspay_refund_ref) WHERE geniuspay_refund_ref IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS uniq_remboursements_geniuspay_refund_ref');
    }
};
