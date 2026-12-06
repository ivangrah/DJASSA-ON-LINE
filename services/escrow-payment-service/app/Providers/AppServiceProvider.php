<?php

namespace App\Providers;

use App\Services\BrevoNotificationService;
use App\Services\EscrowService;
use App\Services\GeniusPayService;
use App\Services\InternalApiClient;
use App\Services\RedisStreamPublisher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(\App\Services\MaintenanceService::class, fn () => new \App\Services\MaintenanceService(
            (string) config('services.redis.host', '127.0.0.1'),
            (int) config('services.redis.port', 6379),
        ));

        $this->app->singleton(GeniusPayService::class);
        $this->app->singleton(BrevoNotificationService::class);
        $this->app->singleton(InternalApiClient::class, fn () => new InternalApiClient(
            (string) config('services.internal.api_url'),
            config('services.internal.signing_key'),
        ));
        $this->app->singleton(RedisStreamPublisher::class, fn () => new RedisStreamPublisher(
            (string) config('services.redis.host'),
            (int) config('services.redis.port'),
            (string) config('services.redis.stream'),
        ));
        $this->app->singleton(EscrowService::class);
    }

    public function boot(): void
    {
        \Illuminate\Database\Eloquent\Model::preventLazyLoading(! app()->isProduction());

        $this->verifierSecretsObligatoires();
    }

    /**
     * B5 : en production, un secret absent ou trop court bloque le démarrage.
     * Hors production (local/testing), on avertit seulement pour les clés présentes
     * mais courtes, afin de ne jamais casser les tests ni le développement local.
     */
    private function verifierSecretsObligatoires(): void
    {
        $production = config('app.env') === 'production';

        // Clés GeniusPay historiquement obligatoires en production (B5).
        if ($production && (
            empty(config('services.geniuspay.api_key')) ||
            empty(config('services.geniuspay.api_secret'))
        )) {
            throw new RuntimeException(
                'escrow-payment-service : clés GENIUSPAY_API_KEY et GENIUSPAY_API_SECRET obligatoires en production.'
            );
        }

        $secrets = [
            'GENIUSPAY_WEBHOOK_SECRET' => (string) config('services.geniuspay.webhook_secret'),
            'DJASSA_INTERNAL_SIGNING_KEY' => (string) config('services.internal.signing_key'),
            'PIN_PEPPER' => (string) config('services.security.pin_pepper'),
        ];

        foreach ($secrets as $nom => $valeur) {
            if (strlen($valeur) >= 32) {
                continue;
            }

            if ($production) {
                throw new RuntimeException(sprintf(
                    'escrow-payment-service : %s est obligatoire en production et doit faire au moins 32 caractères.',
                    $nom
                ));
            }

            if ($valeur !== '') {
                Log::warning(
                    'escrow-payment-service : secret trop court hors production (32 caractères recommandés).',
                    ['variable' => $nom]
                );
            }
        }
    }
}
