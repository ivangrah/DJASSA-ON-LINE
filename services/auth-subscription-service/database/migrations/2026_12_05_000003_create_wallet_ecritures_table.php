<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schéma wallet gelé (revue DBA) : ledger append-only `wallet_ecritures`.
 *
 * Chaque mouvement de solde est une écriture immuable (sens, montant,
 * solde après, clé d'idempotence unique). Le solde du compte reste la
 * somme des écritures, matérialisée par `users.solde_portefeuille`
 * (contrôle CHECK >= 0) mis à jour dans la même transaction que l'écriture.
 * `transaction_ref` est un UUID logique du service appelant (aucune FK
 * cross-service) ; `cle_compensation` garantit au plus une compensation
 * par reversement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_ecritures', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('user_id');
            $table->string('sens', 20);                  // credit | debit | compensation
            $table->decimal('montant', 12, 2);
            $table->decimal('solde_apres', 12, 2);
            $table->uuid('transaction_ref')->nullable(); // UUID logique (service appelant)
            $table->string('source_type', 50)->nullable();
            $table->uuid('source_id')->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->string('cle_compensation', 191)->nullable();
            $table->timestampTz('created_at')->nullable();
        });

        DB::statement('ALTER TABLE wallet_ecritures ADD CONSTRAINT wallet_ecritures_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE wallet_ecritures ADD CONSTRAINT wallet_ecritures_sens_check CHECK (sens IN ('credit', 'debit', 'compensation'))");
        DB::statement('ALTER TABLE wallet_ecritures ADD CONSTRAINT wallet_ecritures_montant_check CHECK (montant > 0)');
        DB::statement('ALTER TABLE wallet_ecritures ADD CONSTRAINT wallet_ecritures_solde_check CHECK (solde_apres >= 0)');
        DB::statement('CREATE INDEX idx_wallet_ecritures_user_created ON wallet_ecritures (user_id, created_at)');
        DB::statement("CREATE UNIQUE INDEX uniq_wallet_ecritures_compensation ON wallet_ecritures (cle_compensation) WHERE cle_compensation IS NOT NULL AND sens = 'compensation'");

        // Un solde ne peut jamais devenir négatif, même par un bug applicatif.
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_solde_portefeuille_check CHECK (solde_portefeuille >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_solde_portefeuille_check');
        Schema::dropIfExists('wallet_ecritures');
    }
};
