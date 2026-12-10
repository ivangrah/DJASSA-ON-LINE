<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refus du rendez-vous cash à la remise (MODE_COD).
 *
 * Le rendez-vous proposé (point_rendez_vous, rendez_vous_at) et accepté
 * (rendez_vous_accepte_at, migration 2026_12_08_000000) n'avaient aucun
 * refus persisté. Ces deux colonnes conservent le refus du vendeur pour
 * notifier l'acheteur et garder l'historique des deux côtés.
 *
 * Compatibilité avec les CHECK existantes de 2026_12_08_000000 :
 * - transactions_rendez_vous_cod_check exige point/date/accepte/
 *   confirmations NULL si non-cod, mais elle liste explicitement ces
 *   colonnes et ne connaît pas rendez_vous_refuse_at (arrivé après).
 *   La contrainte (a) ci-dessous couvre donc aussi le cas non-cod pour
 *   le refus : rendez_vous_refuse_at NOT NULL implique mode 'cod'.
 * - transactions_rendez_vous_check (acceptation ⇒ RDV proposé) et
 *   transactions_cash_confirmations_check (confirmation ⇒ acceptation)
 *   restent inchangées et cohérentes : l'exclusion mutuelle (b) rend
 *   un refus et une acceptation impossibles sur la même transaction,
 *   donc une confirmation cash ne peut pas coexister avec un refus.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::table('transactions', function (Blueprint $table): void {
            $table->timestampTz('rendez_vous_refuse_at')->nullable();
            $table->string('rendez_vous_refus_motif', 500)->nullable();
        });

        // (a) Refus seulement en COD avec un rendez-vous proposé ; motif libre.
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_rendez_vous_refuse_check CHECK (rendez_vous_refuse_at IS NULL OR (mode_paiement = 'cod' AND point_rendez_vous IS NOT NULL AND rendez_vous_at IS NOT NULL))");
        // (b) Exclusion mutuelle refus / acceptation.
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_rendez_vous_refuse_accepte_exclusion_check CHECK (rendez_vous_refuse_at IS NULL OR rendez_vous_accepte_at IS NULL)');
        // (c) Motif seulement si un refus est enregistré.
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_rendez_vous_refus_motif_check CHECK (rendez_vous_refus_motif IS NULL OR rendez_vous_refuse_at IS NOT NULL)');
    }

    public function down(): void
    {
        $donnees = (int) DB::table('transactions')
            ->whereNotNull('rendez_vous_refuse_at')
            ->orWhereNotNull('rendez_vous_refus_motif')
            ->count();

        if ($donnees > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$donnees.' transaction(s) avec refus de rendez-vous. '
                .'Supprimer ces colonnes perdrait l\'historique des refus. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");

        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_rendez_vous_refus_motif_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_rendez_vous_refuse_accepte_exclusion_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_rendez_vous_refuse_check');

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropColumn([
                'rendez_vous_refuse_at', 'rendez_vous_refus_motif',
            ]);
        });
    }
};
