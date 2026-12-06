<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.1 (EXPAND) — encaissement contre remboursement (COD) à la porte.
 *
 * Table sœur 1:1 de transactions (FK intra-service ON DELETE RESTRICT :
 * preuve financière jamais effacée en cascade). Une transaction
 * mode_paiement='livraison' reste 'initiated' côté séquestre ; tout l'état
 * COD (présentation, confirmations acheteur/vendeur, paiement, refus,
 * litige, règlement de la commission et de la part livreur) vit ici.
 * pin_hash reste nullable et n'est jamais écrit en v1 (phase 2).
 * Le down() refuse si la table contient des lignes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::create('encaissements_cod', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('transaction_id')->unique();
            $table->string('statut', 20)->default('initiee');
            $table->string('mode_encaissement', 32)->default('direct_vendeur');
            $table->string('reference_presentee', 64)->unique();
            $table->string('reference_mobile_money', 64)->nullable();
            $table->string('operateur', 20)->nullable();
            $table->decimal('montant_attendu', 12, 2);
            $table->decimal('montant_recue', 12, 2)->nullable();
            $table->timestampTz('presentee_at')->nullable();
            $table->timestampTz('presentee_expire_at')->nullable();
            $table->smallInteger('tentatives_presentations')->default(0);
            $table->timestampTz('confirmee_acheteur_at')->nullable();
            $table->uuid('confirmee_acheteur_par')->nullable();   // UUID logique, aucune FK cross-service
            $table->timestampTz('confirmee_vendeur_at')->nullable();
            $table->uuid('confirmee_vendeur_par')->nullable();    // UUID logique, aucune FK cross-service
            $table->timestampTz('payee_at')->nullable();
            $table->timestampTz('refusee_at')->nullable();
            $table->string('motif_refus', 32)->nullable();
            $table->string('motif_refus_libre', 255)->nullable();
            $table->timestampTz('litige_at')->nullable();
            $table->string('motif_litige', 160)->nullable();
            $table->decimal('commission_due', 12, 2)->default(0);
            $table->decimal('part_livreur_due', 12, 2)->default(0);
            $table->timestampTz('reglee_at')->nullable();
            $table->string('regle_mode', 16)->nullable();
            $table->string('regle_reference', 64)->nullable();
            $table->string('pin_hash', 255)->nullable();          // phase 2, jamais écrit en v1
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_transaction_fk FOREIGN KEY (transaction_id) REFERENCES transactions (id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_statut_check CHECK (statut IN ('initiee','assignee','presentee','confirmee_acheteur','payee','echouee','refusee_porte','litige'))");
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_mode_check CHECK (mode_encaissement IN ('direct_vendeur','plateforme_a_la_porte'))");
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_reference_presentee_check CHECK (reference_presentee ~ '^DJASSA-COD-[A-Za-z0-9-]+$')");
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_reference_mm_check CHECK (reference_mobile_money IS NULL OR reference_mobile_money ~ '^[A-Za-z0-9][A-Za-z0-9._-]{2,}$')");
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_operateur_check CHECK (operateur IS NULL OR operateur IN ('wave','orange','mtn','moov'))");
        DB::statement('ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_montant_attendu_check CHECK (montant_attendu > 0)');
        DB::statement('ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_montant_recue_check CHECK (montant_recue IS NULL OR montant_recue >= 0)');
        DB::statement('ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_expiry_check CHECK (presentee_at IS NULL OR presentee_expire_at IS NULL OR presentee_expire_at > presentee_at)');
        DB::statement('ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_tentatives_check CHECK (tentatives_presentations >= 0 AND tentatives_presentations <= 3)');
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_motif_refus_check CHECK (motif_refus IS NULL OR motif_refus IN ('acheteur_absent','article_non_conforme','paiement_refuse','prix_divergent','autre'))");
        DB::statement('ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_commission_check CHECK (commission_due >= 0)');
        DB::statement('ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_part_livreur_check CHECK (part_livreur_due >= 0)');
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_regle_mode_check CHECK (regle_mode IS NULL OR regle_mode IN ('wallet_debit','facture','renoncee'))");

        // Cohérence d'état : un statut ne peut pas être déclaré sans ses preuves.
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_payee_check CHECK (statut <> 'payee' OR (reference_mobile_money IS NOT NULL AND confirmee_acheteur_at IS NOT NULL AND confirmee_acheteur_par IS NOT NULL AND confirmee_vendeur_at IS NOT NULL AND confirmee_vendeur_par IS NOT NULL AND payee_at IS NOT NULL AND montant_recue IS NOT NULL AND montant_recue = montant_attendu))");
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_confirme_check CHECK (statut <> 'confirmee_acheteur' OR reference_mobile_money IS NOT NULL)");
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_refusee_check CHECK (statut <> 'refusee_porte' OR refusee_at IS NOT NULL)");
        DB::statement("ALTER TABLE encaissements_cod ADD CONSTRAINT encaissements_cod_presentee_check CHECK (statut <> 'presentee' OR presentee_at IS NOT NULL)");

        DB::statement('CREATE UNIQUE INDEX uniq_encaissements_cod_reference_mm ON encaissements_cod (reference_mobile_money) WHERE reference_mobile_money IS NOT NULL');
        DB::statement("CREATE INDEX idx_encaissements_cod_presentee_expire ON encaissements_cod (statut, presentee_expire_at) WHERE statut = 'presentee'");
        DB::statement("CREATE INDEX idx_encaissements_cod_statut_created ON encaissements_cod (statut, created_at) WHERE statut IN ('initiee','assignee','presentee')");
    }

    public function down(): void
    {
        $lignes = (int) DB::table('encaissements_cod')->count();

        if ($lignes > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$lignes.' ligne(s) dans encaissements_cod. '
                .'Preuves COD 1:1 des transactions ; migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        Schema::dropIfExists('encaissements_cod');
    }
};
