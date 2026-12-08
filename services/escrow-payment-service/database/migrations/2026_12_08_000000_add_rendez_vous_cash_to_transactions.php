<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cash à la remise en main propre avec point de rendez-vous.
 *
 * - mode_paiement 'cod' : paiement en espèces entre les parties, hors
 *   séquestre et hors GeniusPay (aucun mouvement d'argent plateforme).
 * - escrow_status 'cash_completed' : état final DÉDIÉ (jamais 'released',
 *   qui implique une libération de fonds séquestrés et des mouvements
 *   wallet/payout trompeurs).
 * - rendez-vous et confirmations croisées, cohérence garantiE en base.
 * - escrow_audit_logs : trace persistante des transitions (aucun secret).
 */
return new class extends Migration
{
    private const STATUTS_AVEC_CASH = "'initiated','held','released','refunded','failed','disputed','cash_completed'";

    private const STATUTS_SANS_CASH = "'initiated','held','released','refunded','failed','disputed'";

    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::table('transactions', function (Blueprint $table): void {
            $table->string('point_rendez_vous', 200)->nullable();
            $table->timestampTz('rendez_vous_at')->nullable();
            $table->timestampTz('rendez_vous_accepte_at')->nullable();
            $table->timestampTz('cash_confirme_acheteur_at')->nullable();
            $table->timestampTz('cash_confirme_vendeur_at')->nullable();
        });

        // varchar(12) -> 20 : 'cash_completed' (14) ne rentrait pas ; en
        // PostgreSQL l'élargissement d'un varchar est une simple métadonnée.
        DB::statement('ALTER TABLE transactions ALTER COLUMN escrow_status TYPE varchar(20)');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT transactions_escrow_status_check');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_escrow_status_check CHECK (escrow_status IN ('.self::STATUTS_AVEC_CASH.'))');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT transactions_mode_paiement_check');
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_mode_paiement_check CHECK (mode_paiement IN ('plateforme','livraison','cod'))");

        // Cohérence du parcours cash main propre.
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_rendez_vous_check CHECK (rendez_vous_accepte_at IS NULL OR (point_rendez_vous IS NOT NULL AND rendez_vous_at IS NOT NULL))');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_cash_confirmations_check CHECK ((cash_confirme_acheteur_at IS NULL OR rendez_vous_accepte_at IS NOT NULL) AND (cash_confirme_vendeur_at IS NULL OR rendez_vous_accepte_at IS NOT NULL))');
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_cash_completed_check CHECK (escrow_status <> 'cash_completed' OR (cash_confirme_acheteur_at IS NOT NULL AND cash_confirme_vendeur_at IS NOT NULL))");
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_rendez_vous_cod_check CHECK (mode_paiement = 'cod' OR (point_rendez_vous IS NULL AND rendez_vous_at IS NULL AND rendez_vous_accepte_at IS NULL AND cash_confirme_acheteur_at IS NULL AND cash_confirme_vendeur_at IS NULL))");

        Schema::create('escrow_audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('transaction_id');
            $table->string('action', 64);
            $table->uuid('acteur_id')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('transaction_id')->references('id')->on('transactions')->cascadeOnDelete();
            $table->index(['transaction_id', 'created_at'], 'escrow_audit_transaction_idx');
        });
    }

    public function down(): void
    {
        $donnees = (int) DB::table('transactions')
            ->where('mode_paiement', 'cod')
            ->orWhere('escrow_status', 'cash_completed')
            ->orWhereNotNull('point_rendez_vous')
            ->orWhereNotNull('rendez_vous_at')
            ->orWhereNotNull('rendez_vous_accepte_at')
            ->orWhereNotNull('cash_confirme_acheteur_at')
            ->orWhereNotNull('cash_confirme_vendeur_at')
            ->count();

        if ($donnees > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$donnees.' transaction(s) cash/rendez-vous. '
                .'Supprimer ces colonnes perdrait le parcours cash. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        Schema::dropIfExists('escrow_audit_logs');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_rendez_vous_cod_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_cash_completed_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_cash_confirmations_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_rendez_vous_check');

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropColumn([
                'point_rendez_vous', 'rendez_vous_at', 'rendez_vous_accepte_at',
                'cash_confirme_acheteur_at', 'cash_confirme_vendeur_at',
            ]);
        });

        DB::statement('ALTER TABLE transactions DROP CONSTRAINT transactions_escrow_status_check');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_escrow_status_check CHECK (escrow_status IN ('.self::STATUTS_SANS_CASH.'))');
        DB::statement('ALTER TABLE transactions ALTER COLUMN escrow_status TYPE varchar(12)');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT transactions_mode_paiement_check');
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_mode_paiement_check CHECK (mode_paiement IN ('plateforme','livraison'))");
    }
};
