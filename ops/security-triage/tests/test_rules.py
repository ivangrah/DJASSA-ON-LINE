import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path

from triage.aggregate import agreger
from triage.logs import lire
from triage.rules import charger_seuils, evaluer, evaluer_fraicheur, fusionner, max_gravite

FIXTURES = Path(__file__).resolve().parents[1] / "fixtures"
MAINTENANT = datetime(2026, 12, 9, 3, 10, tzinfo=timezone.utc)

IA_INFO = {"severity": "info", "category": "autre", "summary": "RAS", "recommended_action": "none", "suspects": []}
IA_CRITIQUE = {"severity": "critical", "category": "brute_force", "summary": "Rafale", "recommended_action": "escalate_human", "suspects": []}


def agregats_fixture(nom):
    lecture = lire([FIXTURES / f"{nom}.jsonl"], MAINTENANT, 600)

    return agreger(lecture.evenements, "pepper-test")


class RulesTest(unittest.TestCase):
    def test_hmac_invalide_isole_reste_high(self):
        alertes = evaluer(agregats_fixture("hmac_invalide"))

        self.assertTrue(any(a.regle == "hmac_invalid" and a.gravite == "high" for a in alertes), alertes)

    def test_force_brute_noyee_dans_le_bruit(self):
        alertes = evaluer(agregats_fixture("brute_force_bruite"))
        rafales = [a for a in alertes if a.regle == "rafale_auth"]

        self.assertTrue(any(a.gravite == "high" for a in rafales), rafales)

    def test_pic_legitime_plafonne_sans_ban(self):
        alertes = evaluer(agregats_fixture("pic_deploiement"))
        rafales = [a for a in alertes if a.regle == "rafale_auth"]

        self.assertTrue(rafales)
        # Un pic avec des succès de la même IP ne dépasse jamais medium.
        self.assertEqual("medium", max_gravite(*(a.gravite for a in rafales)))

    def test_seuils_configurables(self):
        alertes = evaluer(agregats_fixture("brute_force_bruite"), charger_seuils('{"rafale_auth_high": 100}'))
        rafales = [a for a in alertes if a.regle == "rafale_auth"]

        self.assertTrue(any(a.gravite == "medium" for a in rafales), rafales)
        self.assertFalse(any(a.gravite in ("high", "critical") for a in rafales), rafales)

    def test_fusion_max_ia_escalade_jamais_attenue(self):
        alertes = evaluer(agregats_fixture("brute_force_bruite"))

        verdict_info = fusionner(alertes, IA_INFO)
        self.assertEqual("high", verdict_info["gravite"])
        self.assertEqual("high", verdict_info["gravite_deterministe"])
        self.assertEqual("info", verdict_info["gravite_ia"])

        verdict_critique = fusionner([], IA_CRITIQUE)
        self.assertEqual("critical", verdict_critique["gravite"])

        self.assertEqual("info", fusionner([])["gravite"])

    def test_fraicheur_alerte_high_les_services_sans_log_recent(self):
        maintenant = datetime(2026, 12, 9, 3, 0, tzinfo=timezone.utc)
        services = {
            "auth-subscription-service": maintenant - timedelta(minutes=30),
            "escrow-payment-service": maintenant - timedelta(minutes=2),
            "troc-engine-service": None,
        }

        alertes = evaluer_fraicheur(services, gateway_actif=True, maintenant=maintenant, seuil_minutes=15)

        self.assertEqual(["auth-subscription-service", "troc-engine-service"], [a.service for a in alertes])
        self.assertTrue(all(a.regle == "log_stale" and a.gravite == "high" for a in alertes))

    def test_fraicheur_sans_trafic_gateway_desactivee(self):
        maintenant = datetime(2026, 12, 9, 3, 0, tzinfo=timezone.utc)

        self.assertEqual([], evaluer_fraicheur({"x": None}, gateway_actif=False, maintenant=maintenant, seuil_minutes=15))


if __name__ == "__main__":
    unittest.main()
