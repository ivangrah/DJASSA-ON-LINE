<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.2 (EXPAND) — KYC de la candidature livreur (table existante
 * `candidatures_livreur`, créée par 2026_11_25_000003) :
 * commune de résidence, zones couvertes (matching par communes), véhicule,
 * pièces justificatives (chemins de stockage privé applicatif, jamais
 * publics) et revue admin.
 *
 * Additif uniquement. Une seule candidature pending par utilisateur est
 * déjà garantie — plus fort — par l index unique partiel existant
 * `candidatures_livreur_active_user_uniq` (user_id) WHERE statut IN
 * ('pending','approved','suspended') : aucune contrainte ajoutée ici.
 *
 * Écart signalé au contrat gelé : `photo_path`, `motif_refus`,
 * `revu_par_uuid` et `revu_at` doublent fonctionnellement les colonnes
 * existantes `photo`, `motif_rejet`, `reviewed_by` (FK users ON DELETE SET
 * NULL) et `reviewed_at`. Les noms gelés sont créés tels quels pour le code
 * backend en cours ; la fusion des deux paires est un contract ultérieur.
 * Le down() refuse si des données du nouveau domaine existent.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::table('candidatures_livreur', function (Blueprint $table): void {
            if (! Schema::hasColumn('candidatures_livreur', 'commune_residence')) {
                $table->string('commune_residence', 80)->nullable();
            }
            if (! Schema::hasColumn('candidatures_livreur', 'zones_couvertes')) {
                $table->jsonb('zones_couvertes')->default(DB::raw("'[]'::jsonb"));
            }
            if (! Schema::hasColumn('candidatures_livreur', 'vehicule_type')) {
                $table->string('vehicule_type', 20)->nullable();
            }
            if (! Schema::hasColumn('candidatures_livreur', 'vehicule_immatriculation')) {
                $table->string('vehicule_immatriculation', 30)->nullable();
            }
            if (! Schema::hasColumn('candidatures_livreur', 'telephone_mobile_money')) {
                $table->string('telephone_mobile_money', 30)->nullable();
            }
            if (! Schema::hasColumn('candidatures_livreur', 'piece_recto_path')) {
                $table->text('piece_recto_path')->nullable();   // stockage privé applicatif
            }
            if (! Schema::hasColumn('candidatures_livreur', 'piece_verso_path')) {
                $table->text('piece_verso_path')->nullable();   // stockage privé applicatif
            }
            if (! Schema::hasColumn('candidatures_livreur', 'photo_path')) {
                $table->text('photo_path')->nullable();         // stockage privé applicatif
            }
            if (! Schema::hasColumn('candidatures_livreur', 'motif_refus')) {
                $table->text('motif_refus')->nullable();
            }
            if (! Schema::hasColumn('candidatures_livreur', 'revu_par_uuid')) {
                $table->uuid('revu_par_uuid')->nullable();
            }
            if (! Schema::hasColumn('candidatures_livreur', 'revu_at')) {
                $table->timestampTz('revu_at')->nullable();
            }
        });

        DB::statement("ALTER TABLE candidatures_livreur ADD CONSTRAINT candidatures_livreur_zones_check CHECK (jsonb_typeof(zones_couvertes) = 'array')");
        DB::statement("ALTER TABLE candidatures_livreur ADD CONSTRAINT candidatures_livreur_vehicule_type_check CHECK (vehicule_type IS NULL OR vehicule_type IN ('moto','voiture','velo','a_pied'))");
        DB::statement('ALTER TABLE candidatures_livreur ADD CONSTRAINT candidatures_livreur_revu_par_fk FOREIGN KEY (revu_par_uuid) REFERENCES users (id) ON DELETE SET NULL');

        // Matching par zones : recherche des candidatures couvrant une commune.
        DB::statement('CREATE INDEX idx_candidatures_livreur_zones_gin ON candidatures_livreur USING GIN (zones_couvertes)');
    }

    public function down(): void
    {
        $lignes = (int) DB::table('candidatures_livreur')
            ->where(function ($q): void {
                $q->whereNotNull('commune_residence')
                    ->orWhereRaw("zones_couvertes <> '[]'::jsonb")
                    ->orWhereNotNull('vehicule_type')
                    ->orWhereNotNull('vehicule_immatriculation')
                    ->orWhereNotNull('telephone_mobile_money')
                    ->orWhereNotNull('piece_recto_path')
                    ->orWhereNotNull('piece_verso_path')
                    ->orWhereNotNull('photo_path')
                    ->orWhereNotNull('motif_refus')
                    ->orWhereNotNull('revu_par_uuid')
                    ->orWhereNotNull('revu_at');
            })->count();

        if ($lignes > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$lignes.' candidature(s) avec des données KYC du Lot 2.2. '
                .'Supprimer les colonnes perdrait commune, zones, véhicule et pièces. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement('DROP INDEX IF EXISTS idx_candidatures_livreur_zones_gin');
        DB::statement('ALTER TABLE candidatures_livreur DROP CONSTRAINT IF EXISTS candidatures_livreur_revu_par_fk');
        DB::statement('ALTER TABLE candidatures_livreur DROP CONSTRAINT IF EXISTS candidatures_livreur_vehicule_type_check');
        DB::statement('ALTER TABLE candidatures_livreur DROP CONSTRAINT IF EXISTS candidatures_livreur_zones_check');

        Schema::table('candidatures_livreur', function (Blueprint $table): void {
            $colonnes = array_filter(
                ['commune_residence', 'zones_couvertes', 'vehicule_type', 'vehicule_immatriculation',
                    'telephone_mobile_money', 'piece_recto_path', 'piece_verso_path', 'photo_path',
                    'motif_refus', 'revu_par_uuid', 'revu_at'],
                fn (string $c): bool => Schema::hasColumn('candidatures_livreur', $c)
            );
            if ($colonnes !== []) {
                $table->dropColumn(array_values($colonnes));
            }
        });
    }
};
