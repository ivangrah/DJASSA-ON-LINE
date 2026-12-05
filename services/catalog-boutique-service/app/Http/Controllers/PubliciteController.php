<?php
namespace App\Http\Controllers;

use App\Models\Publicite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Publicités & promos publiques du carrousel de la page d'accueil. */
class PubliciteController extends Controller
{
    // Projection minimale : rien d'administratif (actif, dates) ne sort côté public.
    private const COLS = ['id', 'titre', 'sous_titre', 'image_url', 'cta_label', 'cta_url', 'type', 'ordre'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['sometimes', 'string', Rule::in(Publicite::TYPES)],
        ]);
        $q = Publicite::query()->actives()->select(self::COLS);
        if (isset($data['type'])) $q->where('type', $data['type']);
        $publicites = $q->orderBy('ordre')->orderByDesc('created_at')->limit(20)->get();
        return response()->json(['data' => $publicites]);
    }
}
