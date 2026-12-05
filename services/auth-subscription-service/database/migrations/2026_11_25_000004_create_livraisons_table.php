<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Missions de livraison (V1.3, étape 7).
 *
 * Une mission est rattachée à une transaction escrow (reference logique, sans FK
 * inter-services) et à un livreur. Transitions serveur-validées :
 * proposee -> acceptee -> en_cours -> livree, ou proposee/acceptee/en_cours -> annulee
 * (suspension livreur). Annulee/livree sont terminales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('livraisons', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('transaction_ref')->unique();
            $table->uuid('livreur_id');
            $table->string('statut', 20);
            $table->text('motif_annulation')->nullable();
            $table->timestampsTz();
            $table->foreign('livreur_id')->references('id')->on('users')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE livraisons ADD CONSTRAINT livraisons_statut_check CHECK (statut IN ('proposee','acceptee','en_cours','annulee','livree'))");

        // Les transactions escrow portent déjà un idempotency_key unique ; la mission
        // reference la transaction par son identifiant logique.
    }

    public function down(): void
    {
        Schema::dropIfExists('livraisons');
    }
};
