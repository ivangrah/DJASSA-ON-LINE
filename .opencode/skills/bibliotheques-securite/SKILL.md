---
name: bibliotheques-securite
description: Bibliothèques et outils de sécurité standard à préférer au code maison, par écosystème (PHP/Laravel, JavaScript/Node, Python, Java) : crypto et hachage, auth/IAM, protections web OWASP, audit de dépendances. Se charge dès qu'il faut choisir une lib pour hacher, signer, vérifier un token, assainir une entrée, poser une CSP ou auditer des dépendances, et pour rappeler les règles Argon2id/bcrypt, TLS et validation serveur.
---

# Bibliothèques de sécurité

## Nom

`bibliotheques-securite` — ne pas réinventer la crypto, l'auth ou l'assainissement : utiliser les bibliothèques standard de l'écosystème, éprouvées et maintenues.

## Catégorie

Connaissance sécurité applicative / choix de dépendances.

## Description

Règle de base : une primitive de sécurité écrite à la main est une vulnérabilité.
On choisit une bibliothèque standard selon la plateforme, on la garde à jour, et
on laisse les algorithmes aux spécialistes.

## Crypto et hachage

- **Bas niveau** : libsodium (préféré) ou OpenSSL.
- **Python** : `cryptography`, `argon2-cffi` (mots de passe), `passlib`.
- **Node/JS** : `node:crypto`, `argon2`, `bcrypt`.
- **Java** : Google Tink, Bouncy Castle.
- **PHP/Laravel** : `ext-sodium`, `password_hash` / `Hash::make` (bcrypt par défaut).

## Authentification et IAM

- **Node/JS** : Passport.js, Auth.js, `jose` (JWT/JWE).
- **Python** : Authlib, PyJWT ; auth native Django / FastAPI.
- **Java** : Spring Security.
- **Plateformes clés en main** : Keycloak, SDK Auth0 / Firebase.

## Protection web OWASP

- **En-têtes/CSP** : Helmet (Node), django-csp.
- **Assainissement HTML** : DOMPurify (JS), Bleach (Python).
- **Validation d'entrées** : Zod, Joi (JS) ; Pydantic (Python).

## Audit et DevSecOps

- **Analyse dynamique/statique** : Bandit (Python), Semgrep.
- **Dépendances** : OWASP Dependency-Check, `npm audit`, `pip-audit`.

## Bonnes pratiques

- Hachage de mots de passe : **Argon2id** en priorité ; sinon bcrypt **lent et salé**
  (jamais MD5/SHA1 seul).
- **TLS systématique** pour tout échange, interne comme externe.
- **Valider toutes les entrées côté serveur**, même si le frontend valide déjà : le
  frontend est contournable.
- Ne jamais stocker token/secret dans un format lisible par un script non fiable
  (préférer cookie HttpOnly aux tokens en localStorage quand c'est possible).

## Formulaires (champs et limites)

Le navigateur n'est jamais une frontière de sécurité : un radio, un select ou un
`<input type="number" min max>` se modifie en deux clics dans l'inspecteur ou par
requête directe.

- **Validation de schéma côté serveur** : Zod/Valibot (JS), Pydantic/Django Forms
  (Python), Laravel Validation/Respect\Validation (PHP). Type, longueur min/max,
  format.
- **Texte libre affiché** : assainir avant rendu — DOMPurify (client),
  Bleach/nh3/HTML Purifier (serveur). L'échappement de sortie reste la règle.
- **Radio / select** : allowlist serveur de l'énumération exacte
  (`z.enum([...])`, `Literal[...]`, `Rule::in(...)`) ; une valeur hors liste est
  rejetée même si l'UI ne la propose pas.
- **Compteurs** : entier borné côté serveur (`min`, `max`), jamais l'attribut HTML
  seul ; un négatif non contrôlé peut créditer un panier au lieu de le débiter.
- **Abus / bots** : rate limiting (RateLimiter Laravel, express-rate-limit,
  SlowAPI, django-axes) + anti-bot (Cloudflare Turnstile, reCAPTCHA) sur les
  actions répétables (vote, like, inscription).

## Application Djassa

- Séquestre/PIN/webhooks : `security-escrow-audit` reste obligatoire, ce skill ne
  le remplace pas.
- PHP/Laravel : `password_hash`/`Hash::make`, `Crypt`, `ext-sodium` ; React : Zod,
  DOMPurify, CSP déjà posée en meta.
- Toute nouvelle dépendance de sécurité : vérifier qu'elle est maintenue, épinglée
  et auditée (`composer audit`, `npm audit`).

## Conditions d'activation

- Choix ou revue d'une bibliothèque de crypto, auth, validation, assainissement.
- Écriture de code qui hache, signe, vérifie un token ou filtre une entrée HTML.
- Audit de dépendances ou revue OWASP.

## Restrictions

- Jamais d'algorithme maison pour hacher, chiffrer ou signer.
- Jamais MD5/SHA1 pour un mot de passe, jamais de secret en clair ou en log.
- Ne remplace pas les skills séquestre/PIN/webhooks propres au projet.

## Méthode de vérification

- [ ] La bibliothèque choisie est standard, maintenue et déjà utilisée dans le dépôt si possible.
- [ ] Les mots de passe utilisent Argon2id ou bcrypt lent+salé, jamais un hash faible.
- [ ] Toute entrée est validée côté serveur avant usage.
- [ ] Les dépendances ajoutées passent `composer audit` / `npm audit`.
