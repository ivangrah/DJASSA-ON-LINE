<?php

namespace Database\Seeders;

use App\Models\Article;
use App\Models\Boutique;
use App\Models\Categorie;
use App\Models\Souhait;
use Illuminate\Database\Seeder;

/**
 * Jeu de données de test LOCAL uniquement (catalogue : boutique, articles,
 * catégories, souhaits). Refuse de s'exécuter en production.
 *
 * Les UUID utilisateurs sont des références logiques cross-service :
 * les passer via TEST_VENDEUR_UUID / TEST_PARTICULIER_UUID (récupérés
 * dans djassa_auth_db). Aucun mot de passe ici.
 */
class TestDataDevSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('TestDataDevSeeder interdit en production.');
        }

        $vendeurId = env('TEST_VENDEUR_UUID');
        $particulierId = env('TEST_PARTICULIER_UUID');
        if (! $vendeurId || ! $particulierId) {
            throw new \RuntimeException('TEST_VENDEUR_UUID et TEST_PARTICULIER_UUID requis.');
        }

        foreach ([
            ['electronique', 'Électronique'],
            ['informatique', 'Informatique'],
            ['mode', 'Mode'],
            ['maison', 'Maison & Meubles'],
            ['vehicules', 'Véhicules'],
            ['sport', 'Sport & Loisirs'],
        ] as [$slug, $nom]) {
            Categorie::firstOrCreate(['slug' => $slug], ['nom' => $nom]);
        }

        $boutique = Boutique::firstOrCreate(
            ['slug' => 'boutique-tests-djassa'],
            [
                'utilisateur_id' => $vendeurId,
                'nom_boutique' => 'Boutique Tests Djassa',
                'description' => 'Boutique de démonstration locale pour tester le catalogue Djassa (données fictives).',
                'telephone' => '+225 07 47 47 47 47',
                'categorie' => 'Électronique',
                'adresse' => 'Plateau, Rue des Jardins',
                'ville' => 'Abidjan',
                'is_active' => true,
                'verifie' => true,
                'accepte_troc' => true,
                'note_moyenne' => 4.8,
                'nombre_avis' => 12,
                'total_ventes' => 35,
            ],
        );

        $articlesNeufs = [
            [
                'titre' => 'Smartphone Galaxy A55 5G — 256 Go',
                'description' => 'Smartphone neuf scellé, garantie boutique 12 mois. Facture fournie — idéal pour tester le parcours achat séquestré.',
                'prix' => 185000, 'stock' => 6, 'categorie' => 'Électronique',
                'specs' => ['marque' => 'Samsung', 'stockage' => '256 Go', 'ram' => '8 Go'],
            ],
            [
                'titre' => 'Écouteurs Bluetooth sans fil Pro',
                'description' => 'Écouteurs neufs avec boîtier de charge, réduction de bruit active. Vente flash pour tester les prix barrés.',
                'prix' => 15000, 'prix_flash' => 11900, 'stock' => 25, 'categorie' => 'Électronique',
                'specs' => ['autonomie' => '30 h avec boîtier', 'bluetooth' => '5.3'],
            ],
            [
                'titre' => 'Montre connectée Series 9',
                'description' => 'Montre connectée neuve, écran AMOLED, suivi santé et notifications. Bracelet sport inclus.',
                'prix' => 95000, 'stock' => 4, 'categorie' => 'Électronique',
                'specs' => ['ecran' => 'AMOLED', 'etanche' => '5 ATM'],
            ],
            [
                'titre' => 'Sneakers running unisexe',
                'description' => 'Baskets de course neuves, pointures 38 à 44. Échange possible contre un autre modèle (troc accepté).',
                'prix' => 45000, 'stock' => 8, 'categorie' => 'Mode',
                'specs' => ['pointures' => '38-44', 'usage' => 'course'],
                'mode_transaction' => Article::MODE_MIXTE,
            ],
        ];

        foreach ($articlesNeufs as $index => $data) {
            Article::firstOrCreate(
                ['titre' => $data['titre']],
                array_merge([
                    'utilisateur_id' => $vendeurId,
                    'boutique_id' => $boutique->id,
                    'description' => $data['description'],
                    'prix_negociable' => true,
                    'condition' => Article::CONDITION_NEUF,
                    'mode_transaction' => Article::MODE_VENTE,
                    'est_trocable' => ($data['mode_transaction'] ?? Article::MODE_VENTE) !== Article::MODE_VENTE,
                    'specs' => $data['specs'],
                    'images' => ['https://picsum.photos/seed/djassa-boutique-'.($index + 1).'/800/600'],
                    'ville' => 'Abidjan',
                    'quartier' => 'Plateau',
                    'statut' => Article::STATUT_PUBLISHED,
                    'vente_flash' => isset($data['prix_flash']),
                    'flash_fin_at' => isset($data['prix_flash']) ? now()->addDays(3) : null,
                    'vues' => 40 + $index * 17,
                    'favoris' => 3 + $index,
                ], $data),
            );
        }

        // Anciens articles de test : images placeholder si absentes, compteurs réalistes.
        Article::where('titre', 'bxdbcdbccvcgc')->delete();
        Article::query()->each(function (Article $article) {
            $images = is_array($article->images) ? array_filter($article->images) : [];
            if ($images === []) {
                $article->images = ['https://picsum.photos/seed/'.md5($article->titre).'/800/600'];
            }
            if ((int) $article->vues === 0) {
                $article->vues = 25;
            }
            if ((int) $article->favoris === 0) {
                $article->favoris = 2;
            }
            $article->save();
        });

        foreach ([
            ['iPhone 13 ou équivalent en bon état', 300000, false, 'Électronique'],
            ["Canapé d'angle tissu, gris ou beige", 180000, true, 'Maison & Meubles'],
            ['Vélo VTT taille M en bon état', 90000, true, 'Sport & Loisirs'],
        ] as [$titre, $budget, $troc, $categorie]) {
            Souhait::firstOrCreate(
                ['utilisateur_id' => $particulierId, 'titre' => $titre],
                [
                    'description' => 'Souhait de test local pour le matching catalogue (donnée fictive).',
                    'budget_max' => $budget,
                    'accepte_troc' => $troc,
                    'categorie' => $categorie,
                    'ville' => 'Abidjan',
                    'statut' => Souhait::STATUT_ACTIVE,
                ],
            );
        }

        $this->command?->info('TestDataDevSeeder : boutique, articles, catégories et souhaits de test en place.');
    }
}
