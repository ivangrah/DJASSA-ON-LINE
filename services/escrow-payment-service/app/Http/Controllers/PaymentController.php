<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\InitPaymentRequest;
use App\Models\Transaction;
use App\Services\FraisService;
use App\Services\GeniusPayService;
use App\Services\InternalApiClient;
use Illuminate\Http\JsonResponse;

class PaymentController extends Controller
{
    public function __construct(
        private readonly GeniusPayService $geniusPay,
        private readonly InternalApiClient $internal,
        private readonly FraisService $frais,
    ) {
    }

    public function init(InitPaymentRequest $request): JsonResponse
    {
        $type = $request->validated('type');
        $userId = (string) $request->header('X-User-Id');
        abort_unless($userId !== '', 401, 'Identité manquante.');

        // Idempotence : un double-clic (ou un retry) ne doit pas créer deux transactions.
        $idempotencyKey = (string) $request->header('Idempotency-Key', '');
        if ($idempotencyKey === '') {
            $idempotencyKey = (string) \Illuminate\Support\Str::uuid();
        }
        $existing = Transaction::where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return response()->json($this->detailFinancier($existing) + [
                'payment_url' => null,
                'mock' => false,
                'geniuspay_ref' => $existing->geniuspay_ref,
                'transaction_id' => $existing->id,
                'idempotent' => true,
            ]);
        }

        $vendeurPro = false;

        if ($type === Transaction::TYPE_ACHAT) {
            $article = $this->internal->getArticle((string) $request->validated('article_id'));
            if (($article['statut'] ?? 'published') !== 'published') {
                return response()->json(['message' => 'Article indisponible.'], 409);
            }
            $vendeurId = (string) ($article['utilisateur_id'] ?? '');
            if ($vendeurId !== '' && $vendeurId === $userId) {
                return response()->json(['message' => 'Vous ne pouvez pas acheter votre propre article.'], 422);
            }
            $prix = (int) round((float) ($article['prix_actuel'] ?? $article['prix'] ?? 0));
            // Pro détecté uniquement depuis le payload du catalogue (jamais sa base).
            $vendeurPro = $this->estVendeurPro($article);
            $offreId = null;
            $articleId = (string) $request->validated('article_id');
        } else {
            $offre = $this->internal->getOffre((string) $request->validated('offre_troc_id'));
            if (($offre['acheteur_id'] ?? null) !== $userId) {
                return response()->json(['message' => 'Seul l’auteur de la proposition peut régler la soulte.'], 403);
            }
            $vendeurId = (string) ($offre['vendeur_id'] ?? '');
            $prix = (int) round((float) ($offre['montant_contre_offre_fcfa'] ?? $offre['montant_soulte_fcfa'] ?? 0));
            $offreId = (string) $request->validated('offre_troc_id');
            $articleId = (string) ($offre['article_cible_id'] ?? '');
        }

        // Livraison non intégrée au checkout dans ce lot : L = 0 (remise en main propre).
        $partLivraisonAcheteur = 0;  // La
        $partLivraisonVendeur = 0;   // Lv
        $montantBloque = $prix + $partLivraisonAcheteur; // N

        $commission = $this->frais->commission($prix, $vendeurPro); // C
        $detail = $this->frais->calculer($montantBloque, $request->validated('operateur'));
        $montantTotal = $detail['montant_total']; // T

        $transaction = Transaction::create([
            'acheteur_id' => $userId,
            'vendeur_id' => $vendeurId,
            'article_id' => $articleId,
            'offre_troc_id' => $offreId,
            'type' => $type,
            'prix_produit' => $prix,
            'montant' => $montantBloque,
            'frais_escrow' => $detail['frais_geniuspay'] + $detail['frais_operateur'],
            'frais_operateur' => $detail['frais_operateur'],
            'operateur' => $detail['operateur'],
            'montant_total' => $montantTotal,
            'commission' => $commission,
            'vendeur_pro' => $vendeurPro,
            'part_livraison_acheteur' => $partLivraisonAcheteur,
            'part_livraison_vendeur' => $partLivraisonVendeur,
            'part_vendeur' => max(0, $prix - $commission - $partLivraisonVendeur),
            'part_livreur' => 0,
            'escrow_status' => Transaction::ESCROW_INITIATED,
            'idempotency_key' => $idempotencyKey,
        ]);

        $reference = 'DJASSA-'.strtoupper($type).'-'.$transaction->id;
        // GeniusPay encaisse T (prix + part livraison acheteur + frais), converti en centimes par le service.
        $session = $this->geniusPay->initiate((float) $montantTotal, $reference, [
            'description' => 'Séquestre Djassa Online',
            'metadata' => ['transaction_id' => $transaction->id],
        ]);
        $transaction->update(['geniuspay_ref' => $session['geniuspay_ref']]);

        return response()->json([
            'payment_url' => $session['payment_url'],
            'montant' => (string) $montantTotal,
            'mock' => $session['mock'],
            'geniuspay_ref' => $session['geniuspay_ref'],
            'transaction_id' => $transaction->id,
        ] + $this->detailFinancier($transaction));
    }

    /** Flag Pro : boutique présente ou rôle Pro dans le payload catalogue. */
    private function estVendeurPro(array $article): bool
    {
        if (! empty($article['boutique_id']) || ! empty($article['boutique'])) {
            return true;
        }

        $role = $article['role'] ?? $article['user_role'] ?? null;

        return $role === 'vendeur_pro' || ! empty($article['is_pro']) || ! empty($article['vendeur_pro']);
    }

    /**
     * Détail financier affiché à l'acheteur (T, N, F, C). Les montants sont
     * figés à la création et ne changent plus ensuite.
     *
     * @return array<string, mixed>
     */
    private function detailFinancier(Transaction $tx): array
    {
        $fraisOperateur = (int) round((float) $tx->frais_operateur);
        $fraisGeniuspay = (int) round((float) $tx->frais_escrow) - $fraisOperateur;
        $montantBloque = (int) round((float) $tx->montant);
        $montantTotal = $tx->montant_total !== null
            ? (int) round((float) $tx->montant_total)
            : $montantBloque + $fraisOperateur + $fraisGeniuspay;

        return [
            'montant' => (string) $montantTotal,
            'montant_total' => (string) $montantTotal,
            'montant_bloque' => (string) $montantBloque,
            'frais_geniuspay' => (string) $fraisGeniuspay,
            'frais_operateur' => (string) $fraisOperateur,
            'frais' => [
                'geniuspay' => (string) $fraisGeniuspay,
                'operateur' => (string) $fraisOperateur,
                'total' => (string) ($fraisOperateur + $fraisGeniuspay),
            ],
            'operateur' => $tx->operateur,
            'commission' => (string) (int) round((float) $tx->commission),
            'vendeur_pro' => (bool) $tx->vendeur_pro,
        ];
    }
}
