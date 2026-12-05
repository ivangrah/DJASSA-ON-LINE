<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('publicites', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->string('titre', 150);
            $table->string('sous_titre')->nullable();
            $table->string('image_url', 2048)->nullable();
            $table->string('cta_label', 50)->nullable();
            $table->string('cta_url', 2048)->nullable();
            $table->string('type', 10);
            $table->boolean('actif')->default(true);
            $table->integer('ordre')->default(0);
            $table->timestampTz('date_debut')->nullable();
            $table->timestampTz('date_fin')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE publicites ADD CONSTRAINT publicites_type_check CHECK (type IN ('pub','promo'))");
        DB::statement('CREATE INDEX idx_publicites_type_actif_ordre ON publicites (type, actif, ordre)');
    }
    public function down(): void { Schema::dropIfExists('publicites'); }
};
