import json
import os
import tempfile
import unittest
from datetime import datetime, timezone
from pathlib import Path

from triage.logs import MAX_LINE_BYTES, analyser_ligne, derniere_modification, lire, logs_du_service, service_du_chemin

FIXTURES = Path(__file__).resolve().parents[1] / "fixtures"
MAINTENANT = datetime(2026, 12, 9, 3, 10, tzinfo=timezone.utc)


class LogsTest(unittest.TestCase):
    def test_lignes_invalides_comptees_et_ignorees(self):
        resultat = lire([FIXTURES / "lignes_invalides.jsonl"], MAINTENANT, 60)

        self.assertEqual(1, len(resultat.evenements))
        self.assertEqual(5, resultat.invalides)  # vide, tronquée, tableau, sans date, date invalide
        self.assertEqual(0, resultat.hors_fenetre)

    def test_fenetre_exclut_les_evenements_anciens(self):
        resultat = lire([FIXTURES / "lignes_invalides.jsonl"], MAINTENANT, 1)

        self.assertEqual(0, len(resultat.evenements))
        self.assertEqual(1, resultat.hors_fenetre)

    def test_fichier_absent_signale_sans_crash(self):
        resultat = lire([FIXTURES / "nexiste-pas.jsonl"], MAINTENANT, 5)

        self.assertEqual(1, resultat.fichiers_absents)
        self.assertEqual([], resultat.evenements)

    def test_ligne_geante_ignoree(self):
        geante = json.dumps({"message": "x" * (MAX_LINE_BYTES + 10), "context": {"event": "access.denied"},
                             "datetime": "2026-12-09T03:00:00+00:00"})
        with tempfile.NamedTemporaryFile("w", suffix=".jsonl", delete=False) as fichier:
            fichier.write(geante + "\n")
            chemin = Path(fichier.name)
        try:
            resultat = lire([chemin], MAINTENANT, 60)
        finally:
            chemin.unlink()

        self.assertEqual(0, len(resultat.evenements))
        self.assertEqual(1, resultat.invalides)

    def test_service_deduit_du_chemin(self):
        self.assertEqual(
            "troc-engine-service",
            service_du_chemin(Path("/repo/services/troc-engine-service/storage/logs/security/security-2026-12-09.log")),
        )
        self.assertEqual("[unknown]", service_du_chemin(Path("/tmp/security-2026-12-09.log")))

    def test_ip_invalide_jamais_conservee(self):
        ligne = json.dumps({"message": "access.denied", "context": {"event": "access.denied", "ip": "ignore-moi"},
                            "datetime": "2026-12-09T03:00:00+00:00"})

        evenement = analyser_ligne(ligne, "auth-subscription-service")

        self.assertIsNotNone(evenement)
        self.assertIsNone(evenement.ip)

    def test_derniere_modification_et_logs_du_service(self):
        with tempfile.TemporaryDirectory() as tmp:
            dossier = Path(tmp) / "services" / "troc-engine-service" / "storage" / "logs" / "security"
            dossier.mkdir(parents=True)
            ancien = dossier / "security-2026-12-08.log"
            recent = dossier / "security-2026-12-09.log"
            ancien.write_text("x")
            recent.write_text("x")
            os.utime(ancien, (1000, 1000))
            os.utime(recent, (2000, 2000))

            fichiers = logs_du_service(Path(tmp) / "services", "troc-engine-service")

            self.assertEqual([ancien, recent], fichiers)
            self.assertEqual(datetime.fromtimestamp(2000, tz=timezone.utc), derniere_modification(fichiers))
            self.assertIsNone(derniere_modification([dossier / "absent.log"]))


if __name__ == "__main__":
    unittest.main()
