<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\MouvementsEscrow;
use App\Http\Controllers\Controller;
use App\Http\Requests\EscrowForceReleaseRequest;
use App\Http\Requests\EscrowPayoutRequest;
use App\Http\Requests\EscrowRefundRequest;
use App\Http\Requests\VerifyPinRequest;
use App\Http\Resources\TransactionResource;
use App\Models\Transaction;
use App\Models\WebhookLog;
use App\Services\EscrowService;
use App\Services\ReceiptService;
use App\Services\TransactionConsultationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

class TransactionController extends Controller
{
    use MouvementsEscrow;
    public function __construct(
        private readonly EscrowService $escrow,
        private readonly ReceiptService $receipts,
        private readonly TransactionConsultationService $consultation,
    ) {
    }

    /**
     * Liste : admin = toutes les transactions (filtres), partie = les siennes.
     * Une dépendance indisponible renvoie 503, jamais 500.
     */
    public function index(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $data = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'escrow_status' => ['nullable', Rule::in([
                Transaction::ESCROW_INITIATED, Transaction::ESCROW_HELD, Transaction::ESCROW_RELEASED,
                Transaction::ESCROW_REFUNDED, Transaction::ESCROW_FAILED, Transaction::ESCROW_DISPUTED,
            ])],
            'acheteur_id' => ['nullable', 'uuid'],
            'vendeur_id' => ['nullable', 'uuid'],
        ]);

        try {
            $transactions = $this->consultation->lister(
                $userId,
                (string) $request->header('X-User-Role', ''),
                array_filter([
                    'escrow_status' => (string) ($data['escrow_status'] ?? ''),
                    'acheteur_id' => (string) ($data['acheteur_id'] ?? ''),
                    'vendeur_id' => (string) ($data['vendeur_id'] ?? ''),
                ], fn (string $valeur) => $valeur !== ''),
                (int) ($data['per_page'] ?? 20),
            );
        } catch (Throwable $e) {
            Log::error('[Escrow] Consultation des transactions indisponible', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Service escrow indisponible.'], 503);
        }

        return response()->json([
            'data' => TransactionResource::collection($transactions)->resolve(),
            'meta' => ['current_page' => $transactions->currentPage(), 'last_page' => $transactions->lastPage(), 'total' => $transactions->total()],
        ]);
    }

    /** Détail : admin = toute transaction, partie = seulement la sienne. 503 si dépendance indisponible. */
    public function show(Request $request, string $transaction): JsonResponse
    {
        $userId = $this->userId($request);

        try {
            $tx = $this->consultation->consulter($transaction);
        } catch (ModelNotFoundException $e) {
            throw $e; // 404 standard, jamais transformé en 503
        } catch (Throwable $e) {
            Log::error('[Escrow] Consultation d’une transaction indisponible', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Service escrow indisponible.'], 503);
        }

        abort_unless($this->isAdmin($request) || $userId === $tx->acheteur_id || $userId === $tx->vendeur_id, 403);

        return response()->json(['data' => TransactionResource::make($tx)->resolve()]);
    }

    public function verifyPin(VerifyPinRequest $request, Transaction $transaction): JsonResponse
    {
        // Le livreur ne valide jamais le PIN ni ne libère de fonds (règle de rôle étanche).
        abort_if($request->header('X-User-Role') === 'livreur', 403, 'Le livreur ne peut jamais valider un code PIN.');

        try {
            $tx = $this->escrow->verifierPin(
                $transaction,
                (string) $request->header('X-User-Id'),
                $request->validated('pin'),
                $request->ip(),
            );
        } catch (\RuntimeException $e) {
            $status = in_array($e->getCode(), [409, 423, 429], true) ? $e->getCode() : 422;

            return response()->json(['message' => $e->getMessage()], $status);
        }

        return response()->json([
            'message' => 'Code PIN valide — fonds libérés.',
            'transaction' => TransactionResource::make($tx),
        ]);
    }

    public function receipt(Request $request, Transaction $transaction): HttpResponse
    {
        abort_unless($this->isParty($request, $transaction), 403);

        return $this->receipts->download($transaction);
    }

    /**
     * Journal des webhooks GeniusPay (admin uniquement) : projection minimale
     * du journal d'idempotence, aucun payload brut ni secret exposé.
     */
    public function webhooks(Request $request): JsonResponse
    {
        abort_unless($this->isAdmin($request), 403, 'Accès réservé aux administrateurs.');

        $q = WebhookLog::query()->select(['id', 'fournisseur', 'reference', 'event_id', 'payload_hash', 'traite_le', 'created_at']);
        if ($v = $request->string('fournisseur')->toString()) {
            $q->where('fournisseur', $v);
        }
        if ($v = $request->string('reference')->toString()) {
            $q->where('reference', $v);
        }
        $page = $q->latest()->paginate(20);

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]]);
    }

    /** Remboursement total/partiel déclenché par un administrateur. */
    public function refund(EscrowRefundRequest $request, Transaction $transaction): JsonResponse
    {
        try {
            $resultat = $this->escrow->rembourser(
                $transaction,
                (string) $request->validated('montant'),
                (string) $request->validated('motif'),
                (string) $request->validated('idempotency_key'),
                $this->acteur($request),
                $request->validated('imputabilite'),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($resultat, $this->statutHttp($resultat['statut']));
    }

    /** Reversement vendeur/livreur déclenché par un administrateur après distribution. */
    public function payout(EscrowPayoutRequest $request, Transaction $transaction): JsonResponse
    {
        try {
            $resultat = $this->escrow->payerBeneficiaires(
                $transaction,
                $this->recipients($request->validated('beneficiaires')),
                (string) $request->validated('idempotency_key'),
                $this->acteur($request),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($resultat, $this->statutHttp($resultat['statut']));
    }

    /** Libération forcée d'un séquestre disputé par arbitrage administrateur. */
    public function forceRelease(EscrowForceReleaseRequest $request, Transaction $transaction): JsonResponse
    {
        try {
            $resultat = $this->escrow->libererParArbitrageAdmin(
                $transaction,
                (string) $request->validated('motif'),
                (string) $request->validated('idempotency_key'),
                $this->acteur($request),
            );
        } catch (RuntimeException $e) {
            $status = in_array($e->getCode(), [409, 423, 429], true) ? $e->getCode() : 422;

            return response()->json(['message' => $e->getMessage()], $status);
        }

        return response()->json($resultat);
    }

    /**
     * Acteur du mouvement : uniquement le header X-User-Id vérifié par la
     * gateway (signature Ed25519 A2). acteur_id du corps est ignoré :
     * accepté par la validation pour compatibilité, jamais lu ici.
     */
    private function acteur(Request $request): ?string
    {
        $id = (string) $request->header('X-User-Id', '');

        return $id !== '' ? $id : null;
    }

    private function isParty(Request $request, Transaction $transaction): bool
    {
        $id = $this->userId($request);

        return $id === $transaction->acheteur_id || $id === $transaction->vendeur_id;
    }

    private function isAdmin(Request $request): bool
    {
        return $request->header('X-User-Role') === 'admin';
    }

    /** Le gateway doit injecter une identité valide ; sinon 401 (jamais de SQL avec ''). */
    private function userId(Request $request): string
    {
        $id = (string) $request->header('X-User-Id');
        abort_unless($id !== '', 401, 'Identité manquante.');

        return $id;
    }
}
