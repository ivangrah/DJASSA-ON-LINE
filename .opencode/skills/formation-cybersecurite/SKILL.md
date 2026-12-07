---
name: Formation Cybersécurité
description: Fondamentaux défense issus de la formation cybersécurité (PDF, nov. 2026) adaptés à Djassa Online — triade CIA, ingénierie sociale/mobile money, malwares et sauvegardes 3-2-1, OWASP web, attaques réseau, auth/sessions/moindre privilège, sécurité API/données, routine DevSecOps et hygiène humaine. À charger par l'agent cybersécurité pour tout audit, revue ou checklist ; complète formation-securite (audit pré-commit séquestre/PIN/webhooks).
---

# Formation Cybersécurité — fondamentaux défensifs (Djassa)

Source : `Formation_Cybersecurite_Ivan.pdf` (support d'auto-formation, nov. 2026).
Contenu repris côté **défense uniquement** : aucun mode d'exploitation, aucune charge utile.
Complète `formation-securite` (pré-commit, PIN/webhooks) — ne s'y substitue pas.
Usage offensif : uniquement environnements possédés ou autorisation écrite explicite (labs/CTF).

## Raisonnement systématique

- Triade CIA d'abord : pour chaque menace, nommer le pilier cassé — Confidentialité,
  Intégrité, Disponibilité — puis choisir la défense qui restaure ce pilier.
- Vocabulaire imposé dans les rapports : vulnérabilité, exploit, menace, surface
  d'attaque, risque (probabilité × impact), patch. Pas de jargon non défini.
- Menace réaliste par défaut pour Djassa : scanners automatisés (failles connues,
  ports ouverts) et phishing générique/ciblé — pas l'attaquant sophistiqué. Les bases
  bien appliquées éliminent l'immense majorité du risque : les auditer avant le reste.
- Réflexe de clôture de tout audit : « qu'est-ce qui pourrait mal tourner ici, et
  qu'est-ce que ça coûterait si ça arrivait ? »

## Ingénierie sociale et phishing (risque humain n°1)

- Vecteurs à connaître : phishing e-mail, spear phishing (personnalisé),
  **smishing (SMS — faux paiement mobile money / fausse livraison)**, vishing
  (faux support/banque au téléphone), pretexting (faux audit/faux stagiaire).
- Règles à faire appliquer à l'équipe et au support Djassa :
  - vérifier expéditeur réel et domaine exact du lien ; ne jamais cliquer via un
    message suspect — toujours repasser par le canal connu (site tapé, numéro enregistré) ;
  - **jamais demander ni communiquer PIN, mot de passe ou code OTP par téléphone,
    e-mail ou SMS, même à un « support »** (cohérent avec les règles PIN du dépôt) ;
  - MFA activée sur GitHub, hébergeur, e-mail et tout accès VPS/opérateur.
- L'agent cybersécurité signale tout message/ procédure interne qui habituerait
  utilisateurs ou support à transmettre un secret ou un code.

## Malwares et résilience

- Familles à reconnaître (pour la réponse, pas pour l'attaque) : virus, ver,
  trojan, ransomware (double extorsion : exfiltration + chiffrement), spyware,
  adware/bundling, rootkit (persistance post-compromission).
- Défenses attendues sur Djassa/ops :
  - sauvegardes **3-2-1 testées** (3 copies, 2 supports, 1 hors site) — une
    sauvegarde non restaurée pour de vrai = pas une sauvegarde ; sauvegardes chiffrées ;
  - OS, antivirus et logiciels tenus à jour ; jamais de binaire reçu par e-mail ou
    téléchargé sur site non vérifié exécuté sur un poste/serveur ;
  - surface exposée minimale sur les serveurs (ports justifiés, SSH par clés,
    pas de root par mot de passe).

## Attaques applicatives web (OWASP) — contrôles Djassa

- Injection SQL : Eloquent/query builder ou requêtes préparées avec bindings
  toujours ; jamais de concaténation d'entrée utilisateur dans du SQL brut.
- XSS : React échappe par défaut — `dangerouslySetInnerHTML` interdit sauf contenu
  nettoyé (ex. DOMPurify) et justifié ; Blade `{{ }}` échappé, pas `{!! !!}` ;
  Content-Security-Policy présente et restrictive.
- CSRF : protection Laravel active sur toute route à effet de bord ; cookies
  SameSite Strict/Lax et vérification d'origine pour les API web.
- Auth défaillante / IDOR : contrôle de propriété **côté serveur** à chaque accès
  (Policies/Gates), jamais confiance au rôle venu du frontend ; routes admin
  vérifiées rôle réel, sessions/tokens expirants.
- Vue rapide à auditer à chaque lot : `APP_DEBUG=false` en prod et erreurs
  génériques ; dépendances à jour + audits (`composer audit`, `npm audit`) ;
  chiffrement des données sensibles au repos, jamais de secret en log ;
  journalisation des échecs répétés (détection en cours) ; upload validé par le
  **type réel** du fichier et stocké hors dossier public exécutable.

## Attaques réseau

- MITM : HTTPS systématique (frontend↔API et interne sensible), HSTS quand TLS
  est en place ; pas d'opération sensible (admin VPS, dashboard) sur Wi-Fi public.
- DoS/DDoS : rate limiting (`throttle`, zones gateway) sur routes sensibles,
  surveillance CPU/trafic, filtrage amont (CDN/pare-feu) avant l'origine.
- Spoofing/sniffing : chiffrement généralisé (HTTPS/SSH) rend la capture illisible ;
  SPF/DKIM/DMARC correctement configurés sur le ou les domaines d'envoi (Brevo).

## Authentification, mots de passe, sessions, moindre privilège

- Attaques connues : credential stuffing (mots de passe réutilisés testés ailleurs),
  brute force/dictionnaires → mots de passe uniques via gestionnaire, MFA partout
  où c'est possible, hachage bcrypt/argon2 (jamais clair, MD5 ou SHA1 simple),
  limitation des tentatives échouées.
- Sessions/tokens : expiration courte par inactivité ; refresh maîtrisé côté
  serveur ; **invalidation serveur à la déconnexion** (jamais seulement côté client) ;
  pas de token sensible en `localStorage` si un cookie HttpOnly est possible
  (impact XSS limité) — point d'audit récurrent côté frontend.
- Moindre privilège partout : chaque compte humain, clé API et rôle de base ne
  reçoit que les droits nécessaires à sa fonction (ex. rôles PG par service,
  pas de lecture large pour un compte applicatif en lecture).

## Sécurité API et données

- Versionner (`/api/v1/...`) ; valider **toutes** les entrées côté serveur
  (Form Requests) même si le frontend valide déjà — le frontend se contourne.
- Réponses minimales : n'exposer que les champs nécessaires (jamais hash de mot
  de passe, token interne, colonne sensible) — API Resources.
- Rate limiting par utilisateur/IP sur endpoints sensibles ; CORS restrictif
  (domaines réellement consommateurs uniquement), preflight traité sans exposer l'API.
- En transit : HTTPS + certificat renouvelé automatiquement. Au repos : chiffrer
  les données vraiment sensibles (ex. pièces d'identité, `Crypt::encrypt`).
- Secrets : jamais dans le code versionné — `.env` ignoré, variables d'environnement ;
  **clé exposée = révoquer et régénérer immédiatement** (l'historique Git la garde),
  activer secret scanning/Dependabot sur les dépôts.
- Sauvegardes chiffrées, surtout si elles contiennent des données clients.

## Routine DevSecOps (rythme Djassa)

- Code : dépendances à jour en continu ; `composer audit` + `npm audit`
  périodiques (et en CI, bloquants quand le chef l'a arbitré) ; `APP_DEBUG=false`
  vérifié en prod ; relecture obligatoire des zones auth/paiement/permissions.
- Infrastructure : OS patché régulièrement ; pare-feu n'ouvrant que les ports
  nécessaires ; SSH par clés, root distant par mot de passe désactivé ; fail2ban
  sur les accès exposés ; sauvegardes automatiques **hors du serveur** et restaurées
  pour test ; limites de ressources quand l'orchestration le permet.
- Humain/organisationnel : inventaire « qui a accès à quoi » tenu à jour, accès
  retirés dès qu'inutilisés ; utilisateurs/clients sensibilisés (ne pas partager
  les identifiants admin, signaler tout comportement suspect) ; changelog et logs
  conservés pour reconstituer un incident.

## Checklist de démarrage (ordre d'impact)

- Cette semaine : MFA GitHub/hébergeur/e-mail/VPS ; aucun `.env` dans un dépôt
  partagé ; gestionnaire de mots de passe ; `APP_DEBUG=false` en prod vérifié.
- Ce mois-ci : audits dépendances passés et corrigés ; sauvegardes testées ;
  pare-feu + fail2ban ; rôles/permissions revus au moindre privilège.
- En continu : patches, vigilance messages suspects, veille des annonces de
  sécurité des outils du stack (Laravel, React, PostgreSQL, nginx).

## Interdits

- Tout contenu ou procédure offensive contre un système réel sans autorisation
  écrite explicite du propriétaire (entraînement uniquement : OWASP Juice Shop,
  PortSwigger Academy, TryHackMe/Hack The Box, CTF — jamais un site tiers).
- Présenter une hypothèse (payload fournisseur, comportement réseau) comme un fait :
  [vérifié `fichier:ligne`] ou [hypothèse — à contrôler], comme `formation-securite`.
- Affaiblir un contrôle (MFA, throttle, HSTS/TLS, moindre privilège) pour faire
  passer un test, un déploiement ou un audit.
