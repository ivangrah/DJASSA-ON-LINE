<?php

namespace App\Http\Controllers;

use App\Jobs\SendPasswordResetEmail;
use App\Services\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Parcours autonome « mot de passe oublié » par OTP e-mail (public, throttle).
 *
 * Anti-énumération : la demande répond TOUJOURS 202 avec le même message ;
 * les erreurs de code et de jeton sont TOUJOURS les mêmes 422 génériques.
 */
class PasswordResetController extends Controller
{
    public function __construct(private readonly PasswordResetService $resets)
    {
    }

    /** POST /api/v1/auth/forgot-password {email} */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        $demande = $this->resets->demander($data['email']);
        if ($demande !== null) {
            SendPasswordResetEmail::dispatch($demande['email'], $demande['code'])->afterCommit();
        }

        return response()->json(['message' => PasswordResetService::MESSAGE_DEMANDE], 202);
    }

    /** POST /api/v1/auth/reset-password/verify {email, code} */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'string', 'max:12'],
        ]);

        $resultat = $this->resets->verifierCode($data['email'], $data['code']);

        if ($resultat['reset_token'] !== null) {
            // Le jeton en clair n'est renvoyé qu'ici, une seule fois.
            return response()->json(['reset_token' => $resultat['reset_token']]);
        }

        $corps = [
            'message' => PasswordResetService::MESSAGE_CODE_INVALIDE,
            'essais_restants' => $resultat['essais_restants'],
        ];

        // 423 au 5e échec : la demande est invalidée (message toujours générique).
        return response()->json($corps, $resultat['verrouille'] ? 423 : 422);
    }

    /** POST /api/v1/auth/reset-password {email, reset_token, password, password_confirmation} */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'reset_token' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'max:255'],
        ]);

        if (! $this->resets->reinitialiser($data['email'], $data['reset_token'], $data['password'])) {
            return response()->json(['message' => PasswordResetService::MESSAGE_JETON_INVALIDE], 422);
        }

        return response()->json(['message' => PasswordResetService::MESSAGE_SUCCES]);
    }
}
