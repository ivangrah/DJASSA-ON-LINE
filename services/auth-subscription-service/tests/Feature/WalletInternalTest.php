<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WalletEcriture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lots 2-3 (schéma wallet gelé DBA) : ledger append-only `wallet_ecritures`,
 * débit atomique conditionnel, compensation et crédit de libération
 * idempotents. Montants échangés en centimes entiers, jamais en flottant.
 */
class WalletInternalTest extends TestCase
{
    use RefreshDatabase;

    private function user(float $solde = 1000): User
    {
        return User::create([
            'nom' => 'Wallet Test', 'email' => 'wallet-'.Str::uuid().'@example.ci',
            'password' => bcrypt('password123'), 'role' => User::ROLE_VENDEUR_PRO,
            'solde_portefeuille' => $solde,
        ]);
    }

    /** POST signé HMAC sur le corps brut réel (aucun contournement gateway). */
    private function posterSigne(string $path, array $payload)
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', "POST\n".$path."\n".$body, (string) config('services.internal.signing_key'));

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DJASSA_SIGNATURE' => $signature,
        ], $body);
    }

    private function debit(User $user, array $payload = [])
    {
        return $this->posterSigne('/internal/auth/users/'.$user->id.'/wallet/debit', $payload + [
            'montant_centimes' => 70000,
            'idempotency_key' => 'debit-'.Str::uuid(),
        ]);
    }

    private function credit(User $user, array $payload = [])
    {
        return $this->posterSigne('/internal/auth/users/'.$user->id.'/wallet/credit', $payload + [
            'montant_centimes' => 70000,
            'idempotency_key' => 'credit-'.Str::uuid(),
        ]);
    }

    public function test_debit_atomique_inscrit_une_ecriture_et_rejeu_idempotent(): void
    {
        $user = $this->user(1000);
        $payload = ['montant_centimes' => 70000, 'idempotency_key' => 'debit-payout-1', 'transaction_ref' => (string) Str::uuid(), 'source_type' => 'reversement', 'source_id' => (string) Str::uuid()];

        $this->debit($user, $payload)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('solde_portefeuille', '300.00');

        $this->assertSame('300.00', (string) $user->fresh()->solde_portefeuille);
        $ecriture = WalletEcriture::firstOrFail();
        $this->assertSame('debit', $ecriture->sens);
        $this->assertSame('debit-payout-1', $ecriture->idempotency_key);
        $this->assertSame('700.00', (string) $ecriture->montant);
        $this->assertSame('300.00', (string) $ecriture->solde_apres);
        $this->assertNotNull($ecriture->created_at);

        // Rejeu de la même clé : aucun second débit.
        $this->debit($user, $payload)->assertOk()->assertJsonPath('idempotent', true);

        $this->assertSame('300.00', (string) $user->fresh()->solde_portefeuille);
        $this->assertSame(1, WalletEcriture::count());
    }

    public function test_debit_superieur_au_solde_est_refuse_sans_ecriture(): void
    {
        $user = $this->user(300);

        $this->debit($user, ['montant_centimes' => 70000, 'idempotency_key' => 'debit-trop'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Solde wallet insuffisant.');

        $this->assertSame('300.00', (string) $user->fresh()->solde_portefeuille);
        $this->assertSame(0, WalletEcriture::count());

        // Aucune écriture « demande » : la même clé reste utilisable après recrédit.
        $this->credit($user, ['montant_centimes' => 100000, 'idempotency_key' => 'credit-renflouement'])->assertOk();
        $this->debit($user, ['montant_centimes' => 70000, 'idempotency_key' => 'debit-trop'])->assertOk();
        $this->assertSame('600.00', (string) $user->fresh()->solde_portefeuille);
    }

    public function test_deux_debits_concurrents_ne_depensent_jamais_le_meme_solde(): void
    {
        $user = $this->user(1000);

        $this->debit($user, ['montant_centimes' => 70000, 'idempotency_key' => 'debit-a'])->assertOk();
        $this->debit($user, ['montant_centimes' => 70000, 'idempotency_key' => 'debit-b'])->assertStatus(422);

        $this->assertSame('300.00', (string) $user->fresh()->solde_portefeuille);
        $this->assertSame(1, WalletEcriture::count());
    }

    public function test_compensation_rejouee_ne_recredite_quune_fois(): void
    {
        $user = $this->user(300);
        $payload = ['montant_centimes' => 70000, 'idempotency_key' => 'compensation-1', 'nature' => 'compensation'];

        $this->credit($user, $payload)->assertOk()->assertJsonPath('idempotent', false);
        $this->credit($user, $payload)->assertOk()->assertJsonPath('idempotent', true);

        $this->assertSame('1000.00', (string) $user->fresh()->solde_portefeuille);
        $ecriture = WalletEcriture::firstOrFail();
        $this->assertSame('compensation', $ecriture->sens);
        $this->assertSame('compensation-1', $ecriture->cle_compensation);
        $this->assertSame(1, WalletEcriture::count());
    }

    public function test_credit_liberation_idempotent_par_cle(): void
    {
        $user = $this->user(0);
        $payload = ['montant_centimes' => 2000000, 'idempotency_key' => 'escrow-release-tx-1:vendeur', 'nature' => 'credit'];

        $this->credit($user, $payload)->assertOk();
        $this->credit($user, $payload)->assertOk()->assertJsonPath('idempotent', true);

        $this->assertSame('20000.00', (string) $user->fresh()->solde_portefeuille);
        $this->assertSame('credit', WalletEcriture::firstOrFail()->sens);
        $this->assertSame(1, WalletEcriture::count());
    }

    public function test_debit_exige_cle_et_montant_positif(): void
    {
        $user = $this->user(1000);

        $this->debit($user, ['montant_centimes' => 100, 'idempotency_key' => null])->assertStatus(422);
        $this->debit($user, ['montant_centimes' => 0, 'idempotency_key' => 'debit-zero'])->assertStatus(422);
        $this->debit($user, ['montant_centimes' => '700.00', 'idempotency_key' => 'debit-flottant'])->assertStatus(422);

        $this->assertSame('1000.00', (string) $user->fresh()->solde_portefeuille);
        $this->assertSame(0, WalletEcriture::count());
    }

    public function test_appel_signe_passe_et_appel_non_autorise_est_refuse(): void
    {
        $user = $this->user(1000);
        $body = ['montant_centimes' => 10000, 'idempotency_key' => 'debit-signe-1'];
        $path = '/internal/auth/users/'.$user->id.'/wallet/debit';
        $raw = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', "POST\n".$path."\n".$raw, (string) config('services.internal.signing_key'));

        $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DJASSA_SIGNATURE' => $signature,
        ], $raw)->assertOk();

        // Sans signature, même avec le contournement historique → 401.
        $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_GATEWAY_INTERNAL' => '1',
        ], $raw)->assertStatus(401);

        // Signature calculée sur un corps vide ou '[]' alors que le payload
        // réel est envoyé → 401 (la signature couvre le corps réel seul).
        foreach (['', '[]'] as $corpsSigne) {
            $sigVide = hash_hmac('sha256', "POST\n".$path."\n".$corpsSigne, (string) config('services.internal.signing_key'));
            $this->call('POST', $path, [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_DJASSA_SIGNATURE' => $sigVide,
            ], $raw)->assertStatus(401);
        }

        $this->assertSame('900.00', (string) $user->fresh()->solde_portefeuille);
        $this->assertSame(1, WalletEcriture::count());
    }

    public function test_credit_exige_cle_idempotence_et_montant_strictement_positif(): void
    {
        $user = $this->user(1000);

        // Même contrat que le débit : clé obligatoire, montant entier > 0.
        $this->credit($user, ['montant_centimes' => 10000, 'idempotency_key' => null])->assertStatus(422);
        $this->posterSigne('/internal/auth/users/'.$user->id.'/wallet/credit', ['montant_centimes' => 10000])
            ->assertStatus(422);
        $this->credit($user, ['montant_centimes' => 0, 'idempotency_key' => 'credit-zero'])->assertStatus(422);
        $this->credit($user, ['montant_centimes' => '700.00', 'idempotency_key' => 'credit-flottant'])->assertStatus(422);

        $this->assertSame('1000.00', (string) $user->fresh()->solde_portefeuille);
        $this->assertSame(0, WalletEcriture::count());
    }

    public function test_credit_sur_utilisateur_absent_renvoie_404(): void
    {
        $absent = (string) Str::uuid();

        $this->posterSigne('/internal/auth/users/'.$absent.'/wallet/credit', [
            'montant_centimes' => 10000, 'idempotency_key' => 'credit-absent-1',
        ])->assertStatus(404)->assertJsonPath('message', 'Utilisateur introuvable.');

        $this->assertSame(0, WalletEcriture::count());
    }
}
