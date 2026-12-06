# Formation cybersécurité 2026-12-05 — agent CYBERSÉCURITÉ

Statut : formation terminée, **lecture seule sur le code applicatif** (services et gateway
non modifiés). Aucun commit, aucun push. Aucun secret/PIN/clé du dépôt envoyé en ligne :
requêtes web génériques uniquement. Délégation subagent tentée pour la recherche
supply-chain : refusée par la plateforme (profondeur max. 1, session déjà sous-agent) —
recherche donc menée directement en websearch/webfetch.

## Sources consultées

- OWASP API Security Top 10 (2023) : https://api-security.owasp.org/editions/2023/en/0x11-t10/
- OWASP ASVS (référentiel de vérification) : https://asvs.owasp.org/ — chapitres V2 Authentication et V13 API (dépôt OWASP/ASVS, v4.0)
- OWASP Webhook Security Cheat Sheet : https://cheatsheetseries.owasp.org/cheatsheets/Webhook_Security_Cheat_Sheet.html
- OWASP Secrets Management Cheat Sheet : https://cheatsheetseries.owasp.org/cheatsheets/Secrets_Management_Cheat_Sheet.html
- NIST SP 800-63B (secrets mémorisés, PIN, limitation des échecs) : https://pages.nist.gov/800-63-4/sp800-63b.html
- Sigstore (documentation officielle) : https://docs.sigstore.dev/about/overview/ — SLSA FAQ : https://slsa.dev/spec/v1.0/faq
- Semgrep : règlesets `p/security-audit` https://semgrep.dev/p/security-audit , politiques https://docs.semgrep.dev/semgrep-code/policies , CI sans plateforme cloud https://docs.semgrep.dev/semgrep-ci/running-semgrep-ci-without-semgrep-cloud-platform
- Gitleaks (scanner de secrets Git) : https://github.com/gitleaks/gitleaks
- OpenCode — format des skills : https://opencode.ai/docs/skills/

## Découvertes appliquées à Djassa

**API (OWASP API Top 10:2023 + ASVS).** Les risques directement pertinents pour Djassa :
API1 BOLA (contrôle de propriété à chaque accès par identifiant, en plus du contrôle de
rôle au gateway), API2/4/6 (authentification, consommation, flux sensibles — échecs
PIN/OTP/login limités avec `429` + `Retry-After`), API5 BFLA (rôles étanches
`particulier | vendeur_pro | admin`, fonctions admin séparées), API8 misconfiguration
(défauts dev dans compose, debug exposé), API9 inventaire (routes gateway à jour, versions
dépréciées retirées), API10 consommation d'API tierce (payload GeniusPay/Brevo traité
comme non fiable : schéma strict, taille bornée, montants `NUMERIC(12,2)`).

**Webhooks (OWASP Cheat Sheet).** Ordre imposé confirmé : corps brut → HMAC-SHA256 en
temps constant (`401` générique si absent/invalide, jamais dire pourquoi) → fraîcheur sur
timestamp authentifié si le protocole le fournit (tolérance ~5 min côté Stripe/Standard
Webhooks, horloge NTP ; une tolérance à 0 désactive le contrôle) → déduplication par ID
d'événement persistée sur toute la fenêtre de retry du fournisseur → effets idempotents.
Points retenus : ne pas supposer la livraison dans l'ordre (relire l'état courant),
`200` pour un doublon authentifié déjà traité, un secret par webhook, rotation planifiée
à double signature pendant la fenêtre, révocation immédiate si compromission, jamais de
secret ni de corps complet dans les logs, alerte sur pic d'échecs de signature.
État actuel vérifié en lecture : `WebhookController.php:51` (vérification avant
traitement), `:62-64` (fraîcheur si timestamp fourni), `:78-87` (journal d'idempotence
avant effets, `payload_hash`).

**Secrets (OWASP Cheat Sheet + audit Lot 1 du jour).** Principes : centraliser, moindre
privilège par secret, rotation au risque (immédiate si suspicion), jamais partager un
secret entre services/endpoints. Constats du jour qui les illustrent : `APP_KEY` unique
et présente dans les 5 `.env.docker` suivis (= `.env` locaux), `DJASSA_INTERNAL_SIGNING_KEY`
et `DB_PASSWORD` présents dans les gabarits, défauts `POSTGRES_PASSWORD`/signing dans
compose (lignes 13-173) alors que compose charge `.env.docker` en `env_file`. Règle
d'interprétation : un secret passé dans Git ou l'historique est compromis — on révoque/
rotatie d'abord, la réécriture d'historique est secondaire et disruptive.

**PIN/OTP (NIST SP 800-63B + ASVS V2).** Le PIN est un secret mémorisé court : la
protection principale est le hachage bcrypt + pepper serveur côté vérificateur et la
limitation stricte des échecs (par transaction ET par IP, IP hachée), avec verrouillage.
État actuel vérifié : `EscrowService.php:45-52` — pepper vide ⇒ vérification refusée,
aucun repli ; `:55-59` clé de limitation par IP hachée SHA-256.

**Supply-chain / Semgrep.** Semgrep local présent (v1.185.0 testé) avec 3 règles
(`security/semgrep/djassa-rules.yml` : secret GeniusPay en dur, PIN journalisé, SQL brut).
Scan de contrôle sur `escrow-payment-service/app` + `config` : **0 finding, exit 0** —
ce qui démontre les angles morts (ni le pepper, ni les gabarits `.env`, ni la comparaison
de signature ne sont couverts). Le registry `p/security-audit` et `p/owasp-top-ten`
existent, mais leur adoption génère des faux positifs à trier (fixtures de test, gabarits).

## Erreurs analysées → règles préventives ajoutées

1. **Repli sans pepper toléré trop longtemps dans `checkPin`.** Cause : compatibilité
   passée avant fail-closed ; un code qui « marche sans pepper » transforme une
   configuration manquante en vérification affaiblie. Règle : pepper absent/vide ⇒
   rejet toujours ; test automatisé « pepper vide → vérification refusée » vert avant
   tout GO ; mint et verify sur la même source de pepper.
2. **`.env.example` avec `DB_PASSWORD` non vide laissé passer.** Cause : traiter un
   gabarit comme inoffensif par définition, sans regarder les valeurs (même en masqué).
   Règle : audit masqué obligatoire de tout gabarit suivi avant commit (nom + présent/
   vide, égalité vs `.env` locaux et défauts compose en interne) ; sensible non vide =
   NO-GO du lot sauf vidage ou justification « dev seulement » écrite ; un gabarit chargé
   en `env_file` est un défaut réel.
3. **Hypothèses GeniusPay présentées comme des faits.** Cause : champs/en-têtes/tolérance
   affirmés de mémoire ou depuis des fixtures de test, sans distinction fait/hypothèse.
   Règle : toute affirmation fournisseur étiquetée [vérifié `fichier:ligne`] ou
   [hypothèse — doc fournisseur à contrôler] ; ordre webhook ci-dessus vérifié dans le
   code avant tout GO, tests : signature invalide → 401, rejeu → 200 sans double effet.

## Installations effectuées (périmètre cybersécurité uniquement)

- `.opencode/agents/cybersecurite.md` : section finale
  `## Apprentissages (formation 2026-12-05)` ajoutée (13 lignes de règles vérifiables).
- `.opencode/skills/formation-securite/SKILL.md` : nouveau skill défensif court
  (audit pré-commit masqué, PIN fail-closed, ordre webhook, discipline fait/hypothèse) —
  format conforme à la documentation OpenCode des skills.
- `audits/formation/cybersecurite-2026-12-05.md` : présent rapport.
- Rien d'autre : ni services, ni gateway, ni autres agents, ni config globale OpenCode.

## Propositions NON installées (arbitrage du chef)

| # | Proposition | Bénéfice | Risque / limite | Coût | Procédure exacte proposée |
|---|---|---|---|---|---|
| P1 | **Gitleaks** en pré-merge + scan d'historique | Détecte les secrets réels et anciens (y compris supprimés), là où Semgrep ne voit rien | Faux positifs sur gabarits/fixtures actuels tant qu'ils ne sont pas nettoyés ; valeurs base64 de test | Faible : 1 job CI | 1) Épingler une version précise (release officielle + checksum vérifié). 2) Config `.gitleaks.toml` : allowlist par chemin uniquement pour fixtures de test identifiées. 3) Job CI « secrets » : `gitleaks git` sur l'historique complet + détection sur le diff de PR ; merge bloqué sur finding non trié. 4) Tout vrai secret trouvé → rotation immédiate avant tout nettoyage d'historique. |
| P2 | **4 règles Semgrep locales** dans `security/semgrep/djassa-rules.yml` | Couvre les angles morts actuels : fallback littéral sur secret dans `env(...)`, `Hash::check` de PIN sans pepper, comparaison `==` de signature webhook, `DB_PASSWORD=` non vide dans gabarits (mode generic) | Faux positifs attendus sur tests/fixtures ; la règle pepper demandera une revue manuelle des résultats | Faible : 1 fichier, 1 passe de triage | 1) Ajouter les règles en sévérité WARNING d'abord. 2) Baseline : `semgrep scan --config security/semgrep/djassa-rules.yml --error .` et triage écrit des findings. 3) Ajuster/allowlist les fixtures. 4) Passage en ERROR seulement après arbitrage. |
| P3 | **Durcissement CI** (job unique « security ») | Rend P1/P2 permanents ; audit dépendances avant merge | CI rouge sur vulnérabilités transitives de dev ou faux positifs → tentation de contourner | Moyen : maintenance du job | 1) Épingler chaque action tierce par SHA de commit. 2) Jobs : semgrep (P2), gitleaks (P1), `composer audit` par service, `npm audit` frontend — échec bloquant sur sévérités critiques/hautes, exceptions datées et justifiées si acceptées. 3) Aucun secret de prod dans la CI : variables de test factices dédiées. |
| P4 | **SBOM puis signature Sigstore/cosign à la release** | Provenance vérifiable des images/artefacts distribués ; détection de substitution | Disproportionné tant que les images ne circulent pas hors de l'infra ; chaîne d'outils à maintenir | Moyen-élevé | 1) D'abord SBOM CycloneDX/SPDX généré en CI à chaque release d'image, archivé sans signature. 2) Si/quand des artefacts sont distribués à des tiers : signature keyless cosign (OIDC GitHub) en job de release + vérification au déploiement. Ne pas signer en CI de PR. |
| P5 | **Processus secrets/rotation** (sans nouvel outil) | Corrige la cause des constats Lot 1 : `APP_KEY` unique sur 5 services, défauts compose | Rotation mal préparée = interruption de service ; PER-service keys = plus de variables à provisionner | Moyen (ops) | 1) Une clé par service (`APP_KEY`, signing, webhook) générée par le futur `scripts/gen-env.sh` dans les `.env` ignorés. 2) Rotation webhook : fenêtre double signature planifiée, révocation immédiate si compromission. 3) Registre minimal des secrets (propriétaire, service, date de rotation) tenu à jour. |
| P6 | **MCP / outil externe** | — | Surface d'attaque et fuite de contexte supplémentaires ; les CLI épinglées en CI sont auditables et reproductibles | — | **Recommandation : ne rien installer.** Si un MCP est un jour proposé, évaluation préalable selon l'OWASP MCP Security Cheat Sheet (https://cheatsheetseries.owasp.org/cheatsheets/MCP_Security_Cheat_Sheet.html), lecture seule sur des chemins bornés, arbitrage explicite du chef. ZAP/pentest : uniquement sur environnement possédé/staging, après accord écrit — hors périmètre de cette formation. |

## Ce qui n'a pas pu être vérifié

- Délégation subagent de recherche refusée (profondeur max. 1) : contournée par recherche directe, aucune source manquante identifiée.
- Contenu fournisseur GeniusPay réel (doc/paylods live) : non consulté en ligne (données du dépôt interdites en requête) — les règles ci-dessus sont issues des cheat sheets OWASP génériques et du code local vérifié `fichier:ligne`.
- Couverture Semgrep des propositions P2 : non testée (règles non écrites/installées, sur arbitrage uniquement).
