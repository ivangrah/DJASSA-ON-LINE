#!/usr/bin/env python3
"""Triage local des journaux de sécurité Djassa Online (stdlib uniquement).

Lit les security-*.log des 5 services, agrège en code, applique des règles
déterministes, puis envoie éventuellement UNIQUEMENT un JSON d'agrégats fermés
à l'IA. Aucun bannissement automatique : le rôle de fail2ban.

Variables d'environnement (aucune valeur par défaut secrète) :
  SECURITY_TRIAGE_WINDOW_MINUTES, SECURITY_TRIAGE_MODEL, ANTHROPIC_API_KEY,
  TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID, SECURITY_LOG_PEPPER,
  SECURITY_TRIAGE_THRESHOLDS, SECURITY_TRIAGE_MAX_APPELS_JOUR,
  SECURITY_TRIAGE_TIMEOUT, SECURITY_TRIAGE_DEDUP_MINUTES, SECURITY_TRIAGE_STATE_DIR.
"""
from __future__ import annotations

import argparse
import glob
import json
import logging
import os
import sys
from datetime import datetime, timedelta, timezone
from pathlib import Path

RACINE = Path(__file__).resolve().parents[2]

from triage import ai, logs, rules, telegram  # noqa: E402
from triage.aggregate import agreger  # noqa: E402
from triage.state import Etat  # noqa: E402

log = logging.getLogger("triage")


def chemins_par_defaut() -> list[Path]:
    motif = str(RACINE / "services" / "*" / "storage" / "logs" / "security" / "security-*.log")

    return sorted(Path(p) for p in glob.glob(motif))


def construire_parseur() -> argparse.ArgumentParser:
    parseur = argparse.ArgumentParser(description="Triage local des journaux de sécurité Djassa.")
    parseur.add_argument("--log", action="append", default=[], metavar="CHEMIN",
                         help="journal à lire (répétable) ; défaut : services/*/storage/logs/security/security-*.log")
    parseur.add_argument("--window-minutes", type=int, default=None,
                         help="fenêtre d'analyse (défaut SECURITY_TRIAGE_WINDOW_MINUTES ou 5)")
    parseur.add_argument("--dry-run", action="store_true",
                         help="affiche le payload d'agrégats qui serait envoyé à l'IA, sans réseau ni alerte")
    parseur.add_argument("--no-ai", action="store_true", help="règles déterministes uniquement (aucune clé requise)")
    parseur.add_argument("--gateway-access-log", default=None, metavar="CHEMIN",
                         help="access.log de la gateway pour la règle de fraîcheur (défaut SECURITY_TRIAGE_GATEWAY_ACCESS_LOG)")

    return parseur


def _interroger_ia(payload: dict | None, etat: Etat) -> dict | None:
    cle = os.environ.get("ANTHROPIC_API_KEY", "")
    modele = os.environ.get("SECURITY_TRIAGE_MODEL", "")
    if not cle or not modele:
        log.warning("[triage] IA désactivée (ANTHROPIC_API_KEY ou SECURITY_TRIAGE_MODEL absent)")
        return None
    if payload is None:
        log.warning("[triage] agrégats trop volumineux : IA ignorée")
        return None
    if not etat.peut_appeler_ia(int(os.environ.get("SECURITY_TRIAGE_MAX_APPELS_JOUR", "96"))):
        log.warning("[triage] plafond d'appels IA atteint pour aujourd'hui")
        return None

    etat.enregistrer_appel_ia()
    texte = ai.appel_anthropic(payload, cle, modele, int(os.environ.get("SECURITY_TRIAGE_TIMEOUT", "10")))
    reponse = ai.valider_reponse(texte, ai.refs_du_payload(payload))
    if texte is not None and reponse is None:
        log.warning("[triage] réponse IA rejetée (schéma strict)")  # jamais son contenu

    return reponse


def _alerter(verdict: dict, ip_par_ref: dict[str, str], fenetre: int, etat: Etat, maintenant: datetime) -> None:
    if not verdict["alertes"] and (verdict["ia"] is None or verdict["gravite"] == "info"):
        return

    message = telegram.formater_message(verdict, ip_par_ref, fenetre)
    token = os.environ.get("TELEGRAM_BOT_TOKEN", "")
    chat_id = os.environ.get("TELEGRAM_CHAT_ID", "")
    if not token or not chat_id:
        log.info("[triage] Telegram non configuré, alerte non envoyée:\n%s", message)
        return

    cle = telegram.cle_deduplication(message)
    if etat.deja_envoye(cle, maintenant, int(os.environ.get("SECURITY_TRIAGE_DEDUP_MINUTES", "15"))):
        log.info("[triage] alerte identique déjà envoyée, dédupliquée")
        return

    if telegram.envoyer(message, token, chat_id, int(os.environ.get("SECURITY_TRIAGE_TIMEOUT", "10"))):
        etat.marquer_envoye(cle, maintenant)


def executer(args: argparse.Namespace) -> int:
    fenetre = args.window_minutes if args.window_minutes is not None else int(os.environ.get("SECURITY_TRIAGE_WINDOW_MINUTES", "5"))
    chemins = [Path(c) for c in args.log] or chemins_par_defaut()
    maintenant = datetime.now(timezone.utc)

    lecture = logs.lire(chemins, maintenant, fenetre)
    agregats = agreger(lecture.evenements, os.environ.get("SECURITY_LOG_PEPPER", ""))
    agregats.invalides = lecture.invalides
    agregats.hors_fenetre = lecture.hors_fenetre

    # Règle de fraîcheur : service silencieux alors que la gateway voit du trafic.
    seuil_fraicheur = int(os.environ.get("SECURITY_TRIAGE_STALE_MINUTES", "15"))
    chemin_gateway = args.gateway_access_log or os.environ.get("SECURITY_TRIAGE_GATEWAY_ACCESS_LOG", "")
    gateway = Path(chemin_gateway) if chemin_gateway else None
    gateway_actif = False
    etat_fraicheur = "desactivee"
    if gateway is None:
        log.warning("[triage] règle fraîcheur désactivée (SECURITY_TRIAGE_GATEWAY_ACCESS_LOG / --gateway-access-log non configuré)")
    elif not gateway.is_file():
        log.warning("[triage] règle fraîcheur désactivée (access.log gateway introuvable : %s)", gateway)
    else:
        derniere_gateway = logs.derniere_modification([gateway])
        gateway_actif = derniere_gateway is not None and derniere_gateway >= maintenant - timedelta(minutes=seuil_fraicheur)
        etat_fraicheur = "active" if gateway_actif else "sans_trafic"

    racine_services = RACINE / "services"
    services_vus = {
        service.name: logs.derniere_modification(logs.logs_du_service(racine_services, service.name))
        for service in sorted(racine_services.iterdir()) if service.is_dir()
    } if racine_services.is_dir() else {}

    alertes = rules.evaluer(agregats, rules.charger_seuils(os.environ.get("SECURITY_TRIAGE_THRESHOLDS")))
    alertes += rules.evaluer_fraicheur(services_vus, gateway_actif, maintenant, seuil_fraicheur)
    alertes.sort(key=lambda a: (-rules.rang(a.gravite), -a.nombre))
    payload = ai.payload_ia(agregats, alertes, fenetre)

    if args.dry_run:
        # Exactement le JSON qui serait envoyé à l'IA (aucun champ libre).
        print(json.dumps(payload, ensure_ascii=False, indent=2))
        return 0

    etat = Etat()
    if not etat.verrouiller():
        print("Triage déjà en cours (verrou actif), sortie.")
        return 0
    try:
        ia = None if args.no_ai else _interroger_ia(payload, etat)
        verdict = rules.fusionner(alertes, ia)
        _alerter(verdict, agregats.ip_par_ref, fenetre, etat, maintenant)
        print(
            f"lignes={agregats.lignes} invalides={agregats.invalides} "
            f"alertes={len(alertes)} gravite={verdict['gravite']} ia={verdict['gravite_ia'] or '-'} fraicheur={etat_fraicheur}"
        )
        return 0
    finally:
        etat.liberer()


def main(argv: list[str] | None = None) -> int:
    logging.basicConfig(level=logging.INFO, format="%(message)s", stream=sys.stderr, force=True)

    return executer(construire_parseur().parse_args(argv))


if __name__ == "__main__":
    raise SystemExit(main())
