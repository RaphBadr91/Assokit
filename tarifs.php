<?php
/**
 * tarifs.php — grille publique (décembre 2026, ton « marketing » validé par le fondateur)
 * --------------------------------------------------------------
 * Trois cartes courtes, aucune formule gratuite :
 * - Essentiel (ak-essentiel), Pro (slug assokit, au centre, mis en avant), Équipe (ak-equipe) :
 *   prix HT et volumes lus en base par ak_pricing_state (includes-pricing.php : le même calcul
 *   que la page de paiement), valeurs de référence de la grille en repli (ligne absente ou pas encore
 *   passée à la grille, ex. la formule historique « pro » en production : Pro reste à la référence) ;
 * - sous les cartes : option « Site internet Assokit » (prix lus par ak_site_option_price, affichée
 *   seulement si l'option est proposée à la vente dans asso_options ; seule offre avec un engagement,
 *   12 mois puis mensuel) et Sur-mesure (fédérations, collectivités : sur devis, lien /contact).
 * Essai gratuit de 14 jours sur Pro, sans carte bancaire. Formules : abonnement mensuel, sans
 * engagement ; paiement à l'année possible (12 mois payés 10, « 2 mois offerts ») seulement une fois la vente à
 * l'année ouverte par le fondateur (ak_annual_enabled, annual-billing-helpers.php) : ligne « ou … HT/an » sous
 * chaque prix et deux phrases de FAQ, calculées depuis les prix mensuels lus ; fermée, la page est inchangée.
 * Ton : court, orienté bénéfice. AUCUN calcul affiché (prix par jour, par membre, par gestionnaire,
 * rapports « x fois plus ») ; seule phrase chiffrée : l'écart Pro − Essentiel, CALCULÉ depuis les prix
 * lus (masqué s'il est nul, négatif ou inconnu). Aucun avis, chiffre ou logo inventé ; aucun
 * aggregateRating/Review.
 * Lignes conditionnelles : une fonction n'est citée que si elle existe (N1 journal-equipe.php,
 * N2 boite-mail-attribuer.php, N3 cron-point-tresorier.php, N4 support prioritaire branché dans
 * support-tickets.php) ; le paiement par carte seulement si Stripe est configuré ; badge
 * « Le plus choisi » seulement si ak_plan_badge() le constate (sinon « Recommandé »).
 * --------------------------------------------------------------
 */
// config.php : prix et TVA lus en base (comme blog.php et contact.php, pages publiques elles aussi)
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-public.php';
require_once __DIR__ . '/app-context.php';
require_once __DIR__ . '/includes-pricing.php';
// ak_plan_badge (plan-helpers.php) : facultatif, la page fonctionne sans
if (!function_exists('ak_plan_badge') && is_file(__DIR__ . '/plan-helpers.php')) {
    try { require_once __DIR__ . '/plan-helpers.php'; } catch (Throwable $e) { error_log('[tarifs] plan-helpers: ' . get_class($e)); }
}

// Page publique, mais c'est la vitrine tarifaire : elle n'a rien à faire dans
// l'app (Apple 3.1.1). Depuis un navigateur, rien ne change : la session y est
// désormais ouverte (en-tête « Mon tableau de bord », includes-public.php), mais
// un client ou un prospect connecté à la démo doit toujours pouvoir lire les tarifs.
if (ak_is_mobile_app()) ak_block_billing_page();

$db = (isset($pdo) && $pdo instanceof PDO) ? $pdo : null;
$grid = ak_pricing_state($db);
$P = $grid['plans'];
$stripe_on = !empty($grid['stripe']);
$trial_days = defined('AK_TRIAL_DAYS') ? (int)AK_TRIAL_DAYS : 14;
$vat_note = ak_vat_note($db);                  // note 293 B seulement si le taux vaut 0
$price = [];
foreach (['ak-essentiel', 'assokit', 'ak-equipe'] as $s) $price[$s] = ak_plan_price($s, $db);
// Option « Site internet Assokit » : prix lus en base (asso_options) ; bloc, FAQ et ligne du comparatif
// seulement si elle est proposée à la vente
$site_opt = ak_site_option_price($db);
$site_on = !empty($site_opt['sellable']);
// Formule annuelle (12 mois payés 10) : annoncée seulement si la vente à l'année est ouverte et le paiement en ligne en
// service. Prix annuel = 10 × le prix mensuel HT lu ci-dessus (jamais écrit en dur).
$annual_on = false;
if ($db && $stripe_on && is_file(__DIR__ . '/annual-billing-helpers.php')) {
    try { require_once __DIR__ . '/annual-billing-helpers.php'; $annual_on = ak_annual_enabled($db); } catch (Throwable $e) { $annual_on = false; }
}
// « ou 149,90 € HT/an · 2 mois offerts » (TTC ajouté si la TVA s'applique)
$annual_line = function (string $slug) use ($P, $grid, $annual_on): string {
    if (!$annual_on || (int)($P[$slug]['price'] ?? 0) <= 0) return '';
    $a = ak_annual_price((int)$P[$slug]['price'], $grid['vat_rate']);
    return 'ou ' . $a['label'] . ' · ' . $a['offer'];
};

// Fonctions d'Équipe : citées seulement une fois livrées
$live_n1 = is_file(__DIR__ . '/journal-equipe.php');
$live_n2 = is_file(__DIR__ . '/boite-mail-attribuer.php');
// Point du lundi : annoncé seulement s'il part VRAIMENT (tâche cron installée à la main dans le cPanel,
// « 40 7 * * 1 », docs/stripe-mise-en-service.md) : un passage réussi un lundi depuis moins de 8 jours dans
// cron_runs. Le fichier seul ne suffit pas (un envoi --force un autre jour ne compte pas).
$live_n3 = false;
if (is_file(__DIR__ . '/cron-point-tresorier.php') && $db) {
    try {
        $live_n3 = (bool)$db->query("SELECT 1 FROM cron_runs WHERE job_name = 'point-tresorier' AND status = 'success'
                                     AND DAYOFWEEK(started_at) = 2 AND started_at >= DATE_SUB(NOW(), INTERVAL 8 DAY) LIMIT 1")->fetchColumn();
    } catch (Throwable $e) { $live_n3 = false; }
}
$live_n4 = is_file(__DIR__ . '/support-tickets.php') && strpos((string)@file_get_contents(__DIR__ . '/support-tickets.php'), 'priority_support') !== false;
$change_plan_live = $stripe_on && is_file(__DIR__ . '/stripe-change-plan.php');
// Accès limité de Démarrage (consultation et export) : annoncé seulement une fois branché ET le
// préavis de 30 jours envoyé (cgu.php § 12) ; le fondateur le déclare dans config.php.
$readonly_live = defined('AK_DEMARRAGE_READONLY_LIVE') && AK_DEMARRAGE_READONLY_LIVE && function_exists('ak_plan_is_readonly');

// Badge de Pro : allégation factuelle (L121-2), jamais « Le plus choisi » en dur
$badge = null;
try { if ($db && function_exists('ak_plan_badge')) $badge = ak_plan_badge($db, 'assokit'); } catch (Throwable $e) { $badge = null; }
if ($badge !== 'Le plus choisi') $badge = 'Recommandé';

$nb = "\u{00A0}";
$fi = fn($n) => number_format((int)$n, 0, ',', "\u{00A0}");
// « 1 € » pour un montant rond, sinon « 0,70 € » (espaces insécables)
$eur = fn(int $cents) => ($cents % 100 === 0 ? number_format(intdiv($cents, 100), 0, ',', $nb) : number_format($cents / 100, 2, ',', $nb)) . $nb . '€';
// Volumes d'une carte : « Jusqu'à 20 membres · 3 gestionnaires » (une limite vide = sans plafond)
$vol = function (string $slug) use ($P, $fi, $nb): string {
    $a = $P[$slug]['adherents'] ?? null; $m = $P[$slug]['managers'] ?? null;
    $ta = $a === null ? 'Membres sans plafond' : 'Jusqu’à ' . $fi($a) . $nb . 'membres';
    $tm = $m === null ? 'gestionnaires sans plafond' : $fi($m) . $nb . 'gestionnaire' . ($m > 1 ? 's' : '');
    return $ta . ' · ' . $tm;
};
// « jusqu'à 20 membres » (FAQ)
$upto = function (string $slug) use ($P, $fi): string {
    $a = $P[$slug]['adherents'] ?? null;
    return $a === null ? 'sans plafond de membres' : 'jusqu’à ' . $fi($a) . ' membres';
};
// [« plus de 3 000 membres », « plus de 25 gestionnaires »] : seuils au-delà desquels on passe à
// Sur-mesure ; une limite vide (sans plafond) n'est pas citée
$over = function (string $slug) use ($P, $fi): array {
    $a = $P[$slug]['adherents'] ?? null; $m = $P[$slug]['managers'] ?? null;
    return array_values(array_filter([$a === null ? null : 'plus de ' . $fi($a) . ' membres', $m === null ? null : 'plus de ' . $fi($m) . ' gestionnaires']));
};
$sm_over = $over('ak-equipe');
$conv_equipe = ($P['ak-equipe']['mail_ai'] ?? null) === null ? null : (int)$P['ak-equipe']['mail_ai'] * 15;   // lots de 15 conversations
$amt = fn(array $p) => str_replace("{$nb}€", '', $p['ht']);
$per = fn(array $p) => '€' . $nb . 'HT/mois';
$ttc_line = fn(array $p) => $p['has_vat'] ? 'soit ' . $p['ttc'] . ' TTC par mois' : '';

// « Seulement 7 € de plus qu'Essentiel » : écart CALCULÉ depuis les prix lus (base, ou grille de
// référence si la ligne manque) ; masqué si l'un des prix est inconnu ou si l'écart est nul ou négatif.
// « HT » ajouté seulement si la TVA s'applique (sans TVA, le prix HT est le prix payé).
$c_ess = (int)($P['ak-essentiel']['price'] ?? 0);
$c_pro = (int)($P['assokit']['price'] ?? 0);
$gap_ess_pro = ($c_ess > 0 && $c_pro > 0) ? $c_pro - $c_ess : 0;
$gap_line = $gap_ess_pro > 0
    ? 'Seulement ' . $eur($gap_ess_pro) . ($price['assokit']['has_vat'] ? $nb . 'HT' : '') . ' de plus qu’Essentiel'
    : '';

// Option Site internet : « 60 € HT à la création, puis 15 € HT/mois » (montants lus en base)
$site_setup_txt = $eur((int)$site_opt['setup_cents']) . $nb . 'HT';
$site_month_txt = $eur((int)$site_opt['monthly_cents']) . $nb . 'HT/mois';
$site_months = (int)$site_opt['min_months'];

$breadcrumb = build_breadcrumb_jsonld([
    ['name' => 'Accueil', 'url' => '/'],
    ['name' => 'Tarifs',  'url' => '/tarifs'],
]);

// Une seule entité SoftwareApplication (@id …/#software), sans 'offers' ni note : décision
// documentée dans _landing-seo.php (sans avis notés réels, rien à fabriquer).
$product_schema = ak_software_jsonld("Logiciel de gestion pour associations loi 1901 et TPE : adhérents, cotisations, factures et devis, comptabilité, assemblées générales, subventions, communication et IA. Formules Essentiel, Pro, Équipe et Sur-mesure, sans engagement.");

$credit_def = '1 crédit IA = 1 texte rédigé, 1 réponse du copilote ou 1 justificatif lu. Les tâches de fond (tri de la boîte mail, priorités du jour, coach hebdomadaire) ne consomment pas de crédit.';
$email_def  = 'Sont comptés dans les e-mails : diffusions, invitations, convocations d’AG et relances. Les factures et devis envoyés un par un ne sont jamais comptés.';

// FAQ : source unique de la section visible ET du schema FAQPage (rich results Google)
$tarifs_faqs = [];
$tarifs_faqs[] = ['L’essai est-il vraiment gratuit ?',
    'Oui. ' . $trial_days . ' jours sur la formule Pro, sans carte bancaire et sans engagement (pendant l’essai : 100 crédits IA, envois et imports plafonnés). À la fin, vous choisissez votre formule ou vous arrêtez : sans formule choisie, rien n’est prélevé.'
    . ($stripe_on ? ' Vous pouvez aussi vous abonner pendant l’essai, par carte ou mandat SEPA : vous gardez vos jours d’essai, le premier mois n’est prélevé qu’à la fin de l’essai, et vous pouvez annuler sans frais d’ici là.' : '')];
$tarifs_faqs[] = ['Quelle formule choisir ?',
    'Essentiel (' . $price['ak-essentiel']['per_month'] . ') pour une petite structure qui gère tout à la main, ' . $upto('ak-essentiel') . '. '
    . 'Pro (' . $price['assokit']['per_month'] . ') pour que les relances, les factures récurrentes et le copilote IA travaillent à votre place, ' . $upto('assokit') . '.'
    . ($badge === 'Le plus choisi' ? ' C’est la formule la plus choisie.' : '') . ' '
    . 'Équipe (' . $price['ak-equipe']['per_month'] . ') quand plusieurs personnes gèrent chaque jour, ou pour une petite fédération réunie dans un seul espace, ' . $upto('ak-equipe') . '. '
    . 'Sur-mesure, sur devis, pour les fédérations, ligues et collectivités qui suivent plusieurs structures.'];
$tarifs_faqs[] = ['Puis-je changer de formule ?', $change_plan_live
    ? 'Oui, depuis Mon abonnement. Une montée prend effet tout de suite, au prorata ; une baisse, à la fin du mois payé.'
    : 'Oui, sur simple demande au support : nous faisons le changement pour vous.'];
$tarifs_faqs[] = ['Y a-t-il un engagement ?', ($annual_on
        // Vente à l'année ouverte : l'année est payée d'avance, sans remboursement au prorata (« non » vaut pour le mois)
        ? 'Non pour le paiement au mois' . ($site_on ? ' des formules' : '') . ' : il est résiliable à tout moment depuis votre espace, et la résiliation prend effet à la fin du mois déjà payé, sans frais ni remboursement du mois entamé.'
          . ' Vous pouvez aussi payer à l’année : 12 mois pour le prix de ' . AK_ANNUAL_PAID_MONTHS . ', payés d’avance et renouvelés chaque année (un e-mail vous le rappelle au moins un mois avant) ; la résiliation prend alors effet à la fin de l’année payée, sans remboursement de l’année entamée.'
        : 'Non' . ($site_on ? ', pour les formules' : '') . '. L’abonnement est mensuel et résiliable à tout moment depuis votre espace. La résiliation prend effet à la fin du mois déjà payé : pas de frais, pas de remboursement du mois entamé.')
    . ($site_on ? ' Seule l’option Site internet, facultative, a une durée minimale de ' . $site_months . ' mois.' : '')];
$tarifs_faqs[] = ['Existe-t-il une formule gratuite ? Que se passe-t-il si je ne choisis rien ?', $readonly_live
    ? 'Non. Après l’essai, sans formule choisie, vos données sont conservées et votre espace reste consultable et exportable, mais vous ne pouvez plus rien créer ni envoyer. Vous reprenez où vous en étiez dès que vous choisissez une formule.'
    : 'Non. Après l’essai, votre espace passe en accès limité, vos données sont conservées et vous choisissez votre formule quand vous le souhaitez.'];
if ($site_on) {
    $tarifs_faqs[] = ['Pouvez-vous créer le site internet de notre structure ?',
        'Oui, en option, avec toute formule payante. Nous mettons en ligne un site simple à l’adresse assokit.fr/site/votre-structure (présentation, activités, horaires et lieux, événements et projets, adhésion et dons en ligne, contact, mentions légales), puis vous le modifiez vous-même depuis Assokit. '
        . $site_setup_txt . ' à la création, puis ' . $site_month_txt . ', avec un engagement de ' . $site_months . ' mois à compter de la première mensualité, puis mensuel et résiliable. '
        . 'Nom de domaine personnel non inclus. L’option se commande depuis votre espace, une fois une formule choisie. ' . $vat_note];
}
$tarifs_faqs[] = ['Que compte un crédit IA, et quels e-mails sont comptés ?', $credit_def . ' ' . $email_def . ' Les compteurs repartent à zéro le 1er de chaque mois.'];
$tarifs_faqs[] = ['Comment se passe le paiement ?',
    ($stripe_on ? 'Par carte ou prélèvement SEPA, chaque mois' . ($annual_on ? ' ou une fois par an (2 mois offerts)' : '') . ', en paiement sécurisé par Stripe.' : 'Sur facture mensuelle, par virement.')
    . ' Vos factures sont dans votre espace, rubrique « Mon abonnement › Mes factures ». ' . $vat_note];
$tarifs_faqs[] = ['Le support est-il humain ? Et la facture électronique ?',
    'Oui. Une équipe répond en français, par e-mail, sous 24 h ouvrées, dans toutes les formules. Avec Équipe, une prise en main d’une heure en visio est incluse (à demander dans les 3 mois)' . ($live_n4 ? ' et vos demandes passent en tête de file' : '') . '. '
    . 'Vos factures sont au format Factur-X ; le raccordement à une plateforme agréée est en préparation.'];
$tarifs_faqs[] = ['Mes données sont-elles hébergées en France ?', 'Oui, chez O2Switch à Clermont-Ferrand, avec des sauvegardes quotidiennes, dans le respect du RGPD. Vos données vous appartiennent : adhérents, factures et fichier des écritures comptables (FEC) s’exportent à tout moment.'];
$tarifs_faqs[] = ['Pour qui est l’offre Sur-mesure ?', ($sm_over ? 'Pour les structures de ' . implode(' ou de ', $sm_over) . ', et pour' : 'Pour')
    . ' celles qui en suivent plusieurs, chacune dans son propre espace : fédérations, ligues, comités, têtes de réseau, collectivités territoriales et intercommunalités. '
    . 'Un portail de pilotage permet de suivre les associations rattachées et de leur écrire. Volumes, reprise des données, formation et paiement sur facture : tout est fixé au devis.'];
$tarifs_faqs[] = ['Peut-on voir Assokit avant de s’inscrire ?', 'Oui. Demandez une démonstration : nous vous présentons Assokit en visio, à partir de vos besoins. Sans engagement.'];
// Typographie : espace insécable avant « : ; ? ! » et dans « 24 h »
$tarifs_faqs = array_map(fn($qa) => array_map(fn($t) => preg_replace(['/ ([:;?!»])/u', '/« /u', '/(\d) h /u'], ["{$nb}$1", "«{$nb}", "$1{$nb}h "], $t), $qa), $tarifs_faqs);

$faq_schema = [
    '@context'   => 'https://schema.org',
    '@type'      => 'FAQPage',
    'mainEntity' => array_map(fn($qa) => [
        '@type'          => 'Question',
        'name'           => $qa[0],
        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $qa[1]],
    ], $tarifs_faqs),
];

render_public_head([
    'title'       => 'Tarifs Assokit : ' . ak_offer_from_price($db) . ', essai gratuit ' . $trial_days . ' jours',
    // ≤ 160 caractères (render_public_head coupe au-delà) : essai d'abord, puis les trois prix lus en base
    'description' => $trial_days . ' jours d’essai gratuit, sans carte bancaire ni engagement. Puis Essentiel ' . $price['ak-essentiel']['per_month'] . ', Pro ' . $price['assokit']['per_month'] . ' ou Équipe ' . $price['ak-equipe']['per_month'] . '.',
    'path'        => '/tarifs',
    'schema_jsonld' => [$breadcrumb, $product_schema, $faq_schema],
]);

render_public_nav('tarifs');

// Puces d'une carte (texte déjà échappé)
$li = function (array $items): void {
    foreach (array_filter($items) as $html) echo '<li>' . $html . "</li>\n";
};
?>

<section class="pub-hero ak-tarifs-hero">
  <div class="pub-container pub-text-center">
    <div class="pub-breadcrumb ak-tarifs-crumb">
      <a href="/">Accueil</a><span class="pub-breadcrumb-sep">›</span>
      <strong style="color:var(--c-encre);">Tarifs</strong>
    </div>
    <h1 class="pub-h1 ak-tarifs-title">Gérez votre association <em>sans y passer vos soirées.</em></h1>
    <p class="ak-tarifs-sub"><?= (int)$trial_days ?>&nbsp;jours d’essai gratuit <span aria-hidden="true">·</span> Sans carte bancaire <span aria-hidden="true">·</span> Sans engagement</p>
  </div>
</section>

<!-- PRICING -->
<section class="pub-section ak-pricing-sec ak-pricing">
  <div class="pub-container">
    <div class="ak-pricing-grid">

      <!-- ESSENTIEL -->
      <article class="ak-pcard ak-pcard-ess" id="offre-essentiel">
        <p class="ak-pcard-kicker">Pour bien démarrer</p>
        <h2 class="ak-pcard-name">Essentiel</h2>
        <div class="ak-pcard-price">
          <span class="ak-pcard-amt"><?= pub_h($amt($price['ak-essentiel'])) ?></span><span class="ak-pcard-per"><?= pub_h($per($price['ak-essentiel'])) ?></span>
        </div>
        <?php if ($price['ak-essentiel']['has_vat']): ?><p class="ak-pcard-ttc"><?= pub_h($ttc_line($price['ak-essentiel'])) ?></p><?php endif; ?>
        <?php if (($al = $annual_line('ak-essentiel')) !== ''): ?><p class="ak-pcard-ttc ak-pcard-annual"><?= pub_h($al) ?></p><?php endif; ?>
        <p class="ak-pcard-pitch">Tout votre asso, enfin au même endroit.</p>
        <p class="ak-pcard-vol"><?= pub_h($vol('ak-essentiel')) ?></p>
        <ul class="ak-pcard-features">
          <?php $li([
              'Adhérents et cotisations',
              'Factures et devis',
              'Événements et communication',
              'Exports prêts pour le comptable',
          ]); ?>
        </ul>
        <a href="/signup" class="ak-pcard-cta ak-pcard-cta-ghost">Commencer gratuitement</a>
      </article>

      <!-- PRO (mis en avant) -->
      <article class="ak-pcard ak-pcard-featured ak-pcard-pro" id="offre-pro">
        <span id="offre-assokit" class="ak-anchor"></span><span id="offre-essai" class="ak-anchor"></span>
        <div class="ak-pcard-badge"><?= pub_h($badge) ?></div>
        <p class="ak-pcard-kicker ak-pcard-kicker-empty" aria-hidden="true"></p>
        <h2 class="ak-pcard-name">Pro</h2>
        <div class="ak-pcard-price">
          <span class="ak-pcard-amt"><?= pub_h($amt($price['assokit'])) ?></span><span class="ak-pcard-per"><?= pub_h($per($price['assokit'])) ?></span>
        </div>
        <?php if ($price['assokit']['has_vat']): ?><p class="ak-pcard-ttc"><?= pub_h($ttc_line($price['assokit'])) ?></p><?php endif; ?>
        <?php if (($al = $annual_line('assokit')) !== ''): ?><p class="ak-pcard-ttc ak-pcard-annual"><?= pub_h($al) ?></p><?php endif; ?>
        <p class="ak-pcard-pitch">Assokit travaille à votre place.</p>
        <?php if ($gap_line !== ''): ?><p class="ak-pcard-gap"><?= pub_h($gap_line) ?></p><?php endif; ?>
        <p class="ak-pcard-vol"><?= pub_h($vol('assokit')) ?></p>
        <p class="ak-pcard-feat-title">Tout Essentiel, plus&nbsp;:</p>
        <ul class="ak-pcard-features">
          <?php $li([
              'Relances automatiques des cotisations en retard',
              'Factures récurrentes et devis signés en ligne',
              'Copilote IA&nbsp;: vos priorités chaque matin',
              'Prévisions de trésorerie',
              'Boîte mail intégrée',
          ]); ?>
        </ul>
        <a href="/signup" class="ak-pcard-cta ak-pcard-cta-primary">Essayer Pro gratuitement</a>
      </article>

      <!-- ÉQUIPE -->
      <article class="ak-pcard ak-pcard-equipe" id="offre-equipe">
        <p class="ak-pcard-kicker">Pour les structures qui grandissent</p>
        <h2 class="ak-pcard-name">Équipe</h2>
        <div class="ak-pcard-price">
          <span class="ak-pcard-amt"><?= pub_h($amt($price['ak-equipe'])) ?></span><span class="ak-pcard-per"><?= pub_h($per($price['ak-equipe'])) ?></span>
        </div>
        <?php if ($price['ak-equipe']['has_vat']): ?><p class="ak-pcard-ttc"><?= pub_h($ttc_line($price['ak-equipe'])) ?></p><?php endif; ?>
        <?php if (($al = $annual_line('ak-equipe')) !== ''): ?><p class="ak-pcard-ttc ak-pcard-annual"><?= pub_h($al) ?></p><?php endif; ?>
        <p class="ak-pcard-pitch">Toute l’équipe avance dans le même sens.</p>
        <p class="ak-pcard-vol"><?= pub_h($vol('ak-equipe')) ?></p>
        <p class="ak-pcard-feat-title">Tout Pro, plus&nbsp;:</p>
        <ul class="ak-pcard-features">
          <?php $li([
              $live_n2 ? 'Boîte mail partagée&nbsp;: chaque message a son responsable' : null,
              'Emploi du temps de l’équipe',
              'Alertes en cas d’anomalie',
              $live_n1 ? 'Journal d’activité' : null,
              $live_n4 ? 'Support prioritaire' : null,
          ]); ?>
        </ul>
        <a href="/signup" class="ak-pcard-cta ak-pcard-cta-dark">Essayer gratuitement</a>
      </article>
    </div>

    <p class="ak-trial-note">L’essai gratuit de <?= (int)$trial_days ?>&nbsp;jours se fait sur Pro. À la fin, vous choisissez votre formule, ou vous arrêtez&nbsp;: rien n’est prélevé.<br><?= pub_h($vat_note) ?></p>

    <div class="ak-extras<?= $site_on ? '' : ' ak-extras-one' ?>">
<?php if ($site_on): ?>
      <!-- OPTION SITE INTERNET : prix lus en base (asso_options), affichée seulement si proposée à la vente -->
      <div class="ak-extra ak-upsell" id="option-site-internet">
        <p class="ak-extra-text"><strong>Option Site internet&nbsp;:</strong> votre site pro, hébergé et mis à jour depuis Assokit. <?= pub_h($site_setup_txt) ?> à la création, puis <?= pub_h($site_month_txt) ?>.</p>
        <p class="ak-extra-fine">Engagement <?= $site_months ?>&nbsp;mois, puis mensuel<?= $site_opt['monthly']['has_vat'] ? ' · soit ' . pub_h($site_opt['setup']['ttc']) . ' TTC, puis ' . pub_h($site_opt['monthly']['ttc']) . ' TTC par mois' : '' ?> · <a href="/cgu#option-site-internet">Conditions</a> · <a href="/mon-asso-plan#site-internet">Déjà client&nbsp;? Ajouter mon site</a></p>
      </div>
<?php endif; ?>
      <div class="ak-extra ak-extra-dark" id="offre-sur-mesure">
        <p class="ak-extra-text"><strong>Fédération ou collectivité&nbsp;?</strong> Offre <span class="ak-nowrap">sur-mesure,</span> <a href="/contact?plan=sur-mesure">parlons-en</a>.</p>
      </div>
    </div>

    <p class="ak-compare-wrap"><a href="#comparer" class="ak-compare-link">Comparer les formules en détail ↓</a></p>
  </div>
</section>

<!-- TABLEAU COMPARATIF -->
<section class="pub-section pub-section-creme" id="comparer">
  <div class="pub-container">
    <div class="pub-section-head">
      <span class="pub-section-eyebrow">Comparer les formules</span>
      <h2 class="pub-h2">Tout voir <em>d’un coup d’œil</em>.</h2>
    </div>
    <div class="ak-tabs" role="group" aria-label="Formule affichée">
      <button type="button" class="ak-tab" data-col="1" aria-pressed="false">Essentiel</button>
      <button type="button" class="ak-tab" data-col="2" aria-pressed="true">Pro</button>
      <button type="button" class="ak-tab" data-col="3" aria-pressed="false">Équipe</button>
    </div>
    <div class="ak-table-wrap">
      <table class="ak-cmp ak-cmp-main" data-show="2">
        <thead>
          <tr>
            <th scope="col"><span class="sr-only">Ce que vous obtenez</span></th>
            <th scope="col" data-c="1">Essentiel<span>Pour bien démarrer</span></th>
            <th scope="col" data-c="2" class="ak-col-pro">Pro <em class="ak-cmp-badge"><?= pub_h($badge) ?></em><span>Assokit travaille à votre place</span></th>
            <th scope="col" data-c="3">Équipe<span>Pour les structures qui grandissent</span></th>
            <th scope="col" data-c="4">Sur-mesure<span>Fédérations et collectivités</span></th>
          </tr>
        </thead>
        <tbody>
          <?php
          $yes = '<span aria-label="Inclus">✓</span>';
          $no  = '<span aria-label="Non inclus">—</span>';
          $n = fn(string $slug, string $k) => ($P[$slug][$k] ?? null) === null ? 'Sans plafond' : $fi($P[$slug][$k]);
          $rows = [
              ['<em>Prix</em>', pub_h($price['ak-essentiel']['per_month']), '<strong>' . pub_h($price['assokit']['per_month']) . '</strong>', pub_h($price['ak-equipe']['per_month']),
                  '<a href="/contact?plan=sur-mesure">Sur devis</a>'],
              ['<strong>Toute votre gestion au même endroit</strong> (adhérents, cotisations, factures et devis illimités au format Factur-X, compta, FEC, AG, projets, subventions, appli mobile)', $yes, $yes, $yes, $yes],
              ['<strong>Membres (bureau compris) / gestionnaires</strong>',
                  $n('ak-essentiel', 'adherents') . ' / ' . $n('ak-essentiel', 'managers'), '<strong>' . $n('assokit', 'adherents') . ' / ' . $n('assokit', 'managers') . '</strong>',
                  $n('ak-equipe', 'adherents') . ' / ' . $n('ak-equipe', 'managers'), 'Sans plafond'],
              ['<strong>Relances des retards</strong> (cotisations, factures)', 'Manuelles, en un clic', '<strong>Automatiques + factures récurrentes</strong>', $yes, $yes],
              ['<strong>Devis signés en ligne</strong> (signature simple, horodatée)', $no, $yes, $yes, $yes],
              ['<strong>Crédits IA par mois</strong> (courriers, réponses du copilote)', $n('ak-essentiel', 'ai'), '<strong>' . $n('assokit', 'ai') . '</strong>', $n('ak-equipe', 'ai'), 'Au devis'],
              ['<strong>Priorités du jour</strong> (copilote IA)', $no, '<strong>Pour les gestionnaires</strong>', 'Pour toute l’équipe', 'Pour toute l’équipe'],
              ['<strong>Boîte mail intégrée</strong>', $no, '<strong>Gmail triée par règles, brouillons IA</strong>',
                  'Tri IA' . ($conv_equipe ? ' jusqu’à ' . $fi($conv_equipe) . ' conversations par mois' : '') . ($live_n2 ? ', boîte partagée' : ''), 'Tri IA, volume au devis'],
              ['<strong>Prévisions de trésorerie</strong> et analytique', '1 export de bilan analytique au total', '<strong>Prévisions + bilans analytiques sans limite</strong>', $yes, $yes],
              ['<strong>Alertes en cas d’anomalie</strong> dans les comptes' . ($live_n3 ? ' (et point du lundi)' : ''), $no, $no, $yes, $yes],
              ['<strong>Travail d’équipe</strong> (emploi du temps, absences, prospection partagée' . ($live_n1 ? ', journal d’activité' : '') . ')', $no, $no, $yes, $yes],
              ['<strong>E-mails par mois</strong> (diffusions, invitations, convocations, relances)', $n('ak-essentiel', 'emails'), '<strong>' . $n('assokit', 'emails') . '</strong>', $n('ak-equipe', 'emails'), 'Au devis'],
              ['<strong>Support</strong>', 'E-mail, sous 24&nbsp;h ouvrées', '<strong>E-mail, sous 24&nbsp;h ouvrées</strong>',
                  ($live_n4 ? 'Prioritaire, ' : '') . '1&nbsp;h de visio + reprise du fichier', 'Interlocuteur unique, formation, portail de pilotage'],
          ];
          // Ligne facultative : l'option Site internet, la même pour toutes les formules payantes
          if ($site_on) {
              $opt_cell = 'En option';
              $rows[] = ['<strong>Site internet (option)</strong> : ' . pub_h($site_setup_txt) . ' à la création, puis ' . pub_h($site_month_txt) . ', engagement ' . $site_months . '&nbsp;mois · <a href="#option-site-internet">détails</a>',
                  $opt_cell, $opt_cell, $opt_cell, $opt_cell];
          }
          foreach ($rows as $r): ?>
          <tr>
            <th scope="row"><?= $r[0] ?></th>
            <td data-c="1"><?= $r[1] ?></td>
            <td data-c="2" class="ak-col-pro"><?= $r[2] ?></td>
            <td data-c="3"><?= $r[3] ?></td>
            <td data-c="4"><?= $r[4] ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="ak-cmp-foot">
      <p><?= pub_h($vat_note === AK_VAT_293B_NOTE ? 'Prix HT. ' . $vat_note : $vat_note) ?></p>
      <p>Formules sans engagement<?= $site_on ? ' (option Site internet&nbsp;: ' . $site_months . '&nbsp;mois minimum)' : '' ?>. Essai gratuit de <?= (int)$trial_days ?>&nbsp;jours sur Pro, sans carte bancaire.</p>
      <p>Les factures et devis envoyés un par un ne sont pas comptés dans les e-mails.</p>
    </div>
  </div>
</section>

<!-- GARANTIES -->
<section class="pub-section">
  <div class="pub-container">
    <div class="pub-section-head">
      <span class="pub-section-eyebrow">Sans engagement</span>
      <h2 class="pub-h2">Essayez d’abord. <em>Décidez ensuite.</em></h2>
    </div>
    <ul class="ak-promise">
      <li><strong><?= (int)$trial_days ?>&nbsp;jours gratuits, sans carte bancaire.</strong> Toutes les fonctions Pro. Sans formule choisie, rien n’est prélevé.</li>
      <li><strong>Résiliable à tout moment.</strong> <?= $annual_on ? 'Au mois : résiliation en quelques clics, effective à la fin du mois payé. À l’année (payée d’avance)&nbsp;: effective à la fin de l’année payée.' : 'Abonnement mensuel, résiliation en quelques clics, effective à la fin du mois payé.' ?><?= $site_on ? ' Seule l’option Site internet a une durée minimale (' . $site_months . '&nbsp;mois).' : '' ?></li>
      <li><strong>Pas de hausse surprise.</strong> Toute hausse est annoncée au moins 30&nbsp;jours avant&nbsp;: vous pouvez résilier avant.</li>
      <li><strong>Vos données vous appartiennent.</strong> Adhérents, factures, FEC&nbsp;: exportables quand vous voulez.</li>
      <li><strong>Hébergé en France.</strong> Chez O2Switch, sauvegardes quotidiennes, RGPD, double authentification.</li>
      <li><strong>Des humains vous répondent.</strong> En français, par e-mail, sous 24&nbsp;h ouvrées.</li>
      <?php if ($stripe_on): ?><li><strong>Paiement sécurisé par Stripe</strong>, par carte ou prélèvement SEPA.</li><?php endif; ?>
    </ul>
  </div>
</section>

<!-- FAQ -->
<section class="pub-section pub-section-creme" id="faq">
  <div class="pub-container">
    <div class="pub-section-head">
      <span class="pub-section-eyebrow">Questions fréquentes</span>
      <h2 class="pub-h2">Vos questions, <em>nos réponses</em>.</h2>
    </div>

    <div class="pub-faq">
      <?php foreach ($tarifs_faqs as [$q, $a]): ?>
      <details class="pub-faq-item">
        <summary><?= pub_h($q) ?></summary>
        <div class="pub-faq-item-body"><?= pub_h($a) ?></div>
      </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- CTA -->
<section class="pub-section">
  <div class="pub-container">
    <div class="pub-cta-section">
      <h2>Vos soirées vous attendent.</h2>
      <p><?= (int)$trial_days ?>&nbsp;jours d’essai gratuit, sans carte bancaire, sans engagement. Une question&nbsp;? Notre équipe vous répond.</p>
      <a href="/signup" class="pub-btn pub-btn-primary pub-btn-lg">Démarrer mon essai gratuit</a>
      <a href="/contact" class="pub-btn pub-btn-ghost pub-btn-lg">Nous contacter</a>
    </div>
  </div>
</section>

<style>
/* Téléphone : marge latérale de 16 px (le conteneur public n'en laisse que 8) */
@media (max-width: 480px) { .ak-tarifs-hero .pub-container, .ak-pricing-sec .pub-container, #comparer .pub-container { padding-left: 16px; padding-right: 16px; } }
.sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0; }

/* En-tête */
.ak-tarifs-hero { padding: 56px 0 16px; }
.ak-tarifs-crumb { margin-bottom: 26px; justify-content: center; display: flex; }
.ak-tarifs-title { max-width: 820px; margin: 0 auto 16px; }
.ak-tarifs-sub { margin: 0 auto; font-size: 16px; font-weight: 700; color: #065F46; }
.ak-pricing-sec { padding: 34px 0 60px; }

/* Grille des 3 cartes : Essentiel, Pro (centre, surélevé), Équipe */
.ak-pricing-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 20px; max-width: 1120px; margin: 0 auto; align-items: stretch; }
.ak-pcard { background: #fff; border: 1px solid #e5e7eb; border-radius: 20px; padding: 32px 28px 28px; position: relative; display: flex; flex-direction: column; min-width: 0; }
.ak-anchor { position: absolute; top: -90px; }
.ak-pcard-featured {
  background: linear-gradient(165deg, #fff 0%, #F0FDF4 100%);
  border: 2px solid #10B981;
  box-shadow: 0 20px 50px rgba(16,185,129,0.18), 0 4px 12px rgba(0,0,0,0.04);
  transform: translateY(-12px); z-index: 2;
}
.ak-pcard-badge {
  position: absolute; top: -14px; left: 50%; transform: translateX(-50%);
  background: linear-gradient(135deg, #10B981, #059669); color: #fff;
  padding: 7px 18px; border-radius: 999px; font-size: 12.5px; font-weight: 700; letter-spacing: 0.02em;
  box-shadow: 0 6px 16px rgba(16,185,129,0.35); white-space: nowrap;
}
.ak-pcard-kicker { font-size: 12px; color: #6b7280; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; margin: 0 0 6px; min-height: 1.4em; }
.ak-pcard-name { font-size: 26px; font-weight: 800; color: #111827; letter-spacing: -0.01em; line-height: 1.1; margin: 0 0 14px; }
.ak-pcard-featured .ak-pcard-name { color: #065F46; }
.ak-pcard-price { display: flex; align-items: baseline; flex-wrap: wrap; gap: 6px; }
.ak-pcard-amt { font-size: 48px; font-weight: 800; color: #111827; line-height: 1; letter-spacing: -0.02em; font-variant-numeric: tabular-nums; }
.ak-pcard-per { font-size: 15px; color: #374151; font-weight: 700; }
.ak-pcard-ttc { font-size: 13px; color: #4b5563; margin: 6px 0 0; }
.ak-pcard-annual { color: #047857; font-weight: 600; }
.ak-pcard-pitch { font-size: 17px; font-weight: 700; color: #111827; line-height: 1.35; margin: 18px 0 0; }
.ak-pcard-gap { align-self: flex-start; margin: 10px 0 0; padding: 5px 12px; border-radius: 999px; background: #D1FAE5; color: #065F46; font-size: 13.5px; font-weight: 700; }
.ak-pcard-vol { font-size: 14px; color: #047857; font-weight: 700; margin: 12px 0 0; }
.ak-pcard-feat-title { font-size: 12px; color: #6b7280; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; margin: 20px 0 0; }
.ak-pcard-features { list-style: none; padding: 0; margin: 14px 0 26px; display: flex; flex-direction: column; gap: 10px; border-top: 1px solid #f3f4f6; padding-top: 16px; }
.ak-pcard-feat-title + .ak-pcard-features { margin-top: 10px; border-top: 0; padding-top: 0; }
.ak-pcard-features li { font-size: 14.5px; color: #374151; line-height: 1.45; padding-left: 28px; position: relative; overflow-wrap: anywhere; }
.ak-pcard-features li::before {
  content: ""; position: absolute; left: 0; top: 1px; width: 19px; height: 19px; border-radius: 50%;
  background: #ECFDF5 url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='%2310B981'><path d='M16.7 5.3a1 1 0 010 1.4l-7 7a1 1 0 01-1.4 0l-4-4a1 1 0 111.4-1.4L9 11.6l6.3-6.3a1 1 0 011.4 0z'/></svg>") center/12px no-repeat;
}
.ak-pcard-cta { margin-top: auto; display: block; padding: 14px 18px; border-radius: 12px; text-align: center; font-size: 15px; font-weight: 700; text-decoration: none; transition: background 0.2s, box-shadow 0.2s, border-color 0.2s; letter-spacing: 0.01em; }
.ak-pcard-cta:hover { text-decoration: none; }
.ak-pcard-cta-ghost { background: #fff; color: #111827; border: 1.5px solid #d1d5db; }
.ak-pcard-cta-ghost:hover { border-color: #10B981; color: #047857; }
.ak-pcard-cta-primary { background: linear-gradient(135deg, #10B981, #059669); color: #fff; border: 0; box-shadow: 0 6px 18px rgba(16,185,129,0.35); }
.ak-pcard-cta-primary:hover { color: #fff; box-shadow: 0 10px 24px rgba(16,185,129,0.45); }
.ak-pcard-cta-dark { background: #111827; color: #fff; border: 0; }
.ak-pcard-cta-dark:hover { color: #fff; background: #000; }
.ak-pcard-cta:focus-visible, .ak-tab:focus-visible { outline: 3px solid #10B981; outline-offset: 2px; }

/* Sous les cartes : essai, option Site internet, Sur-mesure */
.ak-trial-note { text-align: center; max-width: 760px; margin: 30px auto 0; font-size: 13.5px; color: #4b5563; line-height: 1.6; }
.ak-extras { max-width: 1120px; margin: 26px auto 0; display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); gap: 16px; }
.ak-extras-one { grid-template-columns: minmax(0, 1fr); max-width: 760px; }
.ak-extra { border-radius: 16px; padding: 20px 24px; background: #fff; border: 1.5px solid #A7F3D0; display: flex; flex-direction: column; justify-content: center; scroll-margin-top: 90px; }
.ak-extra-text { margin: 0; font-size: 15.5px; color: #111827; line-height: 1.5; }
.ak-extra-fine { margin: 6px 0 0; font-size: 12.5px; color: #6b7280; line-height: 1.5; }
.ak-extra-fine a { color: #047857; font-weight: 600; }
.ak-extra-dark { background: #0F172A; border-color: #0F172A; }
.ak-extra-dark .ak-extra-text { color: #E2E8F0; }
.ak-extra-dark strong { color: #fff; }
.ak-extra-dark a { color: #6EE7B7; font-weight: 700; text-decoration: underline; text-underline-offset: 3px; }
.ak-nowrap { white-space: nowrap; }
.ak-compare-wrap { text-align: center; margin: 26px 0 0; }
.ak-compare-link { font-weight: 700; color: #047857; }

/* Tableau comparatif */
.ak-table-wrap { max-width: 1200px; margin: 0 auto; }
.ak-cmp { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #E5E7EB; border-radius: 14px; overflow: hidden; font-size: 14px; }
.ak-cmp th, .ak-cmp td { padding: 12px 14px; border-bottom: 1px solid #F1F5F9; text-align: left; vertical-align: top; line-height: 1.45; }
.ak-cmp thead th { background: #F8FAFC; font-size: 15px; color: #111827; }
.ak-cmp thead th span { display: block; font-size: 12px; font-weight: 600; color: #6b7280; }
.ak-cmp tbody th { font-weight: 500; color: #374151; }
.ak-cmp .ak-col-pro { background: #F0FDF4; }
.ak-cmp a { color: #047857; font-weight: 700; }
.ak-cmp-badge { font-style: normal; font-size: 11px; font-weight: 700; background: #10B981; color: #fff; padding: 2px 8px; border-radius: 999px; margin-left: 4px; white-space: nowrap; }
.ak-cmp-foot { max-width: 820px; margin: 16px auto 0; text-align: center; font-size: 13px; color: #4b5563; line-height: 1.55; }
.ak-cmp-foot p { margin: 0 0 4px; }
.ak-tabs { display: none; }

.ak-promise { max-width: 1000px; margin: 0 auto; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 26px; list-style: none; padding: 0; }
.ak-promise li { font-size: 14.5px; color: #374151; line-height: 1.55; padding-left: 26px; position: relative; }
.ak-promise li::before { content: "✓"; position: absolute; left: 0; color: #059669; font-weight: 800; }

/* Téléphone et tablette : Pro, Essentiel, Équipe */
@media (max-width: 1000px) {
  .ak-pricing-grid { grid-template-columns: minmax(0, 1fr); max-width: 520px; gap: 26px; }
  .ak-pcard-featured { transform: none; }
  .ak-pcard-pro { order: 1; }
  .ak-pcard-ess { order: 2; }
  .ak-pcard-equipe { order: 3; }
  .ak-pcard-kicker-empty { display: none; }
  .ak-extras { grid-template-columns: minmax(0, 1fr); max-width: 520px; }
  .ak-tabs { display: flex; gap: 6px; justify-content: center; margin: 0 0 14px; }
  .ak-tab { border: 1px solid #A7F3D0; background: #fff; color: #065F46; font: inherit; font-weight: 700; font-size: 14px; padding: 8px 14px; border-radius: 999px; cursor: pointer; }
  .ak-tab[aria-pressed="true"] { background: #065F46; color: #fff; border-color: #065F46; }
  /* Une seule colonne de formule visible, la colonne des libellés reste à gauche */
  .ak-cmp-main [data-c] { display: none; }
  .ak-cmp-main[data-show="1"] [data-c="1"], .ak-cmp-main[data-show="2"] [data-c="2"], .ak-cmp-main[data-show="3"] [data-c="3"] { display: table-cell; }
  .ak-cmp-main th, .ak-cmp-main td { width: 50%; }
  .ak-promise { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 480px) {
  .ak-tarifs-hero { padding: 40px 0 8px; }
  .ak-tarifs-sub { font-size: 14.5px; }
  .ak-pcard { padding: 28px 20px 22px; }
  .ak-pcard-amt { font-size: 42px; }
  .ak-extra { padding: 18px 18px; }
  .ak-cmp th, .ak-cmp td { padding: 10px 10px; font-size: 13.5px; }
}
@media (prefers-reduced-motion: reduce) { .ak-pcard-cta { transition: none; } }
</style>
<script>
(function () {
  // Onglets du tableau comparatif (téléphone)
  var table = document.querySelector('.ak-cmp-main');
  document.querySelectorAll('.ak-tab').forEach(function (t) {
    t.addEventListener('click', function () {
      if (table) table.setAttribute('data-show', t.getAttribute('data-col'));
      document.querySelectorAll('.ak-tab').forEach(function (o) { o.setAttribute('aria-pressed', o === t ? 'true' : 'false'); });
    });
  });
})();
</script>

<?php
render_public_footer();
render_public_foot();
