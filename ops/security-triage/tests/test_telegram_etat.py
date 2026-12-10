import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path

from triage.rules import Alerte, fusionner
from triage.state import Etat
from triage.telegram import cle_deduplication, formater_message

MAINTENANT = datetime(2026, 12, 9, 3, 0, tzinfo=timezone.utc)


class MessageTest(unittest.TestCase):
    def test_reassociation_pseudo_ip_et_gravite_finale(self):
        verdict = fusionner(
            [Alerte("rafale_auth", "high", 12, ("abc123",))],
            {"severity": "medium", "category": "brute_force", "summary": "Rafale\u0000 suspecte",
             "recommended_action": "review_logs", "suspects": ["abc123"]},
        )

        message = formater_message(verdict, {"abc123": "203.0.113.7"}, 5)

        self.assertIn("gravite high", message)  # max(déterministe high, IA medium)
        self.assertIn("abc123 (203.0.113.7)", message)  # réassociation locale pour l'opérateur
        self.assertIn("Rafale suspecte", message)  # caractère de contrôle retiré
        self.assertIn("Aucun bannissement automatique", message)

    def test_cle_deduplication_stable(self):
        self.assertEqual(cle_deduplication("alerte"), cle_deduplication("alerte"))
        self.assertNotEqual(cle_deduplication("alerte"), cle_deduplication("autre"))


class EtatTest(unittest.TestCase):
    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self.dossier = Path(self._tmp.name)

    def tearDown(self):
        self._tmp.cleanup()

    def test_verrou_anti_chevauchement(self):
        premier, second = Etat(self.dossier), Etat(self.dossier)

        self.assertTrue(premier.verrouiller())
        self.assertFalse(second.verrouiller())
        premier.liberer()
        self.assertTrue(second.verrouiller())
        second.liberer()

    def test_plafond_appels_ia_par_jour(self):
        etat = Etat(self.dossier)

        self.assertTrue(etat.peut_appeler_ia(1, MAINTENANT))
        etat.enregistrer_appel_ia(MAINTENANT)
        self.assertFalse(etat.peut_appeler_ia(1, MAINTENANT))
        self.assertTrue(etat.peut_appeler_ia(2, MAINTENANT))

    def test_dedup_avec_ttl(self):
        etat = Etat(self.dossier)

        self.assertFalse(etat.deja_envoye("k", MAINTENANT, 15))
        etat.marquer_envoye("k", MAINTENANT)
        self.assertTrue(etat.deja_envoye("k", MAINTENANT + timedelta(minutes=5), 15))
        self.assertFalse(etat.deja_envoye("k", MAINTENANT + timedelta(minutes=20), 15))


if __name__ == "__main__":
    unittest.main()
