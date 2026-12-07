<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Dépôt candidature livreur KYC (multipart, Lot 2.2).
 * Documents : pièces en image ou PDF, photo en image ; 5 Mo max par fichier
 * (aucun pattern d'upload préexistant dans ce service — cap aligné sur les
 * limites usuelles du dépôt). Stockage disque privé « local » uniquement.
 */
class StoreCandidatureRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'ville' => ['sometimes', 'string', 'max:100'],
            'zone' => ['required', 'string', 'max:150'],
            'commune_residence' => ['required', 'string', 'max:80'],
            'zones_couvertes' => ['required', 'array', 'min:1', 'max:20'],
            'zones_couvertes.*' => ['required', 'string', 'max:80'],
            'vehicule_type' => ['required', 'in:moto,voiture,velo,a_pied'],
            'vehicule_immatriculation' => ['nullable', 'string', 'max:30'],
            'telephone_mobile_money' => ['nullable', 'string', new \App\Rules\TelephoneIvoirien()],
            'piece_recto' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'piece_verso' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:5120'],
        ];
    }
}
