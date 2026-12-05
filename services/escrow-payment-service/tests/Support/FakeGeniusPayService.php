<?php

namespace Tests\Support;

use App\Services\GeniusPayService;

/**
 * Consultation distante simulée pour les tests de la réconciliation :
 * aucune requête HTTP, réponses déclarées test par test.
 */
class FakeGeniusPayService extends GeniusPayService
{
    /** @var array<string, array<string, mixed>> réponses indexées "type|référence" */
    public array $reponses = [];

    /** @var array<int, array{0: string, 1: string}> */
    public array $consultations = [];

    public function consulterOperation(string $type, string $reference): array
    {
        $this->consultations[] = [$type, $reference];

        return $this->reponses[$type.'|'.$reference] ?? [
            'statut' => 'indisponible',
            'statut_distant' => null,
            'reference' => $reference,
            'montant' => null,
            'message' => 'Aucune réponse simulée.',
        ];
    }
}
