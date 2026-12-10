<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fil de conversation d'un ticket de support.
 *
 * FK `ticket_id` INTRA-service (support_tickets est dans la même base) :
 * autorisée, avec ON DELETE CASCADE — un ticket supprimé emporte son fil.
 * `auteur_id` reste un UUID logique (la table users est dans une autre base).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_messages', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->uuid('auteur_id');
            $table->string('auteur_role', 20);
            $table->string('auteur_type', 20);
            $table->text('contenu');
            // Canal utilisé pour NOTIFIER ce message (pas pour le stocker).
            $table->string('canal_diffusion', 10)->nullable();
            $table->timestampTz('lu_le')->nullable();
            $table->timestampsTz();

            $table->index(['ticket_id', 'created_at'], 'idx_support_messages_ticket');
        });

        DB::statement("ALTER TABLE support_messages ADD CONSTRAINT support_messages_auteur_type_check CHECK (auteur_type IN ('demandeur','admin'))");
        DB::statement("ALTER TABLE support_messages ADD CONSTRAINT support_messages_role_check CHECK (auteur_role IN ('particulier','vendeur_pro','livreur','admin'))");
        DB::statement("ALTER TABLE support_messages ADD CONSTRAINT support_messages_canal_check CHECK (canal_diffusion IS NULL OR canal_diffusion IN ('email','sms','push','in_app'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
    }
};
