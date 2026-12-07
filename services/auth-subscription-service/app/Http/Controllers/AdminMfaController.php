<?php

namespace App\Http\Controllers;

use App\Models\AdminMfaEnrollment;
use App\Models\AdminMfaRecoveryCode;
use App\Models\User;
use App\Services\AdminMfaService;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * MFA admin authentifiée (Lot 3) : statut sans donnée secrète, et
 * désactivation confirmée par un facteur courant qui détruit le secret,
 * révoque codes de recovery, challenges et **tous les jetons** de l'admin.
 */
class AdminMfaController extends Controller
{
    public function __construct(
        private readonly AdminMfaService $mfa,
        private readonly AuditService $audit,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $enrollment = AdminMfaEnrollment::query()
            ->where('user_id', $request->user()->id)->first();

        return response()->json([
            'enrolled' => $enrollment !== null && $enrollment->statut === 'active',
        ]);
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:32'],
            'recovery_code' => ['nullable', 'string', 'max:64'],
        ]);
        $hasCode = filled($data['code'] ?? null);
        $hasRecovery = filled($data['recovery_code'] ?? null);
        if ($hasCode === $hasRecovery) {
            return response()->json(['message' => 'Fournir exactement un code ou un code de récupération.'], 422);
        }

        /** @var User $user */
        $user = $request->user();
        $enrollment = AdminMfaEnrollment::query()->where('user_id', $user->id)->first();
        if ($enrollment === null || $enrollment->statut !== 'active' || blank($enrollment->secret_encrypted)) {
            return response()->json(['message' => 'MFA non active pour ce compte.', 'code' => 'mfa_non_active'], 409);
        }

        if ($hasCode) {
            $step = $this->mfa->verifyTotp(
                $this->mfa->decodeBase32($this->mfa->decryptSecret($enrollment->secret_encrypted)),
                (string) $data['code'],
                now()->timestamp
            );
            if ($step === null || ($enrollment->last_used_step !== null && $step <= (int) $enrollment->last_used_step)) {
                return response()->json(['message' => 'Code invalide.'], 401);
            }
        } elseif (! $this->mfa->consommerRecovery($enrollment->id, (string) $data['recovery_code'])) {
            return response()->json(['message' => 'Code invalide.'], 401);
        }

        DB::transaction(function () use ($user, $enrollment): void {
            $verrouille = AdminMfaEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();
            $verrouille->update([
                'statut' => 'disabled',
                'secret_encrypted' => null,
                'disabled_at' => now(),
            ]);
            AdminMfaRecoveryCode::query()
                ->where('enrollment_id', $verrouille->id)
                ->whereNull('used_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            \App\Models\AdminMfaChallenge::query()
                ->where('user_id', $user->id)->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            $user->tokens()->delete(); // révocation complète, jeton courant inclus
            app(\App\Services\AuthJwtService::class)->incrementerEpoch($user); // Lot 4ter : JWT antérieurs révoqués
        });
        $this->audit->record('admin.mfa.disabled', $user->id, $request, ['user_id' => $user->id]);

        return response()->json(['disabled' => true]);
    }
}
