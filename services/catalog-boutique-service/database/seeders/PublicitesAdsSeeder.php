<?php

namespace Database\Seeders;

use App\Models\Publicite;
use Illuminate\Database\Seeder;

/**
 * Les 7 visuels publicitaires de l'accueil (servis par le frontend sous
 * /images/ads/). Idempotent : clé naturelle image_url, aucune autre
 * publicité n'est lue, modifiée ni supprimée.
 *
 * Textes alignés sur frontend/web/src/lib/adsFallback.js (lecture seule) :
 * le kicker n'a pas de colonne en base, il reste donc côté frontend.
 */
class PublicitesAdsSeeder extends Seeder
{
    /** @var list<array{image_url: string, titre: string, sous_titre: string}> */
    private const PUBS = [
        [
            'image_url' => '/images/ads/pub-01-panier-shopping.webp',
            'titre' => 'Le panier malin.',
            'sous_titre' => 'Des bonnes affaires d’occasion, près de chez vous à Abidjan.',
        ],
        [
            'image_url' => '/images/ads/pub-02-ordinateur-podcast.webp',
            'titre' => 'Le numérique d’occasion.',
            'sous_titre' => 'Ordinateurs, accessoires et bons plans à petit prix.',
        ],
        [
            'image_url' => '/images/ads/pub-03-casque-audio.webp',
            'titre' => 'Le bon son, d’occasion.',
            'sous_titre' => 'Casques et enceintes vérifiés, payés en confiance.',
        ],
        [
            'image_url' => '/images/ads/pub-04-cle-securite.webp',
            'titre' => 'Votre compte, votre accès.',
            'sous_titre' => 'Paiement séquestré et PIN à la remise, en toute confiance.',
        ],
        [
            'image_url' => '/images/ads/pub-05-ambiance-fete.webp',
            'titre' => 'Ambiance de fête.',
            'sous_titre' => 'Préparez vos célébrations avec les bons plans du moment.',
        ],
        [
            'image_url' => '/images/ads/pub-06-pere-noel-actu.webp',
            'titre' => 'Les actus du Djassa.',
            'sous_titre' => 'Nouveautés, promos et annonces fraîches toute la journée.',
        ],
        [
            'image_url' => '/images/ads/pub-07-noel-abidjan.webp',
            'titre' => 'Joyeux Noël !',
            'sous_titre' => 'Toute l’équipe Djassa vous souhaite de belles fêtes.',
        ],
    ];

    public function run(): void
    {
        foreach (self::PUBS as $index => $pub) {
            Publicite::query()->updateOrCreate(
                ['image_url' => $pub['image_url']],
                [
                    'titre' => $pub['titre'],
                    'sous_titre' => $pub['sous_titre'],
                    'cta_label' => 'Voir les annonces',
                    'cta_url' => '#feed',
                    'type' => Publicite::TYPE_PUB,
                    'actif' => true,
                    'ordre' => $index + 1,
                    'date_debut' => null,
                    'date_fin' => null,
                ],
            );
        }
    }
}
