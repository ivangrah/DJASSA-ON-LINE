<?php

namespace Tests\Unit;

use App\Services\GeniusPayService;
use PHPUnit\Framework\TestCase;

/** Conversions FCFA ↔ centimes : 1 FCFA = 100 centimes (unité de l'API GeniusPay). */
class GeniusPayConversionTest extends TestCase
{
    private GeniusPayService $geniusPay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->geniusPay = new GeniusPayService();
    }

    public function test_fcfa_vers_centimes(): void
    {
        $this->assertSame(0, $this->geniusPay->fcfaVersCentimes(0.0));
        $this->assertSame(500000, $this->geniusPay->fcfaVersCentimes(5000.0));
        $this->assertSame(500025, $this->geniusPay->fcfaVersCentimes(5000.25));
        $this->assertSame(99999999, $this->geniusPay->fcfaVersCentimes(999999.99));
    }

    public function test_arrondi_au_demi_centime_superieur(): void
    {
        // 0,005 FCFA = 0,5 centime → arrondi au centime supérieur.
        $this->assertSame(1, $this->geniusPay->fcfaVersCentimes(0.005));
        $this->assertSame(2, $this->geniusPay->fcfaVersCentimes(0.015));
        // 1.005 × 100 vaut 100.4999… en binaire : le double arrondi doit donner 101.
        $this->assertSame(101, $this->geniusPay->fcfaVersCentimes(1.005));
    }

    public function test_arrondi_au_centime_inferieur(): void
    {
        // 0,004 FCFA = 0,4 centime → arrondi au centime inférieur.
        $this->assertSame(0, $this->geniusPay->fcfaVersCentimes(0.004));
        $this->assertSame(1000, $this->geniusPay->fcfaVersCentimes(10.004));
    }

    public function test_centimes_vers_fcfa(): void
    {
        $this->assertSame(0.0, $this->geniusPay->centimesVersFcfa(0));
        $this->assertSame(0.01, $this->geniusPay->centimesVersFcfa(1));
        $this->assertSame(5000.0, $this->geniusPay->centimesVersFcfa(500000));
        $this->assertSame(1234.56, $this->geniusPay->centimesVersFcfa(123456));
    }

    public function test_aller_retour_conserve_le_montant(): void
    {
        foreach ([0.0, 0.01, 1234.56, 5000.0, 999999.99] as $montant) {
            $this->assertSame(
                $montant,
                $this->geniusPay->centimesVersFcfa($this->geniusPay->fcfaVersCentimes($montant)),
                'Aller-retour FCFA → centimes → FCFA cassé pour '.$montant
            );
        }
    }
}
