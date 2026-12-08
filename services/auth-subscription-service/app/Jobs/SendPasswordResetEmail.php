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
 * Envoie le code de réinitialisation par e-mail via Brevo (canal du service Auth).
 *
 * Aucune clé API ni aucun code n'est journalisé. Le job est dispatché avec
 * afterCommit() pour ne jamais envoyer de code si la transaction échoue.
 */
class SendPasswordResetEmail implements ShouldQueue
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
            throw new RuntimeException('DJASSA_AUTH_BREVO_API_KEY manquante : envoi du code de réinitialisation impossible.');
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
                'subject' => 'Djassa Online : votre code de réinitialisation',
                'htmlContent' => view('emails.password-reset', ['code' => $this->code])->render(),
                'textContent' => view('emails.text.password-reset', ['code' => $this->code])->render(),
            ]);

        if ($response->failed()) {
            // Statut HTTP uniquement : jamais le code ni le corps de la réponse.
            throw new RuntimeException('Envoi du code de réinitialisation échoué (statut '.$response->status().').');
        }
    }
}
