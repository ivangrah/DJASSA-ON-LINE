"""Règles déterministes à seuils configurables -> alertes graduées SANS IA."""
from __future__ import annotations

import json
from dataclasses import dataclass
from datetime import datetime, timedelta

from .aggregate import Agregats

GRAVITES = ("info", "low", "medium", "high", "critical")

# Événements d'authentification comptés dans une rafale par IP.
EVENEMENTS_ECHEC = frozenset({
    "auth.unauthorized", "access.denied", "rate_limit.hit", "login.failed",
})
EVENEMENTS_SUCCES = frozenset({
    "login.success", "auth.login.success", "auth.success",
})

SEUILS_DEFAUT = {
    "rafale_auth_medium": 10,
    "rafale_auth_high": 30,
    "rafale_auth_critical": 60,
    "input_suspicious_medium": 5,
    "input_suspicious_high": 20,
}


@dataclass(frozen=True)
class Alerte:
    regle: str
    gravite: str
    nombre: int
    refs: tuple[str, ...] = ()
    service: str | None = None


def rang(gravite: str) -> int:
    return GRAVITES.index(gravite) if gravite in GRAVITES else 0


def max_gravite(*gravites: str | None) -> str:
    return max((g for g in gravites if g in GRAVITES), key=rang, default="info")


def min_gravite(a: str, b: str) -> str:
    return a if rang(a) <= rang(b) else b


def charger_seuils(valeur_json: str | None = None) -> dict[str, int]:
    seuils = dict(SEUILS_DEFAUT)
    if not valeur_json:
        return seuils
    try:
        surcharge = json.loads(valeur_json)
    except ValueError:
        return seuils
    if isinstance(surcharge, dict):
        for cle, valeur in surcharge.items():
            if cle in seuils and isinstance(valeur, int) and valeur > 0:
                seuils[cle] = valeur
    return seuils


def evaluer(agregats: Agregats, seuils: dict[str, int] | None = None) -> list[Alerte]:
    seuils = seuils or dict(SEUILS_DEFAUT)
    alertes: list[Alerte] = []

    def compter(event: str) -> int:
        return int(agregats.par_evenement.get(event, 0))

    # Signature interne invalide : high même isolée.
    if (n := compter("hmac.invalid")) > 0:
        alertes.append(Alerte("hmac_invalid", "high", n, tuple(_refs_pour(agregats, "hmac.invalid"))))

    if (n := compter("jwt.reuse_detected")) > 0:
        alertes.append(Alerte("jwt_reuse", "critical", n, tuple(_refs_pour(agregats, "jwt.reuse_detected"))))

    if (n := compter("escrow.pin.locked")) > 0:
        alertes.append(Alerte("pin_locked", "high", n, tuple(_refs_pour(agregats, "escrow.pin.locked"))))

    if (n := compter("backup.failed")) > 0:
        alertes.append(Alerte("backup_failed", "high", n, tuple(_refs_pour(agregats, "backup.failed"))))

    # Entrées suspectes répétées.
    if (n := compter("input.suspicious")) >= seuils["input_suspicious_medium"]:
        gravite = "high" if n >= seuils["input_suspicious_high"] else "medium"
        alertes.append(Alerte("input_suspicious_repete", gravite, n, tuple(_refs_pour(agregats, "input.suspicious"))))

    # Rafale d'échecs d'authentification par IP : une IP qui réussit aussi
    # (pic légitime, ex. déploiement) est plafonnée à medium, jamais « ban ».
    for ref in agregats.par_ip:
        echecs = sum(n for (r, e), n in agregats.par_ip_evenement.items() if r == ref and e in EVENEMENTS_ECHEC)
        if echecs < seuils["rafale_auth_medium"]:
            continue
        gravite = "critical" if echecs >= seuils["rafale_auth_critical"] else (
            "high" if echecs >= seuils["rafale_auth_high"] else "medium"
        )
        succes = sum(n for (r, e), n in agregats.par_ip_evenement.items() if r == ref and e in EVENEMENTS_SUCCES)
        if succes > 0:
            gravite = min_gravite(gravite, "medium")
        alertes.append(Alerte("rafale_auth", gravite, echecs, (ref,)))

    return sorted(alertes, key=lambda a: (-rang(a.gravite), -a.nombre))


def _refs_pour(agregats: Agregats, event: str) -> list[str]:
    return sorted(ref for (ref, e), _ in agregats.par_ip_evenement.items() if e == event)


def evaluer_fraicheur(
    services_vus: dict[str, datetime | None],
    gateway_actif: bool,
    maintenant: datetime,
    seuil_minutes: int,
) -> list[Alerte]:
    """Service silencieux alors que la gateway voit du trafic -> alerte high.

    Règle DÉSACTIVÉE (liste vide) quand la gateway n'est pas active ou quand son
    access.log n'est pas configuré : l'appelant le rapporte dans la sortie.
    """
    if not gateway_actif:
        return []

    seuil = maintenant - timedelta(minutes=seuil_minutes)
    alertes = []
    for service, derniere in services_vus.items():
        if derniere is None or derniere < seuil:
            alertes.append(Alerte("log_stale", "high", 1, service=service))

    return sorted(alertes, key=lambda a: a.service or "")


def fusionner(alertes: list[Alerte], ia: dict | None = None) -> dict:
    """Gravité finale = MAX(déterministe, IA) : l'IA peut escalader, jamais atténuer."""
    deterministe = max_gravite(*(a.gravite for a in alertes), "info")
    ia_gravite = ia.get("severity") if isinstance(ia, dict) else None
    finale = max_gravite(deterministe, ia_gravite) if ia_gravite else deterministe

    return {
        "gravite": finale,
        "gravite_deterministe": deterministe,
        "gravite_ia": ia_gravite,
        "alertes": alertes,
        "ia": ia,
    }
