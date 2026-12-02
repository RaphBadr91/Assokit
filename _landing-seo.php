<?php
/**
 * _landing-seo.php — Blocs partagés par les pages « logiciel-… » (pages commerciales).
 * --------------------------------------------------------------
 * - ak_landing_software_jsonld() : une seule entité SoftwareApplication (même @id partout),
 *   sans 'offers' ni note. Le résultat enrichi « application logicielle » de Google exige
 *   'offers' ET une note ('aggregateRating' ou 'review') : sans avis noté vérifiable, la page
 *   n'y est pas éligible, avec ou sans 'offers'. C'est voulu ; une alerte « champ manquant »
 *   dans la Search Console est attendue et sans effet sur le classement. Le prix reste affiché
 *   en clair sur la page (ak_landing_pricing) et sur /tarifs. L'entité est construite par
 *   ak_software_jsonld() (includes-pricing.php), la même sur /tarifs. ak_offer_jsonld() n'est
 *   donc appelée nulle part.
 * - ak_landing_faq_jsonld() : FAQPage construite à partir des questions AFFICHÉES sur la page.
 * - ak_landing_pricing() / ak_plan_cards() : les trois formules en cartes, au ton validé pour /tarifs
 *   (accroche, volumes, puces, bouton), prix et volumes lus par includes-pricing.php, Sur-mesure sur
 *   devis et l'option Site internet quand elle est proposée à la vente (ak_site_option_price).
 *   Aussi sur l'accueil (index.php).
 * - ak_landing_siblings() : liens entre les pages commerciales, une page = un besoin.
 * Requiert includes-public.php et includes-pricing.php (déjà chargés par les pages).
 * --------------------------------------------------------------
 */

if (!function_exists('ak_landing_software_jsonld')) {
    /** L'entité SoftwareApplication commune (ak_software_jsonld, includes-pricing.php) : ni 'offers' ni note. */
    function ak_landing_software_jsonld(string $description, array $features = [], string $category = 'BusinessApplication'): array {
        if (!function_exists('ak_software_jsonld')) require_once __DIR__ . '/includes-pricing.php';
        return ak_software_jsonld($description, $features, $category);
    }
}

if (!function_exists('ak_landing_faq_jsonld')) {
    /** $faqs : [[question, réponse en texte brut], …] — les mêmes que la FAQ affichée. */
    function ak_landing_faq_jsonld(array $faqs): array {
        return ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(fn($qa) => ['@type' => 'Question', 'name' => $qa[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $qa[1]]], $faqs)];
    }
}

if (!function_exists('ak_eur_short')) {
    /** 6000 → « 60 € », 1999 → « 19,99 € » (espace insécable avant €) : montants des blocs d'offre. */
    function ak_eur_short(int $cents): string {
        return ($cents % 100 === 0 ? number_format(intdiv($cents, 100), 0, ',', "\u{00A0}")
                                   : number_format($cents / 100, 2, ',', "\u{00A0}")) . "\u{00A0}€";
    }
}

if (!function_exists('ak_plan_cards')) {
    /**
     * Les trois formules en cartes, au ton validé par le fondateur (même texte que /tarifs) : court,
     * orienté bénéfice, sans calcul par jour, par membre ni par gestionnaire. Prix, volumes, écart
     * Pro − Essentiel, option Site internet et note de TVA lus par includes-pricing.php (base, sinon
     * dernier relevé, sinon grille de référence : Pro à 20,99 € même si la ligne manque en base).
     * Accueil et pages commerciales (ak_landing_pricing). Styles inclus une seule fois.
     * Mêmes règles que tarifs.php (à garder alignées) : badge de Pro « Le plus choisi » seulement si
     * ak_plan_badge() le constate en base, sinon « Recommandé » (L121-2 ; les pages vitrines n'ouvrent pas
     * la base : « Recommandé ») ; fonctions d'Équipe citées seulement une fois livrées (mêmes tests
     * is_file) ; « HT » après l'écart si la TVA s'applique ; Sur-mesure vers /contact?plan=sur-mesure ;
     * au téléphone, Pro en premier.
     * $audience : 'asso' (texte validé pour /tarifs) ou 'neutre' (pages entreprises et mixtes : mêmes
     * formules, prix, volumes et boutons ; accroche et puces sans « asso » ni « adhérents »).
     */
    function ak_plan_cards(string $audience = 'asso'): void {
        static $css_done = false;
        $neutre = ($audience === 'neutre');
        $db = (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) ? $GLOBALS['pdo'] : null;
        $st = ak_pricing_state($db);
        $vol = static function (string $slug) use ($st): string {
            $p = $st['plans'][$slug] ?? [];
            $n = static fn($v) => number_format((int)$v, 0, ',', "\u{00A0}");
            $m = ($p['adherents'] ?? null) === null ? 'Membres sans plafond' : 'Jusqu’à ' . $n($p['adherents']) . "\u{00A0}membres";
            $g = ($p['managers'] ?? null) === null ? 'gestionnaires sans plafond' : $n($p['managers']) . "\u{00A0}gestionnaire" . ((int)$p['managers'] > 1 ? 's' : '');
            return $m . ' · ' . $g;
        };
        // Écart Pro − Essentiel calculé (base, sinon grille de référence) ; masqué si un prix manque ou s'il n'est pas positif
        $c_ess = (int)($st['plans']['ak-essentiel']['price'] ?? 0);
        $c_pro = (int)($st['plans']['assokit']['price'] ?? 0);
        $gap = ($c_ess > 0 && $c_pro > 0) ? $c_pro - $c_ess : 0;
        $pro_vat = ak_plan_price('assokit', $db)['has_vat'];
        // Badge : allégation factuelle, jamais « Le plus choisi » en dur
        $badge = null;
        if ($db) {
            if (!function_exists('ak_plan_badge') && is_file(__DIR__ . '/plan-helpers.php')) {
                try { require_once __DIR__ . '/plan-helpers.php'; } catch (Throwable $e) { error_log('[ak_plan_cards] plan-helpers: ' . get_class($e)); }
            }
            try { if (function_exists('ak_plan_badge')) $badge = ak_plan_badge($db, 'assokit'); } catch (Throwable $e) { $badge = null; }
        }
        if ($badge !== 'Le plus choisi') $badge = 'Recommandé';
        // Fonctions d'Équipe : citées seulement une fois livrées (mêmes tests que tarifs.php)
        $live_n1 = is_file(__DIR__ . '/journal-equipe.php');
        $live_n2 = is_file(__DIR__ . '/boite-mail-attribuer.php');
        $live_n4 = is_file(__DIR__ . '/support-tickets.php') && strpos((string)@file_get_contents(__DIR__ . '/support-tickets.php'), 'priority_support') !== false;
        $plans = [
            'ak-essentiel' => [
                'name' => 'Essentiel', 'kicker' => 'Pour bien démarrer', 'badge' => '', 'cls' => ' is-ess',
                'hook' => $neutre ? 'Toute votre gestion, enfin au même endroit.' : 'Tout votre asso, enfin au même endroit.', 'plus' => '',
                'items' => $neutre
                    ? ['Clients et contacts', 'Factures et devis', 'Projets et agenda', 'Exports prêts pour le comptable']
                    : ['Adhérents et cotisations', 'Factures et devis', 'Événements et communication', 'Exports prêts pour le comptable'],
                'cta' => 'Commencer gratuitement', 'btn' => 'ghost',
            ],
            'assokit' => [
                'name' => 'Pro', 'kicker' => '', 'badge' => $badge, 'cls' => ' is-pro',
                'hook' => 'Assokit travaille à votre place.',
                'plus' => $gap > 0 ? 'Seulement ' . ak_eur_short($gap) . ($pro_vat ? "\u{00A0}HT" : '') . ' de plus qu’Essentiel' : '',
                'lead' => 'Tout Essentiel, plus :',
                'items' => [$neutre ? 'Relances automatiques des factures impayées' : 'Relances automatiques des cotisations en retard',
                            'Factures récurrentes et devis signés en ligne', 'Copilote IA : vos priorités chaque matin', 'Prévisions de trésorerie', 'Boîte mail intégrée'],
                'cta' => 'Essayer Pro gratuitement', 'btn' => 'primary',
            ],
            'ak-equipe' => [
                'name' => 'Équipe', 'kicker' => 'Pour les structures qui grandissent', 'badge' => '', 'cls' => ' is-equipe',
                'hook' => 'Toute l’équipe avance dans le même sens.', 'plus' => '',
                'lead' => 'Tout Pro, plus :',
                'items' => array_values(array_filter([
                    $live_n2 ? 'Boîte mail partagée : chaque message a son responsable' : null,
                    'Emploi du temps de l’équipe', 'Alertes en cas d’anomalie',
                    $live_n1 ? 'Journal d’activité' : null,
                    $live_n4 ? 'Support prioritaire' : null,
                ])),
                'cta' => 'Essayer gratuitement', 'btn' => 'dark',
            ],
        ];
        if (!$css_done) {
            $css_done = true;
            ?>
<style>
.ak-plans{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;max-width:1080px;margin:0 auto;align-items:stretch}
.ak-plan{position:relative;display:flex;flex-direction:column;background:#fff;border:1px solid var(--c-border,#E2E8F0);border-radius:20px;padding:28px 24px 24px;box-shadow:0 10px 30px -22px rgba(6,78,59,.35);text-align:left}
.ak-plan.is-pro{border:2px solid var(--c-emeraude,#059669);box-shadow:0 22px 50px -24px rgba(5,150,105,.45)}
.ak-plan-badge{position:absolute;top:-13px;left:24px;background:var(--c-emeraude,#059669);color:#fff;font-size:12.5px;font-weight:700;letter-spacing:.02em;padding:5px 12px;border-radius:999px}
.ak-plan-kicker{margin:0 0 4px;font-size:13px;font-weight:600;color:var(--c-emeraude-dark,#047857);text-transform:uppercase;letter-spacing:.04em}
.ak-plan-kicker.is-empty{visibility:hidden}
.ak-plan-name{margin:0;font-size:22px;color:var(--c-encre,#0F172A)}
.ak-plan-price{margin:10px 0 0;display:flex;align-items:baseline;gap:6px;flex-wrap:wrap;color:var(--c-encre,#0F172A)}
.ak-plan-price b{font-size:36px;line-height:1.1;letter-spacing:-.02em}
.ak-plan-price span{font-size:14px;color:var(--c-text-2,#475569);font-weight:600}
.ak-plan-ttc{margin:2px 0 0;font-size:13px;color:var(--c-text-2,#475569)}
.ak-plan-hook{margin:14px 0 0;font-size:17px;font-weight:700;line-height:1.35;color:var(--c-encre,#0F172A)}
.ak-plan-plus{display:inline-block;margin:10px 0 0;padding:5px 10px;border-radius:8px;background:var(--c-emeraude-light,#D1FAE5);color:#065F46;font-size:13.5px;font-weight:700}
.ak-plan-vol{margin:12px 0 0;font-size:14px;font-weight:600;color:var(--c-text-2,#475569)}
.ak-plan-list{list-style:none;margin:16px 0 22px;padding:16px 0 0;border-top:1px solid var(--c-border-soft,#F1F5F9);display:flex;flex-direction:column;gap:9px;flex:1}
.ak-plan-list li{position:relative;padding-left:24px;font-size:14.5px;line-height:1.45;color:var(--c-text,#0F172A)}
.ak-plan-list li::before{content:"";position:absolute;left:2px;top:4px;width:12px;height:7px;border-left:2.5px solid var(--c-emeraude,#059669);border-bottom:2.5px solid var(--c-emeraude,#059669);transform:rotate(-45deg)}
.ak-plan-list li.is-lead{padding-left:0;font-weight:700;color:var(--c-encre,#0F172A)}
.ak-plan-list li.is-lead::before{display:none}
.ak-plan-btn{display:block;text-align:center;padding:13px 18px;border-radius:12px;font-size:15.5px;font-weight:700;text-decoration:none;transition:transform .15s,box-shadow .15s}
.ak-plan-btn:hover{transform:translateY(-1px)}
.ak-plan-btn.is-primary{background:var(--c-emeraude,#059669);color:#fff;box-shadow:0 10px 22px -10px rgba(5,150,105,.6)}
.ak-plan-btn.is-ghost{background:#fff;color:var(--c-emeraude-dark,#047857);border:1.5px solid var(--c-emeraude,#059669)}
.ak-plan-btn.is-dark{background:var(--c-encre,#0F172A);color:#fff}
.ak-plans-extra{max-width:760px;margin:26px auto 0;text-align:center;display:flex;flex-direction:column;gap:10px;font-size:15px;line-height:1.55;color:var(--c-text-2,#475569)}
.ak-plans-extra p{margin:0}
.ak-plans-extra strong{color:var(--c-encre,#0F172A)}
.ak-plans-extra a{color:var(--c-emeraude-dark,#047857);font-weight:700}
.ak-plans-extra small{font-size:13px}
.ak-plans-note{font-size:13px}
@media (max-width:900px){.ak-plans{grid-template-columns:minmax(0,1fr);max-width:520px;gap:26px}.ak-plan.is-pro{order:1}.ak-plan.is-ess{order:2}.ak-plan.is-equipe{order:3}.ak-plan-kicker.is-empty{display:none}}
@media (max-width:480px){.ak-plan{padding:26px 18px 20px}.ak-plan-price b{font-size:32px}.ak-plans{gap:24px}}
</style>
            <?php
        }
        ?>
<div class="ak-plans">
  <?php foreach ($plans as $slug => $c): $pr = ak_plan_price($slug, $db); ?>
  <article class="ak-plan<?= $c['cls'] ?>">
    <?php if ($c['badge'] !== ''): ?><span class="ak-plan-badge"><?= pub_h($c['badge']) ?></span><?php endif; ?>
    <?php if ($c['kicker'] !== ''): ?><p class="ak-plan-kicker"><?= pub_h($c['kicker']) ?></p><?php else: ?><p class="ak-plan-kicker is-empty" aria-hidden="true">&nbsp;</p><?php endif; ?>
    <h3 class="ak-plan-name"><?= pub_h($c['name']) ?></h3>
    <p class="ak-plan-price"><b><?= pub_h($pr['ht']) ?></b><span>HT/mois</span></p>
    <?php if ($pr['has_vat']): ?><p class="ak-plan-ttc"><?= pub_h($pr['ttc_note']) ?></p><?php endif; ?>
    <p class="ak-plan-hook"><?= pub_h($c['hook']) ?></p>
    <?php if ($c['plus'] !== ''): ?><p class="ak-plan-plus"><?= pub_h($c['plus']) ?></p><?php endif; ?>
    <p class="ak-plan-vol"><?= pub_h($vol($slug)) ?></p>
    <ul class="ak-plan-list">
      <?php if (!empty($c['lead'])): ?><li class="is-lead"><?= pub_h($c['lead']) ?></li><?php endif; ?>
      <?php foreach ($c['items'] as $it): ?><li><?= pub_h($it) ?></li><?php endforeach; ?>
    </ul>
    <a href="/signup" class="ak-plan-btn is-<?= $c['btn'] ?>"><?= pub_h($c['cta']) ?></a>
  </article>
  <?php endforeach; ?>
</div>
<?php
        // Option Site internet (seulement si elle est proposée à la vente) et offre sur-mesure
        $site = function_exists('ak_site_option_price') ? ak_site_option_price($db) : ['sellable' => false];
        ?>
<div class="ak-plans-extra">
  <?php if (!empty($site['sellable'])): ?>
  <p><strong>Option Site internet&nbsp;:</strong> votre site pro, hébergé et mis à jour depuis Assokit. <?= pub_h(ak_eur_short((int)$site['setup_cents'])) ?>&nbsp;HT à la création, puis <?= pub_h(ak_eur_short((int)$site['monthly_cents'])) ?>&nbsp;HT/mois. <small>Engagement <?= (int)$site['min_months'] ?>&nbsp;mois.</small></p>
  <?php endif; ?>
  <p>Fédération ou collectivité&nbsp;? Offre sur-mesure, <a href="/contact?plan=sur-mesure">parlons-en</a>.</p>
  <p class="ak-plans-note"><?= pub_h(ak_vat_note($db)) ?> <a href="/tarifs">Comparer toutes les formules</a></p>
</div>
        <?php
    }
}

if (!function_exists('ak_landing_pricing')) {
    /**
     * Bloc « Tarifs » des pages commerciales : les trois formules en cartes (ak_plan_cards), prix lus
     * comme sur /tarifs (ak_pricing_state, dernier relevé en base), essai gratuit, Sur-mesure sur devis.
     * Jamais de prix d'ancienne formule. $title : titre de section (HTML maîtrisé, pas de donnée saisie).
     * $audience : 'asso' ou 'neutre' (pages entreprises et mixtes), voir ak_plan_cards().
     */
    function ak_landing_pricing(string $title = 'Trois formules, <em>sans engagement</em>', string $audience = 'asso'): void {
        $trial = defined('AK_TRIAL_DAYS') ? (int) AK_TRIAL_DAYS : 14;
        // « Sans engagement » n'est pas répété sous un titre qui le dit déjà
        $lead = $trial . "\u{00A0}jours d’essai gratuit · Sans carte bancaire"
              . (stripos(strip_tags($title), 'engagement') === false ? ' · Sans engagement' : '');
        ?>
<section class="pub-section" id="formules">
  <div class="pub-container">
    <div class="pub-section-head"><span class="pub-section-eyebrow">Tarifs</span><h2 class="pub-h2"><?= $title ?></h2><p class="pub-section-lead"><?= pub_h($lead) ?></p></div>
    <?php ak_plan_cards($audience); ?>
  </div>
</section>
        <?php
    }
}

if (!function_exists('ak_landing_siblings')) {
    /** Les autres pages commerciales (hors page courante), chacune sur son besoin propre. */
    function ak_landing_siblings(string $current): void {
        $all = [
            '/logiciel-association'              => ['🤝', 'Logiciel de gestion d\'association', 'Adhérents, cotisations, assemblées générales, projets et communication dans un seul outil.'],
            '/logiciel-adherents'                => ['👥', 'Gestion des adhérents', 'Fichier des membres, rôles, espaces adhérents, import depuis Excel et renouvellements.'],
            '/logiciel-cotisation-association'   => ['💸', 'Gestion des cotisations', 'Campagnes et tarifs, règlements enregistrés, qui est à jour, relances des adhésions.'],
            '/logiciel-comptabilite-association' => ['📊', 'Comptabilité d\'association', 'Recettes, dépenses, justificatifs, bilan par projet et exports pour l\'expert-comptable.'],
            '/logiciel-facturation'              => ['🧾', 'Facturation et devis', 'Devis signés en ligne, factures, avoirs, relances d\'impayés et facture électronique.'],
            '/logiciel-gestion-tpe'              => ['🏗️', 'Gestion de TPE', 'Clients, chantiers, devis, factures, trésorerie et rentabilité par projet.'],
        ];
        unset($all[$current]);
        ?>
<section class="pub-section pub-section-creme">
  <div class="pub-container">
    <div class="pub-section-head reveal"><span class="pub-section-eyebrow">Les autres outils Assokit</span><h2 class="pub-h2">Le même logiciel, <em>pour chaque besoin</em></h2></div>
    <div class="lp-grid">
      <?php foreach ($all as $url => $c): ?>
        <a href="<?= $url ?>" class="lp-card reveal" style="text-decoration:none;color:inherit;"><div class="lp-ic"><?= $c[0] ?></div><h3><?= pub_h($c[1]) ?></h3><p><?= pub_h($c[2]) ?></p></a>
      <?php endforeach; ?>
    </div>
  </div>
</section>
        <?php
    }
}
