# RUNBOOK déploiement Djassa (production)

Commandes uniquement, **aucune valeur secrète dans ce fichier** : les secrets
se renseignent sur le serveur (variables d'environnement du shell de
déploiement ou fichier hors dépôt chargé par l'opérateur), jamais dans le
dépôt ni dans les journaux. Aucun déploiement sans autorisation explicite.

## 1. Prérequis serveur

- Docker avec **BuildKit/buildx** (requis pour builder l'image gateway :
  contexte nommé `frontend-src` pour le front, voir §3).
- Le subnet de production est **figé à `172.20.0.0/16`**
  (`docker-compose.prod.yml`, réseau `djassa-prod-net`) parce que les
  services font foi sur `SECURITY_TRUSTED_REQUEST_ID_SOURCES=172.20.0.0/16`.
  **Dev et prod ne doivent pas tourner simultanément sur le même hôte avec
  ce subnet** (conflit d'adressage possible) : la production se déploie sur
  un serveur dédié, avec le compose mergé seul sur la machine.
- Les **33 variables requises** sont fail-closed (`${VAR:?}` dans les
  compose) : une variable absente fait échouer `docker compose config`.
  Noms uniquement (valeurs uniquement sur le serveur) :

  ```
  POSTGRES_PASSWORD
  DJASSA_DB_PASSWORD_AUTH / DJASSA_DB_PASSWORD_CATALOG / DJASSA_DB_PASSWORD_TROC /
  DJASSA_DB_PASSWORD_ESCROW / DJASSA_DB_PASSWORD_CHAT
  APP_KEYs : DJASSA_AUTH_APP_KEY / DJASSA_CATALOG_APP_KEY / DJASSA_TROC_APP_KEY /
  DJASSA_ESCROW_APP_KEY / DJASSA_NOTIFICATION_APP_KEY
  APP_URL
  DJASSA_INTERNAL_SIGNING_KEY
  DJASSA_GATEWAY_VALIDATE_SECRET
  DJASSA_GATEWAY_IDENTITY_SIGNING_PRIVATE_KEY
  DJASSA_GATEWAY_IDENTITY_VERIFY_PUBLIC_KEY
  DJASSA_GATEWAY_IDENTITY_TOLERANCE_SECONDS (non-secret, défaut 60)
  GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET
  AUTH_JWT_SECRET / OTP_PEPPER / PIN_PEPPER / SECURITY_LOG_PEPPER
  ADMIN_MFA_ENCRYPTION_KEY / ADMIN_MFA_HASH_PEPPER / ADMIN_AUDIT_HMAC_KEY /
  ADMIN_DASHBOARD_EMAIL
  GENIUSPAY_API_KEY / GENIUSPAY_API_SECRET / GENIUSPAY_WEBHOOK_SECRET
  BREVO_API_KEY / BREVO_SENDER_EMAIL / DJASSA_AUTH_BREVO_API_KEY
  FRONTEND_URL
  ```
  (`SECURITY_LOG_PEPPER` est exigé par les 5 services web **et** les 7
  workers longs, via les ancres `x-env-*` du compose prod.)
- Dossiers de journaux hôte (le groupe `djassa-logs` donne lecture au
  triage/fail2ban ; l'UID `10001` est celui de l'utilisateur `app` des
  images PHP-FPM de production) :

  ```bash
  sudo groupadd -f djassa-logs
  for s in auth-subscription-service catalog-boutique-service escrow-payment-service \
           notification-chat-service troc-engine-service; do
    sudo mkdir -p "/var/log/djassa/$s"
    sudo chown 10001:djassa-logs "/var/log/djassa/$s"
    sudo chmod 2750 "/var/log/djassa/$s"
  done
  sudo mkdir -p /var/log/djassa/api-gateway   # ${DJASSA_GATEWAY_LOG_DIR:-/var/log/djassa/api-gateway}
  sudo chgrp djassa-logs /var/log/djassa/api-gateway
  sudo chmod 2750 /var/log/djassa/api-gateway
  ```

  Bind gateway (`/var/log/djassa/api-gateway` → `/var/log/djassa-gateway`)
  **inscriptible côté conteneur** (aucun `:ro` : nginx ouvre ses logs au
  démarrage et échouerait en lecture seule) ; la lecture seule est côté hôte —
  constaté le 2026-12-10 sur un conteneur isolé de l'image gateway : nginx
  (maître root dans le conteneur) crée le fichier en
  **`root:root`, mode `0644`** (`-rw-r--r--`). Le lecteur triage, membre de
  `djassa-logs`, traverse le répertoire hôte (`2750` : `x` pour le groupe) et
  lit le fichier (`0644` lisible par tous) sans pouvoir y écrire (pas
  propriétaire, groupe `root` ≠ `djassa-logs`, bit d'écriture réservé au
  propriétaire `root`).

## 2. Valider avant de déployer

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml config --quiet
```

Doit sortir en silence (exit 0) avec les variables du serveur présentes.
Sans elles, il doit échouer : c'est le comportement attendu (fail-closed).

## 3. Déployer (compose mergé, jamais le fichier prod seul)

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

Ne jamais déployer `docker-compose.prod.yml` seul (`-f docker-compose.prod.yml`
sans le fichier de base) : c'est un override, pas une stack complète
(déploiement = le mergé ci-dessus, rien d'autre).

Build manuel équivalent de la seule gateway (contexte racine + contexte
nommé pour le front exclu du contexte principal par le `.dockerignore`) :

```bash
docker build --build-context frontend-src=frontend/web -f docker/gateway/Dockerfile .
```

## 4. Workers longs à recréer à CHAQUE déploiement

Ces 7 services sont des processus longs (files Redis, scheduler, consommateurs
d'événements) : ils ne lisent **ni le nouveau code (baké dans l'image) ni le
nouvel environnement** tant que leur conteneur n'est pas recréé. Un simple
`restart` ne suffit pas après un changement d'image ou de variables :
recréer explicitement (le `up -d --build` global du §3 les recrée s'ils ont
changé, mais vérifier la liste ci-dessous après chaque déploiement) :

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build --force-recreate \
  auth-worker escrow-worker auth-events-worker catalogue-events-worker \
  chat-events-worker chat-notifications-worker troc-events-worker
```

1. `auth-worker` — file Redis auth (OTP Brevo, etc.)
2. `escrow-worker` — scheduler séquestre (`escrow:delais` horaire)
3. `auth-events-worker` — événements Redis auth
4. `catalogue-events-worker` — événements Redis catalogue
5. `chat-events-worker` — événements Redis chat
6. `chat-notifications-worker` — notifications chat (file dédiée)
7. `troc-events-worker` — événements Redis troc

## 5. Vérifications post-déploiement

```bash
# État et santé de toute la stack (projet djassa-prod)
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps

# Gateway : seul port publié
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec api-gateway wget -qO- http://127.0.0.1:8080/healthz

# /up des 5 services web (en prod ils sont en php-fpm, pas en HTTP direct :
# le healthcheck baké de chaque image rejoue le check FastCGI + /up Laravel)
for s in auth-subscription-service catalog-boutique-service escrow-payment-service \
         notification-chat-service troc-engine-service; do
  docker compose -f docker-compose.yml -f docker-compose.prod.yml exec "$s" /usr/local/bin/djassa-healthcheck && echo "OK $s"
done

# Smoke sécurité par service (en dev/staging, URL HTTP directe du conteneur) :
./ops/security-smoke.sh http://<IP_CONTENEUR>:8080 escrow-payment-service
# idem pour chaque service : auth-subscription-service, catalog-boutique-service,
# notification-chat-service, troc-engine-service (procédure complète :
# ops/RUNBOOK-security.md §3).
```

Attendu : `ps` sans conteneur en erreur/`unhealthy`, `/healthz` répond,
healthcheck OK pour les 5 services web, ligne `input.suspicious` visible
dans `/var/log/djassa/<service>/security-*.log` lors du smoke test.

## 6. Rotation du journal sécurité gateway (hôte)

Le fichier n'est **pas** tourné dans le conteneur (aucun logrotate baké) :
il est tourné sur l'hôte, en `copytruncate` (nginx garde le descripteur
ouvert). Rappel du modèle d'accès (constaté en §1) : le conteneur gateway
écrit dans le bind inscriptible, le fichier créé par nginx est
`root:root` en `0644`, et le triage le lit côté hôte en lecture seule
(traversée du répertoire `2750` via le groupe `djassa-logs`, lecture du
fichier `0644`, aucune écriture pour le lecteur). `copytruncate` conserve
l'inode, le propriétaire et le mode du fichier en place pendant la rotation.
Fichier `/etc/logrotate.d/djassa-gateway` :

```
/var/log/djassa/api-gateway/security-access.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    su root djassa-logs
}
```

```bash
sudo install -m 0644 /dev/stdin /etc/logrotate.d/djassa-gateway <<'EOF'
/var/log/djassa/api-gateway/security-access.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    su root djassa-logs
}
EOF
sudo logrotate --debug /etc/logrotate.d/djassa-gateway   # validation à sec, puis retrait du --debug
```

## 7. Rollback

```bash
git log --oneline -10            # repérer le SHA/tag sain précédent
git revert <SHA_DEFECTUEUX>     # préféré : conserve l'historique, pas de reset destructif
# alternative ponctuelle : git checkout <tag_ou_sha_precedent> (arbre détaché)
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

Les images compose portent des tags fixes (`djassa-php-fpm:prod`,
`djassa-nginx-gateway:prod`, …) : le rollback consiste donc à **rebuilder
l'ancien code** après revert/checkout, puis à revérifier le §5. Si le
déploiement fautif a joué une **migration**, restaurer d'abord la base
concernée selon `database/backups/README.md` (restauration dans une base
scratch, comparaison, puis bascule documentée) — ne jamais restaurer sur
une base existante sans la procédure de ce fichier. Redeployer ensuite le
code d'origine du dump restauré.

## 8. Triage et fail2ban : renvoi au RUNBOOK sécurité

L'installation complète vit dans `ops/RUNBOOK-security.md` :
activation fail2ban (§4 — copie du jail
`ops/fail2ban/jail.d/djassa-security.local.example` vers
`/etc/fail2ban/jail.d/djassa-security.local`, placeholders Cloudflare à
renseigner sur le serveur), test de bannissement avec une IP jetable (§5),
vérification de l'IP réelle (§6). Pour le triage planifié, installer
d'abord le cron **sans IA** (`--no-ai`, règles déterministes seules) à
partir de `ops/security-triage/crontab.example`, valider les alertes, puis
seulement envisager l'IA. Aucun bannissement automatique par le triage :
fail2ban seul bannit.

## 9. Sauvegardes : restauration et PITR

État actuel (voir `database/backups/README.md`, qui fait foi) : dumps
quotidiens `pg_dump --format=custom --no-owner` par le service `db-backup`
(volume `pgbackups`, rétention 7 jours par défaut), et
**`archive_mode=off` : le PITR n'est pas actif aujourd'hui**. Avec les dumps
seuls, le RPO est l'intervalle entre deux dumps (24 h par défaut) ; un retour
à un instant intermédiaire n'est pas possible. Ne pas présenter le PITR
comme déjà en place tant que l'archivage WAL ci-dessous n'est pas configuré
et testé.

### Drill de restauration de référence (sur base scratch, jamais sur la base live)

Toujours restaurer dans une base **scratch** temporaire, comparer, puis
supprimer — jamais sur une base live ou existante (détail et drill automatisé
`database/scripts/backup_restore_test.sh` : `database/backups/README.md`) :

1. Choisir un dump daté `<horodatage>` et la base `<base>` concernée, puis
   copier le dump hors du volume de sauvegarde, par exemple
   `docker cp djassa-db-backup-1:/backups/<base>_<horodatage>.dump /tmp/<base>.dump`
   puis `docker cp /tmp/<base>.dump djassa-postgres-1:/tmp/<base>.dump`.
2. Créer la base scratch :
   `docker exec djassa-postgres-1 psql -U postgres -c 'CREATE DATABASE <base>_restore_test TEMPLATE template0;'`
3. Restaurer dans la scratch uniquement :
   `docker exec djassa-postgres-1 pg_restore --exit-on-error --no-owner -U postgres -d <base>_restore_test /tmp/<base>.dump`
   (un échec de `pg_restore` arrête le drill : ne pas basculer).
4. Comparer scratch et référence (comptages et, si besoin, `md5` du contenu
   table par table), puis seulement décider d'une bascule éventuelle,
   documentée, sur la base concernée.
5. Supprimer la scratch :
   `docker exec djassa-postgres-1 psql -U postgres -c 'DROP DATABASE <base>_restore_test WITH (FORCE);'`
   et retirer la copie temporaire du dump.

### PITR : prérequis et procédure cible (à mettre en place)

Prérequis, tous à définir et à tester sur le serveur avant tout usage
(destinations et commandes avec placeholders `<...>` uniquement, jamais de
secret dans ce fichier ni dans les journaux) :

- Archivage WAL activé (`archive_mode=on`, `archive_command` vers
  `<destination_wal>`) sur un stockage durable distinct des dumps, ou outil
  dédié équivalent (par ex. pgBackRest/WAL-G) choisi par l'exploitant.
- Une **base de référence** récente : sauvegarde de base physique
  (`pg_basebackup`) antérieure à l'instant cible — un dump `pg_dump` seul ne
  suffit pas pour un rejeu WAL entre deux dumps.
- La chaîne complète de segments WAL depuis cette base de référence jusqu'à
  l'instant cible `<instant_cible>`, vérifiée avant restauration.

Étapes numérotées d'une restauration PITR (sur instance/base scratch) :

1. Choisir la base de référence `<base_de_reference>` et l'instant cible
   `<instant_cible>` ; vérifier que les WAL archivés couvrent l'intervalle.
2. Restaurer la base de référence sur l'instance scratch (jamais sur la base
   live) et préparer la récupération vers l'instant cible (fichier
   `recovery.signal`, `recovery_target_time='<instant_cible>'`,
   `recovery_target_action='promote'`).
3. Démarrer la scratch, laisser le rejeu WAL atteindre l'instant cible et
   la promotion se terminer ; en cas d'erreur, ne pas basculer.
4. Comparer la scratch restaurée à la référence attendue, documenter le
   résultat, puis supprimer la scratch si aucune bascule n'est décidée.

### Copie hors site chiffrée

Aujourd'hui les dumps vivent sur le même hôte que PostgreSQL : un sinistre
disque emporte base et sauvegardes. Mettre en place une copie hors site
**chiffrée** avant transfert, vers une destination **à définir par
l'exploitant** (`<destination_hors_site>`, dépôt externe distinct du
serveur) ; la clé de chiffrement se renseigne sur le serveur via le
gestionnaire de secrets de l'exploitant, jamais dans ce fichier, le dépôt
ni les journaux. Après copie, vérifier présence, horodatage et intégrité
du fichier copié (par ex. `pg_restore --list` sur la copie déchiffrée en
scratch) avant de considérer la copie valide.
