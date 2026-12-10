# Checklist pré-production Djassa — actions hors dépôt restantes

- **Date :** 2026-12-10
- **Statut global initial : NON PRÊT** — tant que chaque case n'est pas cochée avec sa preuve datée, aucun déploiement de production.
- **Aucune valeur secrète dans ce document** : noms de variables et commandes seulement ; les valeurs se renseignent sur le serveur, jamais dans le dépôt.
- **Périmètre :** actions hors dépôt uniquement (serveur, consoles tierces, DNS, CI). La procédure détaillée reste dans les runbooks, cités par section sans duplication : `ops/RUNBOOK-deploiement.md` et `ops/RUNBOOK-security.md`.
- **Référence dépôt (instantané du 2026-12-10) :** branche `feat/security-gateway-triage`, HEAD `faac5bb` ; statut de vérification : document rédigé sur les runbooks relus à cette date, actions non encore exécutées.

## Mode d'emploi

- Cocher une case seulement après avoir obtenu la preuve attendue, et conserver cette preuve datée (sortie de commande, capture du dashboard ou lien du run CI) hors dépôt.
- Un item vaut « fait » uniquement si son action, sa commande ou son lien de référence et sa preuve attendue sont tous satisfaits ; sinon laisser la case décochée.
- Toute divergence avec un runbook fait foi dans le runbook : corriger la checklist plutôt que de contourner la procédure.

| Section | Thème | Statut initial |
|---|---|---|
| 1 | Serveur | Non fait |
| 2 | Cloudflare | Non fait |
| 3 | GeniusPay (dashboard marchand) | Non fait |
| 4 | Brevo | Non fait |
| 5 | Triage | Non fait |
| 6 | Données | Non fait |
| 7 | CI | Non fait |

## 1. Serveur

- [ ] Créer les dossiers de journaux des 5 services en root via le script du dépôt : `sudo ops/prepare-log-dirs.sh` (référence : `ops/prepare-log-dirs.sh`, voir aussi `ops/RUNBOOK-deploiement.md` §1 « Prérequis serveur »). Preuve attendue : la sortie `ls -ld` du script montre les 5 dossiers `/var/log/djassa/<service>` en `10001:djassa-logs`, mode `2750`.
- [ ] Renseigner sur le serveur, dans l'environnement de déploiement, les 33 noms de variables requises en fail-closed (référence : `ops/RUNBOOK-deploiement.md` §1 « Prérequis serveur » et §2 « Valider avant de déployer ») : `POSTGRES_PASSWORD` ; `DJASSA_DB_PASSWORD_AUTH`, `DJASSA_DB_PASSWORD_CATALOG`, `DJASSA_DB_PASSWORD_TROC`, `DJASSA_DB_PASSWORD_ESCROW`, `DJASSA_DB_PASSWORD_CHAT` ; `DJASSA_AUTH_APP_KEY`, `DJASSA_CATALOG_APP_KEY`, `DJASSA_TROC_APP_KEY`, `DJASSA_ESCROW_APP_KEY`, `DJASSA_NOTIFICATION_APP_KEY` ; `APP_URL`, `FRONTEND_URL` ; `DJASSA_INTERNAL_SIGNING_KEY` ; `DJASSA_GATEWAY_VALIDATE_SECRET`, `DJASSA_GATEWAY_IDENTITY_SIGNING_PRIVATE_KEY`, `DJASSA_GATEWAY_IDENTITY_VERIFY_PUBLIC_KEY` ; `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` ; `AUTH_JWT_SECRET`, `OTP_PEPPER`, `PIN_PEPPER`, `SECURITY_LOG_PEPPER` ; `ADMIN_MFA_ENCRYPTION_KEY`, `ADMIN_MFA_HASH_PEPPER`, `ADMIN_AUDIT_HMAC_KEY`, `ADMIN_DASHBOARD_EMAIL` ; `GENIUSPAY_API_KEY`, `GENIUSPAY_API_SECRET`, `GENIUSPAY_WEBHOOK_SECRET` ; `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, `DJASSA_AUTH_BREVO_API_KEY`. Preuve attendue : `docker compose -f docker-compose.yml -f docker-compose.prod.yml config --quiet` sort en silence avec le code 0 sur le serveur, et échoue sans les variables (comportement fail-closed du §2).
- [ ] Terminer TLS avec un certificat valide pour le domaine de production sur la gateway ou sur le proxy amont unique qui la précède, sans publier la gateway en HTTP clair sur Internet (référence : en-tête de `docker/gateway/nginx.prod.conf` — TLS terminée par le proxy amont sur le port HTTP de la gateway, HSTS émis seulement si `$scheme` vaut `https` — et commentaire du service `api-gateway` dans `docker-compose.prod.yml`). Preuve attendue : une requête HTTPS sur le domaine de production aboutit avec un certificat valide pour ce domaine, et aucun accès HTTP clair n'est possible depuis Internet.
- [ ] Vérifier l'en-tête HSTS sur la réponse HTTPS de production (référence : `$hsts_value` dans `docker/gateway/nginx.prod.conf`, émis seulement quand la gateway voit `$scheme` à `https`). Preuve attendue : la réponse HTTPS contient `Strict-Transport-Security` avec `max-age=31536000; includeSubDomains`, émis par le terminateur TLS effectif.
- [ ] Restreindre le pare-feu hôte des ports 80/443 aux plages Cloudflare officielles re-vérifiées le jour même (référence : `ops/RUNBOOK-security.md` §7 « Re-vérifier périodiquement les plages Cloudflare » et §6 « Vérifier l'IP réelle du client via la gateway » ; liens officiels : [plages Cloudflare](https://www.cloudflare.com/ips/), [plages IPv4](https://www.cloudflare.com/ips-v4), [plages IPv6](https://www.cloudflare.com/ips-v6)). Preuve attendue : l'export daté des règles du pare-feu montre 80/443 acceptés uniquement depuis les plages officielles re-vérifiées, un accès direct non-Cloudflare est rejeté et un accès via Cloudflare aboutit.

## 2. Cloudflare

- [ ] Renseigner le token API Cloudflare et l'identifiant de zone, noms seulement (`cftoken`, `cfzone`), dans le jail local du serveur `/etc/fail2ban/jail.d/djassa-security.local`, avec un token limité à la zone concernée (référence : `ops/RUNBOOK-security.md` §4 « Activer fail2ban » et gabarit `ops/fail2ban/jail.d/djassa-security.local.example`). Preuve attendue : `sudo fail2ban-client --test` répond OK et `sudo fail2ban-client status` liste les jails actifs, sans qu'aucune valeur d'exemple ne subsiste dans le jail.
- [ ] Tester le cycle banip/unbanip de fail2ban avec une IP jetable contrôlée, jamais une IP réelle d'utilisateur (référence : `ops/RUNBOOK-security.md` §5 « Tester un bannissement avec une IP jetable », commande `sudo fail2ban-client set djassa-security-probe banip` puis `unbanip` sur la même IP). Preuve attendue : `sudo fail2ban-client status djassa-security-probe` liste l'IP jetable après le banip, puis ne la liste plus après l'unbanip.
- [ ] Vérifier côté Cloudflare que la règle de blocage apparaît pendant le test puis disparaît après l'unbanip (référence : `ops/RUNBOOK-security.md` §5 « Tester un bannissement avec une IP jetable », dashboard Security → WAF → Tools et requête API y documentée). Preuve attendue : capture ou sortie datée montrant la règle présente pendant le banip et absente après l'unbanip.

## 3. GeniusPay (dashboard marchand)

- [ ] Configurer dans le dashboard marchand l'URL webhook de production du service séquestre et le secret webhook correspondant, côté serveur dans la variable `GENIUSPAY_WEBHOOK_SECRET` (nom seulement, référence : `ops/RUNBOOK-deploiement.md` §1 « Prérequis serveur »). Preuve attendue : un événement de test du dashboard marchand est accepté par le webhook en production et les webhooks sans signature valide restent rejetés.
- [ ] Demander au support GeniusPay les chemins officiels de consultation paiement, remboursement et reversement, en s'appuyant sur la recherche menée en parallèle et sans deviner d'endpoint (référence : gabarits contenant `{reference}` dans `services/escrow-payment-service/.env.example` et `services/escrow-payment-service/README.md`, éléments « non vérifiables » tant que la documentation Marchand ne confirme pas les chemins). Preuve attendue : réponse écrite du support confirmant, pour chaque opération, chemin, méthode, authentification et format de réponse.
- [ ] Renseigner les gabarits confirmés dans les variables `GENIUSPAY_CONSULTATION_PAIEMENT`, `GENIUSPAY_CONSULTATION_REMBOURSEMENT` et `GENIUSPAY_CONSULTATION_REVERSEMENT`, à la fois dans le `.env.docker` du service escrow et dans l'environnement de production du serveur (noms seulement, référence : `services/escrow-payment-service/.env.example`). Preuve attendue : la liste des noms présents est vérifiable sans afficher les valeurs (`grep -E '^GENIUSPAY_CONSULTATION_' services/escrow-payment-service/.env.docker | cut -d= -f1` côté dépôt, équivalent côté serveur), et le service redémarre avec ces noms présents.

Texte proposé au support GeniusPay (recherche parallèle en cours : les chemins ne sont pas confirmés dans le dépôt au 2026-12-10, aucune URL ne doit être devinée) :

> Bonjour, dans le cadre de l'intégration Djassa Online sur notre compte marchand, pourriez-vous nous confirmer, pour chacune des trois opérations — paiement, remboursement, reversement — le chemin officiel de consultation d'une opération par sa référence (méthode HTTP, paramètres, mécanisme d'authentification attendu et format de réponse, notamment les codes permettant le rapprochement) ? Nous appliquons des gabarits d'URL contenant la référence de l'opération et, faute de chemin confirmé, nous classons ces consultations « non vérifiables » plutôt que de deviner un endpoint. Pourriez-vous également nous confirmer la procédure de configuration de l'URL webhook et de son secret dans le dashboard marchand ? Merci d'avance.

## 4. Brevo

- [ ] Authentifier le domaine d'expéditeur dans Brevo et publier au DNS les enregistrements SPF et DKIM communiqués par Brevo pour ce domaine, tels quels et sans les inventer ni les recopier dans le dépôt (référence : variables d'expédition `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, `DJASSA_AUTH_BREVO_API_KEY` en `ops/RUNBOOK-deploiement.md` §1 « Prérequis serveur »). Preuve attendue : Brevo affiche le domaine comme authentifié, et un message de test part depuis le domaine expéditeur sans échec d'authentification.

## 5. Triage

- [ ] Installer d'abord le cron du triage en mode sans IA (`--no-ai`, règles déterministes seules) à partir de `ops/security-triage/crontab.example` et le laisser tourner quelques jours avant toute activation IA (référence : `ops/RUNBOOK-deploiement.md` §8 « Triage et fail2ban : renvoi au RUNBOOK sécurité » et `ops/security-triage/README.md`). Preuve attendue : `crontab -l` sur le serveur contient le triage avec `--no-ai`, et les journaux du triage sur la période montrent des alertes déterministes relues sans erreur de configuration.
- [ ] Après cette période de validation, renseigner hors dépôt, dans le fichier d'environnement du triage chargé par le cron, les variables `ANTHROPIC_API_KEY`, `SECURITY_TRIAGE_MODEL`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` et `SECURITY_LOG_PEPPER` (noms seulement, référence : `ops/RUNBOOK-security.md` §8 « Valeurs à renseigner sur le serveur » et `ops/security-triage/crontab.example`). Preuve attendue : une alerte de test du triage activé arrive sur la destination Telegram configurée, et aucune valeur n'apparaît dans les journaux ni dans le dépôt.
- [ ] Monter le journal d'accès de la gateway pour le triage : créer le dossier hôte de la gateway prévu au §1 du runbook de déploiement, vérifier le montage `DJASSA_GATEWAY_LOG_DIR` du compose de production et pointer `SECURITY_TRIAGE_GATEWAY_ACCESS_LOG` sur le fichier `security-access.log` de la gateway (référence : `ops/RUNBOOK-deploiement.md` §1 « Prérequis serveur » et §6 « Rotation du journal sécurité gateway », `ops/RUNBOOK-security.md` §8). Preuve attendue : le fichier `security-access.log` de la gateway existe sur l'hôte, est lu par le triage, et le journal du triage ne signale plus la règle de fraîcheur désactivée.

## 6. Données

- [ ] Exécuter un drill de restauration prouvé : restaurer un dump récent dans une base scratch (jamais une base existante), comparer les comptages, puis supprimer la base de test (référence : `database/backups/README.md`, sections « Restauration d'un dump » et drill automatisé `database/scripts/backup_restore_test.sh`). Preuve attendue : le drill daté se termine en PASS avec les comptages comparés, et la base scratch est supprimée.
- [ ] Mettre en place une copie hors site chiffrée des dumps, après décision sur le stockage externe et sur la clé de chiffrement conservée hors dépôt (référence : `database/backups/README.md`, section « Ce qui reste à faire » — copie hors site chiffrée non couverte aujourd'hui). Preuve attendue : une copie chiffrée datée existe hors du serveur, est récupérable, et son intégrité est vérifiée après transfert.
- [ ] Décider et mettre en place le PITR (archivage WAL avec stockage externe, ou outil équivalent du type pgBackRest/WAL-G) pour ramener le RPO à quelques minutes (référence : `database/backups/README.md`, section « Ce qui reste à faire » — PITR non couvert aujourd'hui, `archive_mode` encore désactivé). Preuve attendue : une restauration à un instant précis désigné dans le passé réussit sur une base scratch et est datée dans la preuve du drill.

## 7. CI

- [ ] Vérifier le premier passage GitHub Actions de la branche, en particulier le job « Build images prod (sans push) » et son étape de build de l'image PHP-FPM de production (référence : `.github/workflows/ci.yml`, job `build-images`, étape « Build PHP-FPM de production et vérifie php-fpm dans l'image »). Preuve attendue : le run CI de la branche est vert sur ce job, ou tout passage rouge est corrigé et re-vérifié vert avant tout déploiement.
