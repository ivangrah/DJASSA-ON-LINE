<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motif de refus d'une mission (V1.3, FR-56) : le livreur peut refuser une
 * mission proposée en précisant la raison. Champ distinct de `motif_annulation`
 * (annulation admin/suspension) pour garder l'historique lisible : une mission
 * `refusee` reste consultable et ne bloque plus la transaction, l'admin pouvant
 * réattribuer une nouvelle mission au même transaction_ref.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('livraisons', function (Blueprint $table): void {
            $table->text('motif_refus')->nullable()->after('motif_annulation');
        });
    }

    public function down(): void
    {
        Schema::table('livraisons', function (Blueprint $table): void {
            $table->dropColumn('motif_refus');
        });
    }
};
