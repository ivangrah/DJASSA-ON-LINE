<?php
namespace App\Http\Controllers;
use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Boutique;
use App\Services\RedisCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
/** Endpoints /internal/catalog/* signés HMAC (remplacent ceux de l'orchestrateur). */
class InternalController extends Controller
{
    public function __construct(private readonly RedisCache $cache) {}

    private function verify(Request $request): void
    {
        $key = config('services.internal.signing_key');
        abort_if(empty($key), 503);
        $signature = (string) $request->header('X-Djassa-Signature');
        abort_unless($signature !== '', 401);
        $body = $request->getContent();
        $expected = hash_hmac('sha256', $request->getMethod()."\n".$request->getPathInfo()."\n".$body, $key);
        abort_unless(hash_equals($expected, $signature), 401, 'Signature invalide.');
    }

    public function getArticle(Request $request, string $id): JsonResponse
    {
        $this->verify($request);
        $article = Article::select(['id','utilisateur_id','boutique_id','titre','prix','statut','mode_transaction','est_trocable','stock'])->findOrFail($id);
        return response()->json($article->toArray());
    }

    public function setArticleStatut(Request $request, string $id): JsonResponse
    {
        $this->verify($request);
        $statut = $request->validate(['statut' => 'required|in:draft,published,reserved,sold,archived'])['statut'];
        Article::whereKey($id)->update(['statut' => $statut]);
        $this->cache->forget('feed:');
        return response()->json(['ok' => true, 'statut' => $statut]);
    }

    public function getBoutiqueByUser(Request $request, string $id): JsonResponse
    {
        $this->verify($request);
        $boutique = Boutique::select(['id','utilisateur_id','slug','nom_boutique','verifie','ville','note_moyenne'])
            ->where('utilisateur_id', $id)->first();
        return response()->json(['boutique' => $boutique?->toArray()]);
    }

    public function decrementStock(Request $request, string $id): JsonResponse
    {
        $this->verify($request);
        // Même convention que les autres appels internes du dépôt (ex. escrow
        // refund/payout) : Idempotency-Key obligatoire, sinon un rejeu
        // décrémenterait deux fois. Déduplication par Cache::add (revendication
        // atomique de la clé) ; le résultat terminal est rejoué tel quel.
        $key = trim((string) $request->header('Idempotency-Key', ''));
        abort_if($key === '' || strlen($key) > 191, 422, 'En-tête Idempotency-Key obligatoire.');
        $cacheKey = 'stock-decrement:'.$key;
        $ttl = 86400;
        if (! Cache::add($cacheKey, ['article_id' => $id, 'statut' => 'en_cours', 'stock' => null], $ttl)) {
            $existing = Cache::get($cacheKey);
            if (! is_array($existing) || ($existing['article_id'] ?? null) !== $id) {
                abort(409, 'Clé d’idempotence déjà utilisée pour un autre article.');
            }
            if (($existing['statut'] ?? null) !== 'termine') {
                abort(409, 'Décrément déjà en cours pour cette clé d’idempotence.');
            }
            return response()->json(['ok' => true, 'idempotent' => true, 'stock' => $existing['stock']]);
        }
        $updated = Article::whereKey($id)->where('stock', '>', 0)->decrement('stock');
        if ($updated === 0) {
            Cache::forget($cacheKey);
            if (! Article::whereKey($id)->exists()) {
                abort(404, 'Article introuvable.');
            }
            abort(409, 'Stock épuisé.');
        }
        $stock = (int) Article::whereKey($id)->value('stock');
        Cache::put($cacheKey, ['article_id' => $id, 'statut' => 'termine', 'stock' => $stock], $ttl);
        $this->cache->forget('feed:');
        return response()->json(['ok' => true, 'stock' => $stock]);
    }
}
