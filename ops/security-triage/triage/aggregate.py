"""Agrégation en code pur : comptes fermés, IP pseudonymisées, routes normalisées."""
from __future__ import annotations

import hashlib
import hmac
import re
from collections import Counter
from dataclasses import dataclass, field

from .logs import Evenement

UUID_RE = re.compile(r"[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}")
NOMBRE_RE = re.compile(r"\d+")


def normaliser_route(route: str | None) -> str:
    """UUID et nombres remplacés par {id} ; absente/vide => [unknown]."""
    if not route:
        return "[unknown]"
    valeur = route.split("?", 1)[0].strip()
    if not valeur:
        return "[unknown]"
    valeur = UUID_RE.sub("{id}", valeur)
    valeur = NOMBRE_RE.sub("{id}", valeur)
    return valeur[:200]


def reference_ip(ip: str | None, pepper: str) -> str:
    """Référence HMAC-SHA256 tronquée : jamais l'IP en clair vers l'IA."""
    if not ip:
        return "[unknown]"
    if not pepper:
        return "[no-pepper]"
    return hmac.new(pepper.encode(), ip.encode(), hashlib.sha256).hexdigest()[:16]


@dataclass
class Agregats:
    lignes: int = 0
    invalides: int = 0
    hors_fenetre: int = 0
    par_evenement: dict[str, int] = field(default_factory=dict)
    par_service: dict[str, int] = field(default_factory=dict)
    par_ip: dict[str, int] = field(default_factory=dict)
    par_route: dict[str, int] = field(default_factory=dict)
    # Détail interne aux règles, jamais envoyé à l'IA.
    par_ip_evenement: dict[tuple[str, str], int] = field(default_factory=dict)
    # Réassociation LOCALE pseudonyme -> IP réelle (opérateur uniquement).
    ip_par_ref: dict[str, str] = field(default_factory=dict)


def agreger(evenements: list[Evenement], pepper: str) -> Agregats:
    agregats = Agregats(lignes=len(evenements))
    evenements_c: Counter[str] = Counter()
    services_c: Counter[str] = Counter()
    ips_c: Counter[str] = Counter()
    routes_c: Counter[str] = Counter()
    ip_evenement_c: Counter[tuple[str, str]] = Counter()

    for evenement in evenements:
        ref = reference_ip(evenement.ip, pepper)
        evenements_c[evenement.event] += 1
        services_c[evenement.service] += 1
        ips_c[ref] += 1
        routes_c[normaliser_route(evenement.route)] += 1
        ip_evenement_c[(ref, evenement.event)] += 1
        if evenement.ip and ref not in agregats.ip_par_ref:
            agregats.ip_par_ref[ref] = evenement.ip

    agregats.par_evenement = dict(evenements_c)
    agregats.par_service = dict(services_c)
    agregats.par_ip = dict(ips_c)
    agregats.par_route = dict(routes_c)
    agregats.par_ip_evenement = dict(ip_evenement_c)

    return agregats
