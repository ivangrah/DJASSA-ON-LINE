<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class StartupSecretCheckTest extends TestCase
{
    /**
     * En testing, des clés courtes ou absentes ne doivent jamais empêcher le démarrage :
     * le contrôle de production est désactivé et seules des clés présentes mais courtes sont signalées.
     */
    public function test_le_controle_de_demarrage_n_echoue_pas_en_testing(): void
    {
        config()->set('services.internal.signing_key', 'cle-courte');
        config()->set('services.geniuspay.webhook_secret', 'secret-court');

        Log::spy();
        (new AppServiceProvider($this->app))->boot();

        $this->assertFalse($this->app->environment('production'));
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_le_controle_de_demarrage_ignore_une_cle_absente_hors_production(): void
    {
        config()->set('services.internal.signing_key', '');
        config()->set('services.geniuspay.webhook_secret', '');

        Log::spy();
        (new AppServiceProvider($this->app))->boot();

        // Une clé absente hors production reste silencieuse (seules les clés courtes sont signalées).
        Log::shouldNotHaveReceived('warning');
    }

    public function test_le_controle_de_demarrage_bloque_en_production_si_la_cle_interne_est_trop_courte(): void
    {
        config()->set('app.env', 'production');
        config()->set('services.geniuspay.api_key', 'cle-geniuspay');
        config()->set('services.geniuspay.api_secret', 'secret-geniuspay');
        config()->set('services.geniuspay.webhook_secret', str_repeat('a', 32));
        config()->set('services.internal.signing_key', 'cle-courte');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DJASSA_INTERNAL_SIGNING_KEY');

        (new AppServiceProvider($this->app))->boot();
    }

    public function test_le_controle_de_demarrage_bloque_en_production_si_le_secret_webhook_est_absent(): void
    {
        config()->set('app.env', 'production');
        config()->set('services.geniuspay.api_key', 'cle-geniuspay');
        config()->set('services.geniuspay.api_secret', 'secret-geniuspay');
        config()->set('services.geniuspay.webhook_secret', '');
        config()->set('services.internal.signing_key', str_repeat('b', 32));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GENIUSPAY_WEBHOOK_SECRET');

        (new AppServiceProvider($this->app))->boot();
    }

    public function test_le_controle_de_demarrage_passe_en_production_avec_des_secrets_suffisants(): void
    {
        config()->set('app.env', 'production');
        config()->set('services.geniuspay.api_key', 'cle-geniuspay');
        config()->set('services.geniuspay.api_secret', 'secret-geniuspay');
        config()->set('services.geniuspay.webhook_secret', str_repeat('a', 32));
        config()->set('services.internal.signing_key', str_repeat('b', 32));
        config()->set('services.security.pin_pepper', str_repeat('c', 32));

        $this->expectNotToPerformAssertions();

        (new AppServiceProvider($this->app))->boot();
    }
}
