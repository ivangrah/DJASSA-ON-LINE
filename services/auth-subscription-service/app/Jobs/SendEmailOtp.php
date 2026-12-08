<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Envoie le code OTP par e-mail via Brevo (configuration PROPRE au service Auth).
 *
 * Aucune clé API, aucun code OTP et aucun secret SMTP n'est journalisé. Le job
 * est dispatché avec afterCommit() pour ne jamais envoyer d'e-mail si la
 * transaction d'inscription échoue.
 */
class SendEmailOtp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 10;

    public function __construct(
        public readonly string $email,
        public readonly string $code,
    ) {
    }

    public function handle(): void
    {
        $apiKey = (string) config('brevo.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('DJASSA_AUTH_BREVO_API_KEY manquante : envoi OTP impossible.');
        }

        $response = Http::withHeaders([
            'api-key' => $apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])->connectTimeout((int) config('brevo.connect_timeout', 3))
            ->timeout((int) config('brevo.timeout', 8))
            ->post('https://api.brevo.com/v3/smtp/email', [
                'sender' => [
                    'email' => (string) config('brevo.from_email'),
                    'name' => (string) config('brevo.from_name'),
                ],
                'to' => [['email' => $this->email]],
                'subject' => 'Djassa Online : vérifiez votre adresse e-mail',
                'htmlContent' => view('emails.otp-verification', ['code' => $this->code])->render(),
                'textContent' => view('emails.text.otp-verification', ['code' => $this->code])->render(),
            ]);

        if ($response->failed()) {
            // On journalise uniquement le statut HTTP, jamais le corps ni le code.
            throw new RuntimeException('Envoi de l\'e-mail de vérification échoué (statut '.$response->status().').');
        }
    }
}
