<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P1) — domaines de statuts validés en base.
 *
 * Ajout additif uniquement : aucune colonne, aucune donnée modifiée.
 * `users.statut` n'était validé que côté applicatif et
 * `candidatures_livreur.statut` n'avait aucun CHECK (seul le statut dérivé
 * `users.statut_livreur` en avait un). Les domaines reprennent les enums
 * existants (`actif|suspendu` ; `pending|approved|rejected|suspended`).
 * Échoue sans rien modifier si des lignes dev/prod sont déjà hors domaine.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_statut_check CHECK (statut IN ('actif', 'suspendu'))");

        DB::statement("ALTER TABLE candidatures_livreur ADD CONSTRAINT candidatures_livreur_statut_check CHECK (statut IN ('pending', 'approved', 'rejected', 'suspended'))");
        DB::statement("ALTER TABLE candidatures_livreur ADD CONSTRAINT candidatures_livreur_statut_precedent_check CHECK (statut_precedent IS NULL OR statut_precedent IN ('pending', 'approved', 'rejected', 'suspended'))");

        DB::statement("ALTER TABLE candidatures_livreur_historique ADD CONSTRAINT candidatures_historique_statut_nouveau_check CHECK (statut_nouveau IN ('pending', 'approved', 'rejected', 'suspended'))");
        DB::statement("ALTER TABLE candidatures_livreur_historique ADD CONSTRAINT candidatures_historique_statut_precedent_check CHECK (statut_precedent IS NULL OR statut_precedent IN ('pending', 'approved', 'rejected', 'suspended'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE candidatures_livreur_historique DROP CONSTRAINT IF EXISTS candidatures_historique_statut_precedent_check');
        DB::statement('ALTER TABLE candidatures_livreur_historique DROP CONSTRAINT IF EXISTS candidatures_historique_statut_nouveau_check');
        DB::statement('ALTER TABLE candidatures_livreur DROP CONSTRAINT IF EXISTS candidatures_livreur_statut_precedent_check');
        DB::statement('ALTER TABLE candidatures_livreur DROP CONSTRAINT IF EXISTS candidatures_livreur_statut_check');
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_statut_check');
    }
};
