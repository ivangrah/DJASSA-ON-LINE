<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P1) — intégrité financière de `transactions`.
 *
 * Ajout additif uniquement : aucune colonne, aucune donnée modifiée.
 * Complète les CHECK existants (montant >= 0, pin_attempts <= 5, parts et
 * commission >= 0) pour les champs restés libres : `frais_escrow`,
 * `prix_produit`, `part_livraison_*`, `commission_encaissee`, `rembourse`,
 * borne basse de `pin_attempts` (colonne signée) et domaine de `type`
 * (`achat|troc_mixte`, cf. Transaction::TYPE_* / InitPaymentRequest).
 * Échoue sans rien modifier si des lignes sont déjà hors domaine.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_type_check CHECK (type IN ('achat', 'troc_mixte'))");
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_frais_escrow_check CHECK (frais_escrow >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_pin_attempts_nonneg_check CHECK (pin_attempts >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_prix_produit_check CHECK (prix_produit IS NULL OR prix_produit >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_part_livraison_acheteur_check CHECK (part_livraison_acheteur >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_part_livraison_vendeur_check CHECK (part_livraison_vendeur >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_commission_encaissee_check CHECK (commission_encaissee IS NULL OR commission_encaissee >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_rembourse_check CHECK (rembourse >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_rembourse_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_commission_encaissee_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_part_livraison_vendeur_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_part_livraison_acheteur_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_prix_produit_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_pin_attempts_nonneg_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_frais_escrow_check');
        DB::statement('ALTER TABLE transactions DROP CONSTRAINT IF EXISTS transactions_type_check');
    }
};
