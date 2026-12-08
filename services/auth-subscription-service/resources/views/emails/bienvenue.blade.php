@extends('emails.layout')

@section('titre', 'Bienvenue sur Djassa Online')

@section('contenu')
    <p style="margin:0 0 16px;">Bonjour{{ $nom !== '' ? ' '.$nom : '' }},</p>
    <p style="margin:0 0 16px;">Bienvenue sur <strong>Djassa Online</strong>, la marketplace d’occasion et de troc à Abidjan.</p>
    <p style="margin:0 0 24px;">Découvrez des articles près de chez vous, discutez avec les vendeurs et faites-vous livrer en toute confiance.</p>
    <p style="margin:0 0 24px;text-align:center;">
        <a href="{{ config('app.frontend_url') }}" style="display:inline-block;padding:12px 24px;background-color:#780000;color:#FFFFFF;border-radius:8px;text-decoration:none;font-weight:bold;">Découvrir Djassa Online</a>
    </p>
    <p style="margin:0;color:#555555;font-size:14px;">À bientôt sur Djassa Online.</p>
@endsection
