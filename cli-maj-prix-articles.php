<?php
/**
 * cli-maj-prix-articles.php — met les prix d'Assokit cités dans les articles du blog à la grille en vigueur.
 * Ligne de commande uniquement.
 *
 *   /usr/local/bin/php cli-maj-prix-articles.php                  simulation : avant / après, article par article (rien n'est écrit)
 *   /usr/local/bin/php cli-maj-prix-articles.php --apply          sauvegarde l'ancien texte, puis écrit les corrections
 *   /usr/local/bin/php cli-maj-prix-articles.php --restaurer=LOT  remet le texte d'avant une exécution --apply (LOT affiché par --apply)
 *   options : --article=slug   un seul article (essai) ;
 *             --force          accepte d'écrire alors que la grille en base porte encore un ancien prix (voir plus bas).
 *
 * À lancer APRÈS la mise à jour de la grille en base (asso_plans : Essentiel, Pro, Équipe) : les nouveaux
 * prix et la limite de membres d'Essentiel sont LUS EN BASE (ak_pricing_state, includes-pricing.php, la même
 * lecture que /tarifs), jamais écrits ici (grille du 04/12/2026 : Essentiel 14,99 € HT et 20 membres, Pro
 * 21,99 € HT, Équipe 59,99 € HT). Si la base porte encore un ancien prix (Pro à 49,99 €, 29,99 € ou 20,99 € HT,
 * Essentiel à 19,99 € HT), --apply refuse d'écrire (sauf --force) : lancez d'abord les migrations de la grille
 * (2026-12-04-grille-1499-2199.sql).
 *
 * Ce qui est parcouru :
 *   - asso_blog_articles (titre, extrait, texte, titre et description SEO), publiés ou non ;
 *   - asso_blog_topics (sujets encore à rédiger : titre et consignes), pour que le générateur ne
 *     reprenne pas un ancien prix ;
 *   - fond_campagnes (campagnes d'e-mailing du fondateur pas encore terminées) : SIGNALÉES seulement,
 *     jamais modifiées (texte HTML à relire dans fondateur-campagnes.php).
 *
 * Ce qui est corrigé automatiquement, dans une phrase (ou une ligne de tableau) qui parle d'Assokit ou de ses
 * formules, sans autre logiciel plus près du prix :
 *   - un ancien prix de Pro (49,99 € HT de l'ancienne offre unique et 59,99 € TTC ; 29,99 € HT et 35,99 € TTC
 *     de novembre 2026 ; 20,99 € HT et 25,19 € TTC du 02/12/2026) : il devient le prix de Pro lu en base ;
 *   - un ancien prix d'Essentiel (19,99 € HT, 23,99 € TTC) : il devient le prix d'Essentiel lu en base,
 *     quand Essentiel est cité juste à côté (ou quand Assokit seul est cité et que le prix d'entrée de la
 *     grille est celui d'Essentiel : les deux lectures donnent le même montant) ;
 *   - « dès / à partir de » un ancien prix, sans formule citée : le plus petit prix de la grille
 *     (« dès 19,99 € » → « dès 14,99 € ») ;
 *   - l'ancienne limite de membres d'Essentiel (« 50 membres », « 100 membres » de la première grille), quand
 *     Essentiel est cité juste à côté : la limite lue en base (« 20 membres »).
 * Le prix est écrit en HT (« HT » ajouté s'il manquait, sauf dans le titre SEO), ou en TTC quand la TVA
 * s'applique.
 *
 * Sans TVA (art. 293 B du CGI), un ancien prix TTC devient le prix HT (le prix payé), comme sur /tarifs.
 *
 * Ce qui est SIGNALÉ à part, à relire à la main (jamais modifié) : ancien prix sans mention d'Assokit dans
 * la phrase, ou plus près d'un autre logiciel, ou attribué à une autre formule (ancien prix de Pro près
 * d'Essentiel ou d'Équipe, ancien prix d'Essentiel près de Pro ou d'Équipe) ; ancien prix dans une
 * phrase au passé ou de comparaison (« coûtait 49,99 € en 2025 », « passe de 29,99 € à… », « au lieu
 * de… ») ; ancien prix dans une phrase sur l'offre fondateur (20,99 € y était le prix fondateur, qui
 * n'est plus celui de Pro) ; ancien prix qui n'est pas un abonnement mensuel (« par an », « par
 * donateur », cotisation, don, reçu fiscal, réduction d'impôt…) ; ancien prix annuel (599,88 €, 359,88 €, 239,88 €, 251,88 €…) ; « 50 membres » ou « 100 membres »
 * dans une phrase sur Assokit sans Essentiel cité à côté ; « 59,99 € » sans HT ni TTC hors d'une phrase sur
 * Équipe ; prix d'une formule attribué à une autre ; montants ronds ou calculés qui parlent d'Assokit
 * (« 30 €/mois », « 1 € par jour », « 10 € de plus », « 600 € par an ») ; formule « Démarrage ».
 * Les montants juridiques ou fiscaux des articles (153 000 €, 66 %, amende de 15 €…) ne sont jamais
 * touchés : seuls les montants ci-dessus, dans une phrase sur Assokit, le sont.
 * Une phrase (ou ligne de tableau) qui contient un seul point signalé ne reçoit AUCUNE correction
 * automatique : elle est listée entière « À RELIRE », jamais publiée à moitié corrigée (ex. « Essentiel à
 * 14,99 € et Pro à 21,99 € : 1 € d'écart »).
 *
 * Au passage, la lecture de la grille réécrit le relevé des prix des pages vitrines qui n'ouvrent pas la
 * base (uploads/offer-price.json : accueil, pages « logiciel-… ») : un relevé resté à un ancien prix est
 * ainsi remplacé dès ce script lancé, même en simulation.
 *
 * Sauvegarde : chaque texte modifié est d'abord copié dans la table ak_maj_prix_sauvegarde (créée au
 * premier --apply), avec le numéro de lot affiché ; --restaurer=LOT remet ces textes (seulement s'ils
 * n'ont pas été retouchés depuis). Relancé, le script ne trouve plus rien à corriger (idempotent).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-pricing.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    try {
        $pdo = new PDO(
            'mysql:host=' . (defined('DB_HOST') ? DB_HOST : 'localhost') . ';dbname=' . (defined('DB_NAME') ? DB_NAME : '') . ';charset=utf8mb4',
            defined('DB_USER') ? DB_USER : '', defined('DB_PASS') ? DB_PASS : '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } catch (Throwable $e) {
        fwrite(STDERR, "Connexion à la base impossible.\n"); exit(1);
    }
}
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$opts = getopt('', ['apply', 'force', 'help', 'article:', 'restaurer:']);
if (isset($opts['help'])) {
    echo "Usage : php cli-maj-prix-articles.php [--apply [--force]] [--article=slug] | --restaurer=LOT\n"; exit(0);
}
$apply = isset($opts['apply']);
$only_slug = isset($opts['article']) ? (string)$opts['article'] : '';

const AKP_BACKUP = 'ak_maj_prix_sauvegarde';
$NB = "\u{00A0}";

/** Colonnes existantes d'une table ([] si la table n'existe pas). */
function akp_columns(PDO $pdo, string $table): array {
    try {
        $out = [];
        foreach ($pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`')->fetchAll(PDO::FETCH_ASSOC) as $c) $out[$c['Field']] = true;
        return $out;
    } catch (Throwable $e) { return []; }
}

// ============================================================
// --restaurer=LOT
// ============================================================
if (isset($opts['restaurer'])) {
    $lot = (string)$opts['restaurer'];
    if (!akp_columns($pdo, AKP_BACKUP)) { fwrite(STDERR, "Aucune sauvegarde (table " . AKP_BACKUP . " absente).\n"); exit(1); }
    $st = $pdo->prepare('SELECT * FROM ' . AKP_BACKUP . ' WHERE lot = ? ORDER BY id DESC');
    $st->execute([$lot]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) { fwrite(STDERR, "Lot « {$lot} » introuvable.\n"); exit(1); }
    $ok = 0; $skip = 0;
    $pdo->beginTransaction();
    foreach ($rows as $b) {
        $t = $b['table_name']; $c = $b['column_name'];
        if (!in_array($t, ['asso_blog_articles', 'asso_blog_topics'], true) || !preg_match('/^[a-z_]+$/', $c)) { $skip++; continue; }
        $u = $pdo->prepare("UPDATE `$t` SET `$c` = ? WHERE id = ? AND `$c` = ?");
        $u->execute([$b['old_value'], (int)$b['row_id'], $b['new_value']]);
        if ($u->rowCount() > 0) $ok++; else { $skip++; echo "  ⚠ {$t} #{$b['row_id']} {$c} : texte retouché depuis, non restauré\n"; }
    }
    $pdo->commit();
    echo "Restauration du lot {$lot} : {$ok} texte(s) remis, {$skip} ignoré(s).\n";
    exit(0);
}

// ============================================================
// Grille en vigueur (lue en base)
// ============================================================
$state = ak_pricing_state($pdo);
if (($state['source'] ?? '') !== 'db') { fwrite(STDERR, "Base injoignable : prix de la grille illisibles.\n"); exit(1); }
$grid_rows = [];
try {
    $grid_rows = $pdo->query("SELECT slug, price_cents FROM asso_plans WHERE slug IN ('ak-essentiel','assokit','ak-equipe')
                                AND COALESCE(grille_version, 0) >= " . (int)AK_GRID_VERSION . " AND price_cents > 0")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Throwable $e) { $grid_rows = []; }
if (count($grid_rows) < 3) {
    // Raison exacte, formule par formule (Pro = slug technique « assokit », à la grille seulement une fois
    // transformée par la relance de 2026-11-09 : avant, son prix en base est l'ancien prix de 49,99 €).
    $why = [];
    try {
        $by = [];
        foreach ($pdo->query("SELECT slug, price_cents, grille_version FROM asso_plans WHERE slug IN ('ak-essentiel','assokit','ak-equipe','pro') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $by[$r['slug']] ??= $r;
        }
        foreach (['ak-essentiel' => 'Essentiel', 'assokit' => 'Pro', 'ak-equipe' => 'Équipe'] as $s => $n) {
            if (isset($grid_rows[$s])) continue;
            if (!isset($by[$s])) {
                $why[] = ($s === 'assokit' && isset($by['pro']))
                    ? "Pro : aucune ligne « assokit », la formule historique s'appelle « pro » : lancez php migrations/run.php 2026-12-03-formule-historique-pro.sql, puis php migrations/run.php 2026-12-04-grille-1499-2199.sql, puis php cli-rattacher-fondateur.php --apply --email, puis relancez php migrations/run.php 2026-11-09-grille-tarifaire.sql"
                    : "{$n} : ligne « {$s} » absente";
            } elseif ((int)($by[$s]['grille_version'] ?? 0) < (int)AK_GRID_VERSION) {
                $why[] = $s === 'assokit'
                    ? "Pro : la ligne « assokit » est encore la formule historique (" . number_format((int)$by[$s]['price_cents'] / 100, 2, ',', ' ') . " € HT) : rattachez ses clients (php cli-rattacher-fondateur.php --apply --email), puis relancez php migrations/run.php 2026-11-09-grille-tarifaire.sql"
                    : "{$n} : valeurs de la grille pas encore posées (ligne « {$s} »)";
            } else {
                $why[] = "{$n} : prix nul en base (ligne « {$s} »)";
            }
        }
    } catch (Throwable $e) {}
    fwrite(STDERR, "La grille (Essentiel, Pro, Équipe) n'est pas en base (asso_plans.grille_version) : lancez d'abord les migrations de la grille.\n"
        . ($why ? "  - " . implode("\n  - ", $why) . "\n" : ''));
    exit(1);
}
$FORMULAS = ['ak-essentiel' => 'Essentiel', 'assokit' => 'Pro', 'ak-equipe' => 'Équipe'];
$price = [];
foreach ($FORMULAS as $slug => $n) $price[$slug] = (int)$grid_rows[$slug];
$vat = $state['vat_rate'];                       // null = inconnu, 0 = TVA non applicable
$from = (int)$state['from_cents'];
$split = fn(int $c) => ak_price_split($c, $vat);
$site = ak_site_option_price($pdo);

// Ancien prix encore en base (Pro à 49,99 €, 29,99 € ou 20,99 € ; Essentiel à 19,99 €) : la migration de la grille
// n'est pas passée, rien ne doit être réécrit. La grille du 04/12/2026 (1499 / 2199 / 5999) est acceptée, comme
// toute grille réglée ensuite dans Pilotage › Plans tarifaires.
$OLD_PRO = [4999, 2999, 2099];
$OLD_ESS = [1999];
$grid_is_old = in_array($price['assokit'], $OLD_PRO, true) || in_array($price['ak-essentiel'], $OLD_ESS, true);
// Limite de membres d'Essentiel lue en base (null = sans plafond : les anciennes limites ne sont alors que signalées)
$ess_members = $state['plans']['ak-essentiel']['adherents'] ?? null;
$OLD_ESS_MEMBERS = array_values(array_diff([50, 100], [(int)$ess_members]));

// Montants actuels (centimes) : HT, et TTC quand la TVA s'applique
$CUR_HT = []; $CUR_TTC = [];
foreach ($price as $slug => $c) { $CUR_HT[$c] = $slug; $CUR_TTC[$split($c)['ttc_cents']] = $slug; }
foreach ([(int)$site['setup_cents'], (int)$site['monthly_cents']] as $c) if ($c > 0) { $CUR_HT[$c] ??= 'site'; $CUR_TTC[$split($c)['ttc_cents']] ??= 'site'; }
// Montants calculés justes, jamais signalés : écarts entre formules (« 1 € de plus ») et prix par jour
$CUR_GAPS = [max(0, $price['assokit'] - $price['ak-essentiel']) => true, max(0, $price['ak-equipe'] - $price['assokit']) => true];
$CUR_PER_DAY = [];
foreach ($price as $c) $CUR_PER_DAY[(int)round($c / 30)] = true;
// Prix annuels justes (12 mois, au centime ou arrondis à l'euro) : jamais signalés
$CUR_PER_YEAR = [];
foreach ($price as $c) { $CUR_PER_YEAR[$c * 12] = true; $CUR_PER_YEAR[(int)round($c * 12 / 100) * 100] = true; }
// Anciens prix annuels d'Assokit (12 × 49,99 € HT, 29,99 € HT, 35,99 € TTC, 59,99 € TTC ; 12 × 19,99 € HT,
// 23,99 € TTC, 20,99 € HT, 25,19 € TTC) : toujours SIGNALÉS, jamais corrigés (le nouveau montant dépend de la
// phrase : HT, TTC, remise…). Un montant annuel juste au regard de la grille actuelle n'est pas signalé.
$OLD_YEAR = [59988 => true, 35988 => true, 43188 => true, 71988 => true, 23988 => true, 28788 => true, 25188 => true, 30228 => true];
foreach (array_keys($OLD_YEAR) as $c) if (isset($CUR_PER_YEAR[$c])) unset($OLD_YEAR[$c]);

// Anciens prix d'Assokit : [centimes => [taxe attendue, formule dont c'était le prix]]
// Taxe : 'HT' = HT ou sans mention, 'TTC' = TTC ou sans mention, 'TTC!' = TTC seulement.
// Formule : 'assokit' (Pro, ou l'ancienne offre unique), 'ak-essentiel' (Essentiel).
$OLD = [
    4999 => ['HT', 'assokit'], 2999 => ['HT', 'assokit'], 2099 => ['HT', 'assokit'],
    3599 => ['TTC', 'assokit'], 2519 => ['TTC', 'assokit'], 5999 => ['TTC!', 'assokit'],
    1999 => ['HT', 'ak-essentiel'], 2399 => ['TTC', 'ak-essentiel'],
];
// Un ancien montant redevenu prix actuel (HT ou TTC) n'est plus « ancien »
foreach ($OLD as $c => [$t, $own]) {
    if ($t === 'HT' && isset($CUR_HT[$c])) unset($OLD[$c]);
    if ($t === 'TTC' && isset($CUR_TTC[$c]) && !empty($split(100)['has_vat'])) unset($OLD[$c]);
}

$fmt = function (int $cents, string $sep = ','): string {
    return intdiv($cents, 100) . $sep . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
};

echo "Grille en base : Essentiel " . $split($price['ak-essentiel'])['per_month']
   . ($ess_members !== null ? " (" . number_format((int)$ess_members, 0, ',', ' ') . " membres)" : '')
   . ", Pro " . $split($price['assokit'])['per_month']
   . ", Équipe " . $split($price['ak-equipe'])['per_month'] . " ; « dès » " . $split($from)['per_month']
   . " ; TVA : " . ($vat === null ? 'inconnue' : ($vat > 0 ? $split(100)['rate_label'] : 'non applicable')) . "\n";
if (defined('AK_OFFER_CACHE_FILE') && is_file(AK_OFFER_CACHE_FILE)) {
    $cache = json_decode((string)@file_get_contents(AK_OFFER_CACHE_FILE), true);
    $cache_pro = (int)($cache['plans']['assokit']['price'] ?? 0);
    echo "Relevé des pages vitrines (uploads/offer-price.json) : Pro à " . ($cache_pro > 0 ? $split($cache_pro)['per_month'] : '?')
       . ($cache_pro === $price['assokit'] ? " (à jour)\n" : " — NON À JOUR : vérifiez les droits d'écriture sur uploads/\n");
}
if ($grid_is_old) {
    echo "⚠ La grille en base porte un ANCIEN prix (Essentiel " . $split($price['ak-essentiel'])['per_month'] . ", Pro " . $split($price['assokit'])['per_month']
       . ") : lancez d'abord les migrations de la grille (php migrations/run.php 2026-12-04-grille-1499-2199.sql).\n";
    if ($apply && !isset($opts['force'])) { fwrite(STDERR, "--apply refusé (ajoutez --force pour passer outre).\n"); exit(1); }
}
echo ($apply ? "Mode : ÉCRITURE (--apply)\n" : "Mode : simulation (rien n'est écrit ; --apply pour corriger)\n") . "\n";

// ============================================================
// Analyse d'un texte
// ============================================================
// Mentions d'Assokit et de ses formules (« Pro » seul, mais jamais « Chorus Pro », « EBP Pro »…)
// Types : 'brand' (Assokit lui-même), puis les formules, par slug (assokit = Pro)
const AKP_ANCHORS = [
    'brand'        => '/\bAssokit\b|\bnotre (?:logiciel|outil|solution)\b/iu',
    'assokit'      => '/(?<!Chorus )(?<!EBP )(?<!Sage )(?<!Ciel )(?<!Office )(?<!Microsoft )\bPro\b(?![-\x{2019}\'])/u',
    'ak-essentiel' => '/\bEssentiel\b/u',
    'ak-equipe'    => '/\bÉquipe\b/u',
];
// Autres logiciels ou prestataires : un prix plus proche d'eux que d'Assokit n'est pas celui d'Assokit
const AKP_FOREIGN = '/\b(?:HelloAsso|Hello Asso|AssoConnect|Assoconnect|Pep[\'\x{2019}]s ?Up|Assoclic|Basicompta|Sage|EBP|Ciel|Iris ?Asso|Pennylane|Indy|Tiime|Henrri|Axonaut|Sellsy|Zervant|Freebe|Abby|QuickBooks|Odoo|Excel|Google Sheets|Canva|Mailchimp|Brevo|Sendinblue|Wix|WordPress|Jimdo|Weezevent|Billetweb|Yapla|Kananas|Joinly|Twizzit|GestAsso|Qonto|Shine|SumUp|Lydia|Zettle|Stripe|PayPal|Chorus Pro|banque|comptable|expert-comptable|prestataire|concurrent)\b/iu';
// Montant en euros : « 49,99 € », « 49,99€ HT/mois », « 30 euros par mois », « 1 250 € »
const AKP_SP = '[ \t\x{00A0}\x{202F}]*';
define('AKP_AMOUNT', '/(?<![\d.,])(?P<int>\d{1,3}(?:[\x{00A0}\x{202F} ]\d{3})+|\d+)(?:(?P<sep>[,.])(?P<dec>\d{2}))?(?![\d])'
    . '(?P<cur>' . AKP_SP . '(?:€|euros?\b|EUR\b))'
    . '(?P<tax1>' . AKP_SP . '(?:HT|TTC)\b)?'
    . '(?P<per>' . AKP_SP . '(?:\/|par' . AKP_SP . ')' . AKP_SP . '(?:mois|an|jour|personne|membre|utilisateur|adhérent)\b)?'
    . '(?P<tax2>' . AKP_SP . '(?:HT|TTC)\b)?/u');

/**
 * Ancien prix qui n'est sans doute PAS un abonnement mensuel d'Assokit (montant égal par hasard) : raison, ou null.
 * « 19,99 € par an », « 20,99 € par donateur », « une cotisation de 19,99 € », « don moyen de 20,99 € »,
 * phrase sur un reçu fiscal ou une réduction d'impôt. Un tel montant n'est jamais réécrit (ni « HT » ajouté).
 */
function akp_not_subscription(string $text, int $s, int $e, int $pos, int $len, string $per, array $anchors): ?string {
    if ($per !== '' && !preg_match('/\bmois\b/u', $per)) return 'montant « ' . trim($per) . ' » : pas un prix d\'abonnement mensuel ?';
    // « 20,99 € par donateur », « 19,99 € / enfant » (unité que AKP_AMOUNT ne connaît pas)
    $after = substr($text, $pos + $len, max(0, min(40, $e - $pos - $len)));
    if (preg_match('/^' . AKP_SP . '(?:\/|par\b)' . AKP_SP . '(?!mois\b)(\p{L}+)/u', $after, $m)) return 'montant « par ' . $m[1] . ' » : pas un prix d\'abonnement mensuel ?';
    $sentence = substr($text, $s, $e - $s);
    if (preg_match('/r[ée]duction' . AKP_SP . 'd[\'\x{2019}]imp[ôo]ts?|re[çc]us?' . AKP_SP . 'fisca|d[ée]fiscalis|d[ée]ductibles?\b/iu', $sentence))
        return 'phrase fiscale (reçu fiscal, réduction d\'impôt) : montant d\'un don ou d\'une cotisation ?';
    // Mot de cotisation / don juste avant le montant, sans Assokit ni formule entre les deux
    // (« gérez vos cotisations avec Assokit Pro à 20,99 € » reste un prix d'Assokit)
    $w0 = max($s, $pos - 60);
    if (preg_match_all('/\b(?:cotisations?|dons?|donateurs?|donations?|adh[ée]sions?|subventions?|amendes?|billets?|billetterie|repas|participations?)\b/iu',
            substr($text, $w0, $pos - $w0), $mm, PREG_OFFSET_CAPTURE)) {
        $kw = end($mm[0]); $kpos = $w0 + $kw[1];
        foreach ($anchors as $a) if ($a[1] > $kpos && $a[1] < $pos) return null;
        return 'montant près de « ' . $kw[0] . ' » : cotisation, don ou billet plutôt qu\'un prix d\'Assokit ?';
    }
    return null;
}

/** Bornes [début, fin[ (octets) de la phrase, ou de la ligne de tableau, qui contient $pos. */
function akp_segment(string $text, int $pos, int $len): array {
    $ls = strrpos(substr($text, 0, $pos), "\n"); $ls = $ls === false ? 0 : $ls + 1;
    $le = strpos($text, "\n", $pos + $len); $le = $le === false ? strlen($text) : $le;
    $line = substr($text, $ls, $le - $ls);
    if (strpos($line, '|') !== false) return [$ls, $le];   // ligne de tableau Markdown : toute la ligne
    $s = $ls;
    if (preg_match_all('/[.!?…](?:\*\*|\*|»|")?\s+/u', substr($text, $ls, $pos - $ls), $m, PREG_OFFSET_CAPTURE)) {
        $last = end($m[0]); $s = $ls + $last[1] + strlen($last[0]);
    }
    $e = $le;
    if (preg_match('/[.!?…](?=\s|$)/u', substr($text, $pos + $len, $le - $pos - $len), $m, PREG_OFFSET_CAPTURE)) {
        $e = $pos + $len + $m[0][1] + strlen($m[0][0]);
    }
    return [$s, $e];
}

/** Ancres trouvées dans [$s, $e[ : [[type, position], …]. */
function akp_anchors(string $text, int $s, int $e): array {
    $seg = substr($text, $s, $e - $s);
    $out = [];
    foreach (AKP_ANCHORS as $type => $re) {
        if (preg_match_all($re, $seg, $m, PREG_OFFSET_CAPTURE)) foreach ($m[0] as $x) $out[] = [$type, $s + $x[1]];
    }
    return $out;
}
function akp_nearest(array $anchors, int $pos): ?array {
    $best = null;
    foreach ($anchors as $a) { $d = abs($a[1] - $pos); if ($best === null || $d < $best[2]) $best = [$a[0], $a[1], $d]; }
    return $best;
}
function akp_foreign_dist(string $text, int $s, int $e, int $pos): ?int {
    if (!preg_match_all(AKP_FOREIGN, substr($text, $s, $e - $s), $m, PREG_OFFSET_CAPTURE)) return null;
    $best = null;
    foreach ($m[0] as $x) { $d = abs($s + $x[1] - $pos); if ($best === null || $d < $best) $best = $d; }
    return $best;
}
function akp_clip(string $s, int $max = 240): string {
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
}

/**
 * Analyse un texte : ['text' => texte corrigé, 'fixes' => [[avant, après], …], 'review' => [[phrase, raison], …]].
 * $add_ht : ajouter « HT » quand l'ancien prix n'avait pas de mention (faux pour le titre SEO, trop court).
 */
function akp_analyse(string $text, bool $add_ht): array {
    global $OLD, $OLD_YEAR, $CUR_HT, $CUR_TTC, $CUR_GAPS, $CUR_PER_DAY, $CUR_PER_YEAR, $price, $from, $vat, $split, $fmt, $NB, $FORMULAS;
    $fixes = []; $review = []; $edits = []; $segs = []; $blocked = [];
    // Ancienne limite de membres d'Essentiel (« jusqu'à 50 membres »), avant les montants
    akp_members($text, $edits, $segs, $review, $blocked);
    if ($text === '' || !preg_match_all(AKP_AMOUNT, $text, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) $mm = [];
    foreach ($mm as $m) {
        $pos = $m[0][1]; $len = strlen($m[0][0]);
        $int = (int)preg_replace('/\D/', '', $m['int'][0]);
        $has_dec = isset($m['dec']) && $m['dec'][1] >= 0 && $m['dec'][0] !== '';
        $cents = $int * 100 + ($has_dec ? (int)$m['dec'][0] : 0);
        $tax = '';
        foreach (['tax1', 'tax2'] as $k) if (isset($m[$k]) && $m[$k][1] >= 0 && trim($m[$k][0], " \t\u{00A0}\u{202F}") !== '') $tax = trim($m[$k][0], " \t\u{00A0}\u{202F}");
        $per = (isset($m['per']) && $m['per'][1] >= 0) ? $m['per'][0] : '';
        [$s, $e] = akp_segment($text, $pos, $len);
        $sentence = substr($text, $s, $e - $s);
        $anchors = akp_anchors($text, $s, $e);
        $near = akp_nearest($anchors, $pos);                       // Assokit ou une formule, le plus proche
        if ($near === null) {
            // Phrase sans mention : réponse de FAQ ou paragraphe sous un titre qui parle d'Assokit
            // (« **Combien coûte Assokit ?** » ou « ## Combien coûte Assokit ? » sur la ligne non vide précédente)
            $ls = strrpos(substr($text, 0, $s), "\n");
            $prev = $ls === false ? '' : rtrim(substr($text, 0, $ls));
            $pl = strrpos($prev, "\n"); $pl = $pl === false ? 0 : $pl + 1;
            $pline = substr($prev, $pl);
            if (preg_match('/^\s*(?:#{1,6}\s.*|\*\*.*\?\s*\*\*\s*)$/u', $pline)) {
                foreach (akp_anchors($text, $pl, $pl + strlen($pline)) as $a) if ($a[0] === 'brand') { $near = ['brand', $a[1], 1000]; break; }
            }
        }
        $nf = akp_nearest(array_values(array_filter($anchors, fn($a) => $a[0] !== 'brand')), $pos);
        $formula = ($nf !== null && $nf[2] <= 60) ? $nf[0] : null;  // formule citée juste à côté du montant
        $fdist = akp_foreign_dist($text, $s, $e, $pos);
        $about_ak = $near !== null && ($fdist === null || $near[2] <= $fdist);
        $before = substr($text, max($s, $pos - 30), $pos - max($s, $pos - 30));
        $is_from = (bool)preg_match('/(?:à partir de|dès|a partir de)' . AKP_SP . '$/iu', $before);

        // 1) Ancien prix d'Assokit (de Pro ou d'Essentiel)
        // (« 59,99 € » n'est ancien qu'avec « TTC » : sans mention ou en HT, c'est le prix d'Équipe, vu plus bas)
        if ($has_dec && isset($OLD[$cents]) && !($OLD[$cents][0] === 'TTC!' && $tax !== 'TTC')) {
            [$rule, $own] = $OLD[$cents];
            $tax_ok = ($rule === 'HT' && $tax !== 'TTC') || ($rule === 'TTC' && $tax !== 'HT') || ($rule === 'TTC!' && $tax === 'TTC');
            $why = null;
            if (!$about_ak) $why = $near === null ? 'ancien prix d\'Assokit ? (aucune mention d\'Assokit dans la phrase)' : 'ancien prix, plus proche d\'un autre logiciel que d\'Assokit';
            // Offre fondateur : 20,99 € (et 29,99 €) y étaient aussi le prix fondateur, qui n'est plus celui de Pro
            elseif (preg_match('/\bfondat(?:eur|rice)s?\b|\bfounders?\b/iu', $sentence))
                $why = 'ancien prix dans une phrase sur l\'offre fondateur (prix fondateur actuel : voir Pilotage › Plans tarifaires)';
            elseif (($ns = akp_not_subscription($text, $s, $e, $pos, $len, $per, $anchors)) !== null) $why = $ns;
            elseif (!$tax_ok) $why = 'ancien montant avec une mention HT/TTC inattendue';
            elseif ($formula !== null && $formula !== $own) $why = 'ancien prix ' . ($own === 'ak-essentiel' ? 'd\'Essentiel' : 'de Pro') . ' attribué à ' . $FORMULAS[$formula];
            elseif ($own === 'ak-essentiel' && $formula === null && !$is_from && $from !== $price['ak-essentiel'])
                $why = 'ancien prix d\'Essentiel sans formule citée (Essentiel, ou prix d\'entrée de la grille ?)';
            elseif ($rule !== 'HT' && $vat === null) $why = 'ancien prix TTC, taux de TVA inconnu';
            // Sans TVA, un ancien TTC devient le prix HT : à côté d'un autre montant (« 20,99 € HT, soit 25,19 € TTC »),
            // la phrase répéterait le même prix : elle se réécrit à la main
            elseif ($rule !== 'HT' && empty($split(100)['has_vat']) && $tax === 'TTC' && preg_match_all(AKP_AMOUNT, $sentence) > 1)
                $why = 'ancien prix TTC à côté d\'un autre montant (sans TVA, le TTC disparaît : phrase à réécrire)';
            elseif (akp_is_past($sentence)) $why = 'ancien prix cité au passé ou comparé (phrase historique ?)';
            if ($why !== null) {
                $review[] = [$sentence, $why . ' : « ' . trim($m[0][0]) . ' »'];
                // Phrase avec un ancien prix à relire : aucun autre montant n'y est corrigé (jamais une
                // phrase à moitié corrigée, ex. « 21,99 € HT, soit 25,19 € TTC »)
                $blocked[$s] = $e;
                continue;
            }
            // Nouveau montant : celui de la formule dont c'était le prix (Pro ou Essentiel) ; « dès / à partir de »
            // sans formule citée : le plus petit prix de la grille.
            // Ancien prix TTC → prix TTC quand la TVA s'applique ; sans TVA (art. 293 B du CGI), prix HT, le prix
            // payé (comme la page Tarifs, qui n'affiche alors aucun TTC).
            $target_ht = ($is_from && $formula === null) ? $from : $price[$own];
            $want_ttc = $rule !== 'HT' && !empty($split(100)['has_vat']);
            $new_cents = $want_ttc ? $split($target_ht)['ttc_cents'] : $target_ht;
            $new_tax = $want_ttc ? 'TTC' : 'HT';
            $sep = $m['sep'][0] ?: ',';
            $num = $fmt($new_cents, $sep);
            // Reconstruit « nombre + devise + (HT|TTC) + période » en gardant les espaces d'origine
            $cur = $m['cur'][0]; $t1 = (isset($m['tax1']) && $m['tax1'][1] >= 0) ? $m['tax1'][0] : '';
            $t2 = (isset($m['tax2']) && $m['tax2'][1] >= 0) ? $m['tax2'][0] : '';
            $repl_tax = fn(string $t) => $t === '' ? '' : preg_replace('/(?:HT|TTC)$/u', $new_tax, $t);
            if ($t1 === '' && $t2 === '') {
                $t1 = $add_ht || $want_ttc ? $NB . $new_tax : '';
            } else { $t1 = $repl_tax($t1); $t2 = $repl_tax($t2); }
            $new = $num . $cur . $t1 . $per . $t2;
            $edits[] = [$pos, $len, $new];
            $segs[$s] = max($segs[$s] ?? 0, $e);
            continue;
        }
        // Ancien prix annuel d'Assokit (599,88 €, 359,88 €…) : montants assez rares pour être signalés même
        // sans mention d'Assokit dans la phrase
        if ($has_dec && isset($OLD_YEAR[$cents])) {
            $review[] = [$sentence, 'ancien prix ANNUEL d\'Assokit ? (12 × un ancien prix mensuel) : « ' . trim($m[0][0]) . ' »'];
            $blocked[$s] = $e;
            continue;
        }
        // Autres montants : seulement s'ils parlent d'Assokit
        if (!$about_ak) continue;
        $is_ttc = $tax === 'TTC';
        $cur_slug = $is_ttc ? ($CUR_TTC[$cents] ?? null) : ($CUR_HT[$cents] ?? null);
        // 2) Prix actuel d'une formule attribué à une autre formule (« Pro : 14,99 € »)
        if ($cur_slug !== null && isset($FORMULAS[$cur_slug]) && $formula !== null && $formula !== $cur_slug && $nf[2] <= 40) {
            $review[] = [$sentence, 'prix de ' . $FORMULAS[$cur_slug] . ' attribué à ' . $FORMULAS[$formula] . ' : « ' . trim($m[0][0]) . ' »'];
            $blocked[$s] = $e;
            continue;
        }
        // « 59,99 € » sans HT ni TTC : prix d'Équipe s'il est près d'Équipe, sinon peut-être l'ancien prix TTC
        if ($has_dec && $cents === 5999 && $tax === '' && $formula !== 'ak-equipe') {
            $review[] = [$sentence, '« 59,99 € » sans HT ni TTC : prix d\'Équipe, ou ancien prix TTC de l\'offre Assokit ?'];
            $blocked[$s] = $e;
            continue;
        }
        if ($cur_slug !== null) continue;
        // 3) Montant rond ou calculé qui parle d'Assokit (« 30 €/mois », « 1 € par jour », « 10 € de plus »),
        //    sauf un écart ou un prix par jour juste au regard de la grille
        $after = substr($text, $pos + $len, 40);
        $is_gap = (bool)preg_match('/^' . AKP_SP . '(?:HT' . AKP_SP . ')?(?:de plus|d[\'\x{2019}]écart|de différence)\b/iu', $after);
        if ($is_gap && isset($CUR_GAPS[$cents])) continue;
        if (stripos($per, 'jour') !== false && isset($CUR_PER_DAY[$cents])) continue;
        $per_year = (bool)preg_match('/\ban\b/u', $per) || (bool)preg_match('/^' . AKP_SP . '(?:HT' . AKP_SP . '|TTC' . AKP_SP . ')?(?:annuels?|l[\'\x{2019}]an|chaque année|sur (?:un|l[\'\x{2019}])an)\b/iu', substr($text, $pos + $len, 40));
        if ($per_year && isset($CUR_PER_YEAR[$cents])) continue;
        $pricey = $per !== '' || $tax !== '' || $is_from
               || preg_match('/^' . AKP_SP . '(?:de plus|d[\'\x{2019}]écart|de différence|de moins|mensuels?)\b/iu', $after)
               || preg_match('/(?:abonnement|formule|coûte|coût|prix|tarif)/iu', $sentence);
        // Plafond : 500 € (montants mensuels) ; 1 000 € pour un montant annuel (« 599,88 € par an »)
        if ($pricey && $cents <= ($per_year ? 100000 : 50000)) {
            $review[] = [$sentence, 'montant qui semble parler du prix d\'Assokit : « ' . trim($m[0][0]) . ' »'];
            $blocked[$s] = $e;   // ex. « 1 € d'écart » à côté d'anciens prix : la phrase n'est pas corrigée à moitié
        }
    }
    // Phrases bloquées (ancien prix à relire) : aucune correction
    foreach ($blocked as $bs => $be) {
        $edits = array_values(array_filter($edits, fn($x) => $x[0] < $bs || $x[0] >= $be));
        foreach (array_keys($segs) as $ss) if ($ss >= $bs && $ss < $be) unset($segs[$ss]);
    }
    // Avant / après, une fois par phrase (toutes ses corrections ensemble)
    usort($edits, fn($a, $b) => $b[0] <=> $a[0]);
    ksort($segs);
    foreach ($segs as $ss => $se) {
        $seg = substr($text, $ss, $se - $ss);
        foreach ($edits as [$p, $l, $n]) if ($p >= $ss && $p < $se) $seg = substr($seg, 0, $p - $ss) . $n . substr($seg, $p - $ss + $l);
        $fixes[] = [akp_clip(substr($text, $ss, $se - $ss)), akp_clip($seg)];
    }
    // Applique les corrections de la fin vers le début (positions inchangées)
    foreach ($edits as [$p, $l, $n]) $text = substr($text, 0, $p) . $n . substr($text, $p + $l);
    $review = array_merge($review, akp_review_words($text));
    return ['text' => $text, 'fixes' => $fixes, 'review' => $review];
}

/**
 * La phrase parle-t-elle d'un prix PASSÉ ou comparé (« coûtait 49,99 € en 2025 », « passe de 29,99 € à… »,
 * « au lieu de… », « ancien tarif ») ? Un ancien prix y est juste : il est signalé, jamais remplacé.
 */
function akp_is_past(string $sentence): bool {
    if (preg_match('/\b(?:co[uû]tait|valait|était|étaient|facturait|proposait|affichait|payait|payiez|payions|demandait'
        . '|anciens?|anciennes?|anciennement|auparavant|autrefois|jadis|précédente?s?|historique'
        . '|jusqu[\'\x{2019}](?:alors|ici|à présent)|à l[\'\x{2019}]époque|au lieu de'
        . '|pass(?:e|ent|ait|é|ée|er)' . AKP_SP . 'de|baiss\w*|hausse\w*)\b/iu', $sentence)) return true;
    // « en 2025 » : année antérieure à l'année en cours
    if (preg_match_all('/\b(?:en|depuis|avant|jusqu[\'\x{2019}]en)' . AKP_SP . '(20\d\d)\b/u', $sentence, $m)) {
        foreach ($m[1] as $y) if ((int)$y < (int)date('Y')) return true;
    }
    return false;
}

/**
 * Ancienne limite de membres d'Essentiel (« jusqu'à 50 membres », « 100 adhérents » de la première grille) :
 * remplacée par la limite lue en base quand Essentiel est cité juste à côté (60 caractères), dans une phrase
 * qui n'est ni au passé ni une comparaison ; SIGNALÉE quand la phrase parle d'Assokit sans qu'Essentiel soit
 * la formule la plus proche (la phrase est alors bloquée : aucune correction). Ajoute aux tableaux
 * d'akp_analyse ($edits, $segs, $review, $blocked).
 */
function akp_members(string $text, array &$edits, array &$segs, array &$review, array &$blocked): void {
    global $ess_members, $OLD_ESS_MEMBERS;
    if ($text === '' || !$OLD_ESS_MEMBERS) return;
    $re = '/(?<![\d.,])(?<!\d[ \x{00A0}\x{202F}])(?P<n>' . implode('|', array_map('intval', $OLD_ESS_MEMBERS)) . ')(?![\d])'
        . '(?P<sp>' . AKP_SP . ')(?P<w>membres|adhérents)\b/u';
    if (!preg_match_all($re, $text, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return;
    foreach ($mm as $m) {
        $pos = $m[0][1]; $len = strlen($m[0][0]);
        [$s, $e] = akp_segment($text, $pos, $len);
        $anchors = akp_anchors($text, $s, $e);
        if (!$anchors) continue;                          // phrase sans Assokit ni formule : pas une limite d'Assokit
        $sentence = substr($text, $s, $e - $s);
        $nf = akp_nearest(array_values(array_filter($anchors, fn($a) => $a[0] !== 'brand')), $pos);
        $fdist = akp_foreign_dist($text, $s, $e, $pos);
        // Essentiel : la formule la plus proche, à 60 caractères au plus, ou la seule formule de la phrase
        $only_ess = !array_filter($anchors, fn($a) => $a[0] !== 'brand' && $a[0] !== 'ak-essentiel');
        $is_ess = $nf !== null && $nf[0] === 'ak-essentiel' && ($nf[2] <= 60 || $only_ess) && ($fdist === null || $nf[2] <= $fdist);
        if (!$is_ess || $ess_members === null || akp_is_past($sentence)) {
            $review[] = [$sentence, ($is_ess ? ($ess_members === null ? 'ancienne limite d\'Essentiel (Essentiel est maintenant sans plafond)' : 'ancienne limite d\'Essentiel citée au passé ou comparée')
                : 'ancienne limite de membres d\'Essentiel ? (Essentiel n\'est pas la formule citée juste à côté)') . ' : « ' . trim($m[0][0]) . ' »'];
            $blocked[$s] = $e;   // phrase signalée : aucune correction automatique
            continue;
        }
        $edits[] = [$pos, $len, number_format((int)$ess_members, 0, ',', "\u{00A0}") . $m['sp'][0] . $m['w'][0]];
        $segs[$s] = max($segs[$s] ?? 0, $e);
    }
}

/** Mots à relire même sans montant : formule qui n'existe plus. */
function akp_review_words(string $text): array {
    $out = [];
    if (preg_match_all('/\b(?:formule|plan|offre)' . AKP_SP . '(?:«' . AKP_SP . ')?Démarrage\b/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $x) { [$s, $e] = akp_segment($text, $x[1], strlen($x[0])); $out[] = [substr($text, $s, $e - $s), 'formule « Démarrage » (n\'existe plus)']; }
    }
    return $out;
}

// ============================================================
// Parcours
// ============================================================
$sources = [];
$acols = akp_columns($pdo, 'asso_blog_articles');
if (!$acols) { fwrite(STDERR, "Table asso_blog_articles absente.\n"); exit(1); }
$sources[] = ['table' => 'asso_blog_articles', 'label' => 'Article', 'key' => 'slug',
    'cols' => array_values(array_filter(['title', 'excerpt', 'content_md', 'meta_title', 'meta_description'], fn($c) => isset($acols[$c]))),
    'where' => $only_slug !== '' ? 'slug = ' . $pdo->quote($only_slug) : '1=1', 'write' => true, 'touch' => isset($acols['updated_at'])];
$tcols = akp_columns($pdo, 'asso_blog_topics');
if ($tcols && $only_slug === '') {
    $sources[] = ['table' => 'asso_blog_topics', 'label' => 'Sujet à rédiger', 'key' => 'topic_title',
        'cols' => array_values(array_filter(['topic_title', 'briefing_extra'], fn($c) => isset($tcols[$c]))),
        'where' => isset($tcols['status']) ? "status = 'pending'" : '1=1', 'write' => true, 'touch' => false];
}
$ccols = akp_columns($pdo, 'fond_campagnes');
if ($ccols && $only_slug === '') {
    $sources[] = ['table' => 'fond_campagnes', 'label' => 'Campagne e-mail', 'key' => 'nom',
        'cols' => array_values(array_filter(['sujet', 'corps_html'], fn($c) => isset($ccols[$c]))),
        'where' => isset($ccols['statut']) ? "statut <> 'terminee'" : '1=1', 'write' => false, 'touch' => false];
}

$changes = [];   // [table, id, col, old, new]
$reviews = [];   // [label, key, col, phrase, raison]
$n_rows = 0; $n_rows_fixed = 0; $n_fixes = 0;
foreach ($sources as $src) {
    if (!$src['cols']) continue;
    $sql = 'SELECT id, `' . $src['key'] . '` AS k, `' . implode('`, `', $src['cols']) . '` FROM `' . $src['table'] . '` WHERE ' . $src['where'] . ' ORDER BY id';
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $n_rows++;
        $printed = false;
        foreach ($src['cols'] as $col) {
            $old = (string)($row[$col] ?? '');
            if ($old === '') continue;
            $html = $src['table'] === 'fond_campagnes';
            $r = akp_analyse($html ? html_entity_decode(strip_tags($old), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $old, $col !== 'meta_title');
            foreach ($r['review'] as [$ph, $why]) $reviews[] = [$src['label'], $row['k'], $col, akp_clip($ph), $why];
            if ($html) {
                // Campagnes : jamais réécrites ; un ancien prix y est signalé à relire
                foreach ($r['fixes'] as [$av, $ap]) $reviews[] = [$src['label'], $row['k'], $col, $av, 'ancien prix (campagne : à corriger à la main, prix actuel : ' . $ap . ')'];
                continue;
            }
            if (!$r['fixes']) continue;
            if (!$printed) { echo "── {$src['label']} #{$row['id']} · {$row['k']}\n"; $printed = true; $n_rows_fixed++; }
            foreach ($r['fixes'] as [$av, $ap]) {
                echo "   [{$col}]\n     avant : {$av}\n     après : {$ap}\n";
                $n_fixes++;
            }
            if ($r['text'] !== $old) $changes[] = [$src['table'], (int)$row['id'], $col, $old, $r['text'], $src['touch']];
        }
    }
}

echo "\n{$n_rows} texte(s) parcouru(s) : {$n_fixes} correction(s) dans {$n_rows_fixed} article(s) ou sujet(s).\n";

if ($reviews) {
    echo "\n=== À RELIRE À LA MAIN (" . count($reviews) . ", jamais modifié par ce script) ===\n";
    foreach ($reviews as [$label, $k, $col, $ph, $why]) echo "── {$label} · {$k} [{$col}]\n   {$why}\n   « {$ph} »\n";
}

if (!$apply) {
    echo "\nSimulation terminée : rien n'a été écrit." . ($changes ? " Relancez avec --apply pour corriger." : '') . "\n";
    exit(0);
}
if (!$changes) { echo "\nRien à écrire.\n"; exit(0); }

// ============================================================
// Écriture : sauvegarde d'abord, puis correction (une seule transaction)
// ============================================================
$pdo->exec('CREATE TABLE IF NOT EXISTS ' . AKP_BACKUP . ' (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    lot VARCHAR(32) NOT NULL,
    table_name VARCHAR(64) NOT NULL,
    row_id INT UNSIGNED NOT NULL,
    column_name VARCHAR(64) NOT NULL,
    old_value MEDIUMTEXT NULL,
    new_value MEDIUMTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id), KEY idx_lot (lot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$lot = date('Ymd-His') . '-' . bin2hex(random_bytes(2));
$ins = $pdo->prepare('INSERT INTO ' . AKP_BACKUP . ' (lot, table_name, row_id, column_name, old_value, new_value) VALUES (?, ?, ?, ?, ?, ?)');
$written = 0; $stale = 0;
$pdo->beginTransaction();
try {
    foreach ($changes as [$t, $id, $col, $old, $new, $touch]) {
        $ins->execute([$lot, $t, $id, $col, $old, $new]);
        // Seulement si le texte n'a pas changé depuis la lecture
        $u = $pdo->prepare("UPDATE `$t` SET `$col` = ?" . ($touch ? ', updated_at = NOW()' : '') . " WHERE id = ? AND `$col` = ?");
        $u->execute([$new, $id, $old]);
        if ($u->rowCount() > 0) $written++; else $stale++;
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Erreur, rien n'a été écrit : " . $e->getMessage() . "\n"); exit(1);
}
echo "\n✅ {$written} texte(s) corrigé(s)" . ($stale ? ", {$stale} ignoré(s) (modifié(s) entre-temps)" : '') . ".\n";
echo "Sauvegarde : table " . AKP_BACKUP . ", lot {$lot}. Pour revenir en arrière : php cli-maj-prix-articles.php --restaurer={$lot}\n";
