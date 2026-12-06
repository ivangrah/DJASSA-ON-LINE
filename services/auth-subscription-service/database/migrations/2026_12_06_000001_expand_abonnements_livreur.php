<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.1 (EXPAND) — domaine abonnement : formule « livreur », horodatage
 * d'annulation, garde-fous montant/statut et index de lecture/anti-doublon.
 *
 * Additif uniquement : aucune colonne ni donnée existante n'est supprimée ni
 * réécrite. Le down() refuse le retour en arrière si le nouveau domaine est
 * déjà utilisé (formule « livreur » ou cancelled_at renseigné), pour ne pas
 * rendre des lignes invalides ni perdre l'horodatage d'annulation.
 * Pattern de remplacement du CHECK : même patron que
 * 2026_11_25_000001_add_livreur_to_users_role_check.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Session DDL dédiée : verrou borné, jamais via PgBouncer transaction.
        DB::statement("SET LOCAL lock_timeout = '2s'");

        if (! Schema::hasColumn('abonnements', 'cancelled_at')) {
            Schema::table('abonnements', function (Blueprint $table): void {
                $table->timestampTz('cancelled_at')->nullable();
            });
        }

        DB::statement('ALTER TABLE abonnements DROP CONSTRAINT IF EXISTS abonnements_formule_check');
        DB::statement("ALTER TABLE abonnements ADD CONSTRAINT abonnements_formule_check CHECK (formule IN ('gratuit','pro','livreur'))");

        // Sens unique de l'annulation : statut annulé ⟺ cancelled_at renseigné.
        DB::statement("ALTER TABLE abonnements ADD CONSTRAINT abonnements_cancelled_at_check CHECK ((statut = 'cancelled') = (cancelled_at IS NOT NULL))");
        DB::statement('ALTER TABLE abonnements ADD CONSTRAINT abonnements_montant_fcfa_check CHECK (montant_fcfa >= 0)');

        DB::statement('CREATE INDEX idx_abonnements_user_formule_statut_fin ON abonnements (utilisateur_id, formule, statut, fin_at DESC)');
        DB::statement('CREATE INDEX idx_abonnements_geniuspay_ref ON abonnements (geniuspay_ref)');
        // Anti-double-pending : un seul abonnement en attente par (utilisateur, formule).
        DB::statement("CREATE UNIQUE INDEX uniq_abonnements_pending ON abonnements (utilisateur_id, formule) WHERE statut = 'pending'");
    }

    public function down(): void
    {
        $livreurs = (int) DB::table('abonnements')->where('formule', 'livreur')->count();
        $annules = (int) DB::table('abonnements')->whereNotNull('cancelled_at')->count();

        if ($livreurs > 0 || $annules > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$livreurs.' abonnement(s) « livreur » et '.$annules
                .' cancelled_at renseigné(s). Restaurer l ancien schéma les invaliderait '
                .'ou perdrait l horodatage d annulation. Migration manuelle requise.'
            );
        }

        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement('DROP INDEX IF EXISTS uniq_abonnements_pending');
        DB::statement('DROP INDEX IF EXISTS idx_abonnements_geniuspay_ref');
        DB::statement('DROP INDEX IF EXISTS idx_abonnements_user_formule_statut_fin');
        DB::statement('ALTER TABLE abonnements DROP CONSTRAINT IF EXISTS abonnements_montant_fcfa_check');
        DB::statement('ALTER TABLE abonnements DROP CONSTRAINT IF EXISTS abonnements_cancelled_at_check');
        DB::statement('ALTER TABLE abonnements DROP CONSTRAINT IF EXISTS abonnements_formule_check');
        DB::statement("ALTER TABLE abonnements ADD CONSTRAINT abonnements_formule_check CHECK (formule IN ('gratuit','pro'))");

        if (Schema::hasColumn('abonnements', 'cancelled_at')) {
            Schema::table('abonnements', function (Blueprint $table): void {
                $table->dropColumn('cancelled_at');
            });
        }
    }
};
