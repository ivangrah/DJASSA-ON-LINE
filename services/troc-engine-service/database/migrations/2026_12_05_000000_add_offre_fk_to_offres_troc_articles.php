<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P1) — FK intra-service pivot offres / articles.
 *
 * Ajout additif uniquement : une clé étrangère (même base, même domaine),
 * aucune donnée modifiée. `article_offert_id` reste une référence logique
 * cross-service (catalogue), sans FK. `ON DELETE RESTRICT` : pas de
 * suppression en cascade du pivot. Échoue sans rien modifier si des
 * `offre_troc_id` orphelins existent déjà (à contrôler avant application).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE offres_troc_articles ADD CONSTRAINT offres_troc_articles_offre_fk FOREIGN KEY (offre_troc_id) REFERENCES offres_troc (id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE offres_troc_articles DROP CONSTRAINT IF EXISTS offres_troc_articles_offre_fk');
    }
};
