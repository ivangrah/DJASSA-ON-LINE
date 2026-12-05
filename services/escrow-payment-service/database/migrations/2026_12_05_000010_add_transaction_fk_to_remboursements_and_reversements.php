<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 7 (revue DBA, P1) — FK intra-service remboursements / reversements.
 *
 * Ajout additif uniquement : deux clés étrangères vers `transactions`
 * (même base, même domaine — pas de FK cross-service), aucune donnée
 * modifiée. `ON DELETE RESTRICT` : historique financier jamais effacé
 * en cascade. Échoue sans rien modifier si des orphelins existent déjà
 * (à contrôler avant application, cf. rapport Lot 7).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE remboursements ADD CONSTRAINT remboursements_transaction_fk FOREIGN KEY (transaction_id) REFERENCES transactions (id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE reversements ADD CONSTRAINT reversements_transaction_fk FOREIGN KEY (transaction_id) REFERENCES transactions (id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE reversements DROP CONSTRAINT IF EXISTS reversements_transaction_fk');
        DB::statement('ALTER TABLE remboursements DROP CONSTRAINT IF EXISTS remboursements_transaction_fk');
    }
};
