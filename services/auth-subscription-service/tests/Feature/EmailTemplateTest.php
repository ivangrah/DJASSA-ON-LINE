<?php

namespace Tests\Feature;

use App\Jobs\SendEmailOtp;
use App\Jobs\SendPasswordResetEmail;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Template e-mail partagé (charte Djassa) et rendu des deux e-mails transactionnels. */
class EmailTemplateTest extends TestCase
{
    public function test_template_reinitialisation_affiche_le_code_sans_lien(): void
    {
        $html = view('emails.password-reset', ['code' => '123456'])->render();

        $this->assertStringContainsString('123456', $html);
        $this->assertStringContainsString('15 minutes', $html);
        $this->assertStringContainsString('Ne partagez jamais ce code', $html);
        $this->assertStringContainsString('#780000', $html);
        $this->assertStringContainsString('Djassa Online', $html);
        // Plus aucun lien de réinitialisation dans l'e-mail.
        $this->assertStringNotContainsString('reset-password?', $html);
    }

    public function test_template_otp_verification_affiche_le_code(): void
    {
        $html = view('emails.otp-verification', ['code' => '654321'])->render();

        $this->assertStringContainsString('654321', $html);
        $this->assertStringContainsString('10 minutes', $html);
        $this->assertStringContainsString('#780000', $html);
    }

    public function test_donnees_dynamiques_echappees(): void
    {
        $html = view('emails.password-reset', ['code' => '<script>alert(1)</script>'])->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_jobs_envoient_html_et_texte_avec_le_code(): void
    {
        config(['brevo.api_key' => 'test-key']);
        Http::fake(['api.brevo.com/*' => Http::response([], 201)]);

        (new SendPasswordResetEmail('destinataire@example.ci', '123456'))->handle();
        Http::assertSent(fn ($request) => $request->data()['subject'] === 'Djassa Online : votre code de réinitialisation'
            && str_contains($request->data()['htmlContent'], '123456')
            && str_contains($request->data()['textContent'], '123456')
            && ! str_contains($request->data()['htmlContent'], 'reset-password?'));

        (new SendEmailOtp('destinataire@example.ci', '654321'))->handle();
        Http::assertSent(fn ($request) => str_contains($request->data()['htmlContent'], '654321')
            && str_contains($request->data()['textContent'], '654321'));
    }
}
