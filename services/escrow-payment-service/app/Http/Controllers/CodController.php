<?php

namespace App\Http\Controllers;

use App\Exceptions\CodConversionException;
use App\Models\EncaissementCod;
use App\Services\CodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Endpoints COD direct vendeur (Lot 2), sous les routes d'achat existantes.
 *
 * L'acteur vient TOUJOURS du header X-User-Id validé par la gateway ;
 * aucun champ du corps ne peut désigner un autre acteur. La référence
 * Mobile Money saisie par l'acheteur n'est jamais journalisée ni renvoyée.
 */
class CodController extends Controller
{
    public function __construct(private readonly CodService $cod)
    {
    }

    public function show(Request $request, string $transaction): JsonResponse
    {
        try {
            $enc = $this->cod->consulter($transaction, $this->acteurId($request), (string) $request->header('X-User-Role', ''));
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json(['data' => $this->cod->resume($enc)]);
    }

    /**
     * Lot 3 — conversion plateforme→COD après attribution du livreur.
     * Acheteur uniquement (header gateway), commune_destination requise ;
     * la réponse est le même resume que GET cod.
     */
    public function convertir(Request $request, string $transaction): JsonResponse
    {
        $data = $request->validate([
            'commune_destination' => ['required', 'string', 'max:255'],
        ]);

        try {
            $enc = $this->cod->convertir($transaction, $this->acteurId($request), trim($data['commune_destination']));
        } catch (CodConversionException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->codeMetier], (int) $e->getCode());
        }

        return response()->json(['data' => $this->cod->resume($enc)]);
    }

    public function presenter(Request $request, string $transaction): JsonResponse
    {
        try {
            $enc = $this->cod->presenter($transaction, $this->acteurId($request));
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json(['data' => $this->cod->resume($enc)]);
    }

    public function confirmerReception(Request $request, string $transaction): JsonResponse
    {
        $data = $request->validate([
            'reference_mobile_money' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{2,}$/'],
            'operateur' => ['required', Rule::in(['wave', 'orange', 'mtn', 'moov'])],
        ]);

        try {
            $enc = $this->cod->confirmerReception(
                $transaction,
                $this->acteurId($request),
                $data['reference_mobile_money'],
                $data['operateur'],
            );
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json(['data' => $this->cod->resume($enc)]);
    }

    public function confirmerPaiement(Request $request, string $transaction): JsonResponse
    {
        // Montant FCFA décimal ≤ 2 décimales (P1-2) ; égalité vérifiée en
        // centimes entiers bcmath côté service, jamais en flottant.
        $data = $request->validate([
            'montant_recue' => ['required', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
        ]);

        try {
            $resultat = $this->cod->confirmerPaiement($transaction, $this->acteurId($request), (string) $data['montant_recue']);
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json([
            'data' => $this->cod->resume($resultat['encaissement']),
            'reglement' => $resultat['reglement'],
        ]);
    }

    public function refuserPorte(Request $request, string $transaction): JsonResponse
    {
        $data = $request->validate([
            'motif' => ['required', Rule::in(EncaissementCod::MOTIFS_REFUS)],
            'motif_refus_libre' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $enc = $this->cod->refuserPorte(
                $transaction,
                $this->acteurId($request),
                $data['motif'],
                $data['motif_refus_libre'] ?? null,
            );
        } catch (RuntimeException $e) {
            return $this->erreurMetier($e);
        }

        return response()->json(['data' => $this->cod->resume($enc)]);
    }

    /** Identité gateway uniquement ; jamais un acteur lu dans le corps. */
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
