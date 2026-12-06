<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2.1 (EXPAND) — durcissement admin : journal d'audit chaîné append-only
 * et enrollment MFA (TOTP), codes de récupération et challenges.
 *
 * Conception validée, implémentée telle quelle. Aucun rôle PostgreSQL ni
 * GRANT créé dans ce lot (contract ultérieur, après bascule du rôle app —
 * l'application tourne encore en superuser postgres). actor_id est un UUID
 * logique sans FK : le journal doit survivre à la suppression du compte.
 * ip_address INET est forensique (jamais exposée) ; seul ip_hmac (BYTEA 32)
 * a vocation à sortir du service. Triggers append-only opposables même à
 * un UPDATE/DELETE applicatif ; le down() refuse si des lignes existent.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement('CREATE SEQUENCE admin_audit_log_seq START WITH 1');

        Schema::create('admin_audit_log', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->bigInteger('seq')->default(DB::raw("nextval('admin_audit_log_seq')"))->unique();
            $table->uuid('event_id')->unique();
            $table->binary('prev_hash');
            $table->binary('payload_hash');
            $table->binary('entry_hash')->unique();
            $table->uuid('actor_id')->nullable();              // UUID logique, aucune FK (survie au compte)
            $table->string('actor_role', 20);
            $table->string('action', 64);
            $table->string('resource_type', 64)->nullable();
            $table->string('resource_id', 64)->nullable();
            $table->string('service', 32);
            $table->string('outcome', 16);
            $table->ipAddress('ip_address')->nullable();       // INET forensique, jamais exposée
            $table->binary('ip_hmac')->nullable();
            $table->uuid('correlation_id')->nullable();
            $table->jsonb('details')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement('ALTER SEQUENCE admin_audit_log_seq OWNED BY admin_audit_log.seq');
        DB::statement('ALTER TABLE admin_audit_log ADD CONSTRAINT admin_audit_log_prev_hash_check CHECK (octet_length(prev_hash) = 32)');
        DB::statement('ALTER TABLE admin_audit_log ADD CONSTRAINT admin_audit_log_payload_hash_check CHECK (octet_length(payload_hash) = 32)');
        DB::statement('ALTER TABLE admin_audit_log ADD CONSTRAINT admin_audit_log_entry_hash_check CHECK (octet_length(entry_hash) = 32)');
        DB::statement("ALTER TABLE admin_audit_log ADD CONSTRAINT admin_audit_log_actor_role_check CHECK (actor_role IN ('admin','particulier','vendeur_pro','livreur','system','unknown'))");
        DB::statement("ALTER TABLE admin_audit_log ADD CONSTRAINT admin_audit_log_outcome_check CHECK (outcome IN ('attempted','success','failure','denied'))");
        DB::statement('ALTER TABLE admin_audit_log ADD CONSTRAINT admin_audit_log_ip_hmac_check CHECK (ip_hmac IS NULL OR octet_length(ip_hmac) = 32)');
        DB::statement('ALTER TABLE admin_audit_log ADD CONSTRAINT admin_audit_log_details_size_check CHECK (octet_length(details::text) <= 8192)');

        // Append-only : UPDATE/DELETE ligne par ligne et TRUNCATE rejetés en base.
        DB::statement(
            'CREATE OR REPLACE FUNCTION admin_audit_log_deny_mutation() RETURNS trigger '
            .'LANGUAGE plpgsql AS $$ BEGIN '
            ."RAISE EXCEPTION 'admin_audit_log est append-only : % interdit', TG_OP USING ERRCODE = '55000'; "
            .'RETURN NULL; END; $$'
        );
        DB::statement(
            'CREATE TRIGGER trg_admin_audit_log_no_mutation '
            .'BEFORE UPDATE OR DELETE ON admin_audit_log '
            .'FOR EACH ROW EXECUTE FUNCTION admin_audit_log_deny_mutation()'
        );
        DB::statement(
            'CREATE TRIGGER trg_admin_audit_log_no_truncate '
            .'BEFORE TRUNCATE ON admin_audit_log '
            .'FOR EACH STATEMENT EXECUTE FUNCTION admin_audit_log_deny_mutation()'
        );

        // Denylist récursive sur details : aucune clé secrète (même imbriquée) ne peut y entrer.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION admin_audit_log_jsonb_has_denied_key(payload jsonb)
            RETURNS boolean
            LANGUAGE plpgsql
            IMMUTABLE
            AS $$
            DECLARE
                denied CONSTANT text[] := ARRAY[
                    'pin','pin_hash','password','password_hash','passwd',
                    'token','access_token','refresh_token','auth_token','id_token',
                    'secret','client_secret','api_secret','api_key','apikey',
                    'hmac','hmac_secret','pepper','otp','authorization',
                    'mfa_secret','totp_secret','secret_encrypted','code_hash',
                    'geniuspay_api_key','geniuspay_api_secret','geniuspay_webhook_secret'
                ];
                k text;
                v jsonb;
            BEGIN
                IF payload IS NULL THEN
                    RETURN false;
                END IF;
                IF jsonb_typeof(payload) = 'object' THEN
                    FOR k IN SELECT jsonb_object_keys(payload) LOOP
                        IF lower(k) = ANY (denied) THEN
                            RETURN true;
                        END IF;
                        IF admin_audit_log_jsonb_has_denied_key(payload -> k) THEN
                            RETURN true;
                        END IF;
                    END LOOP;
                ELSIF jsonb_typeof(payload) = 'array' THEN
                    FOR v IN SELECT value FROM jsonb_array_elements(payload) LOOP
                        IF admin_audit_log_jsonb_has_denied_key(v) THEN
                            RETURN true;
                        END IF;
                    END LOOP;
                END IF;
                RETURN false;
            END;
            $$
            SQL);
        DB::statement(
            'CREATE OR REPLACE FUNCTION admin_audit_log_check_details() RETURNS trigger '
            .'LANGUAGE plpgsql AS $$ BEGIN '
            .'IF NEW.details IS NOT NULL AND admin_audit_log_jsonb_has_denied_key(NEW.details) THEN '
            ."RAISE EXCEPTION 'admin_audit_log.details contient une clé interdite (secret)' USING ERRCODE = '23514'; "
            .'END IF; RETURN NEW; END; $$'
        );
        DB::statement(
            'CREATE TRIGGER trg_admin_audit_log_details_denylist '
            .'BEFORE INSERT ON admin_audit_log '
            .'FOR EACH ROW EXECUTE FUNCTION admin_audit_log_check_details()'
        );

        DB::statement('CREATE INDEX idx_admin_audit_log_actor_created ON admin_audit_log (actor_id, created_at DESC)');
        DB::statement('CREATE INDEX idx_admin_audit_log_action_created ON admin_audit_log (action, created_at DESC)');
        DB::statement('CREATE INDEX idx_admin_audit_log_resource_created ON admin_audit_log (resource_type, resource_id, created_at DESC)');
        DB::statement('CREATE INDEX idx_admin_audit_log_correlation ON admin_audit_log (correlation_id) WHERE correlation_id IS NOT NULL');

        Schema::create('admin_mfa_enrollments', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('user_id')->unique();
            $table->string('methode', 16)->default('totp');
            $table->string('statut', 16)->default('pending');
            $table->text('secret_encrypted')->nullable();
            $table->bigInteger('last_used_step')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('disabled_at')->nullable();
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE admin_mfa_enrollments ADD CONSTRAINT admin_mfa_enrollments_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        DB::statement("ALTER TABLE admin_mfa_enrollments ADD CONSTRAINT admin_mfa_enrollments_methode_check CHECK (methode IN ('totp'))");
        DB::statement("ALTER TABLE admin_mfa_enrollments ADD CONSTRAINT admin_mfa_enrollments_statut_check CHECK (statut IN ('pending','active','disabled'))");

        Schema::create('admin_mfa_recovery_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('enrollment_id');
            $table->binary('code_hash');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement('ALTER TABLE admin_mfa_recovery_codes ADD CONSTRAINT admin_mfa_recovery_codes_enrollment_fk FOREIGN KEY (enrollment_id) REFERENCES admin_mfa_enrollments (id) ON DELETE CASCADE');
        DB::statement('ALTER TABLE admin_mfa_recovery_codes ADD CONSTRAINT admin_mfa_recovery_codes_hash_check CHECK (octet_length(code_hash) = 32)');
        DB::statement('CREATE INDEX idx_admin_mfa_recovery_actifs ON admin_mfa_recovery_codes (enrollment_id, created_at DESC) WHERE used_at IS NULL AND revoked_at IS NULL');

        Schema::create('admin_mfa_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('user_id');
            $table->binary('token_hash')->unique();
            $table->timestampTz('expires_at');
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement('ALTER TABLE admin_mfa_challenges ADD CONSTRAINT admin_mfa_challenges_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        DB::statement('ALTER TABLE admin_mfa_challenges ADD CONSTRAINT admin_mfa_challenges_token_hash_check CHECK (octet_length(token_hash) = 32)');
        DB::statement('ALTER TABLE admin_mfa_challenges ADD CONSTRAINT admin_mfa_challenges_attempts_check CHECK (attempts >= 0 AND attempts <= 5)');
        DB::statement('CREATE INDEX idx_admin_mfa_challenges_user_created ON admin_mfa_challenges (user_id, created_at DESC)');
    }

    public function down(): void
    {
        $lignes = (int) DB::table('admin_audit_log')->count()
            + (int) DB::table('admin_mfa_enrollments')->count()
            + (int) DB::table('admin_mfa_recovery_codes')->count()
            + (int) DB::table('admin_mfa_challenges')->count();

        if ($lignes > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$lignes.' ligne(s) dans admin_audit_log / admin_mfa_*. '
                .'Le journal est append-only ; une migration manuelle est requise.'
            );
        }

        DB::statement('DROP TRIGGER IF EXISTS trg_admin_audit_log_details_denylist ON admin_audit_log');
        DB::statement('DROP TRIGGER IF EXISTS trg_admin_audit_log_no_truncate ON admin_audit_log');
        DB::statement('DROP TRIGGER IF EXISTS trg_admin_audit_log_no_mutation ON admin_audit_log');
        DB::statement('DROP FUNCTION IF EXISTS admin_audit_log_check_details()');
        DB::statement('DROP FUNCTION IF EXISTS admin_audit_log_deny_mutation()');
        DB::statement('DROP FUNCTION IF EXISTS admin_audit_log_jsonb_has_denied_key(jsonb)');

        Schema::dropIfExists('admin_mfa_recovery_codes');
        Schema::dropIfExists('admin_mfa_challenges');
        Schema::dropIfExists('admin_mfa_enrollments');
        Schema::dropIfExists('admin_audit_log');
        DB::statement('DROP SEQUENCE IF EXISTS admin_audit_log_seq');
    }
};
