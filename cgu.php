<?php
require_once __DIR__ . '/config.php';          // paramètres société (identité de l'éditeur)
require_once __DIR__ . '/includes-public.php';
// Éditeur du Service : nom légal saisi dans Assokit › Paramètres société (pub_legal_identity ;
// « RBPS » tant qu'il n'est pas renseigné). Calculé une fois, échappé, repris dans tous les articles.
$editeur = pub_legal_identity()['name'];
$editeur_h = pub_h($editeur);
// ak_billing_hidden() : page vue dans l'application mobile (ou par un compte de démonstration). Le
// contrat reste le même, mais l'app ne décrit ni le mode de paiement ni le lien Tarifs (masqué par
// l'app, ce qui laissait « décrites sur la page  : ») : Apple 3.1.1 / 3.1.3 f, paiements Google Play.
require_once __DIR__ . '/app-context.php';
$cgu_in_app = ak_billing_hidden();
// Grille 2026 : prix HT et volumes lus comme sur /tarifs (includes-pricing.php, dernier relevé en base)
require_once __DIR__ . '/includes-pricing.php';
$cgu_grid = ak_pricing_state();
$cgu_vol = function (string $slug) use ($cgu_grid): string {
    $p = $cgu_grid['plans'][$slug];
    $f = fn($n) => number_format((int)$n, 0, ',', "\u{00A0}");
    return ($p['adherents'] === null ? 'membres sans plafond' : 'jusqu’à ' . $f($p['adherents']) . ' membres (bureau compris)')
        . ', ' . ($p['managers'] === null ? 'gestionnaires sans plafond' : $f($p['managers']) . ' gestionnaires')
        . ', ' . ($p['ai'] === null ? 'crédits IA fixés au devis' : $f($p['ai']) . ' crédits IA par mois')
        . ' et ' . ($p['emails'] === null ? 'e-mails fixés au devis' : $f($p['emails']) . ' e-mails par mois');
};
// Option « Site internet Assokit » (article 4 bis, version complète seulement) : prix lus comme sur /tarifs
// (ak_site_option_price : base, sinon dernier relevé) ; cités seulement quand l'option est proposée à la vente.
$cgu_site = ak_site_option_price();

render_public_head([
    'title'       => 'Conditions générales d\'utilisation et de vente',
    'description' => 'Conditions générales d\'utilisation et de vente du service Assokit.',
    'path'        => '/cgu',
]);
render_public_nav('');
?>
<section class="pub-hero" style="padding: 50px 0 20px;">
  <div class="pub-container">
    <div class="pub-breadcrumb"><a href="/">Accueil</a><span class="pub-breadcrumb-sep">›</span><strong style="color:var(--c-encre);">CGU / CGV</strong></div>
    <h1 class="pub-h1" style="font-size:36px;">Conditions générales</h1>
    <?php /* Date de version du texte (dernière modification) : à changer seulement quand le texte change */ ?>
    <p class="pub-tagline">Version du 02/12/2026</p>
  </div>
</section>
<section class="pub-section" style="padding-top:0;">
  <div class="pub-container-narrow">
    <article class="pub-article-content">
      <h2>1. Objet</h2>
      <p>Les présentes conditions générales (CGU/CGV) régissent l'utilisation du service Assokit, édité par <?= $editeur_h ?>, accessible à l'adresse <a href="https://assokit.fr">assokit.fr</a>. En s'inscrivant, l'utilisateur accepte sans réserve les présentes conditions.</p>

      <h2>2. Définitions</h2>
      <ul>
        <li><strong>Service</strong> : la plateforme Assokit et ses fonctionnalités</li>
        <li><strong>Utilisateur</strong> : toute personne physique ou morale utilisant le Service</li>
        <li><strong>Compte</strong> : espace personnel créé lors de l'inscription</li>
        <li><strong>Contenu</strong> : données, textes, fichiers téléversés ou générés par l'Utilisateur</li>
      </ul>

      <h2>3. Inscription et compte</h2>
      <p>L'inscription est ouverte aux associations loi 1901, TPE, indépendants et autres structures professionnelles. L'Utilisateur s'engage à fournir des informations exactes et à les maintenir à jour.</p>
      <p>La création d’un espace peut être soumise à la validation de notre équipe (c’est le cas d’une demande faite depuis l’application iPhone) : la demande est examinée sous 48 heures, l’espace n’est utilisable qu’après sa validation, et l’Utilisateur est prévenu par e-mail de l’activation comme d’un éventuel refus. Tant qu’elle n’est pas validée, ou après un refus, l’Utilisateur peut retirer sa demande à tout moment (page <a href="/retirer-demande">Retirer ma demande</a>, aussi accessible dans l’application)&nbsp;: son compte est supprimé et les informations transmises sont effacées immédiatement.</p>

<?php if ($cgu_in_app): ?>
      <h2>4. Conditions commerciales</h2>
      <p>Les conditions commerciales du Service (formule, durée, prix) sont convenues avec la structure (association, entreprise) lors de sa souscription, et décrites sur notre site, dans la version complète de ces conditions générales. Toute modification de prix est annoncée par e-mail au moins 30 jours avant son application ; la structure qui la refuse peut résilier avant son entrée en vigueur. En cas de défaut de paiement, l'accès peut être suspendu après un préavis de 15 jours.</p>
      <p>Certaines options peuvent comporter une durée minimale d'engagement, indiquée lors de leur souscription sur notre site.</p>
<?php else: ?>
      <h2 id="paiement">4. Formules, essai, tarifs et paiement</h2>
      <p>Le Service est proposé selon quatre formules publiques, décrites sur la page <a href="/tarifs">Tarifs</a>, et un essai gratuit :</p>
      <ul>
        <li><strong>Essentiel</strong> : <?= pub_h(ak_plan_price('ak-essentiel')['per_month']) ?>, <?= pub_h($cgu_vol('ak-essentiel')) ?>.</li>
        <li><strong>Pro</strong> : <?= pub_h(ak_plan_price('assokit')['per_month']) ?>, <?= pub_h($cgu_vol('assokit')) ?>.</li>
        <li><strong>Équipe</strong> : <?= pub_h(ak_plan_price('ak-equipe')['per_month']) ?>, <?= pub_h($cgu_vol('ak-equipe')) ?> ; elle inclut aussi une séance de prise en main d’une heure en visio et la reprise d’un fichier d’adhérents (tableur CSV ou Excel, une fois, à demander dans les 3 mois suivant la souscription).</li>
        <li><strong>Sur-mesure</strong> : offre sur devis pour les structures qui dépassent les volumes de la formule Équipe, et pour les fédérations, ligues, comités, têtes de réseau, collectivités territoriales et intercommunalités qui suivent plusieurs structures, régie par les conditions particulières du devis accepté (volumes, prix et modalités de paiement).</li>
        <li><strong>Essai Pro</strong> : essai gratuit de 14 jours, sans carte bancaire, donnant accès aux fonctions de la formule Pro (pendant l’essai : 100 crédits IA, envois d’e-mails et imports plafonnés). Les fonctions et les volumes propres à la formule Équipe ne font pas partie de l’essai. L’essai ne se transforme jamais en abonnement payant sans action de l’Utilisateur : à son terme, sans souscription, aucun montant n’est prélevé, les données sont conservées et l’espace passe en <strong>accès limité</strong> jusqu’à la souscription d’une formule. L’Utilisateur qui souscrit pendant l’essai garde tous ses jours d’essai (voir ci-dessous).</li>
      </ul>
      <p>Le contenu de chaque formule (fonctions et volumes) est décrit dans l’<a href="#annexe-formules">annexe des présentes</a>, datée ; la page <a href="/tarifs">Tarifs</a> le présente de façon commerciale. Une fonction ajoutée ensuite à une formule s’ajoute à cette annexe ; toute réduction suit la règle des 30 jours ci-dessous. <strong>1 crédit IA</strong> = 1 texte rédigé, 1 réponse du copilote ou 1 justificatif lu ; les tâches de fond (tri de la boîte mail, priorités du jour préparées automatiquement, coach hebdomadaire) ne consomment pas de crédit. Sont comptés dans les <strong>e-mails</strong> : diffusions, invitations, convocations d’AG et relances ; les factures et devis envoyés un par un ne sont jamais comptés. Les compteurs mensuels repartent à zéro le 1er de chaque mois. Une offre réservée à certains clients (par exemple une offre de fidélité) est régie par les conditions communiquées par e-mail à ces clients, et à défaut par les présentes.</p>
      <p><strong>Accès limité</strong> : à la fin d’un essai non suivi d’une souscription, après la résiliation de l’abonnement ou après un impayé non régularisé, l’espace passe en accès limité ; les données restent conservées et exportables, et l’Utilisateur peut choisir une formule à tout moment.<?php if (defined('AK_DEMARRAGE_READONLY_LIVE') && AK_DEMARRAGE_READONLY_LIVE): ?> En accès limité, l’espace est consultable et exportable, mais rien ne peut plus y être créé, modifié ni envoyé ; les pages de cotisation déjà diffusées restent ouvertes 60 jours après le passage en accès limité.<?php endif; ?></p>
      <p>Les prix sont exprimés <strong>hors taxes (HT)</strong>. <?= pub_h(ak_vat_note()) ?> Si la TVA devient applicable, son taux en vigueur s’ajoute au prix HT et le montant toutes taxes comprises (TTC) est indiqué avant tout paiement.</p>
      <p><strong>Changement de formule</strong> : l’Utilisateur peut changer de formule à tout moment, depuis son espace lorsque cette fonction y est proposée, ou sur simple demande au support. Une montée vers une formule supérieure prend effet immédiatement (au prorata en cas de paiement par carte) ; une baisse prend effet à la fin de la période mensuelle déjà payée. Une baisse de formule, ou le choix d’une formule à la fin de l’essai, n’est possible que si les membres (bureau compris) et les gestionnaires de l’Utilisateur tiennent dans les limites de cette formule ; rien n’est jamais supprimé.</p>
      <p>L’abonnement est <strong>mensuel</strong> (il n’existe pas de formule annuelle). Il est payable d’avance chaque mois, via notre partenaire de paiement sécurisé (Stripe), par <strong>carte bancaire</strong>, <strong>Apple Pay</strong>, <strong>Google Pay</strong> ou <strong>prélèvement SEPA</strong>, ou, sur accord, sur facture par virement. Le prélèvement SEPA repose sur un mandat donné lors de la souscription ; chaque prélèvement est annoncé par e-mail au moins 2 jours avant sa date, et sa confirmation par la banque peut prendre quelques jours ouvrés.</p>
      <p>Souscrire pendant l’essai gratuit <strong>ne l’interrompt pas</strong> : l’Utilisateur garde tous ses jours d’essai. Le moyen de paiement (carte bancaire, Apple Pay, Google Pay ou mandat de prélèvement SEPA) est enregistré le jour de la souscription, <strong>sans aucun prélèvement</strong> ; le premier mois est prélevé <strong>automatiquement le jour de la fin de l’essai</strong>, date à laquelle l’abonnement commence. Un e-mail rappelle cette date et ce montant trois jours avant (pour une souscription faite moins de trois jours avant la fin de l’essai, l’e-mail de confirmation de la souscription en tient lieu). Jusqu’à cette date, l’Utilisateur peut <strong>annuler sa souscription sans frais</strong> (rubrique « Mon abonnement ») : aucun montant n’est alors prélevé et l’essai se termine normalement à sa date. Lorsque l’essai se termine dans moins de 48 heures, ou une fois l’essai terminé, le premier mois est prélevé le jour de la souscription.</p>
      <p>L’abonnement se renouvelle ensuite automatiquement <strong>chaque mois à la date anniversaire</strong> du premier prélèvement, jusqu’à sa résiliation. Les factures sont mises à disposition dans l’espace de l’Utilisateur (rubrique « Mon abonnement »).</p>
      <p>Toute hausse de prix, comme toute réduction des fonctions ou des volumes d’une formule, est annoncée par e-mail au moins <strong>30 jours</strong> avant son application à un abonnement en cours ; l’Utilisateur qui la refuse peut résilier avant son entrée en vigueur.</p>
      <p><strong>Paiement refusé</strong> (y compris le premier prélèvement à la fin de l’essai) : l’Utilisateur est prévenu par e-mail et dispose de <strong>15 jours</strong> pour régulariser (mise à jour de la carte ou règlement de la facture), pendant lesquels l’accès est maintenu. Sans régularisation à l’issue de ce délai, certaines fonctionnalités (Assistant IA, diffusion d’e-mails) sont bloquées ; si les nouvelles tentatives de prélèvement échouent aussi, l’abonnement est arrêté et le compte passe en accès limité, ses données restant conservées. L’Utilisateur en est informé par e-mail et peut reprendre un abonnement à tout moment.</p>
      <p>Le Service est réservé aux structures (associations, entreprises, indépendants) qui l’utilisent pour leur organisation ; il n’est pas destiné aux consommateurs. Le droit de rétractation prévu pour les consommateurs (art. L221-18 du Code de la consommation) ne s’applique donc pas ; l’essai gratuit de 14 jours permet d’évaluer le Service avant tout paiement.</p>

      <!-- Article 4 bis (option Site internet, version du 12/11/2026) : à faire relire par un juriste avant
           l'ouverture commerciale de l'option (durée minimale, frais de création non remboursables, impayé,
           rôle d'hébergeur au sens de la LCEN et du règlement européen sur les services numériques). -->
      <h2 id="option-site-internet">4 bis. Option « Site internet Assokit »</h2>
      <p>L’option « Site internet Assokit » est un service facultatif, distinct des formules : <?= $editeur_h ?> prépare, met en ligne et héberge un site internet de présentation de la structure, que la structure modifie et republie ensuite elle-même depuis son espace.</p>
      <ul>
        <li><strong>Souscription.</strong> L’option est commandée depuis l’espace de la structure (rubrique « Mon abonnement »), par un administrateur, lorsque la structure est abonnée à une formule payante : Essentiel, Pro, Équipe, offre fondateur ou Sur-mesure. Elle ne peut pas être commandée pendant un essai gratuit tant qu’aucune formule n’a été souscrite. La commande vaut acceptation du présent article, dans sa version en vigueur à cette date.</li>
        <li><strong>Contenu du site.</strong> Le site présente la structure à partir des informations qu’elle saisit (présentation, activités, horaires, lieux, contact) et de celles de son espace qu’elle choisit d’y afficher (événements, projets, campagnes d’adhésion et de dons), ainsi que ses mentions légales. Il est accessible à l’adresse <code>https://assokit.fr/site/&lt;identifiant&gt;</code>, l’identifiant étant choisi lors de la commande. Le nom de domaine personnel (par exemple « www.mon-association.fr ») n’est pas inclus.</li>
        <li><strong>Prix.</strong> L’option comprend des frais de création, payés une fois à la commande, puis une mensualité<?= !empty($cgu_site['sellable']) ? ' : ' . pub_h($cgu_site['setup_label']) . ' de création, puis ' . pub_h($cgu_site['monthly_label']) . ' à la date de la présente version' : '' ?>. <?= pub_h(ak_vat_note()) ?> Le prix applicable est celui indiqué avant la commande ; il reste le même pendant toute la durée minimale. L’option fait l’objet d’un abonnement et de factures distincts de ceux de la formule.</li>
        <li><strong>Paiement.</strong> Par carte bancaire, en paiement sécurisé par Stripe : les frais de création et la première mensualité sont réglés à la commande, puis la mensualité est prélevée chaque mois à la date anniversaire. Par virement, lorsque le paiement par carte n’est pas proposé : une facture des frais de création et une facture de la première mensualité sont émises à la commande, puis une facture chaque mois.</li>
        <li><strong>Durée minimale.</strong> L’option est souscrite pour une durée minimale de 12 mois à compter du début de la première mensualité (paiement de la commande par carte, ou date de la première facture mensuelle en cas de paiement par virement). À l’issue de cette période, elle se poursuit de mois en mois et reste résiliable à tout moment. Aucune hausse de prix ne s’applique pendant la durée minimale ; ensuite, la règle des 30 jours de l’article 4 s’applique.</li>
        <li><strong>Résiliation.</strong> La structure peut demander la résiliation de l’option à tout moment depuis son espace. L’engagement court jusqu’à son terme : une résiliation demandée pendant la durée minimale prend effet à la fin de celle-ci, les mensualités restant dues jusque-là ; demandée ensuite, elle prend effet à la fin de la période mensuelle en cours, déjà payée. La date d’effet est indiquée dans l’espace et confirmée par e-mail. Aucune autre somme n’est due.</li>
        <li><strong>Frais de création.</strong> Ils rémunèrent la préparation et la mise en ligne du site ; ils ne sont pas remboursables une fois le site préparé.</li>
        <li><strong>Mise en ligne.</strong> <?= $editeur_h ?> prépare le site à partir des informations fournies par la structure et le met en ligne, sans délai garanti. La structure le modifie et le republie ensuite elle-même depuis son espace.</li>
        <li><strong>Responsabilité du contenu.</strong> La structure est l’éditrice de son site : elle est seule responsable de son contenu (textes, images, liens) et des mentions légales qui doivent y figurer, qu’elle renseigne et tient à jour. L’article 7 (obligations de l’Utilisateur, contenus inacceptables) s’applique au site. <?= $editeur_h ?> en est l’hébergeur : un contenu manifestement illicite qui lui est signalé peut être retiré, ou le site mis hors ligne. Un espace suspendu n’a plus de site accessible au public.</li>
        <li><strong>Hébergement.</strong> Le site est hébergé en France, avec le reste du Service (article 6).</li>
        <li><strong>Défaut de paiement.</strong> En cas de paiement refusé ou de facture impayée, la structure est prévenue par e-mail et dispose de <strong>15 jours</strong> pour régulariser. Sans régularisation, le site est mis hors ligne ; son contenu est conservé et le site est remis en ligne après régularisation. Les mensualités de la durée minimale restent dues.</li>
        <li><strong>Lien avec la formule.</strong> Une fois commandée, l’option ne dépend plus de la formule : si l’abonnement à la formule prend fin, l’option continue jusqu’à sa résiliation et le site reste en ligne ; en accès limité, il ne peut plus être modifié ni republié.</li>
        <li><strong>Fin de l’option.</strong> À la fin de l’option, le site est mis hors ligne. Son contenu reste conservé tant que l’espace de la structure existe ; une nouvelle commande permet de le remettre en ligne.</li>
      </ul>
<?php endif; ?>

      <h2>5. Propriété des données</h2>
      <p><strong>Vos données vous appartiennent.</strong> <?= $editeur_h ?> ne s'octroie aucun droit sur les données téléversées par l'Utilisateur. Un export complet est disponible à tout moment.</p>

      <h2>6. Engagements de <?= $editeur_h ?></h2>
      <ul>
        <li>Disponibilité de service supérieure à 99% sur l'année</li>
        <li>Hébergement en France (O2Switch, Clermont-Ferrand)</li>
        <li>Sauvegardes quotidiennes des données</li>
        <li>Support utilisateur en moins de 24h ouvrées</li>
        <li>Conformité RGPD</li>
      </ul>

      <h2>7. Obligations de l'Utilisateur</h2>
      <p>L'Utilisateur s'engage à utiliser le Service conformément à la loi française et aux bonnes mœurs. Il est responsable des contenus qu'il téléverse et de la confidentialité de ses identifiants.</p>
      <p>Sont notamment interdits :</p>
      <ul>
        <li>L'utilisation du Service à des fins illégales</li>
        <li>Le téléversement de contenus protégés par droits d'auteur sans autorisation</li>
        <li>L'envoi de spam ou de communications non sollicitées</li>
        <li>Les tentatives d'intrusion ou de surcharge du Service</li>
      </ul>

      <h3 id="contenus-inacceptables">Contenus inacceptables et signalements : tolérance zéro</h3>
      <p><?= $editeur_h ?> applique une <strong>tolérance zéro</strong> envers les contenus inacceptables et les utilisateurs abusifs. Sont notamment interdits, dans les messages, les documents et tout contenu partagé sur le Service : les contenus illicites, haineux ou discriminatoires, le harcèlement et les menaces, les contenus à caractère sexuel, les contenus violents, les propos diffamatoires ou injurieux, ainsi que le spam.</p>
      <p><strong>Signaler un contenu</strong> : dans l’application, appuyez longuement sur un message, puis touchez <strong>« Signaler ce message »</strong> ; vous pouvez aussi masquer les messages de son auteur. Sur le site comme dans l’application, vous pouvez également écrire au support (rubrique « Support ») ou à <a href="mailto:contact@assokit.fr?subject=Signalement">contact@assokit.fr</a>.</p>
      <p>Tout signalement est <strong>examiné sous 24 heures</strong>. Un contenu contraire aux présentes conditions est <strong>retiré</strong>, et son auteur peut être <strong>exclu</strong> du Service (compte désactivé), sans préjudice des signalements aux autorités compétentes lorsque la loi l’impose.</p>

      <h2 id="resiliation">8. Résiliation</h2>
      <p>L’abonnement est <strong>sans engagement de durée</strong><?= $cgu_in_app ? ' (hors options à durée minimale, voir l’article 4)' : ' (hors option Site internet, voir <a href="#option-site-internet">article 4 bis</a>)' ?>. L'Utilisateur peut le résilier à tout moment, sans frais, <?= $cgu_in_app ? 'depuis son espace sur le site' : 'depuis son espace (rubrique « Mon abonnement »)' ?> ou par e-mail. La résiliation prend effet à la <strong>fin de la période mensuelle en cours</strong>, déjà payée : l’accès à la formule est maintenu jusqu’à cette date et aucun nouveau prélèvement n’a lieu. Aucun remboursement au prorata n’est effectué pour la période entamée. La résiliation est confirmée par e-mail, avec la date de fin d’accès.<?= $cgu_in_app ? '' : ' Une souscription faite pendant l’essai gratuit peut être annulée sans frais jusqu’au premier prélèvement (§ 4) : rien n’est prélevé et l’essai continue jusqu’à sa fin.' ?></p>
      <p>Après la résiliation de l’abonnement, le compte passe en accès limité : les données restent conservées et exportables, et l’Utilisateur peut reprendre un abonnement à tout moment.</p>
      <p><strong>Suppression d’un compte personnel par son titulaire</strong> (depuis son espace, sur le site ou dans l’application) : les données d’identification du compte sont anonymisées immédiatement et la connexion n’est plus possible ; il appartient donc à l’Utilisateur d’exporter ses données avant (Paramètres › Compte). Les contenus qu’il a partagés dans son association restent dans les dossiers de celle-ci, signés « Compte supprimé », tant que l’association utilise le Service. Un compte retiré par un administrateur de l’association reste 30 jours dans la corbeille de l’association, puis il est anonymisé de la même façon.</p>
      <p><strong>Fermeture de l’espace d’une association</strong> (sur demande à <a href="mailto:contact@assokit.fr">contact@assokit.fr</a>, ou depuis l’application, Paramètres › Supprimer mon compte, quand le compte est le seul de l’association) : <?= $editeur_h ?> conserve les données 30 jours pour permettre de les exporter, puis les supprime définitivement, à l’exception des pièces comptables, conservées 10 ans (obligation comptable). Le détail figure sur la page <a href="/suppression-compte">Supprimer votre compte</a>.</p>

      <h2>9. Propriété intellectuelle</h2>
      <p>Le Service — son code source, sa conception, son architecture, ses interfaces, ses textes, ses bases de données, sa marque et son identité visuelle — est la propriété exclusive de <strong>Raphaël Badr Pujol-Siwane</strong>, auteur et titulaire de l'ensemble des droits de propriété intellectuelle qui s'y attachent, y compris ceux portant sur l'innovation qu'il met en œuvre. <?= $editeur_h ?> exploite le Service sur autorisation du titulaire des droits.</p>
      <p>« Assokit » est une <strong>marque déposée</strong> auprès de l'INPI sous le numéro national <strong>26 5259962</strong> (dépôt du 20 mai 2026). Le logo et l'identité visuelle sont protégés au même titre.</p>
      <p>Aucune licence n'est accordée à l'Utilisateur en dehors d'un droit d'usage personnel, non exclusif et non cessible du Service pendant la durée de son abonnement. Sont notamment interdites, sans autorisation écrite préalable : la reproduction, l'adaptation, la traduction, la diffusion, la mise à disposition de tiers, la décompilation en dehors des cas prévus par la loi, ainsi que l'extraction ou la réutilisation substantielle des bases de données.</p>
      <p>Les contenus téléversés par l'Utilisateur (données de son association, documents, fichiers) restent sa propriété pleine et entière. L'ensemble est régi par le droit français, et notamment par le Code de la propriété intellectuelle. Voir également les <a href="/mentions-legales">mentions légales</a>.</p>

      <h2>10. Limitation de responsabilité</h2>
      <p><?= $editeur_h ?> ne pourra être tenue responsable des dommages indirects (perte d'exploitation, perte de bénéfices, etc.) résultant de l'utilisation du Service. Sa responsabilité est en tout état de cause limitée au montant des sommes versées par l'Utilisateur sur les 12 derniers mois.</p>

      <h2 id="integrations">11. Intégrations tierces (Google API)</h2>
      <p>Le Service propose des intégrations optionnelles avec des services tiers, notamment <strong>Google Calendar</strong>, qui sont soumises aux conditions d'utilisation du fournisseur tiers concerné.</p>
      <p><strong>Connexion Google Calendar :</strong> en activant cette intégration, l'Utilisateur autorise Assokit à accéder à son compte Google via le protocole sécurisé OAuth 2.0, dans la limite des autorisations (« scopes ») demandées :</p>
      <ul>
        <li><code>auth/calendar.events</code> — lecture et écriture des événements du calendrier sélectionné par l'Utilisateur, à des fins de synchronisation avec son espace Assokit.</li>
        <li><code>auth/userinfo.email</code> — identification du compte Google connecté.</li>
      </ul>
      <p>L'utilisation et le transfert des données reçues des API Google par Assokit respectent la <a href="https://developers.google.com/terms/api-services-user-data-policy" target="_blank" rel="noopener">Google API Services User Data Policy</a>, y compris les exigences de <strong>Limited Use</strong>. Les conditions détaillées d'usage des données Google figurent dans notre <a href="/confidentialite#google-api">politique de confidentialité — section 12</a>.</p>
      <p>L'Utilisateur peut révoquer cette autorisation à tout moment depuis son espace Assokit (Paramètres → Intégrations → Déconnecter) ou depuis son compte Google (<a href="https://myaccount.google.com/permissions" target="_blank" rel="noopener">myaccount.google.com/permissions</a>).</p>
      <p><?= $editeur_h ?> ne saurait être tenue responsable d'une indisponibilité, d'une limitation, d'une modification ou d'une suppression des API Google indépendante de sa volonté.</p>

      <h2 id="paiements-en-ligne">11 bis. Paiements en ligne reçus par l’Utilisateur (Stripe Connect)</h2>
      <p>Le Service permet à la structure (association, entreprise) de faire payer en ligne, par carte bancaire, Apple Pay, Google Pay ou prélèvement SEPA, ses propres <strong>factures</strong>, <strong>cotisations</strong> et <strong>dons</strong>, par l’intermédiaire du prestataire de paiement <strong>Stripe</strong> (Stripe Payments Europe, Ltd., Irlande).</p>
      <ul>
        <li><strong>Compte Stripe de la structure.</strong> Pour activer cette fonction, la structure ouvre son propre compte Stripe depuis son espace (« Paiements en ligne ») et accepte, auprès de Stripe, les conditions de service de Stripe (<a href="https://stripe.com/fr/legal/ssa" target="_blank" rel="noopener">accord de services Stripe</a>, y compris l’accord applicable aux comptes connectés). Stripe vérifie son identité, celle de son représentant légal et son compte bancaire.</li>
        <li><strong>La structure est le vendeur.</strong> Elle est seule bénéficiaire des paiements : les fonds sont versés directement par le payeur sur le compte Stripe de la structure, puis par Stripe sur son compte bancaire. Elle reste seule responsable de ce qu’elle vend ou collecte, de ses prix, de ses factures, de ses remboursements, des contestations de paiement et de ses obligations comptables, fiscales et, le cas échéant, de délivrance des reçus fiscaux (Assokit n’émet aucun reçu fiscal).</li>
        <li><strong>Assokit est un intermédiaire technique.</strong> <?= $editeur_h ?> fournit le logiciel qui affiche les liens de paiement et enregistre les paiements reçus ; elle n’encaisse, ne détient et ne transfère aucun fonds, n’est pas un prestataire de services de paiement et n’est pas partie aux transactions entre la structure et ses payeurs.</li>
        <li><strong>Frais.</strong> Les frais de Stripe sont à la charge de la structure et prélevés par Stripe sur chaque paiement, selon ses tarifs. <?= $editeur_h ?> ne prélève <strong>aucune commission</strong> sur ces paiements à ce jour ; toute commission future serait annoncée dans les conditions de l’article 12.</li>
        <li><strong>Données des payeurs.</strong> Assokit traite, pour le compte de la structure, le nom, l’adresse e-mail, le montant et les références Stripe de chaque paiement (enregistrement du paiement, reçu envoyé au payeur). Les données de carte et les coordonnées bancaires des payeurs sont traitées par Stripe ; <?= $editeur_h ?> n’y a jamais accès.</li>
        <li><strong>Déconnexion.</strong> La structure peut désactiver les paiements en ligne à tout moment depuis son espace ; son compte Stripe et les fonds qui s’y trouvent restent les siens. Stripe peut limiter ou fermer un compte selon ses propres conditions.</li>
      </ul>

      <h2>12. Modifications</h2>
      <p><?= $editeur_h ?> se réserve le droit de modifier les présentes conditions. Les Utilisateurs seront informés par email au moins 30 jours avant l'entrée en vigueur des modifications substantielles.</p>

      <h2>13. Droit applicable et juridiction</h2>
      <p>Les présentes conditions sont soumises au droit français. En cas de litige, et après tentative de résolution amiable, les tribunaux français seront seuls compétents.</p>

      <h2>14. Contact</h2>
      <p>Pour toute question : <a href="mailto:contact@assokit.fr">contact@assokit.fr</a></p>
<?php if (!$cgu_in_app): ?>
      <h2 id="annexe-formules">Annexe — Contenu des formules (grille en vigueur au 09/11/2026)</h2>
      <p>Cette annexe fait partie des présentes conditions. Elle décrit ce que comprend chaque formule à la date de la présente version ; elle n’est modifiée qu’avec elle (§ 12).</p>
      <ul>
        <li><strong>Toutes les formules payantes</strong> : adhérents, cotisations et dons ; factures et devis en nombre illimité, au format Factur-X (raccordement à une plateforme agréée en préparation) ; comptabilité, bilans et export FEC ; assemblées générales (convocation, vote, procès-verbal, émargement par QR code), projets, agenda et subventions ; rédaction de textes par l’IA dans la limite des crédits de la formule ; relance manuelle en un clic ; application mobile ; support par e-mail sous 24 h ouvrées.</li>
        <li><strong>Essentiel</strong> : ce qui précède, <?= pub_h($cgu_vol('ak-essentiel')) ?> ; un export de bilan analytique au total.</li>
        <li><strong>Pro</strong> : tout Essentiel, plus les relances automatiques (cotisations et impayés) et les factures récurrentes ; les devis signés en ligne (signature simple, horodatée) ; le copilote IA (priorités du jour des gestionnaires, questions sur la structure, assistant de projet, lecture des justificatifs) ; la boîte Gmail intégrée, triée par règles, avec des brouillons de réponse rédigés par l’IA ; les prévisions de trésorerie et la comptabilité analytique sans limite ; <?= pub_h($cgu_vol('assokit')) ?>.</li>
        <li><strong>Équipe</strong> : tout Pro, plus les priorités du jour proposées par l’IA à chaque membre et le tri de la boîte mail par l’IA ; la boîte mail partagée (attribution des conversations) ; le planning d’équipe, les absences et la prospection partagée ; la détection automatique des anomalies dans les comptes ; le journal d’activité de l’équipe ; le support prioritaire (demandes traitées en tête de file, avec le même délai de réponse de 24 h ouvrées) ; une séance de prise en main d’une heure en visio et la reprise d’un fichier d’adhérents (tableur CSV ou Excel, une fois, à demander dans les 3 mois suivant la souscription) ; <?= pub_h($cgu_vol('ak-equipe')) ?>.</li>
        <li><strong>Sur-mesure</strong> : tout Équipe, sans plafond de membres ni de gestionnaires, avec les volumes, les prestations et le prix fixés au devis accepté.</li>
        <li><strong>Option Site internet</strong> (facultative, avec toute formule payante, <a href="#option-site-internet">article 4 bis</a>) : préparation et mise en ligne d’un site de présentation de la structure, à l’adresse assokit.fr/site/&lt;identifiant&gt;, puis hébergement en France et modification par la structure depuis son espace ; nom de domaine personnel non inclus ; durée minimale de 12 mois.</li>
      </ul>
<?php endif; ?>
    </article>
  </div>
</section>
<?php render_public_footer(); render_public_foot(); ?>
