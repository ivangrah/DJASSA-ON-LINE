<?php
namespace App\Http\Controllers;

use App\Models\Publicite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Super Dashboard Admin — CRUD des publicités et promos de la page d'accueil. */
class AdminPubliciteController extends Controller
{
    private const COLS = [
        'id', 'titre', 'sous_titre', 'image_url', 'cta_label', 'cta_url',
        'type', 'actif', 'ordre', 'date_debut', 'date_fin', 'created_at', 'updated_at',
    ];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['sometimes', 'string', Rule::in(Publicite::TYPES)],
        ]);
        $q = Publicite::select(self::COLS);
        if (isset($data['type'])) $q->where('type', $data['type']);
        $page = $q->orderBy('ordre')->latest('created_at')->paginate(20);
        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => Publicite::select(self::COLS)->findOrFail($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $publicite = Publicite::create($this->valider($request));
        return response()->json(['data' => $publicite], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $publicite = Publicite::findOrFail($id);
        $publicite->update($this->valider($request, $publicite));
        return response()->json(['data' => $publicite]);
    }

    /** Bascule actif/inactif sans toucher aux autres champs. */
    public function toggle(string $id): JsonResponse
    {
        $publicite = Publicite::findOrFail($id);
        $publicite->update(['actif' => ! $publicite->actif]);
        return response()->json(['data' => $publicite]);
    }

    public function destroy(string $id): JsonResponse
    {
        Publicite::findOrFail($id)->delete();
        return response()->json(['deleted' => true]);
    }

    /** Validation stricte, partielle en modification ; cohérence date_debut/date_fin. */
    private function valider(Request $request, ?Publicite $publicite = null): array
    {
        $presence = $publicite ? 'sometimes' : 'required';
        $data = $request->validate([
            'titre' => [$presence, 'string', 'min:3', 'max:150'],
            'sous_titre' => ['sometimes', 'nullable', 'string', 'max:255'],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'cta_label' => ['sometimes', 'nullable', 'string', 'max:50'],
            'cta_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'type' => [$presence, 'string', Rule::in(Publicite::TYPES)],
            'actif' => ['sometimes', 'boolean'],
            'ordre' => ['sometimes', 'integer', 'min:0'],
            'date_debut' => ['sometimes', 'nullable', 'date'],
            'date_fin' => ['sometimes', 'nullable', 'date'],
        ]);

        $debut = array_key_exists('date_debut', $data) ? $data['date_debut'] : $publicite?->date_debut;
        $fin = array_key_exists('date_fin', $data) ? $data['date_fin'] : $publicite?->date_fin;
        if ($debut && $fin && \Illuminate\Support\Carbon::parse($fin)->lt(\Illuminate\Support\Carbon::parse($debut))) {
            throw ValidationException::withMessages([
                'date_fin' => 'La date de fin doit être postérieure ou égale à la date de début.',
            ]);
        }
        return $data;
    }
}
