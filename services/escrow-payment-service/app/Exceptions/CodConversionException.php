<?php

namespace App\Exceptions;

use RuntimeException;

/** Erreur métier COD portant le code machine attendu par l'API (Lot 3). */
class CodConversionException extends RuntimeException
{
    public readonly string $codeMetier;

    public function __construct(string $message, int $httpStatus, string $codeMetier)
    {
        parent::__construct($message, $httpStatus);
        $this->codeMetier = $codeMetier;
    }
}
