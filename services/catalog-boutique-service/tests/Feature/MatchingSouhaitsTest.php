<?php

namespace Tests\Feature;

use App\Models\Souhait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * FR-22/FR-29 minimal : la création d'un article publie `article.created`
 * et notifie (endpoint interne escrow signé, faké ici) les souhaits actifs
 * correspondants — jamais le vendeur lui-même, jamais un souhait hors budget.
 */
class MatchingSouhaitsTest extends TestCase
{
    use RefreshDatabase;

    private const VENDEUR = '11111111-1111-4111-8111-111111111111';
    private const ACHETEUR = '22222222-2222-4222-8222-222222222222';
    private const AUTRE = '33333333-3333-4333-8333-333333333333';

    public function test_creation_article_notifie_les_souhaits_correspondants(): void
    {
        Http::fake(['*' => Http::response(['sent' => true], 200)]);

        // Correspondant : même catégorie/ville, budget suffisant, mot-clé présent.
        Souhait::create([
            'utilisateur_id' => self::ACHETEUR, 'titre' => 'Vélo rouge', 'budget_max' => 20000,
            'categorie' => 'Sport', 'ville' => 'Abidjan', 'statut' => Souhait::STATUT_ACTIVE,
        ]);
        // Hors budget : jamais notifié.
        Souhait::create([
            'utilisateur_id' => self::AUTRE, 'titre' => 'Vélo rouge', 'budget_max' => 100,
            'categorie' => 'Sport', 'ville' => 'Abidjan', 'statut' => Souhait::STATUT_ACTIVE,
        ]);
        // Souhait du vendeur lui-même : jamais notifié.
        Souhait::create([
            'utilisateur_id' => self::VENDEUR, 'titre' => 'Vélo rouge', 'budget_max' => 20000,
            'categorie' => 'Sport', 'ville' => 'Abidjan', 'statut' => Souhait::STATUT_ACTIVE,
        ]);

        $this->withHeaders(['X-User-Id' => self::VENDEUR, 'X-User-Role' => 'particulier'])
            ->postJson('/api/v1/products', [
                'titre' => 'Vélo rouge robuste',
                'description' => 'Cadre aluminium, très bon état',
                'prix' => 15000,
                'categorie' => 'Sport',
                'ville' => 'Abidjan',
                'condition' => 'bon_etat',
                'mode_transaction' => 'vente',
            ])
            ->assertStatus(201);

        // Événement publié sur le même mécanisme que souhait.created.
        $this->assertContains('article.created', array_column($this->events->events, 'event'));

        // Exactement une notification : le souhait correspondant de l'acheteur.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/internal/escrow/souhait-match-email')
            && ($request->data()['user_id'] ?? null) === self::ACHETEUR
            && ($request->data()['souhait_titre'] ?? null) === 'Vélo rouge'
            && str_contains((string) ($request->data()['article_titre'] ?? ''), 'Vélo rouge'));
    }
}
