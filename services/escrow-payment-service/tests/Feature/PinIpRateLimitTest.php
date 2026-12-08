<?php

namespace Tests\Feature;

use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Limite PIN par IP derrière le gateway : le service ne doit faire confiance
 * aux en-têtes proxy que depuis le réseau Docker interne (trustProxies).
 * Sans trustProxies, $request->ip() vaut l'IP du conteneur gateway pour tous
 * les clients : 5 échecs PIN de n'importe qui bloqueraient tout le monde.
 */
class PinIpRateLimitTest extends TestCase
{
    use RefreshDatabase;

    /** Pepper de test : le pepper est obligatoire pour vérifier un PIN. */
    private const PEPPER = 'pepper-de-test-pour-les-tests-0123456789';

    /** IP du conteneur gateway dans djassa-net (172.20.0.0/16) : pair de confiance. */
    private const GATEWAY_IP = '172.20.0.16';

    /** IP client simulée transmise par le gateway dans X-Forwarded-For. */
    private const IP_A = '198.51.100.7';

    private const IP_B = '198.51.100.8';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.security.pin_pepper', self::PEPPER);
        config()->set('services.security.pin_ip_attempts', 5);
        config()->set('services.security.pin_ip_decay_seconds', 900);
    }

    private function transaction(): Transaction
    {
        return Transaction::create([
            'acheteur_id' => (string) Str::uuid(),
            'vendeur_id' => (string) Str::uuid(),
            'article_id' => (string) Str::uuid(),
            'montant' => 10000,
            'escrow_status' => Transaction::ESCROW_HELD,
            'pin_hash' => Hash::make('1234'.self::PEPPER),
            'pin_attempts' => 0,
        ]);
    }

    private function tentativeDepuis(string $ip, string $pin): \Illuminate\Testing\TestResponse
    {
        $tx = $this->transaction();

        return $this->withHeader('X-User-Id', $tx->vendeur_id)
            ->withHeader('X-Forwarded-For', $ip)
            ->postJson('/api/v1/escrow/transactions/'.$tx->id.'/verify-pin', ['pin' => $pin]);
    }

    private function cinqEchecsDepuis(string $ip): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->tentativeDepuis($ip, '0000')->assertStatus(422);
        }
    }

    public function test_cinq_echecs_depuis_ip_a_ne_bloquent_pas_ip_b(): void
    {
        // Requêtes vues comme venant du gateway (pair de confiance).
        $this->withServerVariables(['REMOTE_ADDR' => self::GATEWAY_IP]);

        $this->cinqEchecsDepuis(self::IP_A);

        // IP B intacte : PIN correct accepté (pas de 429 hérité du compteur de A).
        $this->tentativeDepuis(self::IP_B, '1234')
            ->assertOk()
            ->assertJsonPath('message', 'Code PIN valide — fonds libérés.');
    }

    public function test_limite_reste_effective_a_la_sixieme_tentative_depuis_ip_a(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => self::GATEWAY_IP]);

        $this->cinqEchecsDepuis(self::IP_A);

        $this->tentativeDepuis(self::IP_A, '0000')
            ->assertStatus(429)
            ->assertJsonPath('message', 'Trop de tentatives de PIN depuis cette adresse. Réessayez plus tard.');
    }

    public function test_en_tetes_proxy_ignores_depuis_un_pair_non_fiable(): void
    {
        // REMOTE_ADDR de test par défaut (127.0.0.1) hors du réseau de confiance :
        // X-Forwarded-For ne doit pas permettre de changer de compteur.
        $this->cinqEchecsDepuis(self::IP_A);

        $this->tentativeDepuis(self::IP_B, '1234')->assertStatus(429);
    }
}
