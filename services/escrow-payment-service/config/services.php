<?php

return [
    'geniuspay' => [
        'api_key' => env('GENIUSPAY_API_KEY'),
        'api_secret' => env('GENIUSPAY_API_SECRET'),
        'webhook_secret' => env('GENIUSPAY_WEBHOOK_SECRET'),
        // Tolérance anti-rejeu de l'horodatage des webhooks (secondes).
        'webhook_tolerance_seconds' => (int) env('GENIUSPAY_WEBHOOK_TOLERANCE_SECONDS', 300),
        // API Marchand legacy V1 (doc fournisseur) : base + montants XOF entiers.
        'base_url' => env('GENIUSPAY_BASE_URL', 'https://geniuspay.ci/api/v1/merchant'),
        /*
         * Réconciliation : gabarits d'URL de consultation par référence
         * (`{reference}` est remplacé par la référence encodée). Défauts issus de la doc officielle :
         * env prioritaire (vide = défaut) ; sans gabarit l'élément reste
         * chemin, l'élément est « non vérifiable » plutôt que d'inventer une URL.
         * paiement / remboursement = relecture /payments/{reference} (MTX d'origine).
         */
        'consultation' => [
            'paiement' => env('GENIUSPAY_CONSULTATION_PAIEMENT') ?: '/payments/{reference}',
            // Remboursement : aucun GET refund dédié dans la doc → relecture du
            // paiement d'origine ; passer la référence MTX, jamais la TXN.
            'remboursement' => env('GENIUSPAY_CONSULTATION_REMBOURSEMENT') ?: '/payments/{reference}',
            // Reversement : GET /payouts/{reference} (doc payout officielle,
            // hôte pay.genius.ci → gabarit absolu par défaut).
            'reversement' => env('GENIUSPAY_CONSULTATION_REVERSEMENT') ?: 'https://pay.genius.ci/api/v1/merchant/payouts/{reference}',
        ],
        // Payout (doc officielle pay.genius.ci/docs/payout-api) : base propre et
        // wallet requis par l'API ; sans wallet configuré, l'appel échouera (fail-closed).
        'payout_base_url' => env('GENIUSPAY_PAYOUT_BASE_URL', 'https://pay.genius.ci/api/v1/merchant'),
        'payout_wallet_id' => env('GENIUSPAY_PAYOUT_WALLET_ID'),
    ],
    /*
     * Tarification Djassa : frais GeniusPay payés par l'acheteur et commission
     * plateforme. Toutes les valeurs sont modifiables sans redéploiement de code.
     * Montants en FCFA, taux en pourcentage.
     */
    'frais' => [
        // Frais GeniusPay : pourcentage du montant encaissé + montant fixe par transaction.
        'geniuspay_pct' => (float) env('FRAIS_GENIUSPAY_PCT', 1),
        'geniuspay_fixe' => (float) env('FRAIS_GENIUSPAY_FIXE', 100),
        // Frais opérateur (Mobile Money, carte, portefeuille) ajoutés par la passerelle.
        'operateurs' => [
            'wave' => (float) env('FRAIS_OPERATEUR_WAVE', 1.5),
            'orange' => (float) env('FRAIS_OPERATEUR_ORANGE', 3.5),
            'mtn' => (float) env('FRAIS_OPERATEUR_MTN', 3.5),
            'moov' => (float) env('FRAIS_OPERATEUR_MOOV', 3.5),
            'pawapay' => (float) env('FRAIS_OPERATEUR_PAWAPAY', 3.5),
            'pal' => (float) env('FRAIS_OPERATEUR_PAL', 3.5),
            'paystack' => (float) env('FRAIS_OPERATEUR_PAYSTACK', 3.5),
            'carte' => (float) env('FRAIS_OPERATEUR_CARTE', 5),
            'cinetpay' => (float) env('FRAIS_OPERATEUR_CINETPAY', 5),
            'paiementpro' => (float) env('FRAIS_OPERATEUR_PAIEMENTPRO', 5),
            'stripe' => (float) env('FRAIS_OPERATEUR_STRIPE', 5),
            'paypal' => (float) env('FRAIS_OPERATEUR_PAYPAL', 10),
        ],
        // Abonnements Pro (taux passerelle dédié, utilisé par le checkout interne).
        'abonnement_pct' => (float) env('FRAIS_ABONNEMENT_PCT', 6),
        // Commission plateforme : 5 % du prix, minimum 100 FCFA, uniquement pour un vendeur Pro.
        'commission_pro_pct' => (float) env('FRAIS_COMMISSION_PRO_PCT', 5),
        'commission_pro_min' => (float) env('FRAIS_COMMISSION_PRO_MIN', 100),
    ],
    /*
     * Délais du séquestre (Lot 9) : au-delà, la transaction passe en litige,
     * jamais en libération automatique. Valeurs jamais en dur dans la commande.
     */
    'escrow' => [
        'delais' => [
            'remise_heures' => (int) env('ESCROW_DELAI_REMISE_HEURES', 24),
            'confirmation_heures' => (int) env('ESCROW_DELAI_CONFIRMATION_HEURES', 24),
            'litige_heures' => (int) env('ESCROW_DELAI_LITIGE_HEURES', 48),
        ],
    ],
    'brevo' => [
        'api_key' => env('BREVO_API_KEY'),
        'sender_email' => env('BREVO_SENDER_EMAIL', 'no-reply@djassaonline.ci'),
        'sender_name' => env('BREVO_SENDER_NAME', 'Djassa Online'),
    ],
    'internal' => [
        'api_url' => env('DJASSA_INTERNAL_API_URL', 'http://api-gateway:8080/internal'),
        'signing_key' => env('DJASSA_INTERNAL_SIGNING_KEY'),
    ],
    'gateway_identity' => [
        'public_key' => env('DJASSA_GATEWAY_IDENTITY_VERIFY_PUBLIC_KEY'),
        'tolerance_seconds' => (int) env('DJASSA_GATEWAY_IDENTITY_TOLERANCE_SECONDS', 60),
    ],
    'redis' => [
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'port' => (int) env('REDIS_PORT', 6379),
        'stream' => env('REDIS_EVENTS_STREAM', 'djassa.events'),
    ],
    'security' => [
        // Pepper serveur du PIN : jamais en clair dans le code, uniquement via l'environnement.
        // Vide en développement/tests pour rester compatible avec les PIN déjà hachés.
        'pin_pepper' => env('PIN_PEPPER', ''),
        'pin_ip_attempts' => (int) env('PIN_IP_ATTEMPTS', 5),
        'pin_ip_decay_seconds' => (int) env('PIN_IP_DECAY_SECONDS', 900),
    ],
];
