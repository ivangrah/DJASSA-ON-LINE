<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tickets du service client (notification-chat-service, base djassa_chat_db).
 *
 * `demandeur_id` est un UUID LOGIQUE : la table `users` vit dans
 * djassa_auth_db (règle Database-per-Service) — aucune FK cross-base.
 * `demandeur_role` est un instantané du rôle au moment de l'ouverture : la
 * file admin n'a ainsi pas à rappeler auth pour trier par rôle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            // Référence logique cross-service (pas de FK : autre base).
            $table->uuid('demandeur_id');
            // Instantané du rôle : particulier | vendeur_pro | livreur.
            $table->string('demandeur_role', 20);
            $table->string('categorie', 40);
            $table->string('sujet', 180);
            $table->string('statut', 20)->default('ouvert');
            $table->string('priorite', 10)->default('normale');
            // Référence métier optionnelle (transaction escrow, article, troc) :
            // UUID logique, jamais de FK cross-service.
            $table->string('reference_metier', 191)->nullable();
            $table->uuid('assigned_admin_id')->nullable();
            $table->timestampTz('derniere_reponse_at')->nullable();
            $table->timestampTz('clos_le')->nullable();
            $table->timestampsTz();

            $table->index(['demandeur_id', 'created_at'], 'idx_support_tickets_demandeur');
            $table->index(['statut', 'created_at'], 'idx_support_tickets_statut');
            $table->index(['categorie'], 'idx_support_tickets_categorie');
            $table->index(['reference_metier'], 'idx_support_tickets_reference');
        });

        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_statut_check CHECK (statut IN ('ouvert','traite','clos'))");
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_priorite_check CHECK (priorite IN ('basse','normale','haute'))");
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_role_check CHECK (demandeur_role IN ('particulier','vendeur_pro','livreur'))");
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_categorie_check CHECK (categorie IN ('probleme_commande','probleme_livraison','probleme_paiement','probleme_compte','probleme_boutique','contestation_produit','autre'))");
        // Un ticket clos porte forcément sa date de clôture.
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_clos_check CHECK ((statut = 'clos') = (clos_le IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('support_tickets');
    }
};
