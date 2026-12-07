<?php
namespace Tests\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lot 4 — soulte entière : refus des décimales. */
class Lot4ValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_soulte_decimale_refusee(): void
    {
        $this->withHeader('X-User-Id', self::ACHETEUR)
            ->postJson('/api/v1/trocs', $this->payload(['montant_soulte_fcfa' => 2500.50]))
            ->assertStatus(422)->assertJsonValidationErrors('montant_soulte_fcfa');
    }
}
