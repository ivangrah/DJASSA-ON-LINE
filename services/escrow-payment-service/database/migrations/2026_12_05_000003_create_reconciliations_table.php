<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 6 : rapport de réconciliation séquestre ↔ GeniusPay.
 *
 * Une ligne par élément examiné (transaction, remboursement, reversement),
 * regroupée par `run_id`. Aucune donnée secrète n'y est écrite : ni PIN, ni
 * clé GeniusPay, uniquement des références d'opération et des statuts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliations', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('run_id');
            $table->timestampTz('executee_le');
            $table->string('mode', 12);                 // dry_run | correction
            $table->string('entite', 16);               // transaction | remboursement | reversement
            $table->uuid('entite_id')->nullable();
            $table->string('reference', 191)->nullable();
            $table->string('statut_local', 20);
            $table->string('statut_distant', 20)->nullable();
            $table->string('classification', 16);       // concordant | en_attente | divergent | non_verifiable
            $table->string('gravite', 16)->nullable();  // avertissement | critique
            $table->string('action', 32)->default('aucune');
            $table->boolean('appliquee')->default(false);
            $table->string('message', 255)->nullable();
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_mode_check CHECK (mode IN ('dry_run','correction'))");
        DB::statement("ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_entite_check CHECK (entite IN ('transaction','remboursement','reversement'))");
        DB::statement("ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_classification_check CHECK (classification IN ('concordant','en_attente','divergent','non_verifiable'))");
        DB::statement("ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_gravite_check CHECK (gravite IS NULL OR gravite IN ('avertissement','critique'))");
        DB::statement('CREATE INDEX idx_reconciliations_run ON reconciliations (run_id)');
        DB::statement('CREATE INDEX idx_reconciliations_entite ON reconciliations (entite, entite_id)');
        DB::statement('CREATE INDEX idx_reconciliations_classification ON reconciliations (classification)');
        DB::statement('CREATE INDEX idx_reconciliations_executee ON reconciliations (executee_le)');
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliations');
    }
};
