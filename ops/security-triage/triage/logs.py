"""Lecture tolérante des journaux de sécurité JSON (une ligne = un événement).

Les lignes invalides (JSON cassé, vide, énorme, sans événement/horodatage) sont
comptées et ignorées : elles ne partent jamais vers l'IA.
"""
from __future__ import annotations

import ipaddress
import json
from collections.abc import Iterable
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from pathlib import Path

# Une ligne de log au-delà de 1 Mio est ignorée (protection mémoire / DoS).
MAX_LINE_BYTES = 1_048_576


@dataclass(frozen=True)
class Evenement:
    service: str
    event: str
    ip: str | None
    route: str | None
    quand: datetime


@dataclass
class ResultatLecture:
    evenements: list[Evenement]
    invalides: int
    hors_fenetre: int
    fichiers_absents: int


def service_du_chemin(chemin: Path) -> str:
    """Identité de service DÉDUITE DU CHEMIN (jamais du champ libre de la ligne)."""
    parties = chemin.resolve().parts
    if "services" in parties:
        i = parties.index("services")
        if i + 1 < len(parties):
            return parties[i + 1]
    return "[unknown]"


def _horodatage(valeur: object) -> datetime | None:
    if not isinstance(valeur, str) or not valeur:
        return None
    try:
        quand = datetime.fromisoformat(valeur.replace("Z", "+00:00"))
    except ValueError:
        return None
    return quand if quand.tzinfo else quand.replace(tzinfo=timezone.utc)


def _texte(valeur: object, max_len: int) -> str | None:
    return valeur[:max_len] if isinstance(valeur, str) and valeur else None


def _ip(valeur: object) -> str | None:
    """IP validée : une valeur non-IP n'est ni agrégée ni réaffichée."""
    if not isinstance(valeur, str):
        return None
    try:
        return str(ipaddress.ip_address(valeur.strip()))
    except ValueError:
        return None


def analyser_ligne(ligne: str, service: str) -> Evenement | None:
    if not ligne.strip():
        return None
    if len(ligne.encode("utf-8", "replace")) > MAX_LINE_BYTES:
        return None
    try:
        obj = json.loads(ligne)
    except ValueError:
        return None
    if not isinstance(obj, dict):
        return None
    ctx = obj.get("context") if isinstance(obj.get("context"), dict) else {}
    event = _texte(ctx.get("event") or obj.get("message"), 64)
    quand = _horodatage(obj.get("datetime") or ctx.get("datetime") or obj.get("time"))
    if event is None or quand is None:
        return None
    return Evenement(
        service=service,
        event=event,
        ip=_ip(ctx.get("ip")),
        route=_texte(ctx.get("route"), 512),
        quand=quand,
    )


def lire(chemins: list[Path], maintenant: datetime, fenetre_minutes: int) -> ResultatLecture:
    debut = maintenant - timedelta(minutes=fenetre_minutes)
    resultat = ResultatLecture([], 0, 0, 0)
    for chemin in chemins:
        chemin = Path(chemin)
        if not chemin.is_file():
            resultat.fichiers_absents += 1
            continue
        service = service_du_chemin(chemin)
        with open(chemin, "r", encoding="utf-8", errors="replace") as fichier:
            for ligne in fichier:
                evenement = analyser_ligne(ligne, service)
                if evenement is None:
                    resultat.invalides += 1
                elif evenement.quand < debut:
                    resultat.hors_fenetre += 1
                else:
                    resultat.evenements.append(evenement)
    return resultat


def derniere_modification(chemins: Iterable[Path]) -> datetime | None:
    """Mtime le plus récent (UTC) des fichiers existants, None si aucun."""
    horodatages = [
        datetime.fromtimestamp(chemin.stat().st_mtime, tz=timezone.utc)
        for chemin in map(Path, chemins)
        if chemin.is_file()
    ]

    return max(horodatages) if horodatages else None


def logs_du_service(racine_services: Path, service: str) -> list[Path]:
    """Journaux de sécurité d'un service (sous-dossier dédié monté vers fail2ban)."""
    return sorted((racine_services / service / "storage" / "logs" / "security").glob("security-*.log"))
