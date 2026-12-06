<?php

namespace App\Services;

use App\Models\Article;
use App\Models\Souhait;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Matching du Mur des souhaits (FR-22/FR-29) à la publication d'un article.
 *
 * Critères sur les champs réels du modèle Souhait (pas de tsvector ce round) :
 * statut actif, propriétaire différent du vendeur, catégorie compatible
 * (souhait sans catégorie ou égale, insensible à la casse), budget_max null
 * ou >= prix actuel, ville compatible (souhait sans ville ou égale), mots du
 * titre du souhait retrouvés (ilike-like, insensible à la casse) dans le
 * titre/la description de l'annonce, et — pour une annonce en troc pur —
 * souhait acceptant le troc.
 *
 * Chaque correspondance déclenche l'e-mail Brevo existant côté escrow via
 * l'endpoint interne signé POST /internal/escrow/souhait-match-email.
 * Best-effort : un échec de notification ne fait jamais échouer la création
 * de l'article (journalisé en warning).
 */
class MatchingSouhaitsService
{
    public function __construct(
        private readonly string $escrowUrl,
        private readonly string $signingKey,
    ) {
    }

    /** @return int nombre de notifications envoyées avec succès */
    public function notifierCorrespondances(Article $article): int
    {
        $prix = (float) $article->prix_actuel;

        $candidats = Souhait::query()
            ->actifs()
            ->where('utilisateur_id', '!=', $article->utilisateur_id)
            ->when($article->categorie, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('categorie')
                ->orWhere('categorie', '')
                ->orWhereRaw('LOWER(categorie) = LOWER(?)', [$article->categorie])))
            ->where(fn ($w) => $w->whereNull('budget_max')->orWhere('budget_max', '>=', $prix))
            ->limit(50)
            ->get()
            ->filter(fn (Souhait $souhait) => $this->correspond($souhait, $article));

        $envoyees = 0;
        foreach ($candidats as $souhait) {
            if ($this->notifier($souhait, $article)) {
                $envoyees++;
            }
        }

        return $envoyees;
    }

    private function correspond(Souhait $souhait, Article $article): bool
    {
        if ($article->mode_transaction === Article::MODE_TROC && ! $souhait->accepte_troc) {
            return false;
        }

        if ($souhait->ville && (! $article->ville || strcasecmp(trim((string) $souhait->ville), trim((string) $article->ville)) !== 0)) {
            return false;
        }

        return $this->motsClesMatchent($souhait, $article);
    }

    private function motsClesMatchent(Souhait $souhait, Article $article): bool
    {
        // Pas de colonne mots-clés dédiée : les mots du titre du souhait
        // tiennent lieu de mots-clés (matching ilike toléré, sans tsvector).
        $mots = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $souhait->titre)) ?: [];
        $mots = array_values(array_filter($mots, fn (string $mot) => mb_strlen($mot) >= 3));
        if ($mots === []) {
            return true;
        }

        $texte = mb_strtolower((string) $article->titre.' '.(string) $article->description);
        foreach ($mots as $mot) {
            if (str_contains($texte, $mot)) {
                return true;
            }
        }

        return false;
    }

    private function notifier(Souhait $souhait, Article $article): bool
    {
        if ($this->signingKey === '') {
            Log::warning('[MatchingSouhaits] Clé de signature interne manquante, notification ignorée', [
                'souhait_id' => $souhait->id,
            ]);

            return false;
        }

        $payload = [
            'user_id' => $souhait->utilisateur_id,
            'souhait_titre' => $souhait->titre,
            'article_titre' => $article->titre,
            'article_url' => '/catalog/articles/'.$article->id,
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', "POST\n/internal/escrow/souhait-match-email\n".$body, $this->signingKey);

        try {
            /** @var HttpRequest $request */
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Djassa-Signature' => $signature,
            ])->withBody($body, 'application/json')
                ->connectTimeout(3)->timeout(8)
                ->post(rtrim($this->escrowUrl, '/').'/internal/escrow/souhait-match-email');

            if (! $response->successful() || ! $response->json('sent')) {
                Log::warning('[MatchingSouhaits] E-mail de matching non envoyé', [
                    'souhait_id' => $souhait->id,
                    'article_id' => $article->id,
                    'status' => $response->status(),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('[MatchingSouhaits] E-mail de matching échoué', [
                'souhait_id' => $souhait->id,
                'article_id' => $article->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
