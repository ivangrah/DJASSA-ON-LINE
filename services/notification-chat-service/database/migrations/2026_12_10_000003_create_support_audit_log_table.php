<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Journal d'audit APPEND-ONLY des actions support (notification-chat-service).
 *
 * ADR 0003 impose la journalisation des actions admin. Le journal hash-chainé
 * de référence (`admin_audit_log`) vit dans auth-subscription-service : on ne
 * peut pas y écrire en transaction depuis ce service sans casser
 * l'atomicité de l'action support. Ce journal local est donc la source de
 * vérité du support (complet, transactionnel), append-only en base.
 *
 * Append-only garanti par trigger : aucune mise à jour ni suppression.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_audit_log', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('ticket_id');
            $table->uuid('actor_id')->nullable();
            $table->string('actor_role', 20)->nullable();
            $table->string('action', 60);
            $table->jsonb('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            // created_at seulement : pas d'updated_at (journal append-only).
            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->index(['ticket_id', 'created_at'], 'idx_support_audit_ticket');
            $table->index(['action'], 'idx_support_audit_action');
        });

        DB::statement("ALTER TABLE support_audit_log ADD CONSTRAINT support_audit_action_check CHECK (action IN ('ticket.created','ticket.replied','ticket.status_changed','ticket.closed','ticket.assigned'))");
        DB::statement("ALTER TABLE support_audit_log ADD CONSTRAINT support_audit_role_check CHECK (actor_role IS NULL OR actor_role IN ('particulier','vendeur_pro','livreur','admin','system'))");

        // Append-only : le trigger bloque UPDATE et DELETE (comme admin_audit_log).
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION support_audit_log_deny_mutation() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'support_audit_log est append-only : % interdit', TG_OP USING ERRCODE = '55000';
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER trg_support_audit_log_no_mutation
            BEFORE UPDATE OR DELETE ON support_audit_log
            FOR EACH ROW EXECUTE FUNCTION support_audit_log_deny_mutation()
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_support_audit_log_no_mutation ON support_audit_log');
        DB::statement('DROP FUNCTION IF EXISTS support_audit_log_deny_mutation()');
        Schema::dropIfExists('support_audit_log');
    }
};
