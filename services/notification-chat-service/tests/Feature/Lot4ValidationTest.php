<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lot 4 — montants entiers (deal) : refus des décimales. */
class Lot4ValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_deal_montant_decimal_refuse(): void
    {
        $conversation = \App\Models\Conversation::query()->first() ?? $this->conversation();

        $this->withHeader('X-User-Id', self::USER)
            ->postJson('/api/v1/deals', [
                'conversation_id' => $conversation->id,
                'montant_fcfa' => 45000.50,
                'lieu_remise' => 'Abidjan',
            ])->assertStatus(422)->assertJsonValidationErrors('montant_fcfa');
    }

    public function test_message_systeme_refuse_en_utilisateur_mais_texte_ok(): void
    {
        $conversation = $this->conversation();

        $this->withHeader('X-User-Id', self::USER)
            ->postJson('/api/v1/messages', [
                'conversation_id' => $conversation->id, 'contenu' => 'Forge systeme', 'type' => 'systeme',
            ])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->assertSame(0, \App\Models\Message::count());

        $this->withHeader('X-User-Id', self::USER)
            ->postJson('/api/v1/messages', [
                'conversation_id' => $conversation->id, 'contenu' => 'Bonjour', 'type' => 'texte',
            ])->assertStatus(201);
    }

    public function test_payload_oversize_refuse_et_photo_normale_ok(): void
    {
        $conversation = $this->conversation();

        $this->withHeader('X-User-Id', self::USER)
            ->postJson('/api/v1/messages', [
                'conversation_id' => $conversation->id, 'contenu' => 'Photo', 'type' => 'texte',
                'payload' => ['photo' => 'data:image/jpeg;base64,'.str_repeat('A', 3200000)],
            ])->assertStatus(422)->assertJsonValidationErrors('payload');

        $this->withHeader('X-User-Id', self::USER)
            ->postJson('/api/v1/messages', [
                'conversation_id' => $conversation->id, 'contenu' => 'Photo jointe', 'type' => 'texte',
                'payload' => ['photo' => 'data:image/jpeg;base64,'.str_repeat('A', 4000), 'photo_nom' => 'p.jpg'],
            ])->assertStatus(201);
    }
}
