import { Link } from 'react-router-dom';
import LegalPage, { LegalSection } from '../../components/LegalPage';
import { supportContactLine } from '../../lib/supportContact';

const TOC = [
  { id: 'editeur', label: 'Éditeur du site' },
  { id: 'publication', label: 'Directeur de publication' },
  { id: 'hebergement', label: 'Hébergement' },
  { id: 'propriete', label: 'Propriété intellectuelle' },
  { id: 'marque', label: 'Marque et signes distinctifs' },
  { id: 'responsabilite', label: 'Responsabilité' },
  { id: 'signalement', label: 'Signalement de contenu' },
  { id: 'donnees', label: 'Données personnelles' },
  { id: 'litiges', label: 'Médiation et litiges' },
  { id: 'droit', label: 'Droit applicable' },
  { id: 'contact', label: 'Contact' },
];

export default function MentionsLegales() {
  return (
    <LegalPage
      title="Mentions légales"
      subtitle="Qui édite Djassa Online, qui héberge le service et comment nous joindre."
      updatedAt="8 décembre 2026"
      toc={TOC}
    >
      <LegalSection id="editeur" n={1} title="Éditeur du site">
        <ul className="list-disc space-y-1.5 pl-5">
          <li><strong>Nom commercial</strong> : Djassa Online</li>
          <li><strong>Raison sociale</strong> : [À COMPLÉTER : raison sociale]</li>
          <li><strong>Forme juridique et capital</strong> : [À COMPLÉTER]</li>
          <li><strong>RCCM</strong> : [À COMPLÉTER : numéro RCCM, Abidjan]</li>
          <li><strong>Siège social</strong> : [À COMPLÉTER : adresse], Abidjan, Côte d’Ivoire</li>
          <li><strong>Contact</strong> : {supportContactLine('le service client, depuis votre espace Djassa Online')}</li>
        </ul>
        <p>Activité : marketplace de revente et de troc, avec séquestre de paiement Mobile Money.</p>
      </LegalSection>

      <LegalSection id="publication" n={2} title="Directeur de publication">
        <p>
          [À COMPLÉTER : nom et qualité du directeur de publication], joignable à
          [À COMPLÉTER : adresse e-mail].
        </p>
      </LegalSection>

      <LegalSection id="hebergement" n={3} title="Hébergement">
        <p>
          Le service est hébergé par [À COMPLÉTER : nom de l’hébergeur], [À COMPLÉTER : adresse de l’hébergeur],
          [À COMPLÉTER : pays]. Les données applicatives sont hébergées dans l’Union européenne et en Côte d’Ivoire
          selon les services [À COMPLÉTER : à confirmer avec l’équipe technique].
        </p>
      </LegalSection>

      <LegalSection id="propriete" n={4} title="Propriété intellectuelle">
        <p>
          L’ensemble du site (structure, textes, illustrations, logo, code) est protégé par le droit de la
          propriété intellectuelle et appartient à Djassa Online ou à ses partenaires. Toute reproduction
          non autorisée est interdite.
        </p>
      </LegalSection>

      <LegalSection id="marque" n={5} title="Marque et signes distinctifs">
        <p>
          « Djassa Online » et son logo sont des signes distinctifs de la plateforme
          [À COMPLÉTER : statut de dépôt de marque]. Toute utilisation sans accord écrit est prohibée,
          sauf lien vers le site ou citation courte.
        </p>
      </LegalSection>

      <LegalSection id="responsabilite" n={6} title="Responsabilité">
        <p>
          Djassa s’efforce de publier des informations exactes mais ne peut garantir l’exhaustivité des
          contenus fournis par les utilisateurs. Les liens externes ne nous engagent pas quant à leur
          contenu.
        </p>
        <p>
          Le détail des responsabilités entre plateforme, vendeurs et acheteurs figure dans les
          {' '}<Link to="/cgu" className="font-semibold text-djassa-red underline underline-offset-4">conditions générales</Link>.
        </p>
      </LegalSection>

      <LegalSection id="signalement" n={7} title="Signalement de contenu">
        <p>
          Pour signaler une annonce illicite, un contenu choquant ou une atteinte à vos droits :
          [À COMPLÉTER : adresse e-mail de signalement], ou depuis le bouton « Signaler » de l’annonce
          quand il est disponible. Précisez l’URL, le motif et vos coordonnées.
        </p>
      </LegalSection>

      <LegalSection id="donnees" n={8} title="Données personnelles">
        <p>
          Les traitements, droits et contacts sont décrits dans la
          {' '}<Link to="/confidentialite" className="font-semibold text-djassa-red underline underline-offset-4">politique de confidentialité</Link>.
          Cadre de référence : loi ivoirienne n° 2013-450 relative à la protection des données à caractère
          personnel et CDP.
        </p>
      </LegalSection>

      <LegalSection id="litiges" n={9} title="Médiation et litiges">
        <p>
          Avant toute action judiciaire, les parties sont invitées à traiter le différend via le litige
          intégré à la transaction ou à contacter le support. Une médiation peut être proposée
          [À COMPLÉTER : médiateur ou plateforme de médiation].
        </p>
      </LegalSection>

      <LegalSection id="droit" n={10} title="Droit applicable">
        <p>
          Le site est soumis au droit ivoirien. Les juridictions d’Abidjan sont compétentes, sauf règles
          impératives contraires.
        </p>
      </LegalSection>

      <LegalSection id="contact" n={11} title="Contact">
        <p>
          Support : [À COMPLÉTER : adresse e-mail] · DPO : [À COMPLÉTER : adresse e-mail du DPO].
        </p>
      </LegalSection>
    </LegalPage>
  );
}
