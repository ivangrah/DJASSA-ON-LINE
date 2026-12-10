import LegalPage, { LegalSection } from '../../components/LegalPage';
import { supportContactLine } from '../../lib/supportContact';

const TOC = [
  { id: 'responsable', label: 'Responsable du traitement' },
  { id: 'cadre', label: 'Cadre de référence' },
  { id: 'donnees', label: 'Données collectées' },
  { id: 'finalites', label: 'Finalités' },
  { id: 'paiements', label: 'Paiements et séquestre' },
  { id: 'pin', label: 'Code PIN et secrets' },
  { id: 'cookies', label: 'Cookies et stockage' },
  { id: 'destinataires', label: 'Destinataires' },
  { id: 'transferts', label: 'Transferts hors Côte d’Ivoire' },
  { id: 'conservation', label: 'Durées de conservation' },
  { id: 'securite', label: 'Sécurité' },
  { id: 'droits', label: 'Vos droits' },
  { id: 'mineurs', label: 'Mineurs' },
  { id: 'modifications', label: 'Modifications' },
  { id: 'contact', label: 'Contact' },
];

export default function Confidentialite() {
  return (
    <LegalPage
      title="Politique de confidentialité"
      subtitle="Quelles données Djassa Online traite, pourquoi, combien de temps, et quels sont vos droits."
      updatedAt="8 décembre 2026"
      toc={TOC}
    >
      <LegalSection id="responsable" n={1} title="Responsable du traitement">
        <p>
          Le responsable du traitement est Djassa Online, [À COMPLÉTER : raison sociale], dont le siège
          est situé [À COMPLÉTER : adresse], Abidjan, Côte d’Ivoire. Le contact pour toute question sur
          vos données est le délégué à la protection des données (DPO) : {supportContactLine('le service client, depuis votre espace Djassa Online')}.
        </p>
      </LegalSection>

      <LegalSection id="cadre" n={2} title="Cadre de référence">
        <p>
          Djassa s’appuie sur la <strong>loi ivoirienne n° 2013-450 du 19 juin 2013</strong> relative à la
          protection des données à caractère personnel, ainsi que sur les recommandations de la
          <strong> CDP (Commission de Protection des Données)</strong>. Cette page décrit nos pratiques
          et ne constitue pas une attestation de conformité certifiée : une revue juridique est en cours.
        </p>
        <p>
          La présente politique couvre le site web, l’application mobile et les services associés
          (paiement, messagerie, livraison).
        </p>
      </LegalSection>

      <LegalSection id="donnees" n={3} title="Données collectées">
        <p>Selon votre usage, nous traitons les catégories suivantes :</p>
        <ul className="list-disc space-y-1.5 pl-5">
          <li><strong>Compte</strong> : nom, e-mail, téléphone, mot de passe haché, rôle (particulier, vendeur Pro, livreur, admin), photo ou initiales.</li>
          <li><strong>Vérification (KYC)</strong> : pièces d’identité et justificatifs des Boutiques Pro et des livreurs, uniquement si vous demandez ces statuts.</li>
          <li><strong>Transactions</strong> : montants en FCFA, références de paiement, statut de séquestre, dates, article concerné, identifiants acheteur/vendeur.</li>
          <li><strong>Messages et contenus</strong> : échanges avec le support ou les autres utilisateurs, annonces, photos publiées.</li>
          <li><strong>Données techniques</strong> : adresse IP, horodatage, type d’appareil, journaux de connexion et d’erreurs.</li>
          <li><strong>Préférences</strong> : panier, favoris, réglages (par exemple le son).</li>
        </ul>
        <p>
          Nous ne demandons pas de données de santé ou d’opinion politique, et rappelons qu’il ne faut
          jamais envoyer de code PIN par message.
        </p>
      </LegalSection>

      <LegalSection id="finalites" n={4} title="Finalités">
        <ul className="list-disc space-y-1.5 pl-5">
          <li>Créer et sécuriser votre compte, vous authentifier.</li>
          <li>Publier vos annonces et vous mettre en relation avec acheteurs, vendeurs et livreurs.</li>
          <li>Initialiser, sécuriser et suivre les paiements en séquestre, éditer reçus et factures.</li>
          <li>Vérifier l’identité des comptes professionnels et des livreurs.</li>
          <li>Prévenir la fraude, lutter contre les abus et répondre aux litiges.</li>
          <li>Respecter nos obligations légales (comptabilité, réquisitions des autorités).</li>
          <li>Améliorer le service (mesures agrégées, corrections d’erreurs).</li>
        </ul>
        <p>
          Ces traitements reposent selon le cas sur l’exécution du contrat, votre consentement, notre
          intérêt légitime à sécuriser la plateforme ou une obligation légale.
        </p>
      </LegalSection>

      <LegalSection id="paiements" n={5} title="Paiements et séquestre">
        <p>
          Les paiements Mobile Money sont opérés avec <strong>GeniusPay</strong> et les opérateurs
          (Wave, Orange Money, MTN, Moov). Ils reçoivent les informations nécessaires à la transaction
          (montant, référence, numéro de paiement) et appliquent leur propre politique de confidentialité.
        </p>
        <p>
          Djassa conserve le statut de séquestre et les références utiles au suivi et aux reçus ; les
          coordonnées de paiement complètes ne sont pas stockées dans nos bases quand le prestataire peut
          les gérer.
        </p>
      </LegalSection>

      <LegalSection id="pin" n={6} title="Code PIN et secrets">
        <p>
          Le code PIN à 4 chiffres n’est jamais stocké en clair ni renvoyé par l’API : il est conservé
          sous forme hachée avec un secret serveur, et les tentatives sont limitées et journalisées.
          Il n’apparaît jamais dans les reçus, les factures ou les messages.
        </p>
      </LegalSection>

      <LegalSection id="cookies" n={7} title="Cookies et stockage">
        <p>
          Nous utilisons des cookies et stockages strictement nécessaires : session HttpOnly pour rester
          connecté, protection anti-CSRF, préférences locales (panier, son, affichage). Aucune publicité
          comportementale n’est activée dans le produit actuel.
        </p>
        <p>
          Vous pouvez supprimer ou bloquer ces stockages dans votre navigateur ; certaines fonctions
          (connexion, panier) peuvent alors cesser de fonctionner.
        </p>
      </LegalSection>

      <LegalSection id="destinataires" n={8} title="Destinataires">
        <p>
          Les données sont accessibles aux équipes habilitées de Djassa, aux prestataires techniques qui
          nous accompagnent (hébergement, paiement, e-mail/SMS, livraison) sous contrat et pour les seuls
          besoins du service, ainsi qu’aux autres utilisateurs pour ce qui est public (annonces, nom de
          boutique, messages que vous envoyez).
        </p>
        <p>
          Nous ne vendons pas vos données. Les autorités judiciaires ou de régulation peuvent en recevoir
          sur réquisition légale.
        </p>
      </LegalSection>

      <LegalSection id="transferts" n={9} title="Transferts hors Côte d’Ivoire">
        <p>
          Certains prestataires peuvent héberger ou traiter des données en dehors de la Côte d’Ivoire, dans
          ce cas encadrés par des garanties contractuelles appropriées. [À COMPLÉTER : liste des pays de
          destination et garanties retenues après revue juridique.]
        </p>
      </LegalSection>

      <LegalSection id="conservation" n={10} title="Durées de conservation">
        <ul className="list-disc space-y-1.5 pl-5">
          <li><strong>Compte actif</strong> : pendant la durée d’utilisation, puis suppression ou anonymisation après fermeture.</li>
          <li><strong>Transactions, factures et reçus</strong> : pendant la durée légale de conservation comptable applicable en Côte d’Ivoire [À COMPLÉTER : durée exacte validée par le conseil juridique].</li>
          <li><strong>KYC</strong> : pendant la relation professionnelle, puis selon les obligations applicables aux prestataires de paiement.</li>
          <li><strong>Journaux techniques et sécurité</strong> : durée limitée, proportionnée à la prévention de la fraude.</li>
          <li><strong>Panier, favoris, réglages</strong> : supprimés avec le compte ou réinitialisables à tout moment.</li>
        </ul>
      </LegalSection>

      <LegalSection id="securite" n={11} title="Sécurité">
        <p>
          Mesures en place : mots de passe hachés, PIN haché avec secret serveur et nombre d’essais limité,
          vérification des webhooks de paiement, séparation des services et de leurs bases, en-têtes de
          sécurité, contrôle des rôles par le gateway, sauvegardes.
        </p>
        <p>
          Aucun système n’est infaillible : si vous constatez un comportement suspect (message demandant votre PIN,
          page imitant Djassa), signalez-le au support sans transmettre de secret.
        </p>
      </LegalSection>

      <LegalSection id="droits" n={12} title="Vos droits">
        <p>
          Dans les conditions de la loi n° 2013-450, vous disposez des droits d’accès, de rectification,
          de suppression, d’opposition et de portabilité sur vos données, ainsi que du droit de saisir la
          CDP en cas de difficulté.
        </p>
        <p>
          Pour exercer ces droits : {supportContactLine('le service client, depuis votre espace')} ou depuis votre espace. Une preuve
          d’identité peut être demandée en cas de doute raisonnable. Nous répondons dans les délais prévus
          par la loi.
        </p>
      </LegalSection>

      <LegalSection id="mineurs" n={13} title="Mineurs">
        <p>
          Le service s’adresse aux personnes majeures ou aux mineurs autorisés par leur représentant légal.
          Les comptes de mineurs non autorisés peuvent être suspendus.
        </p>
      </LegalSection>

      <LegalSection id="modifications" n={14} title="Modifications">
        <p>
          Cette politique est datée et peut évoluer avec la loi ou les services. Les changements
          substantiels sont notifiés dans la plateforme.
        </p>
      </LegalSection>

      <LegalSection id="contact" n={15} title="Contact">
        <p>
          DPO / support : {supportContactLine('le service client, depuis votre espace Djassa Online')} · Adresse postale : [À COMPLÉTER : siège, Abidjan, Côte d’Ivoire].
        </p>
      </LegalSection>
    </LegalPage>
  );
}
