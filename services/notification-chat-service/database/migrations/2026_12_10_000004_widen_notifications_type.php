<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Élargit notifications.type de varchar(30) à varchar(64).
 *
 * Contexte : ConsumeChatEvents tronque l'événement à 30 caractères
 * (mb_substr($event, 0, 30)) parce que `escrow.cash_rendezvous_proposed`
 * et `escrow.cash_rendezvous_accepted` font 31 caractères. L'élargissement
 * de colonne est compatible avec l'ancien code (qui écrit toujours des
 * valeurs tronquées à 30) comme avec le nouveau : aucun autre changement
 * de schéma, aucune colonne supprimée.
 *
 * Le backfill ci-dessous répare les types tronqués déjà écrits en base
 * (UPDATE ciblés sur les deux seules valeurs tronquées connues). Vérifié
 * sur djassa_chat_db avant application : aucune ligne tronquée en live
 * (1 seule notification `troc.offre_created`) — le backfill ne touche
 * donc aucune donnée réelle, il sert pour les bases où des lignes
 * tronquées existent déjà.
 *
 * down() : retour à varchar(30). Les valeurs de plus de 30 caractères
 * sont d'abord re-tronquées à 30 (LEFT(type, 30)) : un rollback perd
 * donc volontairement le dernier caractère des types de 31 caractères
 * (`...proposed` redevient `...propose`), faute de quoi le ALTER
 * échouerait sur ces lignes. C'est le comportement attendu et documenté
 * ici, pas une perte silencieuse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->string('type', 64)->change();
        });

        // Réparation des types tronqués à 30 par l'ancien code.
        DB::table('notifications')
            ->where('type', 'escrow.cash_rendezvous_propose')
            ->update(['type' => 'escrow.cash_rendezvous_proposed']);
        DB::table('notifications')
            ->where('type', 'escrow.cash_rendezvous_accepte')
            ->update(['type' => 'escrow.cash_rendezvous_accepted']);
    }

    public function down(): void
    {
        // Les types de plus de 30 caractères ne peuvent pas survivre au
        // retour à varchar(30) : re-troncature explicite avant le ALTER
        // (voir l'en-tête — perte du dernier caractère, assumée).
        DB::statement('UPDATE notifications SET type = LEFT(type, 30) WHERE char_length(type) > 30');

        Schema::table('notifications', function (Blueprint $table): void {
            $table->string('type', 30)->change();
        });
    }
};
