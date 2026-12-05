<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckOtpRequest;
use App\Http\Requests\SendOtpRequest;
use App\Jobs\SendEmailOtp;
use App\Models\User;
use App\Services\EmailVerificationService;
use Illuminate\Http\JsonResponse;

/**
 * Vérification d'adresse e-mail par OTP (Auth uniquement).
 *
 * Routes publiques : aucune session requise, aucun e-mail préalablement vérifié
 * n'est exigé. Les réponses restent génériques pour ne pas révéler l'existence
 * d'un compte. Le code en clair n'apparaît jamais dans une réponse.
 */
class EmailVerificationController
{
    public function __construct(private readonly EmailVerificationService $verification)
    {
    }

    /** Envoie un code OTP à l'adresse fournie (job dispatché après commit). */
    public function send(SendOtpRequest $request): JsonResponse
    {
        $email = $request->validated('email');
        $user = User::where('email', $email)->first(['id', 'email']);

        // Réponse identique quel que soit le résultat : pas d'énumération de comptes.
        if ($user) {
            $code = $this->verification->issue($user->id, EmailVerificationService::PURPOSE_EMAIL);
            SendEmailOtp::dispatch($user->email, $code)->afterCommit();
        }

        return response()->json([
            'message' => 'Si cette adresse est connue, un code de vérification a été envoyé.',
        ], 202);
    }

    /** Vérifie et consomme atomiquement le code, puis marque l'e-mail vérifié. */
    public function check(CheckOtpRequest $request): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first(['id']);

        if (! $user) {
            return response()->json(['message' => 'Code de vérification invalide.'], 422);
        }

        $this->verification->verify(
            $user->id,
            $request->validated('code'),
            EmailVerificationService::PURPOSE_EMAIL
        );

        return response()->json(['message' => 'Adresse e-mail vérifiée.']);
    }
}
