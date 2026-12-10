<?php
namespace App\Http\Controllers;
use App\Http\Controllers\Controller;
use App\Http\Resources\BoutiqueResource;
use App\Http\Resources\ProductResource;
use App\Models\Article;
use App\Models\Boutique;
use App\Services\RedisCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
class BoutiqueController extends Controller
{
    public function __construct(private readonly RedisCache $cache) {}

    public function index(): JsonResponse
    {
        $data = $this->cache->remember('boutiques:index', fn () => [
            'data' => BoutiqueResource::collection(Boutique::select([
                'id','utilisateur_id','slug','nom_boutique','description','logo','banniere','ville','verifie','note_moyenne','created_at',
            ])->where('is_active', true)->latest()->paginate(20)->items())->resolve(),
        ]);
        return response()->json($data);
    }

    public function show(string $slug): JsonResponse
    {
        $boutiqueArray = $this->cache->remember('boutique:'.$slug,
            fn () => Boutique::where('slug', $slug)->firstOrFail()->toArray(), 600);
        $boutique = (new Boutique())->forceFill($boutiqueArray);
        $articles = Article::query()
            ->select(['id','utilisateur_id','boutique_id','titre','prix','prix_flash',
                'prix_negociable','condition','mode_transaction','est_trocable','stock','categorie',
                'specs','images','ville','quartier','statut','vente_flash','flash_fin_at','vues','favoris','created_at'])
            ->published()
            ->where('boutique_id', $boutique->id)
            ->latest()
            ->paginate(12);
        return response()->json([
            'boutique' => BoutiqueResource::make($boutique)->resolve(),
            'articles' => [
                'data' => ProductResource::collection($articles->items())->resolve(),
                'meta' => [
                    'current_page' => $articles->currentPage(), 'last_page' => $articles->lastPage(),
                    'per_page' => $articles->perPage(), 'total' => $articles->total(),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_if(! in_array($request->header('X-User-Role'), ['vendeur_pro','admin'], true), 403,
            'Ouvrir une Boutique Pro requiert un compte vendeur_pro.');
        $data = $request->validate([
            'nom_boutique' => ['required','string','min:3','max:150','unique:boutiques,nom_boutique'],
            'description' => ['nullable','string','max:2000'],
            'telephone' => ['required','string', new \App\Rules\TelephoneIvoirien()],
            'categorie' => ['required','string','max:100'],
            'adresse' => ['nullable','string','max:255'],
            'ville' => ['sometimes','string','max:100'],
            'accepte_troc' => ['sometimes','boolean'],
        ]);
        $data['telephone'] = \App\Rules\TelephoneIvoirien::normaliser($data['telephone']);
        $slug = Str::slug($data['nom_boutique']);
        $boutique = Boutique::create($data + [
            'utilisateur_id' => (string) $request->header('X-User-Id'),
            'slug' => $slug, 'verifie' => false,
        ]);
        $this->cache->forget('boutiques:');
        return BoutiqueResource::make($boutique)->response()->setStatusCode(201);
    }

    public function update(Request $request, string $id): BoutiqueResource
    {
        $boutique = Boutique::findOrFail($id);
        abort_unless($boutique->utilisateur_id === (string) $request->header('X-User-Id'), 403);
        $data = $request->validate([
            'nom_boutique'=>'sometimes|string|min:3|max:150','description'=>'nullable|string|max:2000',
            'telephone'=>['sometimes','nullable','string', new \App\Rules\TelephoneIvoirien()],
            'ville'=>'sometimes|string|max:100','accepte_troc'=>'sometimes|boolean',
            // Chemin /uploads/... renvoyé par l'upload ou URL https uniquement :
            // rejette http://, data:, javascript:, //protocole-relative, espaces.
            'banniere'=>['nullable','string','max:2048','regex:/^(\/uploads\/[A-Za-z0-9._-]+|https:\/\/[^\s]+)$/'],
        ]);
        if (array_key_exists('telephone', $data)) {
            $data['telephone'] = $data['telephone'] !== null ? \App\Rules\TelephoneIvoirien::normaliser($data['telephone']) : null;
        }
        $boutique->update($data);
        $this->cache->forget('boutiques:');
        $this->cache->forget('boutique:');
        return BoutiqueResource::make($boutique->refresh());
    }

    public function uploadBanniere(Request $request, string $id): BoutiqueResource
    {
        $boutique = Boutique::findOrFail($id);
        abort_unless($boutique->utilisateur_id === (string) $request->header('X-User-Id'), 403);
        $request->validate([
            'banniere' => ['required','file','mimes:jpg,jpeg,png,webp,avif','max:3072'],
        ]);
        // Même patron de stockage que ProductController (public/uploads, uuid,
        // extension dérivée du mime réel du fichier, jamais du nom client).
        $file = $request->file('banniere');
        $mime = (string) $file->getMimeType();
        $ext = match ($mime) {
            'image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png',
            'image/avif' => 'avif', default => 'img',
        };
        \Illuminate\Support\Facades\File::ensureDirectoryExists(public_path('uploads'));
        $ancienneBanniere = (string) ($boutique->banniere ?? '');
        $name = Str::uuid()->toString().'.'.$ext;
        $file->move(public_path('uploads'), $name);
        $boutique->update(['banniere' => '/uploads/'.$name]);
        $this->supprimerAncienneBanniere($ancienneBanniere, (string) $boutique->id);
        $this->cache->forget('boutiques:');
        $this->cache->forget('boutique:');
        return BoutiqueResource::make($boutique->refresh());
    }

    /**
     * Supprime l'ancien fichier bannière après remplacement réussi.
     * Uniquement une ancienne valeur /uploads/... résolue SOUS public/uploads
     * (realpath + préfixe vérifié : jamais hors de public_path, jamais une URL).
     * Échec = warning journalisé, jamais d'échec de l'upload.
     */
    private function supprimerAncienneBanniere(string $ancienneValeur, string $boutiqueId): void
    {
        if (! str_starts_with($ancienneValeur, '/uploads/')) {
            return;
        }
        $base = realpath(public_path('uploads'));
        $cible = $base !== false ? realpath(public_path($ancienneValeur)) : false;
        if ($cible === false || ! str_starts_with($cible, $base.DIRECTORY_SEPARATOR)) {
            return; // absent ou hors du dossier uploads : rien à supprimer
        }
        if (! @unlink($cible)) {
            \Illuminate\Support\Facades\Log::warning('[Boutique] Ancienne bannière non supprimée', ['boutique_id' => $boutiqueId]);
        }
    }
}
