<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 4 : historique vérifiable des remboursements et des reversements.
 *
 * Chaque mouvement garde sa référence GeniusPay, son statut et sa clé
 * d'idempotence unique : un rejeu ne peut ni rembourser ni reverser deux fois.
 * Aucune FK cross-domaine (D2) ; transaction_id est un UUID logique du même domaine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remboursements', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('transaction_id');
            $table->decimal('montant', 12, 2);
            $table->string('source', 12)->default('sequestre');   // sequestre | tresorerie
            $table->string('statut', 12)->default('demande');     // demande | reussi | echoue | inconnu
            $table->string('geniuspay_refund_ref', 191)->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->string('motif', 255)->nullable();
            $table->string('imputabilite', 12)->nullable();       // vendeur | acheteur
            $table->uuid('acteur_id')->nullable();
            $table->string('message', 255)->nullable();
            $table->timestampsTz();
        });

        Schema::create('reversements', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('transaction_id');
            $table->uuid('beneficiaire_id');
            $table->string('role_beneficiaire', 12);              // vendeur | livreur
            $table->decimal('montant', 12, 2);
            $table->string('operateur', 20);
            $table->string('destination', 32);                    // numéro masqué, jamais en clair
            $table->string('statut', 12)->default('demande');     // demande | reussi | echoue | inconnu
            $table->string('payout_ref', 191)->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->uuid('acteur_id')->nullable();
            $table->string('message', 255)->nullable();
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE remboursements ADD CONSTRAINT remboursements_montant_check CHECK (montant > 0)');
        DB::statement("ALTER TABLE remboursements ADD CONSTRAINT remboursements_source_check CHECK (source IN ('sequestre','tresorerie'))");
        DB::statement("ALTER TABLE remboursements ADD CONSTRAINT remboursements_statut_check CHECK (statut IN ('demande','reussi','echoue','inconnu'))");
        DB::statement("ALTER TABLE remboursements ADD CONSTRAINT remboursements_imputabilite_check CHECK (imputabilite IS NULL OR imputabilite IN ('vendeur','acheteur'))");
        DB::statement('CREATE INDEX idx_remboursements_transaction ON remboursements (transaction_id)');
        DB::statement('CREATE INDEX idx_remboursements_source_statut ON remboursements (source, statut)');

        DB::statement('ALTER TABLE reversements ADD CONSTRAINT reversements_montant_check CHECK (montant > 0)');
        DB::statement("ALTER TABLE reversements ADD CONSTRAINT reversements_role_check CHECK (role_beneficiaire IN ('vendeur','livreur'))");
        DB::statement("ALTER TABLE reversements ADD CONSTRAINT reversements_statut_check CHECK (statut IN ('demande','reussi','echoue','inconnu'))");
        DB::statement('CREATE INDEX idx_reversements_transaction ON reversements (transaction_id)');
        DB::statement('CREATE INDEX idx_reversements_beneficiaire ON reversements (beneficiaire_id)');
        // Un bénéficiaire ne peut avoir qu'un reversement actif par transaction :
        // un second versement (ou un rejeu) est impossible tant que le premier
        // n'est pas définitivement échoué.
        DB::statement(
            "CREATE UNIQUE INDEX uniq_reversements_actifs ON reversements (transaction_id, role_beneficiaire)"
            ." WHERE statut IN ('demande','reussi','inconnu')"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('reversements');
        Schema::dropIfExists('remboursements');
    }
};
