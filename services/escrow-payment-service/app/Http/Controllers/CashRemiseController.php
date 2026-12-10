<?php

namespace App\Http\Controllers;

use App\Http\Resources\TransactionResource;
use App\Services\CashRemiseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Rendez-vous et confirmations du cash à la remise en main propre.
 *
 * L'acteur vient TOUJOURS du header X-User-Id validé par la gateway ; aucun
 * champ du corps ne désigne un acteur. Aucun mouvement d'argent.
 */
class CashRemiseController extends Controller
{
    public function __construct(private readonly CashRemiseService $cash)
    {
    }

    /** POST /transactions/{transaction}/rendez-vous {point_rendez_vous, rendez_vous_at} */
    public function store(Request $request, string $transaction): JsonResponse
    {
        $data = $request->validate([
            'point_rendez_vous' => ['required', 'string', 'max:200'],
            'rendez_vous_at' => ['required', 'date', 'after:now'],
        ]);

        try {
            $tx = $this->cash->fixerRendezVous(
                $transaction, $this->acteurId($request), $data['point_rendez_vous'], (string) $data['rendez_vous_at'],
            );
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json(['data' => TransactionResource::make($tx)->resolve()]);
    }

    /** POST /transactions/{transaction}/rendez-vous/accepter */
    public function accepter(Request $request, string $transaction): JsonResponse
    {
        try {
            $tx = $this->cash->accepterRendezVous($transaction, $this->acteurId($request));
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json(['data' => TransactionResource::make($tx)->resolve()]);
    }

    /** POST /transactions/{transaction}/rendez-vous/refuser {motif?} */
    public function refuser(Request $request, string $transaction): JsonResponse
    {
        $data = $request->validate([
            'motif' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        try {
            $tx = $this->cash->refuserRendezVous(
                $transaction, $this->acteurId($request), $data['motif'] ?? null,
            );
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json(['data' => TransactionResource::make($tx)->resolve()]);
    }

    /** POST /transactions/{transaction}/cash/confirmer */
    public function confirmer(Request $request, string $transaction): JsonResponse
    {
        try {
            $resultat = $this->cash->confirmerCash($transaction, $this->acteurId($request));
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json([
            'data' => TransactionResource::make($resultat['transaction'])->resolve(),
            'deja_confirme' => $resultat['deja_confirme'],
            'termine' => $resultat['termine'],
            'article_sold' => $resultat['article_sold'],
        ]);
    }

    private function acteurId(Request $request): string
    {
        $id = (string) $request->header('X-User-Id', '');
        abort_unless($id !== '', 401, 'Identité manquante.');

        return $id;
    }

    private function erreurMetier(RuntimeException $e): JsonResponse
    {
        $code = (int) $e->getCode();
        if (! in_array($code, [403, 404, 409, 422], true)) {
            throw $e; // erreur inattendue : jamais déguisée en erreur métier
        }

        return response()->json(['message' => $e->getMessage()], $code);
    }
}
