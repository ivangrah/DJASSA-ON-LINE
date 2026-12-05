<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Champs financiers du séquestre (Lot 3) : prix, total payé, frais, commission,
 * parts de libération et livreur. Aucune FK cross-domaine (D2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('prix_produit', 12, 2)->nullable();      // P (prix ou soulte)
            $table->decimal('montant_total', 12, 2)->nullable();     // T = N + F
            $table->decimal('frais_operateur', 12, 2)->default(0);   // part opérateur de F
            $table->string('operateur', 20)->nullable();             // wave, orange, mtn, moov, carte…
            $table->decimal('commission', 12, 2)->default(0);        // C, figée à la création
            $table->boolean('vendeur_pro')->default(false);          // flag Pro lu via l'API interne
            $table->decimal('part_livraison_acheteur', 12, 2)->default(0); // La
            $table->decimal('part_livraison_vendeur', 12, 2)->default(0);  // Lv
            $table->decimal('part_vendeur', 12, 2)->nullable();      // P − C − Lv
            $table->decimal('part_livreur', 12, 2)->nullable();      // L si mission livreur
            $table->uuid('livreur_id')->nullable();                  // UUID logique (aucune FK)
            $table->decimal('commission_encaissee', 12, 2)->nullable(); // C comptabilisée à released
            $table->decimal('rembourse', 12, 2)->default(0);         // N rendu à l'acheteur
        });

        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_commission_check CHECK (commission >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_frais_operateur_check CHECK (frais_operateur >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_part_vendeur_check CHECK (part_vendeur IS NULL OR part_vendeur >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_part_livreur_check CHECK (part_livreur IS NULL OR part_livreur >= 0)');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_montant_total_check CHECK (montant_total IS NULL OR montant_total >= montant)');
        DB::statement('CREATE INDEX idx_transactions_livreur ON transactions (livreur_id)');
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn([
                'prix_produit', 'montant_total', 'frais_operateur', 'operateur',
                'commission', 'vendeur_pro', 'part_livraison_acheteur',
                'part_livraison_vendeur', 'part_vendeur', 'part_livreur',
                'livreur_id', 'commission_encaissee', 'rembourse',
            ]);
        });
    }
};
