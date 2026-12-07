<?php
namespace Tests\Feature;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class InternalApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_appel_sans_signature_est_refuse(): void
    {
        $this->postJson('/internal/chat/notifications',['user_id'=>self::USER,'type'=>'x','titre'=>'y'])->assertStatus(401);
    }

    public function test_signature_sur_corps_vide_ou_variante_rejetee_sur_payload_reel(): void
    {
        $path='/internal/chat/notifications';
        $payload=['user_id'=>self::USER,'type'=>'systeme','titre'=>'Test','canal'=>'in_app'];
        foreach(['','[]','{}'] as $forgedBody){
            $signature=hash_hmac('sha256',"POST\n{$path}\n{$forgedBody}",'test-internal-key');
            $this->withHeaders(['X-Djassa-Signature'=>$signature])
                ->postJson($path,$payload)->assertStatus(401);
            $this->assertSame(0,Notification::count());
        }
    }

    public function test_creation_notification_signee(): void
    {
        $path='/internal/chat/notifications';
        $payload=['user_id'=>self::USER,'type'=>'systeme','titre'=>'Test','canal'=>'in_app'];
        $this->withHeaders($this->signed('POST',$path,$payload))->postJson($path,$payload)
            ->assertStatus(201)->assertJsonPath('titre','Test');
        $this->assertSame(1,Notification::count());
    }
}
