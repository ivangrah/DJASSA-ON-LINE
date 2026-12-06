<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.3 (EXPAND) — attente d'attribution PERSISTANTE pour les missions.
 *
 * Avant ce lot, `livraisons.livreur_id` NOT NULL et un CHECK de statuts sans
 * valeur d'attente rendaient une mission sans livreur éligible
 * impossiblement persistable : l'« attente » était une absence de ligne,
 * invisible pour les déclencheurs différés, et la commune d'enlèvement
 * (connue à la création) était perdue.
 *
 * Ajouts additifs : commune_enlevement (où le livreur doit retirer le colis),
 * livreurs_exclus (JSONB, historique des livreurs ayant refusé cette
 * transaction — cohérent avec les lignes `refusee` conservées comme
 * historique par l index unique partiel existant), `livreur_id` nullable et
 * statut `en_attente` dans le domaine.
 *
 * Cohérence : (statut = 'en_attente') ⟺ (livreur_id IS NULL). Toute autre
 * ligne garde donc un livreur ; l attente n en a jamais.
 *
 * Unicité une seule ligne active par transaction : l index existant
 * `livraisons_transaction_ref_active_unique` (2026_12_04_000002) exclut
 * uniquement `refusee`/`annulee` ; `en_attente` en fait donc déjà partie —
 * une ligne en_attente et une ligne proposee ne peuvent pas coexister pour
 * la même transaction. Aucun ajout nécessaire sur ce point (vérifié).
 *
 * Garde exacte du down() : refus si (a) une ligne en_attente existe,
 * (b) un livreur_id NULL existe, ou (c) commune_enlevement / livreurs_exclus
 * non vides existent sur une ligne — quelle que soit son ancienneté
 * (garde volontairement plus stricte que « lignes actives seules » : le
 * rollback ne doit perdre ni l historique des exclusions ni la commune
 * d enlèvement des missions terminées). Si la garde passe, aucune donnée
 * du nouveau domaine ne serait perdue par le retour au schéma antérieur.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::table('livraisons', function (Blueprint $table): void {
            if (! Schema::hasColumn('livraisons', 'commune_enlevement')) {
                $table->string('commune_enlevement', 80)->nullable();
            }
            if (! Schema::hasColumn('livraisons', 'livreurs_exclus')) {
                $table->jsonb('livreurs_exclus')->default(DB::raw("'[]'::jsonb"));
            }
        });

        DB::statement('ALTER TABLE livraisons ALTER COLUMN livreur_id DROP NOT NULL');

        DB::statement('ALTER TABLE livraisons DROP CONSTRAINT IF EXISTS livraisons_statut_check');
        DB::statement("ALTER TABLE livraisons ADD CONSTRAINT livraisons_statut_check CHECK (statut IN ('en_attente','proposee','acceptee','en_cours','annulee','livree','refusee','echec'))");

        DB::statement("ALTER TABLE livraisons ADD CONSTRAINT livraisons_en_attente_livreur_check CHECK ((statut = 'en_attente') = (livreur_id IS NULL))");
        DB::statement("ALTER TABLE livraisons ADD CONSTRAINT livraisons_livreurs_exclus_check CHECK (jsonb_typeof(livreurs_exclus) = 'array')");

        // Balayage des missions en attente par les déclencheurs différés.
        DB::statement("CREATE INDEX idx_livraisons_en_attente_created ON livraisons (statut, created_at) WHERE statut = 'en_attente'");
    }

    public function down(): void
    {
        $enAttente = (int) DB::table('livraisons')->where('statut', 'en_attente')->count();
        $sansLivreur = (int) DB::table('livraisons')->whereNull('livreur_id')->count();
        $aDonnees = (int) DB::table('livraisons')
            ->where(function ($q): void {
                $q->whereNotNull('commune_enlevement')
                    ->orWhereRaw("livreurs_exclus <> '[]'::jsonb");
            })->count();

        if ($enAttente > 0 || $sansLivreur > 0 || $aDonnees > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$enAttente.' mission(s) en_attente, '.$sansLivreur
                .' livreur_id NULL, '.$aDonnees.' ligne(s) avec commune_enlevement/livreurs_exclus. '
                .'Restaurer l ancien schéma les invaliderait ou perdrait ces données. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement('DROP INDEX IF EXISTS idx_livraisons_en_attente_created');
        DB::statement('ALTER TABLE livraisons DROP CONSTRAINT IF EXISTS livraisons_livreurs_exclus_check');
        DB::statement('ALTER TABLE livraisons DROP CONSTRAINT IF EXISTS livraisons_en_attente_livreur_check');
        DB::statement('ALTER TABLE livraisons DROP CONSTRAINT IF EXISTS livraisons_statut_check');
        DB::statement("ALTER TABLE livraisons ADD CONSTRAINT livraisons_statut_check CHECK (statut IN ('proposee','acceptee','en_cours','annulee','livree','refusee','echec'))");
        DB::statement('ALTER TABLE livraisons ALTER COLUMN livreur_id SET NOT NULL');

        Schema::table('livraisons', function (Blueprint $table): void {
            $colonnes = array_filter(
                ['commune_enlevement', 'livreurs_exclus'],
                fn (string $c): bool => Schema::hasColumn('livraisons', $c)
            );
            if ($colonnes !== []) {
                $table->dropColumn(array_values($colonnes));
            }
        });
    }
};
