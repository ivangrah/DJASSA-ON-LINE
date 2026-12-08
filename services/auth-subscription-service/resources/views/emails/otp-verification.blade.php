@extends('emails.layout')

@section('titre', 'Djassa Online : vérifiez votre adresse e-mail')

@section('contenu')
    <p style="margin:0 0 16px;">Bonjour,</p>
    <p style="margin:0 0 16px;">Voici votre code de vérification d’adresse e-mail :</p>
    <p style="margin:0 0 24px;text-align:center;">
        <span style="display:inline-block;padding:14px 20px;background-color:#F6F6F6;border-radius:8px;font-family:'Courier New',Courier,monospace;font-size:34px;font-weight:bold;letter-spacing:6px;color:#121212;">{{ $code }}</span>
    </p>
    <p style="margin:0 0 16px;">Ce code expire dans <strong>{{ (int) config('brevo.otp.ttl_minutes', 10) }} minutes</strong>.</p>
    <p style="margin:0;color:#555555;font-size:14px;">Ne partagez jamais ce code avec personne. Si vous n’êtes pas à l’origine de cette demande, ignorez cet e-mail.</p>
@endsection
