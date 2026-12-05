<?php
namespace Tests\Feature;
use App\Console\Commands\ConsumeAuthEvents;
use App\Models\Abonnement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class EventConsumerTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_succeeded_active_le_pro(): void
    {
        $user = User::create([
            'nom' => 'Event Test', 'email' => 'event@example.ci', 'password' => bcrypt('password123'),
            'role' => User::ROLE_PARTICULIER, 'plan_abonnement' => User::PLAN_GRATUIT,
        ]);
        $abo = Abonnement::create([
            'utilisateur_id' => $user->id, 'formule' => Abonnement::FORMULE_PRO,
            'montant_fcfa' => Abonnement::PRIX_PRO, 'statut' => Abonnement::STATUT_PENDING,
            'reference' => 'DJASSA-PRO-EVENT',
        ]);

        app(ConsumeAuthEvents::class)->handleEvent('payment.succeeded', [
            'type' => 'abonnement', 'reference' => $abo->reference,
        ]);

        $this->assertSame(Abonnement::STATUT_ACTIVE, $abo->fresh()->statut);
        $this->assertSame(User::ROLE_VENDEUR_PRO, $user->fresh()->role);
    }

    public function test_payment_succeeded_ne_promeut_pas_un_livreur_en_vendeur_pro(): void
    {
        $user = User::create([
            'nom' => 'Livreur Event', 'email' => 'livreur-event@example.ci', 'password' => bcrypt('password123'),
            'role' => User::ROLE_LIVREUR, 'statut' => 'actif', 'statut_livreur' => 'approved',
        ]);
        $abo = Abonnement::create([
            'utilisateur_id' => $user->id, 'formule' => Abonnement::FORMULE_PRO,
            'montant_fcfa' => Abonnement::PRIX_PRO, 'statut' => Abonnement::STATUT_PENDING,
            'reference' => 'DJASSA-PRO-EVT-LIV',
        ]);

        app(ConsumeAuthEvents::class)->handleEvent('payment.succeeded', [
            'type' => 'abonnement', 'reference' => $abo->reference,
        ]);

        $this->assertSame(Abonnement::STATUT_ACTIVE, $abo->fresh()->statut);
        $user->refresh();
        $this->assertSame(User::ROLE_LIVREUR, $user->role);
        $this->assertNull($user->plan_abonnement);
    }

    public function test_payment_succeeded_ne_modifie_pas_un_admin(): void
    {
        $admin = User::create([
            'nom' => 'Admin Event', 'email' => 'admin-event@example.ci', 'password' => bcrypt('password123'),
            'role' => User::ROLE_ADMIN, 'plan_abonnement' => User::PLAN_PRO,
        ]);
        $abo = Abonnement::create([
            'utilisateur_id' => $admin->id, 'formule' => Abonnement::FORMULE_PRO,
            'montant_fcfa' => Abonnement::PRIX_PRO, 'statut' => Abonnement::STATUT_PENDING,
            'reference' => 'DJASSA-PRO-EVT-ADM',
        ]);

        app(ConsumeAuthEvents::class)->handleEvent('payment.succeeded', [
            'type' => 'abonnement', 'reference' => $abo->reference,
        ]);

        $admin->refresh();
        $this->assertSame(User::ROLE_ADMIN, $admin->role);
    }
}
