"""État local du triage : verrou anti-chevauchement, plafond IA/jour, dédup Telegram."""
from __future__ import annotations

import fcntl
import json
import os
import tempfile
from datetime import datetime, timedelta
from pathlib import Path


class Etat:
    def __init__(self, dossier: Path | None = None):
        if dossier is None:
            dossier = Path(os.environ.get("SECURITY_TRIAGE_STATE_DIR") or Path(tempfile.gettempdir()) / "djassa-security-triage")
        dossier.mkdir(parents=True, exist_ok=True)
        self.dossier = dossier
        self._verrou = None

    # --- verrou anti-chevauchement -------------------------------------------
    def verrouiller(self) -> bool:
        self._verrou = open(self.dossier / "triage.lock", "w")
        try:
            fcntl.flock(self._verrou, fcntl.LOCK_EX | fcntl.LOCK_NB)
            return True
        except OSError:
            self._verrou.close()
            self._verrou = None
            return False

    def liberer(self) -> None:
        if self._verrou is not None:
            fcntl.flock(self._verrou, fcntl.LOCK_UN)
            self._verrou.close()
            self._verrou = None

    # --- plafond d'appels IA par jour ----------------------------------------
    def peut_appeler_ia(self, max_par_jour: int, maintenant: datetime | None = None) -> bool:
        compteur = self._lire("appels_ia.json", {})
        jour = (maintenant or datetime.now()).strftime("%Y-%m-%d")

        return compteur.get("jour") != jour or int(compteur.get("appels", 0)) < max_par_jour

    def enregistrer_appel_ia(self, maintenant: datetime | None = None) -> None:
        jour = (maintenant or datetime.now()).strftime("%Y-%m-%d")
        compteur = self._lire("appels_ia.json", {})
        appels = int(compteur.get("appels", 0)) + 1 if compteur.get("jour") == jour else 1
        self._ecrire("appels_ia.json", {"jour": jour, "appels": appels})

    # --- déduplication Telegram ---------------------------------------------
    def deja_envoye(self, cle: str, maintenant: datetime, ttl_minutes: int) -> bool:
        envois = self._lire("envois.json", {})
        quand = envois.get(cle)
        if not isinstance(quand, str):
            return False
        try:
            return datetime.fromisoformat(quand) > maintenant - timedelta(minutes=ttl_minutes)
        except ValueError:
            return False

    def marquer_envoye(self, cle: str, maintenant: datetime) -> None:
        envois = {k: v for k, v in self._lire("envois.json", {}).items() if isinstance(v, str)}
        envois[cle] = maintenant.isoformat()
        self._ecrire("envois.json", envois)

    # --- persistance JSON ----------------------------------------------------
    def _lire(self, nom: str, defaut):
        try:
            return json.loads((self.dossier / nom).read_text(encoding="utf-8"))
        except (OSError, ValueError):
            return defaut

    def _ecrire(self, nom: str, data) -> None:
        cible = self.dossier / nom
        temporaire = cible.with_suffix(".tmp")
        temporaire.write_text(json.dumps(data, ensure_ascii=False), encoding="utf-8")
        temporaire.replace(cible)
