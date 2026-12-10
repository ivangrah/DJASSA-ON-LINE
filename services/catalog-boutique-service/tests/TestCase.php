<?php
namespace Tests;
use App\Services\RedisCache;
use App\Services\RedisStreamPublisher;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeRedisCache;
use Tests\Support\FakeRedisStreamPublisher;
abstract class TestCase extends BaseTestCase
{
    protected FakeRedisCache $cache;
    protected FakeRedisStreamPublisher $events;
    protected string $gatewayIdentitySecretKey;
    protected function setUp(): void
    {
        parent::setUp();
        $this->cache = new FakeRedisCache();
        $this->app->instance(RedisCache::class, $this->cache);
        $this->events = new FakeRedisStreamPublisher();
        $this->app->instance(RedisStreamPublisher::class, $this->events);
        config(['services.internal.signing_key' => 'test-internal-key']);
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
    protected function signed(string $method, string $path, array $payload = []): array
    {
        $body = $payload === [] ? '' : json_encode($payload, JSON_UNESCAPED_SLASHES);
        return ['X-Djassa-Signature' => hash_hmac('sha256', $method."\n".$path."\n".$body, 'test-internal-key')];
    }
    protected function article(array $attrs = []): \App\Models\Article
    {
        return \App\Models\Article::create(array_replace([
            'utilisateur_id' => '22222222-2222-4222-8222-222222222222',
            'titre' => 'Article test', 'prix' => 12000, 'categorie' => 'High-Tech',
            'statut' => \App\Models\Article::STATUT_PUBLISHED,
        ], $attrs));
    }
}
