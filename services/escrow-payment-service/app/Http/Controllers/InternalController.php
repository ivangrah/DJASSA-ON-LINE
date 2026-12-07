<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\MouvementsEscrow;
use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Rules\MobileMoneyIvoirien;
use App\Services\BrevoNotificationService;
use App\Services\GeniusPayService;
use App\Services\InternalApiClient;
use App\Models\WebhookLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Endpoints /internal/* — réseau Docker privé + header HMAC signé (D3). */
class InternalController extends Controller
{
    use MouvementsEscrow;
    private function verifyInternalSignature(Request $request): void
    {
        $key = config('services.internal.signing_key');
        if (empty($key)) {
            throw new RuntimeException('DJASSA_INTERNAL_SIGNING_KEY manquante.');
        }
        $body = $request->getContent();
        $expected = hash_hmac('sha256', $request->getMethod()."\n".$request->getPathInfo()."\n".$body, $key);
        abort_unless(hash_equals($expected, (string) $request->header('X-Djassa-Signature')), 401);
    }

    /** Checkout d'abonnement Pro appelé par auth-subscription ( interne signé ). */
    public function checkout(Request $request, GeniusPayService $geniusPay): JsonResponse
    {
        $this->verifyInternalSignature($request);
        $data = $request->validate([
            'user_id' => ['required','uuid'],
            'reference' => ['required','string','max:191'],
            'montant' => ['required','decimal:0,2','min:0','max:9999999999.99'],
        ]);

        // Idempotence : la référence déterministe (ex. DJASSA-SOULTE-{offre}) sert de clé.
        $existing = Transaction::where('idempotency_key', $data['reference'])->first();
        if ($existing) {
            return response()->json([
                'payment_url' => null, 'mock' => false,
                'geniuspay_ref' => $existing->geniuspay_ref,
                'transaction_id' => $existing->id, 'idempotent' => true,
            ]);
        }

        $transaction = Transaction::create([
            'acheteur_id' => $data['user_id'],
            'vendeur_id' => '00000000-0000-4000-8000-000000000000',
            'type' => Transaction::TYPE_ACHAT, 'montant' => $data['montant'],
            'frais_escrow' => 0, 'escrow_status' => Transaction::ESCROW_INITIATED,
            'idempotency_key' => $data['reference'],
        ]);
        $session = $geniusPay->initiateExact((string) $data['montant'], $data['reference'], [
            'description' => 'Abonnement Pro Djassa Online',
            'metadata' => ['type' => 'abonnement', 'transaction_id' => $transaction->id],
        ]);
        $transaction->update(['geniuspay_ref' => $session['geniuspay_ref']]);

        return response()->json([
            'payment_url' => $session['payment_url'], 'mock' => $session['mock'],
            'geniuspay_ref' => $session['geniuspay_ref'], 'transaction_id' => $transaction->id,
        ]);
    }

    public function getTransaction(Request $request, string $id): JsonResponse
    {
        $this->verifyInternalSignature($request);

        return response()->json(Transaction::findOrFail($id)->toArray());
    }

    /**
     * E-mail de matching d'un souhait (FR-22/FR-29), appelé par le catalogue
     * après publication d'un article correspondant. Le destinataire est
     * résolu via le service auth (jamais depuis le payload appelant).
     */
    public function souhaitMatchEmail(Request $request, BrevoNotificationService $notifications, InternalApiClient $internal): JsonResponse
    {
        $this->verifyInternalSignature($request);

        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'souhait_titre' => ['required', 'string', 'max:255'],
            'article_titre' => ['required', 'string', 'max:255'],
            'article_url' => ['required', 'string', 'max:500'],
        ]);

        try {
            $utilisateur = $internal->getUser($data['user_id']);
        } catch (RuntimeException) {
            return response()->json(['message' => 'Destinataire introuvable.'], 422);
        }

        if (empty($utilisateur['email'])) {
            return response()->json(['message' => 'Destinataire sans e-mail.'], 422);
        }

        $sent = $notifications->souhaitMatchEmail(
            (object) $utilisateur,
            $data['souhait_titre'],
            $data['article_titre'],
            $data['article_url'],
        );

        return response()->json(['sent' => $sent], $sent ? 200 : 502);
    }

    /** Agrégation financière pour le Super Dashboard (appel interne signé). */
    public function stats(Request $request): JsonResponse
    {
        $this->verifyInternalSignature($request);
        $vendeurId = (string) $request->query('vendeur_id', '');
        $q = Transaction::query()->select(['vendeur_id', 'montant', 'escrow_status']);
        if ($vendeurId !== '') $q->where('vendeur_id', $vendeurId);

        $rows = $q->get();
        $ca = (float) $rows->whereIn('escrow_status', ['held', 'released'])->sum('montant');
        $held = (float) $rows->where('escrow_status', 'held')->sum('montant');
        $released = (float) $rows->where('escrow_status', 'released')->sum('montant');

        return response()->json([
            'chiffre_affaires' => $ca,
            'fonds_held' => $held,
            'fonds_released' => $released,
            'volume_ventes' => $rows->count(),
        ]);
    }

    public function hold(Request $request, string $id, \App\Services\EscrowService $escrow): JsonResponse
    {
        $this->verifyInternalSignature($request);
        $escrow->marquerHeld(Transaction::findOrFail($id));

        return response()->json(['held' => true]);
    }

    public function release(Request $request, string $id, \App\Services\EscrowService $escrow): JsonResponse
    {
        $this->verifyInternalSignature($request);
        // Un livreur ne déclenche jamais une libération, même via un appel interne.
        abort_if($request->header('X-User-Role') === 'livreur', 403, 'Le livreur ne peut jamais déclencher une libération de fonds.');

        $body = $request->validate(['vendeur_id' => 'required|uuid', 'pin' => 'required|string|size:4']);
        $transaction = Transaction::findOrFail($id); // 404 avant toute traduction d'erreur métier
        try {
            $tx = $escrow->verifierPin($transaction, $body['vendeur_id'], $body['pin']);
        } catch (RuntimeException $e) {
            return response()->json(
                ['message' => $e->getMessage()],
                in_array($e->getCode(), [409, 423, 429], true) ? $e->getCode() : 422
            );
        }

        return response()->json(['released' => true, 'transaction' => $tx->toArray()]);
    }

    /** Marque la remise obligatoire avant libération (attribution d'une mission livreur). Idempotent. */
    public function remiseRequise(Request $request, string $id, \App\Services\EscrowService $escrow): JsonResponse
    {
        $this->verifyInternalSignature($request);
        $tx = $escrow->marquerRemiseRequise(Transaction::findOrFail($id));

        return response()->json(['remise_requise' => true, 'transaction_id' => $tx->id]);
    }

    /** Enregistre la preuve de remise (mission livrée). Idempotent, 409 si annulée/remboursée. */
    public function remiseConfirmee(Request $request, string $id, \App\Services\EscrowService $escrow): JsonResponse
    {
        $this->verifyInternalSignature($request);
        $transaction = Transaction::findOrFail($id); // 404 avant toute traduction d'erreur métier

        try {
            $tx = $escrow->confirmerRemise($transaction);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 409) {
                throw $e; // une erreur inattendue reste une erreur serveur, jamais un faux 409
            }

            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json([
            'remise_confirmee' => true,
            'transaction_id' => $tx->id,
            'remise_confirmee_at' => $tx->remise_confirmee_at?->toIso8601String(),
        ]);
    }

    public function logWebhook(Request $request): JsonResponse
    {
        $this->verifyInternalSignature($request);
        $data = $request->validate([
            'reference' => 'required|string|max:191', 'event_id' => 'required|string|max:191', 'payload_hash' => 'required|string|size:64',
        ]);
        $exists = WebhookLog::where('reference', $data['reference'])->where('event_id', $data['event_id'])->exists();
        if (! $exists) {
            WebhookLog::create($data + ['fournisseur' => 'geniuspay', 'traite_le' => now()]);
        }

        return response()->json(['logged' => ! $exists, 'idempotent' => $exists]);
    }

    /** Remboursement total/partiel déclenché par un service interne signé. */
    public function refund(Request $request, string $id, \App\Services\EscrowService $escrow): JsonResponse
    {
        $this->verifyInternalSignature($request);

        $key = (string) $request->header('Idempotency-Key', '');
        abort_if($key === '', 422, 'En-tête Idempotency-Key obligatoire.');

        $data = $request->validate([
            'montant' => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'motif' => ['required', 'string', 'max:255'],
            'imputabilite' => ['nullable', Rule::in(['vendeur', 'acheteur'])],
            'acteur_id' => ['nullable', 'uuid'],
        ]);

        try {
            $resultat = $escrow->rembourser(
                Transaction::findOrFail($id),
                (string) $data['montant'],
                $data['motif'],
                $key,
                $this->acteurPrioritaire($request, $data['acteur_id'] ?? null),
                $data['imputabilite'] ?? null,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($resultat, $this->statutHttp($resultat['statut']));
    }

    /** Reversement vendeur/livreur déclenché par un service interne signé après distribution. */
    public function payout(Request $request, string $id, \App\Services\EscrowService $escrow): JsonResponse
    {
        $this->verifyInternalSignature($request);

        $key = (string) $request->header('Idempotency-Key', '');
        abort_if($key === '', 422, 'En-tête Idempotency-Key obligatoire.');

        $data = $request->validate([
            'beneficiaires' => ['required', 'array', 'min:1'],
            'beneficiaires.*.role' => ['required', Rule::in(['vendeur', 'livreur']), 'distinct'],
            'beneficiaires.*.operateur' => ['required', Rule::in(['wave', 'orange', 'mtn', 'moov'])],
            'beneficiaires.*.numero' => ['required', 'string', new MobileMoneyIvoirien()],
            'beneficiaires.*.titulaire' => ['nullable', 'string', 'max:120'],
            'acteur_id' => ['nullable', 'uuid'],
        ]);

        try {
            $resultat = $escrow->payerBeneficiaires(
                Transaction::findOrFail($id),
                $this->recipients($data['beneficiaires']),
                $key,
                $this->acteurPrioritaire($request, $data['acteur_id'] ?? null),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($resultat, $this->statutHttp($resultat['statut']));
    }

    /**
     * Acteur prioritaire : header X-User-Id quand présent (validé en amont
     * par la gateway), sinon repli documenté sur acteur_id du corps
     * (appel interne signé direct). Aucun changement de contrat visible.
     */
    private function acteurPrioritaire(Request $request, ?string $acteurCorps): ?string
    {
        $header = (string) $request->header('X-User-Id', '');

        return $header !== '' ? $header : $acteurCorps;
    }
}
