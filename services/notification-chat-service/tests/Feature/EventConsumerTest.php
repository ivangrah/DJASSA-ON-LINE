<?php
namespace Tests\Feature;
use App\Console\Commands\ConsumeChatEvents;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class EventConsumerTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_succeeded_cree_notification_et_job_sans_pin(): void
    {
        app(ConsumeChatEvents::class)->handleEvent('payment.succeeded', [
            'user_id'=>self::USER,'reference'=>'DJASSA-PRO-E2E','pin'=>'1234','email'=>'acheteur@example.ci',
        ]);
        $this->assertSame(1, Notification::count());
        $this->assertCount(1, $this->queue->jobs);
        $this->assertSame('brevo.send',$this->queue->jobs[0]['type']);
        $this->assertArrayNotHasKey('pin',$this->queue->jobs[0]['payload']);
        $this->assertStringNotContainsString('1234', json_encode($this->queue->jobs));
    }

    public function test_evenement_inconnu_sans_effet(): void
    {
        app(ConsumeChatEvents::class)->handleEvent('unknown.event', ['user_id'=>self::USER]);
        $this->assertSame(0, Notification::count());
        $this->assertSame([], $this->queue->jobs);
    }

    public function test_idempotence_par_reference(): void
    {
        $cmd=app(ConsumeChatEvents::class);
        $payload=['user_id'=>self::USER,'reference'=>'DJASSA-PRO-IDEMP'];
        $cmd->handleEvent('payment.succeeded',$payload);
        $cmd->handleEvent('payment.succeeded',$payload);
        $this->assertSame(1, Notification::count());
    }

    public function test_cash_rendezvous_proposed_cree_notification_in_app_pour_le_vendeur(): void
    {
        $cmd=app(ConsumeChatEvents::class);
        $reference='cash-rdv:01a2606f-0000-4000-8000-000000000001:1700000000';
        $payload=[
            'transaction_id'=>'01a2606f-0000-4000-8000-000000000001',
            'user_id'=>self::OTHER,'acheteur_id'=>self::USER,'vendeur_id'=>self::OTHER,
            'point_rendez_vous'=>'Marché de Cocody','rendez_vous_at'=>'2026-12-11T10:00:00+00:00',
            'reference'=>$reference,
        ];
        $cmd->handleEvent('escrow.cash_rendezvous_proposed',$payload);
        $cmd->handleEvent('escrow.cash_rendezvous_proposed',$payload);

        $this->assertSame(1, Notification::count());
        $notification=Notification::firstOrFail();
        $this->assertSame(self::OTHER,$notification->user_id);
        // Type = nom complet de l'événement (31 car., colonne élargie par la migration DBA).
        $this->assertSame('escrow.cash_rendezvous_proposed',$notification->type);
        $this->assertSame('Rendez-vous en espèces proposé',$notification->titre);
        $this->assertSame('Un acheteur vous propose un rendez-vous en espèces. Ouvrez vos messages pour l’accepter.',$notification->corps);
        $this->assertSame('in_app',$notification->canal);
        $this->assertSame($reference,$notification->source_reference);
    }

    public function test_cash_rendezvous_accepted_cree_notification_in_app_pour_l_acheteur(): void
    {
        $cmd=app(ConsumeChatEvents::class);
        $reference='cash-rdv-ok:01a2606f-0000-4000-8000-000000000001';
        $payload=[
            'transaction_id'=>'01a2606f-0000-4000-8000-000000000001',
            'user_id'=>self::USER,'acheteur_id'=>self::USER,'vendeur_id'=>self::OTHER,
            'point_rendez_vous'=>'Marché de Cocody','rendez_vous_at'=>'2026-12-11T10:00:00+00:00',
            'reference'=>$reference,
        ];
        $cmd->handleEvent('escrow.cash_rendezvous_accepted',$payload);
        $cmd->handleEvent('escrow.cash_rendezvous_accepted',$payload);

        $this->assertSame(1, Notification::count());
        $notification=Notification::firstOrFail();
        $this->assertSame(self::USER,$notification->user_id);
        // Type = nom complet de l'événement (31 car., colonne élargie par la migration DBA).
        $this->assertSame('escrow.cash_rendezvous_accepted',$notification->type);
        $this->assertSame('Rendez-vous en espèces accepté',$notification->titre);
        $this->assertSame('Le vendeur a accepté votre rendez-vous. Confirmez la remise après le paiement en espèces sur place.',$notification->corps);
        $this->assertSame('in_app',$notification->canal);
        $this->assertSame($reference,$notification->source_reference);
    }

    public function test_cash_rendezvous_refused_cree_deux_notifications_puis_deduplique(): void
    {
        $cmd=app(ConsumeChatEvents::class);
        $base=[
            'transaction_id'=>'01a2606f-0000-4000-8000-000000000001',
            'user_id'=>self::USER,'acheteur_id'=>self::USER,'vendeur_id'=>self::OTHER,
            'point_rendez_vous'=>'Marché de Cocody','rendez_vous_at'=>'2026-12-11T10:00:00+00:00',
            'motif'=>'Trop loin pour moi.',
        ];
        $cmd->handleEvent('escrow.cash_rendezvous_refused',array_merge($base,['reference'=>'cash-rdv-ko:01a2606f-0000-4000-8000-000000000001:1700000000']));
        // Second refus (après reproposition) : référence distincte ⇒ seconde notification.
        $cmd->handleEvent('escrow.cash_rendezvous_refused',array_merge($base,['reference'=>'cash-rdv-ko:01a2606f-0000-4000-8000-000000000001:1700003600']));
        // Rejeu de la première référence : dédupliqué, aucune troisième notification.
        $cmd->handleEvent('escrow.cash_rendezvous_refused',array_merge($base,['reference'=>'cash-rdv-ko:01a2606f-0000-4000-8000-000000000001:1700000000']));

        $this->assertSame(2, Notification::count());
        $this->assertCount(2, $this->queue->jobs);
        $notifications=Notification::orderBy('created_at')->orderBy('id')->get();
        foreach($notifications as $notification){
            $this->assertSame(self::USER,$notification->user_id);
            // Type = nom complet de l'événement (34 car., colonne varchar 64).
            $this->assertSame('escrow.cash_rendezvous_refused',$notification->type);
            $this->assertSame('Rendez-vous en espèces refusé',$notification->titre);
            $this->assertSame('Le vendeur a refusé votre rendez-vous. Ouvrez vos messages pour proposer un nouveau lieu et une nouvelle date.',$notification->corps);
            $this->assertSame('in_app',$notification->canal);
        }
        $this->assertSame(
            ['cash-rdv-ko:01a2606f-0000-4000-8000-000000000001:1700000000','cash-rdv-ko:01a2606f-0000-4000-8000-000000000001:1700003600'],
            $notifications->pluck('source_reference')->all()
        );
    }
}
