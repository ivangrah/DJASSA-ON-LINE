<?php
namespace Tests\Feature;
use App\Models\Boutique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lot 4 — téléphone CI boutique + prix entier. */
class TelephoneEtMontantsTest extends TestCase
{
    use RefreshDatabase;
    private const PRO = '66666666-6666-4666-8666-666666666666';

    public function test_boutique_telephone_national_normalise(): void
    {
        $this->withHeaders(['X-User-Id' => self::PRO, 'X-User-Role' => 'vendeur_pro'])
            ->postJson('/api/v1/boutiques', [
                'nom_boutique' => 'Tel Normalisee', 'telephone' => '0708 11 22 33', 'categorie' => 'Mode',
            ])->assertStatus(201)->assertJsonPath('data.telephone', '+2250708112233');
        $this->assertDatabaseHas('boutiques', ['telephone' => '+2250708112233']);
    }

    public function test_boutique_telephone_invalide_422(): void
    {
        $this->withHeaders(['X-User-Id' => self::PRO, 'X-User-Role' => 'vendeur_pro'])
            ->postJson('/api/v1/boutiques', [
                'nom_boutique' => 'Tel Invalide', 'telephone' => '+33708112233', 'categorie' => 'Mode',
            ])->assertStatus(422)->assertJsonValidationErrors('telephone');
        $this->assertSame(0, Boutique::count());
    }

    public function test_produit_prix_decimal_refuse(): void
    {
        $this->withHeaders(['X-User-Id' => self::PRO, 'X-User-Role' => 'vendeur_pro'])
            ->postJson('/api/v1/products', [
                'titre' => 'Prix decimal', 'prix' => 1500.50, 'categorie' => 'Mode',
            ])->assertStatus(422)->assertJsonValidationErrors('prix');
    }
}
