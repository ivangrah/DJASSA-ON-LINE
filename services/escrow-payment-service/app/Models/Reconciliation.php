<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Ligne du rapport de réconciliation (Lot 6) : état local, état distant,
 * classification et action. Aucun PIN ni secret n'y est jamais stocké.
 */
class Reconciliation extends Model
{
    use HasUuids;

    protected $fillable = [
        'run_id', 'executee_le', 'mode', 'entite', 'entite_id', 'reference',
        'statut_local', 'statut_distant', 'classification', 'gravite',
        'action', 'appliquee', 'message',
    ];

    protected function casts(): array
    {
        return [
            'executee_le' => 'datetime',
            'appliquee' => 'boolean',
        ];
    }
}
