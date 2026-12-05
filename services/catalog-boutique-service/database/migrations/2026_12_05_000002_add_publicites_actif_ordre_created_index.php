<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P2) — index de diffusion des publicités actives.
 *
 * Ajout additif uniquement : un index, aucune donnée modifiée.
 * Le seul index existant (`type, actif, ordre`) ne couvre ni la sélection
 * `actif = true` ni le tri public `ordre, created_at DESC`
 * (PubliciteController::index / scope actif du modèle).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX idx_publicites_actif_ordre_created ON publicites (actif, ordre, created_at DESC)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_publicites_actif_ordre_created');
    }
};
