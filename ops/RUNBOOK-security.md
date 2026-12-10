# RUNBOOK sécurité Djassa

Commandes et explications uniquement. **Aucune valeur secrète dans ce fichier** :
les secrets se renseignent sur le serveur, jamais dans le dépôt.

Conventions : `<service>` ∈ `auth-subscription-service`, `catalog-boutique-service`,
`escrow-payment-service`, `notification-chat-service`, `troc-engine-service` ;
les valeurs entre chevrons (`<TOKEN>`, `<ZONE_ID>`, `<IP_JETABLE>`) sont à remplacer
sur le serveur.

## 1. Créer le dossier de journaux et le groupe de lecture

```bash
sudo groupadd -f djassa-logs
for s in auth-subscription-service catalog-boutique-service escrow-payment-service \
         notification-chat-service troc-engine-service; do
  sudo mkdir -p "/var/log/djassa/$s"
  sudo chgrp djassa-logs "/var/log/djassa/$s"
  sudo chmod 2750 "/var/log/djassa/$s"
done
sudo usermod -aG djassa-logs "$USER"   # se reconnecter pour appliquer
```

`2750` : le groupe peut lire, les autres non. Les conteneurs montent
`/var/log/djassa/<service>` sur `storage/logs/security` (voir compose).

## 1bis. Préparation des dossiers de logs (serveur)

Sur le serveur, **avant le premier démarrage** des conteneurs, lancer en
root le script du dépôt (il crée le groupe `djassa-logs` seulement s'il est
absent, crée les 5 dossiers, puis réapplique propriétaire `10001:djassa-logs`
et mode `2750` ; il est idempotent et ne contient aucun `sudo` lui-même) :

```bash
sudo bash ops/prepare-log-dirs.sh   # à lancer en root sur le serveur, avant le premier démarrage
ls -ld /var/log/djassa/*
```

Vérification attendue : les 5 dossiers sont en `10001:djassa-logs`, mode
`2750` (`drwxr-s---`) — `auth-subscription-service`, `catalog-boutique-service`,
`escrow-payment-service`, `notification-chat-service`, `troc-engine-service`.
Relancer le script corrige notamment un dossier resté avec un mauvais UID
(propriétaire réappliqué à chaque passage).

## 2. Vérifier l'UID qui écrit les journaux (PHP-FPM)

```bash
docker compose top escrow-payment-service          # PID hôte, USER, COMMAND
ps -o uid=,user=,cmd= -p <PID_DU_WORKER>            # UID réel du worker FPM
docker compose exec escrow-payment-service id       # côté conteneur
```

Le worker PHP-FPM écrit avec son UID (souvent `www-data`, UID 33) : le dossier
hôte doit être inscriptible par cet UID (propriétaire ou ACL). Sinon :

```bash
sudo setfacl -m "u:<UID_FPM>:rwx" "/var/log/djassa/escrow-payment-service"
sudo setfacl -d -m "u:<UID_FPM>:rwx" "/var/log/djassa/escrow-payment-service"
```

## 3. Smoke test par service

```bash
./ops/security-smoke.sh http://172.20.0.6:8080 escrow-payment-service   # IP conteneur en dev
```

Pour chaque service : remplacer l'URL par celle du service (IP conteneur en dev,
URL interne en production) et le nom. Le script envoie
`GET <url>/up?q=../etc/passwd`, lit `X-Request-Id` et attend ≤ 10 s une ligne
`input.suspicious` avec CE `request_id` dans
`/var/log/djassa/<service>/security-*.log`. Codes de sortie : `0` OK, `1` échec
(le diagnostic est affiché : UID, montage, permissions).

## 4. Activer fail2ban (filtres et jails du dépôt)

```bash
sudo cp ops/fail2ban/filter.d/*.conf /etc/fail2ban/filter.d/
sudo cp ops/fail2ban/jail.d/djassa-security.local.example /etc/fail2ban/jail.d/djassa-security.local
sudo editor /etc/fail2ban/jail.d/djassa-security.local   # remplacer les placeholders Cloudflare
sudo fail2ban-client --test            # configuration valide ?
sudo systemctl enable --now fail2ban
sudo fail2ban-client status            # liste des jails
sudo fail2ban-client status djassa-security-auth
```

Les deux jails lisent `/var/log/djassa/*/security-*.log` en polling. L'action
Cloudflare exige `cftoken` et `cfzone` renseignés (jamais en clair dans le
dépôt) et l'action `cloudflare-token` disponible dans
`/etc/fail2ban/action.d/` (fournie par fail2ban récent ; sinon l'ajouter depuis
la documentation officielle fail2ban). `CHANGE_ME_TOKEN` / `CHANGE_ME_ZONE_ID`
ne sont jamais des valeurs valides en production.

## 5. Tester un bannissement avec une IP jetable

Utiliser une IP que vous contrôlez ou une IP de documentation, **jamais** une IP
réelle d'utilisateur, jamais la boucle locale ni un réseau privé (déjà en
`ignoreip`).

```bash
sudo fail2ban-client set djassa-security-probe banip <IP_JETABLE>
sudo fail2ban-client status djassa-security-probe        # IP listée ?
curl -s -H "Authorization: Bearer <TOKEN_CLOUDFLARE>" \
  "https://api.cloudflare.com/client/v4/zones/<ZONE_ID>/firewall/access_rules/rules?mode=block&configuration.target=ip&configuration.value=<IP_JETABLE>" \
  | head -c 400                                           # règle visible côté Cloudflare
sudo fail2ban-client set djassa-security-probe unbanip <IP_JETABLE>
```

Vérifier dans le dashboard Cloudflare (Security → WAF → Tools) que la règle
apparaît puis disparaît. Si le bannissement iptables local est utilisé à la place
de Cloudflare, tester la chaîne `DOCKER-USER` (documentée dans le jail).

## 6. Vérifier l'IP réelle du client via la gateway

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/api/v1/maintenance
docker compose logs --tail=5 api-gateway
```

Dans la ligne d'accès, `$remote_addr` doit être l'IP publique du client :
- en direct sur le VPS, c'est normal de voir l'IP du pont Docker (`172.20.0.1`)
  pour un test depuis l'hôte ;
- derrière Cloudflare, la gateway applique `set_real_ip_from` (22 plages CF :
  15 IPv4 + 7 IPv6, ensembles identiques en dev `backend/gateway/nginx.conf`
  et en prod `docker/gateway/nginx.prod.conf` — conf bakée dans l'image
  gateway, tout correctif impose un rebuild de l'image :
  `docker build --build-context frontend-src=frontend/web -f docker/gateway/Dockerfile .`
  — contexte racine `.` pour la conf bakée, plus le contexte nommé
  `frontend-src` pour le front buildé dans l'image ; voir
  `ops/RUNBOOK-deploiement.md`) et
  `real_ip_header CF-Connecting-IP` : on doit voir l'IP publique du client, pas
  une IP Cloudflare.

Côté service, le champ `ip` du journal security (voir smoke test) doit être la
même IP publique. S'il vaut une IP Docker (`172.20.x`) pour une requête
externe, la gateway ne transmet pas `X-Forwarded-For` : vérifier la config nginx
avant d'incriminer le service.

## 7. Re-vérifier périodiquement les plages Cloudflare

```bash
curl -s https://www.cloudflare.com/ips-v4
curl -s https://www.cloudflare.com/ips-v6
# comparer aux lignes set_real_ip_from des deux confs gateway
# (backend/gateway/nginx.conf dev ET docker/gateway/nginx.prod.conf prod) :
# les ensembles doivent être identiques (diff des listes triées = vide)
```

Cloudflare peut annoncer de nouvelles plages : toute divergence impose une mise
à jour de la config gateway (revue réseau) et un redéploiement. À planifier
trimestriellement, ou après annonce Cloudflare.

## 8. Valeurs à renseigner sur le serveur (jamais dans le dépôt)

| Valeur | Usage |
|---|---|
| Token API Cloudflare | action `cloudflare-token` de fail2ban |
| Zone ID Cloudflare | idem |
| `SECURITY_LOG_PEPPER` | hachage des identifiants/IP dans le journal sécurité et le triage |
| `ANTHROPIC_API_KEY` | triage IA (ops/security-triage) |
| `SECURITY_TRIAGE_MODEL` | modèle IA du triage |
| `TELEGRAM_BOT_TOKEN` | alerte du triage |
| `TELEGRAM_CHAT_ID` | destination de l'alerte |

Optionnelles du triage : `SECURITY_TRIAGE_WINDOW_MINUTES`,
`SECURITY_TRIAGE_STALE_MINUTES`, `SECURITY_TRIAGE_GATEWAY_ACCESS_LOG`,
`SECURITY_TRIAGE_THRESHOLDS`, `SECURITY_TRIAGE_MAX_APPELS_JOUR`,
`SECURITY_TRIAGE_TIMEOUT`, `SECURITY_TRIAGE_DEDUP_MINUTES`,
`SECURITY_TRIAGE_STATE_DIR`.

## 8bis. Triage : journal d'accès gateway et règle de fraîcheur

Pour activer la règle de fraîcheur du triage, renseigner sur le serveur
(chaîne de chemin uniquement, **aucune valeur secrète**) :

```
SECURITY_TRIAGE_GATEWAY_ACCESS_LOG=/var/log/djassa-gateway/access.log
```

Ce fichier est le journal d'accès monté depuis la gateway prod. Sans cette
variable renseignée, la règle de fraîcheur reste désactivée : les autres
règles du triage restent inchangées, mais l'absence de journaux récents ne
sera pas signalée par cette règle.

## 9. Rappels

- Triage planifié : `ops/security-triage/crontab.example` (5 min, journaux en
  lecture seule) ou le timer systemd fourni.
- Aucun bannissement automatique n'est fait par le triage : fail2ban seul bannit.
- Les plages Cloudflare et les IP d'admin doivent rester en `ignoreip`.
