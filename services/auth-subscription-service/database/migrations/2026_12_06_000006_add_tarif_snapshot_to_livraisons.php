<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.2 (EXPAND) — snapshot du tarif à l'attribution de la mission.
 *
 * La table des missions est `livraisons` (modèle Livraison /
 * MissionLivreurService) : elle ne portait ni commune de destination ni
 * montant figé. Ajout additif nullable uniquement : le tarif courant du
 * livreur (livreur_tarifs) peut évoluer après l'attribution, la mission
 * garde le montant convenu au moment de l'attribution. Le down() refuse
 * si un snapshot ou une commune est déjà renseigné.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::table('livraisons', function (Blueprint $table): void {
            if (! Schema::hasColumn('livraisons', 'tarif_snapshot_fcfa')) {
                $table->decimal('tarif_snapshot_fcfa', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('livraisons', 'commune_destination')) {
                $table->string('commune_destination', 80)->nullable();
            }
        });

        DB::statement('ALTER TABLE livraisons ADD CONSTRAINT livraisons_tarif_snapshot_check CHECK (tarif_snapshot_fcfa IS NULL OR tarif_snapshot_fcfa > 0)');
    }

    public function down(): void
    {
        $lignes = (int) DB::table('livraisons')
            ->where(function ($q): void {
                $q->whereNotNull('tarif_snapshot_fcfa')->orWhereNotNull('commune_destination');
            })->count();

        if ($lignes > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$lignes.' mission(s) avec tarif snapshot / commune du Lot 2.2. '
                .'Supprimer les colonnes perdrait le montant figé à l attribution. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement('ALTER TABLE livraisons DROP CONSTRAINT IF EXISTS livraisons_tarif_snapshot_check');

        Schema::table('livraisons', function (Blueprint $table): void {
            $colonnes = array_filter(
                ['tarif_snapshot_fcfa', 'commune_destination'],
                fn (string $c): bool => Schema::hasColumn('livraisons', $c)
            );
            if ($colonnes !== []) {
                $table->dropColumn(array_values($colonnes));
            }
        });
    }
};
