<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 4 : suivi du remboursement sur la transaction.
 *
 * `rembourse` (Lot 3) porte le montant cumulé réellement rendu à l'acheteur
 * depuis le séquestre : aucune seconde colonne de montant n'est ajoutée pour
 * éviter un double comptage du même argent.
 *
 * `statut_remboursement` : partiel | total | tresorerie (remboursement après
 * distribution, financé par la trésorerie plateforme, hors séquestre).
 */
return new class extends Migration
{
    private const CONSTRAINT = 'transactions_statut_remboursement_check';

    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('statut_remboursement', 12)->nullable();
        });

        DB::statement(
            'ALTER TABLE transactions ADD CONSTRAINT '.self::CONSTRAINT
            ." CHECK (statut_remboursement IS NULL OR statut_remboursement IN ('partiel','total','tresorerie'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('statut_remboursement');
        });
    }
};
