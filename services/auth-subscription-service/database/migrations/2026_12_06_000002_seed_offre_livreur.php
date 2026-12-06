<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 2.1 (EXPAND) — offre catalogue « livreur » : 5 000 FCFA / 30 jours.
 *
 * Seed idempotent : ON CONFLICT (code) DO NOTHING sur la contrainte unique
 * existante de offres_abonnement.code. Colonnes réelles de la table
 * (2026_11_22_000005 + 2026_11_22_000010) : code, nom, description,
 * montant_fcfa, duree_jours, avantages, actif, role_cible, max_articles,
 * is_featured, timestamps. Aucune offre existante n'est modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "INSERT INTO offres_abonnement "
            .'(code, nom, description, montant_fcfa, duree_jours, avantages, actif, role_cible, max_articles, is_featured, created_at, updated_at) '
            ."VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, now(), now()) "
            .'ON CONFLICT (code) DO NOTHING',
            [
                'livreur',
                'Livreur',
                'Abonnement livreur Djassa — 30 jours.',
                5000,
                30,
                '[]',
                true,
                'livreur',
                null,
                false,
            ]
        );
    }

    public function down(): void
    {
        $livreurs = (int) DB::table('abonnements')->where('formule', 'livreur')->count();

        if ($livreurs > 0) {
            throw new RuntimeException(
                'Rollback refusé : '.$livreurs.' abonnement(s) « livreur » existe(nt). '
                .'Supprimer l offre catalogue les priverait de définition. Migration manuelle requise.'
            );
        }

        DB::table('offres_abonnement')->where('code', 'livreur')->delete();
    }
};
