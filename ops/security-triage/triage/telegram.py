"""Alerte Telegram en texte brut (SANS parse_mode), déduplication et réassociation locale."""
from __future__ import annotations

import hashlib
import logging
import urllib.parse
import urllib.request

log = logging.getLogger("triage")


def _nettoyer(texte: str, max_len: int = 300) -> str:
    propre = "".join(c for c in str(texte) if c.isprintable() or c == " ")
    return " ".join(propre.split())[:max_len]


def formater_message(verdict: dict, ip_par_ref: dict[str, str], fenetre_minutes: int) -> str:
    """Texte brut : aucune balise, seules des valeurs fermées et des IP validées."""
    lignes = [f"[Djassa security] gravite {verdict['gravite']} - fenetre {fenetre_minutes} min"]

    for alerte in verdict["alertes"][:10]:
        refs = " ".join(f"{ref} ({ip_par_ref.get(ref, '?')})" for ref in alerte.refs[:3])
        suffixe_service = f" service={alerte.service}" if alerte.service else ""
        lignes.append(_nettoyer(f"- {alerte.regle}: {alerte.gravite} ({alerte.nombre}){suffixe_service} {refs}", 200))

    ia = verdict.get("ia")
    if isinstance(ia, dict):
        lignes.append(f"IA: {ia['category']} / action {ia['recommended_action']}")
        lignes.append(_nettoyer(ia["summary"]))
        if ia.get("suspects"):
            lignes.append("Suspects IA: " + " ".join(
                f"{ref} ({ip_par_ref.get(ref, '?')})" for ref in ia["suspects"][:5]
            ))

    lignes.append("Aucun bannissement automatique (role de fail2ban).")

    return "\n".join(lignes)[:3500]


def cle_deduplication(message: str) -> str:
    return hashlib.sha256(message.encode()).hexdigest()


def envoyer(message: str, token: str, chat_id: str, timeout: int = 10) -> bool:
    """Envoi texte brut ; le token n'apparaît jamais dans un log."""
    url = f"https://api.telegram.org/bot{token}/sendMessage"
    donnees = urllib.parse.urlencode({
        "chat_id": chat_id,
        "text": message,
        "disable_web_page_preview": "true",
        # jamais de parse_mode : pas d'interprétation Markdown/HTML par Telegram
    }).encode()
    requete = urllib.request.Request(url, data=donnees, method="POST")

    try:
        with urllib.request.urlopen(requete, timeout=timeout) as reponse:
            return 200 <= reponse.status < 300
    except Exception as e:  # jamais le message : l'URL contient le token
        log.warning("[triage] envoi Telegram échoué (%s)", type(e).__name__)
        return False
