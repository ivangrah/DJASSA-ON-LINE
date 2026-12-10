<?php

namespace Tests;

use App\Services\InternalApiClient;
use App\Services\RedisStreamPublisher;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeEventPublisher;
use Tests\Support\FakeInternalApiClient;

abstract class TestCase extends BaseTestCase
{
    protected FakeEventPublisher $events;
    protected FakeInternalApiClient $internal;
    protected string $gatewayIdentitySecretKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->events = new FakeEventPublisher();
        $this->internal = new FakeInternalApiClient();
        $this->app->instance(RedisStreamPublisher::class, $this->events);
        $this->app->instance(InternalApiClient::class, $this->internal);

        // Hermétisme GeniusPay : les clés du conteneur (.env) ne doivent
        // jamais déclencher de vrais appels HTTP en test. Les tests qui
        // exercent l'API réelle la reconfigurent explicitement (Http::fake).
        config([
            'services.geniuspay.api_key' => '',
            'services.geniuspay.api_secret' => '',
        ]);

        // Hermétisme du journal de sécurité : aucune écriture réelle dans
        // storage/logs/security-*.log pendant les tests. Les tests Feature qui
        // inspectent le canal posent leur propre faux logger après ce setUp.
        config(['logging.channels.security' => [
            'driver' => 'monolog',
            'handler' => \Monolog\Handler\NullHandler::class,
        ]]);

        $keypair = sodium_crypto_sign_keypair();
        $this->gatewayIdentitySecretKey = sodium_crypto_sign_secretkey($keypair);
        config(['services.gateway_identity.public_key' => base64_encode(sodium_crypto_sign_publickey($keypair))]);
    }

    /** En-têtes d'identité gateway signés (keypair éphémère de test, jamais de clé en dur). */
    protected function gatewayIdentityHeaders(string $id, string $role = 'particulier', ?int $ts = null): array
    {
        $ts ??= time();
        $canonical = "djassa-identity-v1\n{$id}\n{$role}\n{$ts}";
        return [
            'X-User-Id' => $id,
            'X-User-Role' => $role,
            'X-Identity-Ts' => (string) $ts,
            'X-Identity-Signature' => base64_encode(sodium_crypto_sign_detached($canonical, $this->gatewayIdentitySecretKey)),
        ];
    }

    protected function withGatewayIdentity(string $id, ?string $role = null, ?int $ts = null): static
    {
        return $this->withHeaders($this->gatewayIdentityHeaders($id, $role ?? 'particulier', $ts));
    }
}
