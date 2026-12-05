<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P1) — FK intra-service articles -> boutiques.
 *
 * Ajout additif uniquement : une clé étrangère (même base, même domaine),
 * aucune donnée modifiée. La colonne nullable reste nullable.
 * `ON DELETE RESTRICT` : pas de suppression en cascade d'articles.
 * Échoue sans rien modifier si des `boutique_id` orphelins existent déjà
 * (à contrôler avant application, cf. rapport Lot 7).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE articles ADD CONSTRAINT articles_boutique_fk FOREIGN KEY (boutique_id) REFERENCES boutiques (id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE articles DROP CONSTRAINT IF EXISTS articles_boutique_fk');
    }
};
