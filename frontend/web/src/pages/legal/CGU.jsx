import { Link } from 'react-router-dom';
import LegalPage, { LegalSection } from '../../components/LegalPage';
import { supportContactLine } from '../../lib/supportContact';

const TOC = [
  { id: 'objet', label: 'Objet et acceptation' },
  { id: 'roles', label: 'Définitions et rôles' },
  { id: 'compte', label: 'Compte et sécurité' },
  { id: 'annonces', label: 'Annonces et contenus' },
  { id: 'paiement', label: 'Prix, paiement et séquestre' },
  { id: 'pin', label: 'Code PIN et remise' },
  { id: 'livraison', label: 'Livraison' },
  { id: 'troc', label: 'Troc' },
  { id: 'obligations', label: 'Obligations des utilisateurs' },
  { id: 'interdits', label: 'Contenus et usages interdits' },
  { id: 'pi', label: 'Propriété intellectuelle' },
  { id: 'responsabilite', label: 'Responsabilité et garanties' },
  { id: 'suspension', label: 'Suspension et résiliation' },
  { id: 'litiges', label: 'Litiges et médiation' },
  { id: 'modification', label: 'Modification des CGU' },
  { id: 'droit', label: 'Droit applicable et contact' },
];

export default function CGU() {
  return (
    <LegalPage
      title="Conditions générales d’utilisation"
      subtitle="Les règles d’usage de Djassa Online, marketplace de revente et de troc entre particuliers et Boutiques Pro à Abidjan, Côte d’Ivoire."
      updatedAt="8 décembre 2026"
      toc={TOC}
    >
      <LegalSection id="objet" n={1} title="Objet et acceptation">
        <p>
          Les présentes conditions générales d’utilisation (« CGU ») encadrent l’accès et l’usage de la
          plateforme Djassa Online, accessible sur le web et en application mobile : mise en relation,
          publication d’annonces, achat, vente, troc et paiement sécurisé par séquestre.
        </p>
        <p>
          Créer un compte, publier une annonce ou conclure une transaction vaut acceptation pleine des
          CGU, des <Link className="font-semibold text-djassa-red underline underline-offset-4" to="/confidentialite">règles de confidentialité</Link> et
          des <Link className="font-semibold text-djassa-red underline underline-offset-4" to="/mentions-legales">mentions légales</Link>.
          L’utilisateur qui refuse ces documents doit cesser d’utiliser le service.
        </p>
        <p>
          Djassa Online est un intermédiaire technique de mise en relation et de séquestre de paiement :
          sauf mention contraire, il n’est ni le vendeur ni l’acquéreur des biens échangés.
        </p>
      </LegalSection>

      <LegalSection id="roles" n={2} title="Définitions et rôles">
        <ul className="list-disc space-y-1.5 pl-5">
          <li><strong>Particulier</strong> : utilisateur qui publie des annonces d’occasion, achète ou troque.</li>
          <li><strong>Vendeur Pro</strong> : professionnel disposant d’une boutique vérifiée, autorisé à vendre du neuf et à gérer ses stocks.</li>
          <li><strong>Livreur</strong> : utilisateur agréé qui assure la remise ou l’enlèvement d’une commande dans les zones couvertes.</li>
          <li><strong>Administrateur</strong> : équipe Djassa chargée de la modération, de la vérification et de l’arbitrage des litiges.</li>
          <li><strong>Séquestre</strong> : blocage des fonds chez le prestataire de paiement jusqu’à la remise confirmée.</li>
        </ul>
        <p>
          Les rôles sont attribués selon le profil vérifié et peuvent entraîner des accès différents :
          un compte particulier ne peut pas ouvrir de boutique ni publier d’article neuf.
        </p>
      </LegalSection>

      <LegalSection id="compte" n={3} title="Compte et sécurité">
        <p>
          L’utilisateur fournit des informations exactes et à jour (nom, e-mail, téléphone) et s’engage à
          les corriger sans délai. Un seul compte par personne est recommandé ; les comptes multiples
          servant à contourner une suspension peuvent être fermés.
        </p>
        <p>
          L’utilisateur est responsable de la confidentialité de ses identifiants et des actions faites
          depuis son compte. Toute connexion suspecte doit être signalée immédiatement au support.
        </p>
        <p>
          Les pièces d’identité transmises pour la vérification (KYC) des vendeurs Pro et des livreurs
          sont traitées dans les conditions décrites par la politique de confidentialité.
        </p>
      </LegalSection>

      <LegalSection id="annonces" n={4} title="Annonces et contenus">
        <p>
          Le vendeur décrit le bien avec exactitude : état, dimensions, défauts visibles, photos réelles
          et prix en francs CFA (FCFA). Une annonce trompeuse peut être retirée sans préavis.
        </p>
        <p>
          Les articles d’occasion sont vendus entre particuliers ; les articles neufs proviennent des
          Boutiques Pro vérifiées. Les produits réglementés, illicites ou dangereux sont interdits.
        </p>
        <p>
          Djassa peut modérer, masquer ou supprimer toute annonce qui manque aux présentes règles ou à la
          réglementation ivoirienne applicable.
        </p>
      </LegalSection>

      <LegalSection id="paiement" n={5} title="Prix, paiement et séquestre">
        <p>
          Les paiements s’effectuent en FCFA via Mobile Money (Wave, Orange Money, MTN, Moov) par
          l’intermédiaire du prestataire de paiement GeniusPay. Les montants affichés incluent le prix de
          l’article et, le cas échéant, les frais de sécurisation Djassa indiqués avant validation.
        </p>
        <p>
          Lors d’un achat sécurisé, les fonds sont encaissés puis bloqués en séquestre : le vendeur n’est
          payé qu’après remise effective et validation. En cas d’échec, de litige ou de remboursement, les
          fonds suivent les règles de la transaction (remboursement, arbitrage administrateur).
        </p>
        <p>
          L’utilisateur doit vérifier le récapitulatif (article, montant, vendeur, lieu) avant de payer.
          Aucun paiement ne doit être effectué en dehors des canaux officiels affichés par Djassa.
        </p>
      </LegalSection>

      <LegalSection id="pin" n={6} title="Code PIN et remise">
        <p>
          Le code PIN à 4 chiffres est l’outil de validation de la remise. Il est communiqué à l’acheteur
          par les canaux officiels et n’est <strong>jamais</strong> affiché en clair dans la plateforme,
          ni demandé par le vendeur ou un livreur avant remise.
        </p>
        <p>
          À la remise, l’acheteur vérifie l’article puis communique le PIN au vendeur (ou au livreur selon
          le mode de remise) pour libérer le séquestre. Un nombre limité d’essais est autorisé : au-delà,
          la transaction est verrouillée et un administrateur peut être saisi.
        </p>
        <p>
          Ne partagez jamais votre PIN par message, téléphone ou capture d’écran : aucune équipe Djassa
          légitime ne le demande avant la remise.
        </p>
      </LegalSection>

      <LegalSection id="livraison" n={7} title="Livraison">
        <p>
          La livraison peut être assurée par un livreur agréé ou par remise en main propre convenue entre
          les parties. Les zones, délais et frais éventuels sont indiqués avant la commande.
        </p>
        <p>
          À réception, l’acheteur vérifie le colis ; les dommages visibles doivent être signalés dans la
          plateforme au moment de la remise. Un retard ou une indisponibilité du livreur n’ouvre pas droit
          à un dédommagement supérieur aux montants effectivement payés pour la prestation.
        </p>
      </LegalSection>

      <LegalSection id="troc" n={8} title="Troc">
        <p>
          Le troc pur (sans soulte) repose sur une confirmation mutuelle des deux parties. Le troc mixte
          combine un bien et un complément en FCFA ; le complément suit alors le circuit séquestre décrit
          ci-dessus.
        </p>
        <p>
          Chaque partie décrit son bien avec la même exigence qu’une annonce classique. Toute contestation
          sur l’état d’un bien troqué est traitée comme un litige.
        </p>
      </LegalSection>

      <LegalSection id="obligations" n={9} title="Obligations des utilisateurs">
        <ul className="list-disc space-y-1.5 pl-5">
          <li>Ne pas usurper l’identité d’une autre personne ou d’une boutique.</li>
          <li>Ne pas contourner le séquestre (paiement hors plateforme, fausse remise).</li>
          <li>Ne pas harceler, menacer ou discriminer un autre utilisateur.</li>
          <li>Ne pas publier de données personnelles d’autrui sans consentement.</li>
          <li>Ne pas automatiser l’accès au service sans autorisation (scraping massif, bots).</li>
        </ul>
      </LegalSection>

      <LegalSection id="interdits" n={10} title="Contenus et usages interdits">
        <p>
          Sont notamment interdits : les produits illicites ou volés, les services financiers non agréés,
          les contenus violents, haineux, sexuels impliquant des mineurs, la contrefaçon, les tentatives
          de fraude ou d’hameçonnage, et tout contenu portant atteinte aux droits de tiers.
        </p>
        <p>
          Tout manquement peut entraîner le retrait du contenu, la suspension du compte et, si nécessaire,
          la transmission aux autorités compétentes.
        </p>
      </LegalSection>

      <LegalSection id="pi" n={11} title="Propriété intellectuelle">
        <p>
          La marque, le logo, l’interface et les textes de Djassa Online appartiennent à leur titulaire
          [À COMPLÉTER : raison sociale]. L’utilisateur concède à Djassa une licence non exclusive pour
          afficher les photos et descriptions qu’il publie, le temps de leur présence sur la plateforme.
        </p>
        <p>
          Toute reproduction de l’interface ou des contenus Djassa sans autorisation est interdite.
        </p>
      </LegalSection>

      <LegalSection id="responsabilite" n={12} title="Responsabilité et garanties">
        <p>
          Djassa met en œuvre des moyens raisonnables pour assurer la disponibilité du service, sans
          garantir une disponibilité continue : maintenance, panne réseau ou indisponibilité d’un
          prestataire de paiement peuvent l’interrompre temporairement.
        </p>
        <p>
          La plateforme ne garantit pas l’état des biens vendus entre particuliers ; les garanties légales
          du vendeur professionnel s’appliquent aux achats en Boutique Pro dans les conditions prévues
          par la réglementation ivoirienne. Dans les limites permises par la loi, la responsabilité de
          Djassa est plafonnée aux montants effectivement payés pour la transaction concernée.
        </p>
      </LegalSection>

      <LegalSection id="suspension" n={13} title="Suspension et résiliation">
        <p>
          L’utilisateur peut fermer son compte à tout moment depuis son espace ou en contactant le
          support, sous réserve des obligations légales de conservation (transactions, facturation).
        </p>
        <p>
          Djassa peut suspendre ou résilier un compte en cas de violation grave ou répétée des CGU, après
          notification quand la situation le permet. Une suspension de boutique peut être liée à
          l’expiration de l’abonnement Pro.
        </p>
      </LegalSection>

      <LegalSection id="litiges" n={14} title="Litiges et médiation">
        <p>
          En cas de désaccord sur une commande, l’acheteur ou le vendeur ouvre un litige depuis la transaction.
          Le séquestre est alors maintenu jusqu’à accord ou décision d’arbitrage d’un administrateur, sur
          la base des preuves fournies (photos, échanges, suivi de livraison).
        </p>
        <p>
          Les parties sont invitées à épuiser cette voie amiable avant toute action contentieuse. Une
          médiation facultative [À COMPLÉTER : médiateur ou plateforme de médiation] peut être proposée.
        </p>
      </LegalSection>

      <LegalSection id="modification" n={15} title="Modification des CGU">
        <p>
          Djassa peut faire évoluer les CGU pour suivre la loi, la sécurité ou de nouveaux services. La
          nouvelle version est datée et accessible en permanence ; l’usage continu après sa mise en ligne
          vaut acceptation, et une notification est faite pour les changements substantiels.
        </p>
      </LegalSection>

      <LegalSection id="droit" n={16} title="Droit applicable et contact">
        <p>
          Les CGU sont soumises au droit ivoirien. En cas de litige non résolu à l’amiable, les juridictions
          d’Abidjan sont compétentes, sauf règles impératives contraires.
        </p>
        <p>
          Contact : {supportContactLine('le service client, depuis votre espace Djassa Online')} · Siège : [À COMPLÉTER : adresse, Abidjan, Côte d’Ivoire].
        </p>
      </LegalSection>
    </LegalPage>
  );
}
