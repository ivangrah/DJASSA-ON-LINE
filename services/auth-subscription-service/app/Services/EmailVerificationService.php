<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Vérification d'adresse e-mail par OTP, propre au service Auth.
 *
 * Le code en clair n'est jamais stocké ni journalisé : seul un hash HMAC-SHA256
 * utilisant OTP_PEPPER est conservé en base. La vérification est atomique
 * (verrou SELECT ... FOR UPDATE) et le code est à usage unique.
 */
class EmailVerificationService
{
    public const PURPOSE_EMAIL = 'email_verification';

    /** HMAC du code avec le pepper propre à Auth. Jamais journalisé. */
    public function hashCode(string $code): string
    {
        $pepper = (string) config('brevo.otp_pepper');
        if ($pepper === '') {
            throw new RuntimeException('OTP_PEPPER manquante : impossible de hacher un code OTP.');
        }

        return hash_hmac('sha256', $code, $pepper);
    }

    /** Code à 6 chiffres, généré côté serveur avec random_int (jamais journalisé). */
    public function generateCode(): string
    {
        $length = max(4, (int) config('brevo.otp.length', 6));
        $max = (10 ** $length) - 1;

        return str_pad((string) random_int(0, $max), $length, '0', STR_PAD_LEFT);
    }

    /** Cooldown de 60 s et maximum 3 demandes par heure, par utilisateur et purpose. */
    public function assertCanRequest(string $userId, string $purpose = self::PURPOSE_EMAIL): void
    {
        $cooldown = (int) config('brevo.otp.cooldown_seconds', 60);
        $maxPerHour = (int) config('brevo.otp.max_requests_per_hour', 3);
        $now = now();

        $last = DB::table('email_verification_codes')
            ->where('user_id', $userId)
            ->where('purpose', $purpose)
            ->orderByDesc('created_at')
            ->first(['created_at']);

        if ($last?->created_at && $now->diffInSeconds($last->created_at) < $cooldown) {
            throw new TooManyRequestsHttpException($cooldown, 'Veuillez patienter avant de demander un nouveau code.');
        }

        $count = DB::table('email_verification_codes')
            ->where('user_id', $userId)
            ->where('purpose', $purpose)
            ->where('created_at', '>=', $now->copy()->subHour())
            ->count();

        if ($count >= $maxPerHour) {
            throw new TooManyRequestsHttpException(3600, 'Nombre maximal de demandes de code atteint.');
        }
    }

    /**
     * Invalide les codes en attente puis crée un nouveau code.
     * Retourne le code en clair uniquement à l'appelant (pour le job d'envoi).
     */
    public function issue(string $userId, string $purpose = self::PURPOSE_EMAIL): string
    {
        $this->assertCanRequest($userId, $purpose);

        $code = $this->generateCode();
        $hash = $this->hashCode($code);

        DB::transaction(function () use ($userId, $purpose, $hash): void {
            DB::table('email_verification_codes')
                ->where('user_id', $userId)
                ->where('purpose', $purpose)
                ->whereNull('consomme_at')
                ->update(['consomme_at' => now()]);

            DB::table('email_verification_codes')->insert([
                'user_id' => $userId,
                'code_hash' => $hash,
                'purpose' => $purpose,
                'expires_at' => now()->addMinutes((int) config('brevo.otp.ttl_minutes', 10)),
                'tentatives' => 0,
                'consomme_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return $code;
    }

    /**
     * Vérifie et consomme atomiquement le code, puis marque l'e-mail vérifié.
     *
     * Après 5 tentatives infructueuses, toutes les vérifications retournent 429.
     * Un code consommé n'est plus réutilisable. Aucun secret ni code n'est loggé.
     */
    public function verify(string $userId, string $code, string $purpose = self::PURPOSE_EMAIL): void
    {
        $maxAttempts = (int) config('brevo.otp.max_attempts', 5);

        // On mémorise le niveau courant : en test, RefreshDatabase enveloppe déjà
        // la requête dans une transaction. Il ne faut jamais annuler cette
        // transaction englobante en cas d'exception métier.
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $row = DB::table('email_verification_codes')
                ->where('user_id', $userId)
                ->where('purpose', $purpose)
                ->orderByDesc('created_at')
                ->lockForUpdate()
                ->first();

            if (! $row) {
                throw new NotFoundHttpException('Aucun code de vérification en attente.');
            }

            if ($row->consomme_at !== null) {
                throw new UnprocessableEntityHttpException('Code de vérification déjà utilisé.');
            }

            if ((int) $row->tentatives >= $maxAttempts) {
                throw new TooManyRequestsHttpException(60, 'Nombre maximal de tentatives atteint.');
            }

            if (now()->greaterThan($row->expires_at)) {
                throw new UnprocessableEntityHttpException('Code de vérification expiré.');
            }

            if (! hash_equals($row->code_hash, $this->hashCode($code))) {
                DB::table('email_verification_codes')->where('id', $row->id)->increment('tentatives');
                $tentatives = (int) $row->tentatives + 1;
                DB::commit();

                if ($tentatives >= $maxAttempts) {
                    throw new TooManyRequestsHttpException(60, 'Nombre maximal de tentatives atteint.');
                }

                throw new UnprocessableEntityHttpException('Code de vérification invalide.');
            }

            DB::table('email_verification_codes')
                ->where('id', $row->id)
                ->update(['consomme_at' => now()]);
            DB::table('users')->where('id', $userId)->update(['email_verified_at' => now()]);
            DB::commit();
        } catch (\Throwable $e) {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            throw $e;
        }
    }
}
