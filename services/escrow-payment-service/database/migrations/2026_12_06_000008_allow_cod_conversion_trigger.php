<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 3 (EXPAND) — conversion plateforme → COD après attribution livreur.
 *
 * La version initiale du trigger (2026_12_06_000001) rendait mode_paiement
 * totalement immuable. Ce lot introduit la conversion unique
 * 'plateforme' → 'livraison', autorisée seulement si la transaction est
 * encore 'initiated' des deux côtés de l UPDATE (OLD et NEW) : la
 * conversion fige la ligne en initiated pour le COD (aucun argent
 * plateforme ne transite ensuite, garde inchangée). Tout autre changement
 * de mode — inverse, depuis 'livraison', hors initiated, ou accompagné d'un
 * changement de statut dans le même UPDATE — reste rejeté.
 *
 * Remplace le corps de la fonction du trigger (même nom, même trigger
 * recréé) ; aucune colonne ni contrainte modifiée. Le down() refuse si une
 * ligne 'livraison' existe (trace d'une conversion, le mode étant sinon
 * immuable) et restaure la garde d'immutabilité initiale.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        DB::statement('DROP TRIGGER IF EXISTS trg_transactions_mode_paiement_guard ON transactions');
        DB::statement(
            'CREATE OR REPLACE FUNCTION transactions_mode_paiement_guard() RETURNS trigger '
            .'LANGUAGE plpgsql AS $$ BEGIN '
            .'IF NEW.mode_paiement IS DISTINCT FROM OLD.mode_paiement THEN '
            ."IF NOT (OLD.mode_paiement = 'plateforme' AND NEW.mode_paiement = 'livraison' AND OLD.escrow_status = 'initiated' AND NEW.escrow_status = 'initiated') THEN "
            ."RAISE EXCEPTION 'conversion mode_paiement non autorisée (seule plateforme→livraison en initiated est permise)' USING ERRCODE = '23514'; "
            .'END IF; '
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
        $converties = (int) DB::table('transactions')->where('mode_paiement', 'livraison')->count();

        if ($converties > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$converties.' transaction(s) mode_paiement = livraison. '
                .'Une conversion plateforme→COD a eu lieu ; restaurer l immutabilité totale '
                .'les invaliderait. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement('DROP TRIGGER IF EXISTS trg_transactions_mode_paiement_guard ON transactions');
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
};
