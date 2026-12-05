<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P1) — FK conversations + unicité sans article.
 *
 * Ajout additif uniquement : deux FK intra-service (`messages`,
 * `deals` -> `conversations`, même base) et un index unique partiel,
 * aucune donnée modifiée, contrainte existante conservée.
 * L'unique historique `(participant_1, participant_2, article_id)` ne
 * protège pas le cas `article_id IS NULL` (NULL distincts en PostgreSQL) :
 * l'index partiel bouche ce trou sans toucher à l'ancien unique.
 * Échoue sans rien modifier si doublons/orphelins existent déjà.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_conversation_fk FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE deals ADD CONSTRAINT deals_conversation_fk FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE RESTRICT');
        DB::statement('CREATE UNIQUE INDEX conversations_p1p2_sans_article_unique ON conversations (participant_1, participant_2) WHERE article_id IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS conversations_p1p2_sans_article_unique');
        DB::statement('ALTER TABLE deals DROP CONSTRAINT IF EXISTS deals_conversation_fk');
        DB::statement('ALTER TABLE messages DROP CONSTRAINT IF EXISTS messages_conversation_fk');
    }
};
