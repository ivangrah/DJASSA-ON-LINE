<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.1 (EXPAND) — mode de paiement de la transaction : plateforme vs
 * livraison (encaissement à la porte, cf. encaissements_cod).
 *
 * Additif uniquement : colonne NOT NULL DEFAULT 'plateforme' (les lignes
 * existantes restent en séquestre plateforme). mode_paiement est immuable
 * après création, et une transaction 'livraison' ne peut jamais quitter
 * escrow_status='initiated' (aucun argent plateforme ne transite : le COD
 * est encaissé hors séquestre, sa preuve vit dans encaissements_cod).
 * Le down() refuse si une ligne 'livraison' existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        if (! Schema::hasColumn('transactions', 'mode_paiement')) {
            Schema::table('transactions', function (Blueprint $table): void {
                $table->string('mode_paiement', 16)->default('plateforme');
            });
        }

        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_mode_paiement_check CHECK (mode_paiement IN ('plateforme','livraison'))");
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_mode_paiement_livraison_check CHECK (mode_paiement <> 'livraison' OR (type = 'achat' AND livreur_id IS NOT NULL))");
        DB::statement('CREATE INDEX idx_transactions_mode_paiement_created ON transactions (mode_paiement, created_at)');

        DB::statement(
            'CREATE OR REPLACE FUNCTION transactions_mode_paiement_guard() RETURNS trigger '
            .'LANGUAGE plpgsql AS $$ BEGIN '
            .'IF NEW.mode_paiement IS DISTINCT FROM OLD.mode_paiement THEN '
            ."RAISE EXCEPTION 'transactions.mode_paiement est immuable après création' USING ERRCODE = '23514'; "
            .'END IF; '
            ."IF OLD.mode_paiement = 'livraison' AND OLD.escrow_status = 'initiated' AND NEW.escrow_status IS DISTINCT FROM 'initiated' THEN "
            ."RAISE EXCEPTION 'transaction livraison : sortie de initiated interdite (COD hors séquestre)' USING ERRCODE = '23514'; "
            .'END IF; '
            .'RETURN NEW; END; $$'
        );
        DB::statement(
            'CREATE TRIGGER trg_transactions_mode_paiement_guard '
            .'BEFORE UPDATE ON transactions '
            .'FOR EACH ROW EXECUTE FUNCTION transactions_mode_paiement_guard()'
        );
    }

    public function down(): void
    {
        $livraisons = (int) DB::table('transactions')->where('mode_paiement', 'livraison')->count();

        if ($livraisons > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$livraisons.' transaction(s) mode_paiement = livraison. '
                .'Supprimer la colonne perdrait le mode COD. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement('DROP TRIGGER IF EXISTS trg_transactions_mode_paiement_guard ON transactions');
        DB::statement('DROP FUNCTION IF EXISTS transactions_mode_paiement_guard()');
        DB::statement('DROP INDEX IF EXISTS idx_transactions_mode_paiement_created');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_mode_paiement_livraison_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_mode_paiement_check');

        if (Schema::hasColumn('transactions', 'mode_paiement')) {
            Schema::table('transactions', function (Blueprint $table): void {
                $table->dropColumn('mode_paiement');
            });
        }
    }
};
