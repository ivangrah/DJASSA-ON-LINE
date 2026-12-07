<?php
namespace Tests\Feature;
use App\Console\Commands\ConsumeTrocEvents;
use App\Models\OffreTroc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class InternalApiTest extends TestCase
{
    use RefreshDatabase;

    private function offre(): OffreTroc
    {
        return OffreTroc::create([
            'article_cible_id'=>self::CIBLE,'acheteur_id'=>self::ACHETEUR,'vendeur_id'=>self::VENDEUR,
            'montant_soulte_fcfa'=>0,'statut'=>OffreTroc::STATUT_ACCEPTED,
            'reference'=>'DJASSA-TROC-E2E',
        ]);
    }

    public function test_appel_sans_signature_est_refuse(): void
    {
        $this->getJson('/internal/troc/offres/'.(string)\Illuminate\Support\Str::uuid())->assertStatus(401);
    }

    public function test_lecture_offre_signe(): void
    {
        $offre = $this->offre();
        $path = '/internal/troc/offres/'.$offre->id;
        // getJson transmet le corps « [] » : signature sur ce corps réel.
        $this->withHeaders(['X-Djassa-Signature' => hash_hmac('sha256', "GET\n{$path}\n[]", 'test-internal-key')])
            ->getJson($path)->assertStatus(200)->assertJsonPath('reference', 'DJASSA-TROC-E2E');
    }

    public function test_cloture_offre_signee(): void
    {
        $offre = $this->offre();
        $path = '/internal/troc/offres/'.$offre->id.'/complete';
        $signature = hash_hmac('sha256', "POST\n{$path}\n[]", 'test-internal-key');
        $this->withHeaders(['X-Djassa-Signature' => $signature])->postJson($path, [])->assertStatus(200);
        $this->assertSame(OffreTroc::STATUT_COMPLETED, $offre->fresh()->statut);
    }

    public function test_signature_sur_corps_vide_ou_variante_rejetee_sur_payload_reel(): void
    {
        $offre = $this->offre();
        $path = '/internal/troc/offres/'.$offre->id.'/complete';
        $payload = ['motif' => 'cloture-test'];
        foreach (['', '[]', '{}'] as $forgedBody) {
            $signature = hash_hmac('sha256', "POST\n{$path}\n{$forgedBody}", 'test-internal-key');
            $this->withHeaders(['X-Djassa-Signature' => $signature])
                ->postJson($path, $payload)->assertStatus(401);
            $this->assertSame(OffreTroc::STATUT_ACCEPTED, $offre->fresh()->statut);
        }
    }

    public function test_signature_valide_sur_corps_reel_acceptee(): void
    {
        $offre = $this->offre();
        $path = '/internal/troc/offres/'.$offre->id.'/complete';
        $payload = ['motif' => 'cloture-test'];
        $this->withHeaders($this->signed('POST', $path, $payload))
            ->postJson($path, $payload)->assertStatus(200)->assertJsonPath('ok', true);
        $this->assertSame(OffreTroc::STATUT_COMPLETED, $offre->fresh()->statut);
    }

    public function test_escrow_released_cloture_loffre(): void
    {
        $offre = $this->offre();
        app(ConsumeTrocEvents::class)->handleEvent('escrow.released', ['reference'=>$offre->reference]);
        $this->assertSame(OffreTroc::STATUT_COMPLETED, $offre->fresh()->statut);
    }
}
