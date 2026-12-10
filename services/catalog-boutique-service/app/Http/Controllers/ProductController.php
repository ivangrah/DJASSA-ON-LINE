<?php
namespace App\Http\Controllers;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Article;
use App\Services\RedisCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
class ProductController extends Controller
{
    private const FEED_COLUMNS = [
        'id','utilisateur_id','boutique_id','titre','prix','prix_flash',
        'prix_negociable','condition','mode_transaction','est_trocable','stock','categorie',
        'specs','images','ville','quartier','statut','vente_flash','flash_fin_at','vues','favoris','created_at',
    ];

    /** Tri supporté par le catalogue public (contrat consommé par l'accueil). */
    private const SORTS = ['latest', 'popular', 'price_asc', 'price_desc'];

    /** Pagination : bornes dures pour ne jamais laisser le client
     * fixer une taille de page arbitraire (règle 14). */
    private const PER_PAGE_DEFAULT = 20;
    private const PER_PAGE_MAX = 60;

    public function __construct(
        private readonly RedisCache $cache,
        private readonly \App\Services\RedisStreamPublisher $events,
        private readonly \App\Services\MatchingSouhaitsService $matching,
    ) {}

    public function index(Request $request): JsonResponse
    {
        // P2 : filtres prix validés bornés (422 plutôt que cast silencieux).
        $request->validate([
            'min_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'max_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'sort' => ['nullable', 'string', 'in:'.implode(',', self::SORTS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::PER_PAGE_MAX],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $sort = $request->string('sort')->toString() ?: 'latest';
        $perPage = (int) ($request->input('per_page') ?: self::PER_PAGE_DEFAULT);
        $perPage = max(1, min($perPage, self::PER_PAGE_MAX));

        // La clé de cache ne dépend QUE des paramètres qui change réellement le
        // résultat (tri, pagination, filtres). On normalise l'ordre des paramètres
        // pour que deux requêtes identiques ne fragmentent pas le cache.
        $cacheParams = [
            'sort' => $sort,
            'per_page' => $perPage,
            'page' => (int) $request->input('page', 1),
            'q' => $request->string('q')->toString(),
            'category' => $request->string('category')->toString(),
            'marche' => $request->string('marche')->toString(),
            'condition' => $request->string('condition')->toString(),
            'mode' => $request->string('mode')->toString(),
            'boutique' => $request->string('boutique')->toString(),
            'flash' => $request->boolean('flash') ? '1' : '0',
            'min_price' => $request->input('min_price'),
            'max_price' => $request->input('max_price'),
        ];
        $key = 'feed:'.md5(json_encode($cacheParams, JSON_UNESCAPED_UNICODE));

        $result = $this->cache->remember($key, function () use ($request, $sort, $perPage) {
            $q = Article::query()->select(self::FEED_COLUMNS)->published();
            if ($v = $request->string('q')->toString()) $q->where('titre', 'ilike', '%'.$v.'%');
            if ($v = $request->string('category')->toString()) $q->where('categorie', $v);
            if ($v = $request->string('marche')->toString()) {
                $q->when($v === 'occ', fn ($x) => $x->where('condition', '!=', Article::CONDITION_NEUF))
                  ->when($v === 'neuf', fn ($x) => $x->where('condition', Article::CONDITION_NEUF))
                  // `pro` = articles publiés par une boutique (indépendamment de
                  // la condition). `neuf` reste réservé au condition=neuf.
                  ->when($v === 'pro', fn ($x) => $x->whereNotNull('boutique_id'));
            }
            if ($v = $request->string('condition')->toString()) $q->where('condition', $v);
            if ($v = $request->string('mode')->toString()) {
                $q->when($v === 'barter', fn ($x) => $x->where('est_trocable', true));
            }
            if ($v = $request->string('boutique')->toString()) {
                $slugBoutique = \App\Models\Boutique::where('slug', $v)->value('id');
                $q->when($slugBoutique, fn ($x) => $x->where('boutique_id', $slugBoutique));
            }
            if ($request->boolean('flash')) $q->where('vente_flash', true);
            if ($request->filled('min_price')) $q->whereRaw('COALESCE(prix_flash, prix) >= ?', [(float) $request->input('min_price')]);
            if ($request->filled('max_price')) $q->whereRaw('COALESCE(prix_flash, prix) <= ?', [(float) $request->input('max_price')]);

            // Tri explicite — le tri par défaut est `latest` (created_at desc).
            // `latest()` n'est JAMAIS chaîné après un orderBy : il le remplacerait.
            // On termine toujours par `id` pour un ordre stable (pagination).
            match ($sort) {
                'popular' => $q->orderByDesc('vues')->orderByDesc('favoris')->orderByDesc('created_at')->orderByDesc('id'),
                'price_asc' => $q->orderByRaw('COALESCE(prix_flash, prix) ASC')->orderByDesc('created_at')->orderByDesc('id'),
                'price_desc' => $q->orderByRaw('COALESCE(prix_flash, prix) DESC')->orderByDesc('created_at')->orderByDesc('id'),
                default => $q->orderByDesc('created_at')->orderByDesc('id'),
            };

            $page = $q->paginate($perPage);

            // La boutique est dans le même domaine (catalog) : on la charge pour
            // que le front affiche le vrai nom du vendeur et le badge Pro.
            // L'ORDRE de la page est préservé : on re-charge par id mais on
            // réordonne selon la page paginée (sinon `whereIn` perd le tri).
            // MÊME projection de colonnes que le SELECT principal : le feed
            // public ne doit jamais exposer `description` (filtre foliage).
            $ordered = $page->items();
            $byId = Article::query()->select(self::FEED_COLUMNS)->with('boutique')
                ->whereIn('id', array_map(fn ($a) => $a->id, $ordered))
                ->get()
                ->keyBy('id');
            $items = ProductResource::collection(
                collect($ordered)->map(fn ($a) => $byId->get($a->id) ?? $a)
            )->resolve();

            return ['data' => $items, 'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ]];
        });

        return response()->json($result);
    }

    public function show(string $id): ProductResource
    {
        return ProductResource::make(Article::with('boutique')->findOrFail($id));
    }

    /**
     * Agrégats réels du catalogue pour la barre de réassurance de l'accueil.
     * Aucune valeur n'est codée en dur : le front affiche ce que la base
     * contient réellement (règle de crédibilité — aucun chiffre inventé).
     */
    public function stats(): JsonResponse
    {
        $result = $this->cache->remember('feed:stats', function () {
            $articles = Article::query()->published()->count();
            $boutiques = \App\Models\Boutique::query()
                ->where('is_active', true)->where('verifie', true)->count();
            $noteMoyenne = (float) \App\Models\Boutique::query()
                ->where('is_active', true)->where('verifie', true)
                ->where('nombre_avis', '>', 0)
                ->avg('note_moyenne');

            return [
                'articles_publies' => (int) $articles,
                'boutiques_verifiees' => (int) $boutiques,
                'note_moyenne' => $noteMoyenne > 0 ? round($noteMoyenne, 1) : null,
            ];
        });

        return response()->json($result);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'titre' => ['required','string','max:180'],
            'description' => ['nullable','string','max:5000'],
            'prix' => ['required','integer','min:0'],
            'categorie' => ['required','string','max:100'],
            'condition' => ['sometimes','string','in:neuf,comme_neuf,bon_etat,usage'],
            'mode_transaction' => ['sometimes','string','in:vente,troc,mixte'],
            'est_trocable' => ['sometimes','boolean'],
            'stock' => ['sometimes','integer','min:0'],
            'ville' => ['sometimes','nullable','string','max:100'],
            'quartier' => ['sometimes','nullable','string','max:100'],
            'images' => ['sometimes','array','max:6'],
            'images.*' => ['file','mimes:jpg,jpeg,png,webp,avif','max:2048'],
        ]);
        // Les fichiers uploadés sont enregistrés dans public/uploads du service
        // et exposés en URLs courtes (/uploads/<uuid>.<ext>) via le gateway.
        // Le contrat `images` reste un tableau de chaînes (src d'<img>).
        $images = [];
        \Illuminate\Support\Facades\File::ensureDirectoryExists(public_path('uploads'));
        foreach ($request->file('images', []) as $file) {
            // P1-3 : tout fichier envoyé est validé ci-dessus ; un échec
            // d'upload est une 422 explicite, jamais un article sans image silencieux.
            if (count($images) >= 6) break;
            if (!$file?->isValid()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'images' => 'Un fichier image envoyé est invalide.',
                ]);
            }
            $mime = (string) $file->getMimeType();
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true)
                || $file->getSize() > 2 * 1024 * 1024) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'images' => 'Format d’image non accepté (jpg, jpeg, png, webp, avif ; 2 Mo max).',
                ]);
            }
            $ext = match ($mime) {
                'image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png',
                'image/avif' => 'avif', default => 'img',
            };
            $name = \Illuminate\Support\Str::uuid()->toString().'.'.$ext;
            $file->move(public_path('uploads'), $name);
            $images[] = '/uploads/'.$name;
        }
        $data['images'] = $images;

        $condition = $data['condition'] ?? Article::CONDITION_BON_ETAT;
        $boutiqueId = null;
        if ($condition === Article::CONDITION_NEUF) {
            abort_if(! in_array($request->header('X-User-Role'), ['vendeur_pro','admin'], true), 403,
                'La publication d’un article neuf est réservée aux vendeurs Pro.');
            $boutiqueId = \App\Models\Boutique::where('utilisateur_id', $this->userId($request))->value('id');
            abort_if(! $boutiqueId, 403, 'Une boutique Pro est requise pour vendre du neuf.');
        } elseif ($request->header('X-User-Role') === 'vendeur_pro') {
            // Pro hors neuf (occasion, bon_etat, usage…) : rattacher l'article
            // à sa boutique, sinon il est invisible dans la vitrine publique
            // (BoutiqueController::show filtre par boutique_id). Null si le Pro
            // n'a pas de boutique : une occasion ne doit pas être bloquée pour ça.
            // Particulier et admin hors neuf restent sans boutique (inchangés).
            $boutiqueId = \App\Models\Boutique::where('utilisateur_id', $this->userId($request))->value('id');
        }
        $article = Article::create($data + [
            'utilisateur_id' => $this->userId($request),
            'boutique_id' => $boutiqueId,
            'statut' => Article::STATUT_PUBLISHED,
        ]);
        $this->cache->forget('feed:');
        $this->events->publish('article.created', [
            'article_id' => $article->id,
            'user_id' => $article->utilisateur_id,
            'titre' => $article->titre,
            'categorie' => $article->categorie,
            'prix' => (string) $article->prix_actuel,
        ]);
        // Matching Mur des souhaits (FR-22/FR-29) : best-effort, ne fait jamais
        // échouer la création de l'article déjà persistée.
        try {
            $this->matching->notifierCorrespondances($article);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[MatchingSouhaits] Correspondances non notifiées', ['article_id' => $article->id, 'error' => $e->getMessage()]);
        }
        return ProductResource::make($article)->response()->setStatusCode(201);
    }

    public function update(Request $request, string $id): ProductResource
    {
        $article = Article::findOrFail($id);
        abort_unless($article->utilisateur_id === $this->userId($request) || $request->header('X-User-Role') === 'admin', 403);
        $article->update($request->validate(['titre'=>'sometimes|string|max:180','prix'=>'sometimes|integer|min:0','stock'=>'sometimes|integer|min:0','statut'=>['sometimes','string','in:draft,published,reserved,sold,archived']]));
        $this->cache->forget('feed:');
        return ProductResource::make($article->refresh());
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $article = Article::findOrFail($id);
        abort_unless($article->utilisateur_id === $this->userId($request), 403);
        $article->delete();
        $this->cache->forget('feed:');
        return response()->json(['deleted' => true]);
    }

    private function assertRole(Request $request): void
    {
        abort_if($request->header('X-User-Role') !== 'vendeur_pro' && $request->header('X-User-Role') !== 'admin', 403,
            'Cette action est réservée aux vendeurs Pro.');
    }

    private function userId(Request $request): string
    {
        $id = (string) $request->header('X-User-Id');
        abort_unless($id !== '', 401, 'Identité manquante.');
        return $id;
    }
}
