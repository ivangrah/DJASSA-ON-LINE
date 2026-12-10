<?php
namespace Tests\Feature;
use App\Models\Boutique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Diagnostic utilisateur (lot catalogue) :
 * - un article occasion publié par un vendeur Pro DOIT être rattaché à sa
 *   boutique (sinon invisible dans la vitrine publique, filtrée par boutique_id) ;
 * - l'upload de bannière de boutique (multipart champ `banniere`).
 */
class BoutiqueBanniereLiaisonTest extends TestCase
{
    use RefreshDatabase;

    private const PRO = '77777777-7777-4777-8777-777777777777';
    private const PRO_SANS_BOUTIQUE = '88888888-8888-4888-8888-888888888888';
    private const PARTICULIER = '99999999-9999-4999-8999-999999999999';
    private const AUTRE = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private array $tracked = [];

    protected function tearDown(): void
    {
        foreach ($this->tracked as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function boutiqueDe(string $utilisateurId): Boutique
    {
        return Boutique::create([
            'utilisateur_id' => $utilisateurId,
            'nom_boutique' => 'Boutique Liaison', 'slug' => 'boutique-liaison',
            'telephone' => '+2250700000000', 'categorie' => 'Mode',
        ]);
    }

    private function fichierTemporaire(string $contenu, string $nom, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'banniere').'_'.$nom;
        file_put_contents($path, $contenu);
        $this->tracked[] = $path;

        return new UploadedFile($path, $nom, $mime, null, true);
    }

    /** PNG 1x1 réel (détectable par finfo), même patron que Lot4UploadTest. */
    private function pngValide(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    public function test_store_pro_occasion_est_lie_a_sa_boutique(): void
    {
        $boutique = $this->boutiqueDe(self::PRO);

        $this->withGatewayIdentity(self::PRO, 'vendeur_pro')
            ->postJson('/api/v1/products', [
                'titre' => 'Occasion Pro', 'prix' => 15000, 'categorie' => 'Mode',
                'condition' => 'bon_etat',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.boutique_id', $boutique->id);

        $this->assertDatabaseHas('articles', [
            'utilisateur_id' => self::PRO,
            'boutique_id' => $boutique->id,
            'condition' => 'bon_etat',
        ]);
    }

    public function test_store_pro_occasion_sans_boutique_cree_un_article_sans_boutique(): void
    {
        // Un Pro sans boutique ne doit pas être bloqué pour une occasion.
        $this->withGatewayIdentity(self::PRO_SANS_BOUTIQUE, 'vendeur_pro')
            ->postJson('/api/v1/products', [
                'titre' => 'Occasion Pro libre', 'prix' => 8000, 'categorie' => 'Mode',
                'condition' => 'usage',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.boutique_id', null);

        $this->assertDatabaseHas('articles', [
            'utilisateur_id' => self::PRO_SANS_BOUTIQUE,
            'boutique_id' => null,
        ]);
    }

    public function test_store_particulier_occasion_reste_sans_boutique(): void
    {
        // Même si un enregistrement boutique existait pour cet utilisateur,
        // un particulier ne se voit jamais rattacher une boutique.
        $this->boutiqueDe(self::PARTICULIER);

        $this->withGatewayIdentity(self::PARTICULIER, 'particulier')
            ->postJson('/api/v1/products', [
                'titre' => 'Occasion Particulier', 'prix' => 3000, 'categorie' => 'Mode',
                'condition' => 'bon_etat',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.boutique_id', null);

        $this->assertDatabaseHas('articles', [
            'utilisateur_id' => self::PARTICULIER,
            'boutique_id' => null,
        ]);
    }

    public function test_upload_banniere_proprietaire(): void
    {
        $boutique = $this->boutiqueDe(self::PRO);
        $image = $this->fichierTemporaire($this->pngValide(), 'banniere.png', 'image/png');

        $reponse = $this->withGatewayIdentity(self::PRO, 'vendeur_pro')
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/api/v1/boutiques/'.$boutique->id.'/banniere', ['banniere' => $image])
            ->assertStatus(200);

        $persistee = (string) $boutique->fresh()->banniere;
        $this->assertStringStartsWith('/uploads/', $persistee);
        $this->assertSame($persistee, $reponse->json('data.banniere'));
        $this->assertDatabaseHas('boutiques', ['id' => $boutique->id, 'banniere' => $persistee]);
        $this->assertFileExists(public_path($persistee));
        $this->tracked[] = public_path($persistee);
    }

    public function test_upload_banniere_non_proprietaire_refuse(): void
    {
        $boutique = $this->boutiqueDe(self::PRO);
        $image = $this->fichierTemporaire($this->pngValide(), 'banniere.png', 'image/png');

        $this->withGatewayIdentity(self::AUTRE, 'vendeur_pro')
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/api/v1/boutiques/'.$boutique->id.'/banniere', ['banniere' => $image])
            ->assertStatus(403);

        $this->assertNull($boutique->fresh()->banniere);
    }

    public function test_upload_banniere_fichier_invalide_refuse(): void
    {
        $boutique = $this->boutiqueDe(self::PRO);
        $texte = $this->fichierTemporaire('ceci nest pas une image', 'banniere.txt', 'text/plain');

        $this->withGatewayIdentity(self::PRO, 'vendeur_pro')
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/api/v1/boutiques/'.$boutique->id.'/banniere', ['banniere' => $texte])
            ->assertStatus(422)
            ->assertJsonValidationErrors('banniere');

        $this->assertNull($boutique->fresh()->banniere);
    }
}
