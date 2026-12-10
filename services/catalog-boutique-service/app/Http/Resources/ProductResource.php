<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'titre' => $this->titre, 'description' => $this->description,
            'prix' => (string) $this->prix, 'prix_flash' => $this->prix_flash !== null ? (string) $this->prix_flash : null,
            'prix_actuel' => $this->prix_actuel, 'prix_negociable' => (bool) $this->prix_negociable,
            'condition' => $this->condition, 'mode_transaction' => $this->mode_transaction,
            'est_trocable' => (bool) $this->est_trocable, 'stock' => (int) $this->stock,
            'categorie' => $this->categorie, 'specs' => $this->specs ?? new \stdClass(),
            'images' => $this->images ?? [], 'image_principale' => $this->image_principale,
            'ville' => $this->ville, 'quartier' => $this->quartier, 'statut' => $this->statut,
            'vente_flash' => (bool) $this->vente_flash,
            'flash_fin_at' => $this->flash_fin_at?->toIso8601String(),
            'vues' => (int) $this->vues, 'favoris' => (int) $this->favoris,
            'est_neuf_boutique' => $this->est_neuf_boutique,
            'boutique_id' => $this->boutique_id, 'utilisateur_id' => $this->utilisateur_id,
            // `nom` et `score_confiance` vivent dans le service auth (autre base) :
            // on ne les invente pas ici. `nom` reste null tant que la résolution
            // interne n'a pas eu lieu ; le front affiche alors un libellé neutre.
            'proprietaire' => [
                'id' => $this->utilisateur_id,
                'nom' => $this->whenLoaded('proprietaire', fn () => $this->proprietaire->nom ?? null),
                'score_confiance' => $this->whenLoaded('proprietaire', fn () => (int) ($this->proprietaire->score_confiance ?? 50)),
            ],
            // La boutique est dans la base catalog : la relation est chargée par
            // le contrôleur. `whenLoaded` ne se déclenche pas quand la relation
            // est absente — on renvoie donc explicitement null dans ce cas.
            'boutique' => $this->relationLoaded('boutique')
                ? ($this->boutique === null ? null : [
                    'id' => $this->boutique->id,
                    'nom_boutique' => $this->boutique->nom_boutique,
                    'slug' => $this->boutique->slug,
                    'verifie' => (bool) $this->boutique->verifie,
                    'note_moyenne' => (string) $this->boutique->note_moyenne,
                    'nombre_avis' => (int) $this->boutique->nombre_avis,
                ])
                : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
