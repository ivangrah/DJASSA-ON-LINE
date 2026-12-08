<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Statuts de campagne observables + compteurs d'envoi.
 * Statut : queued -> sending -> sent | failed | partially_failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_campaigns', function (Blueprint $table): void {
            $table->unsignedInteger('sent_count')->default(0)->after('destinataires_count');
            $table->unsignedInteger('failed_count')->default(0)->after('sent_count');
            $table->string('error_message', 500)->nullable()->after('statut');
        });

        // Statut et compteurs validés en base, en plus de la validation applicative.
        DB::statement("ALTER TABLE admin_campaigns ADD CONSTRAINT admin_campaigns_statut_check CHECK (statut IN ('queued','sending','sent','failed','partially_failed'))");
        DB::statement('ALTER TABLE admin_campaigns ADD CONSTRAINT admin_campaigns_compteurs_check CHECK (sent_count >= 0 AND failed_count >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE admin_campaigns DROP CONSTRAINT IF EXISTS admin_campaigns_statut_check');
        DB::statement('ALTER TABLE admin_campaigns DROP CONSTRAINT IF EXISTS admin_campaigns_compteurs_check');
        Schema::table('admin_campaigns', function (Blueprint $table): void {
            $table->dropColumn(['sent_count', 'failed_count', 'error_message']);
        });
    }
};
