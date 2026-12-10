# ops/security-triage

Triage **local** des journaux de sécurité des 5 microservices Djassa. Lecture
seule des journaux, agrégation en code, règles déterministes, puis envoi
éventuel à l'IA d'**uniquement** un JSON d'agrégats fermés. **Aucun
bannissement automatique** : c'est le rôle de fail2ban.

## Langage

Python 3 **stdlib uniquement** (`argparse`, `json`, `hmac`, `urllib`,
`unittest`, `fcntl`) : tests et CLI sans aucun paquet installé, aucune
dépendance à un service Laravel ni à son `vendor/`.

## Utilisation

```bash
# Analyse des 5 services (famille security-*.log d'origine)
python3 security_triage.py --no-ai

# Chemins explicites + fenêtre
python3 security_triage.py --log services/auth-subscription-service/storage/logs/security/security-2026-12-09.log \
    --window-minutes 60 --no-ai

# Ce qui serait envoyé à l'IA, sans réseau ni alerte
python3 security_triage.py --dry-run
```

| Option | Effet |
|---|---|
| `--log CHEMIN` | journal à lire (répétable) ; défaut `services/*/storage/logs/security/security-*.log` |
| `--window-minutes N` | fenêtre d'analyse (défaut `SECURITY_TRIAGE_WINDOW_MINUTES` ou 5) |
| `--dry-run` | affiche le payload d'agrégats exact qui serait envoyé à l'IA, aucune alerte |
| `--no-ai` | règles déterministes seules, aucune clé requise |

## Variables d'environnement (aucune valeur secrète dans ce dépôt)

| Variable | Rôle |
|---|---|
| `SECURITY_TRIAGE_WINDOW_MINUTES` | fenêtre d'analyse en minutes (défaut 5) |
| `SECURITY_TRIAGE_MODEL` | nom du modèle IA (aucun modèle en dur) |
| `ANTHROPIC_API_KEY` | clé IA — jamais journalisée |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` | alerte Telegram (absentes = pas d'envoi) |
| `SECURITY_LOG_PEPPER` | pepper HMAC des références d'IP |
| `SECURITY_TRIAGE_THRESHOLDS` | JSON de surcharge des seuils (ex. `{"rafale_auth_high": 100}`) |
| `SECURITY_TRIAGE_MAX_APPELS_JOUR` | plafond d'appels IA quotidiens (défaut 96) |
| `SECURITY_TRIAGE_TIMEOUT` | timeout réseau en secondes (défaut 10) |
| `SECURITY_TRIAGE_DEDUP_MINUTES` | fenêtre anti-spam Telegram (défaut 15) |
| `SECURITY_TRIAGE_STATE_DIR` | dossier d'état (verrou, plafond, dédup) ; défaut temporaire système |

## Pipeline

1. **Lecture tolérante** : une ligne JSON invalide, vide, énorme (> 1 Mio),
   sans événement ou sans horodatage est comptée et ignorée. Le service est
   déduit du **chemin** (`services/<nom>/…`), jamais d'un champ libre.
2. **Agrégation en code** : comptes par événement, service, route normalisée
   (UUID/nombres → `{id}`) et IP **pseudonymisée** (HMAC-SHA256 tronqué).
   La correspondance pseudonyme → IP réelle reste locale.
3. **Règles déterministes** : rafales d'échecs d'authentification par IP
   (plafonnées si l'IP réussit aussi : pic légitime), `hmac.invalid` (high même
   isolé), `jwt.reuse_detected`, `escrow.pin.locked`, `backup.failed`,
   `input.suspicious` répété. Seuils surchargeables.
4. **IA (optionnelle)** : ne reçoit que des enums fermés (événements, services
   connus, sinon `[unknown]`), des nombres et des références d'IP. **Jamais**
   `user_agent`, `match`, `data`, route brute ni message.
5. **Validation stricte** de la réponse IA : enums exacts, champs requis,
   aucun champ en trop, `summary` ≤ 300, `suspects` limités aux références de
   l'entrée. Toute réponse non conforme est rejetée et journalisée **sans son
   contenu**.
6. **Gravité finale = MAX(déterministe, IA)** : l'IA escalade, jamais atténue.
7. **Telegram** : texte brut, **sans `parse_mode`**, dédupliqué, avec
   réassociation locale `référence (IP réelle)` pour l'opérateur.

## Robustesse

- Verrou fichier (`flock`) : deux exécutions ne se chevauchent jamais.
- Plafond d'appels IA par jour, timeout et **un seul retry**.
- API IA indisponible → les alertes déterministes partent quand même.
- Clés API et token Telegram jamais journalisés (seul le type d'exception l'est).

## Planification (toutes les 5 minutes)

Exécution **sur l'hôte** (ou conteneur dédié avec journaux montés en lecture
seule), pas dans un service applicatif. Ce dépôt fournit un timer systemd :

```bash
sudo cp ops/security-triage/systemd/djassa-security-triage.* /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now djassa-security-triage.timer
```

Alternative cron :

```cron
*/5 * * * * cd /opt/djassa/ops/security-triage && set -a && . /etc/djassa/security-triage.env && set +a && /usr/bin/python3 security_triage.py >> /var/log/djassa-security-triage.log 2>&1
```

Le dossier d'état doit être inscriptible (`SECURITY_TRIAGE_STATE_DIR`), les
journaux seulement lisibles.

## Tests

```bash
cd ops/security-triage && python3 -m unittest discover -s tests
```

Fixtures adverses dans `fixtures/` : injections (user_agent, route, data,
événement forgé, fausse ligne JSON), force brute noyée dans le bruit, pic
légitime de déploiement, `hmac.invalid` isolé, lignes invalides/vides/tronquées.
