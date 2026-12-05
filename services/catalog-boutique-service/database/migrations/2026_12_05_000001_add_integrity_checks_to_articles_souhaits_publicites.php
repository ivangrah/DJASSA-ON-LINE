<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P1) — CHECK d'intégrité catalogue restés libres.
 *
 * Ajout additif uniquement : aucune colonne, aucune donnée modifiée.
 * `articles.prix_flash` et `souhaits.budget_max` n'avaient pas de garde
 * `>= 0` ; `publicites` n'avait ni cohérence de fenêtre de diffusion
 * (`date_fin >= date_debut`) ni borne sur `ordre`.
 * Échoue sans rien modifier si des lignes sont déjà hors domaine.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE articles ADD CONSTRAINT articles_prix_flash_check CHECK (prix_flash IS NULL OR prix_flash >= 0)');
        DB::statement('ALTER TABLE souhaits ADD CONSTRAINT souhaits_budget_max_check CHECK (budget_max IS NULL OR budget_max >= 0)');
        DB::statement('ALTER TABLE publicites ADD CONSTRAINT publicites_dates_check CHECK (date_fin IS NULL OR date_debut IS NULL OR date_fin >= date_debut)');
        DB::statement('ALTER TABLE publicites ADD CONSTRAINT publicites_ordre_check CHECK (ordre >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE publicites DROP CONSTRAINT IF EXISTS publicites_ordre_check');
        DB::statement('ALTER TABLE publicites DROP CONSTRAINT IF EXISTS publicites_dates_check');
        DB::statement('ALTER TABLE souhaits DROP CONSTRAINT IF EXISTS souhaits_budget_max_check');
        DB::statement('ALTER TABLE articles DROP CONSTRAINT IF EXISTS articles_prix_flash_check');
    }
};
