<?php
/**
 * mon-asso-site.php — Éditeur du site internet de l'association (option « Site internet Assokit »).
 * ------------------------------------------------------------------------------------------------
 * Accès : administrateur et coordinateur de l'association (l'équipe Assokit prépare le site en incarnant
 * l'administrateur, avec cette même page). Jamais dans l'appli ni pour le compte d'examen
 * (ak_block_billing_page → /dashboard). L'association est TOUJOURS celle de la session.
 *
 * Sans site : présentation de l'option ; l'administrateur voit le prix (ak_site_option_price, includes-
 * pricing.php) et le bouton « Commander mon site » (/mon-asso-plan-site) ; le coordinateur, aucun prix.
 * Avec site : éditeur « sans compétence technique » du BROUILLON, en formulaires classiques (tout fonctionne
 * sans JavaScript ; assets/site-editor.js n'ajoute que du confort) :
 *   1. Modèle (5 modèles, démo, aperçu de mon site dans chaque modèle ; changer de modèle garde tout le contenu)
 *   2. Apparence (palettes du modèle, couleurs de la structure, couleurs personnalisées avec contrôle du
 *      contraste, police, logo)        3. Bandeau d'accueil        4. Sections (ordre, affichage, ajout,
 *   sections suggérées)  5. Réseaux sociaux  6. Référencement  7. Informations légales  8. Adresse  9. Images.
 * Le contenu est lu et écrit UNIQUEMENT par les fonctions de site-helpers.php (ak_site_get_draft,
 * ak_site_save_draft, ak_site_apply_template, ak_site_add_suggested_sections, ak_site_new_section…) :
 * aucune requête SQL de contenu ici.
 * Publication : brouillon → « Votre site sera mis en ligne par l'équipe Assokit » ; en ligne →
 * « Publier les modifications » (mentions légales complètes exigées) ; hors ligne → message selon la raison.
 * Accès limité (akc_readonly) : lecture seule (fieldset désactivé, aucun envoi accepté).
 *
 * POST (jeton CSRF sinon 419, 120 actions par heure et par personne, redirection 303 avec message) :
 *   action=save      formulaire complet (+ op = add | up:N | down:N | del:N | toggle:N | suggest | preview ;
 *                    + modele=<id> : bouton « Choisir ce modèle » du formulaire, la saisie en cours est gardée)
 *   action=template  modele=<id> : ak_site_apply_template sur le brouillon enregistré, puis ak_site_save_draft
 *   action=suggest   ak_site_add_suggested_sections sur le brouillon enregistré, puis ak_site_save_draft
 *   action=publish   publie le brouillon (site déjà en ligne)
 *   action=slug      change l'adresse (avant la première mise en ligne)
 *   action=delete_image  supprime une image (chemin lu en base pour l'association de la session)
 * ------------------------------------------------------------------------------------------------
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-layout.php';
require_once __DIR__ . '/site-helpers.php';
if (!function_exists('akc_readonly') && is_file(__DIR__ . '/plan-controls.php')) require_once __DIR__ . '/plan-controls.php';
if (!function_exists('ak_site_billing_get') && is_file(__DIR__ . '/site-billing-helpers.php')) require_once __DIR__ . '/site-billing-helpers.php';
if (!function_exists('ak_site_option_price') && is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';

require_login();
// Apple 3.1.1 : l'option se gère sur le site, jamais dans l'appli (ni pour le compte d'examen).
if (function_exists('ak_billing_hidden') && ak_billing_hidden()) ak_block_billing_page('/dashboard');

$user = current_user();
$org_id = (int)($user['org_id'] ?? 0);
$uid = (int)($user['id'] ?? 0);
$role = (string)($user['role'] ?? '');
$is_admin = $role === 'admin';

if ($org_id <= 0 || !in_array($role, ['admin', 'coordinator'], true)) {
    http_response_code(403);
    render_head('Site internet');
    render_sidebar('mon-asso-site');
    echo '<main class="main"><div style="max-width:640px;margin:40px auto;background:#fff;border:1px solid #E7EEEA;border-radius:16px;padding:24px">'
       . '<h1 style="font-size:20px;margin:0 0 8px">Accès réservé</h1>'
       . '<p style="margin:0;color:#45544D">Le site internet de la structure est géré par son administrateur et ses coordinateurs.</p></div></main>';
    render_foot();
    exit;
}

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf = (string)(function_exists('csrf_token') ? csrf_token() : $_SESSION['csrf_token']);

$tables = ak_site_tables_ready($pdo);
$site = $tables ? ak_site_get($pdo, $org_id) : null;
$readonly = function_exists('akc_readonly') && akc_readonly($pdo, $org_id);

/** Redirection 303 vers l'éditeur avec un message (et, facultatif, la section à garder ouverte). */
function akse_back(string $msg, bool $ok = true, array $list = [], string $anchor = '', string $open = '', bool $saved = false): void
{
    $_SESSION['flash_site'] = ['type' => $ok ? 'ok' : 'err', 'msg' => $msg, 'list' => array_values(array_slice($list, 0, 20)),
                               'open' => $open, 'at' => $saved ? date('H:i') : ''];
    header('Location: /mon-asso-site' . ($anchor !== '' ? '#' . $anchor : ''), true, 303);
    exit;
}

function akse_str($v): string
{
    return is_string($v) ? $v : '';
}

/** Éléments d'une liste de section reçus du formulaire (clés connues seulement ; « Retirer » coché : élément écarté). */
function akse_items($items, array $keys): array
{
    $items = is_array($items) ? $items : [];
    ksort($items, SORT_NUMERIC);
    $out = [];
    foreach ($items as $it) {
        if (!is_array($it) || !empty($it['_del'])) continue;
        $r = [];
        foreach ($keys as $k) $r[$k] = akse_str($it[$k] ?? '');
        $out[] = $r;
    }
    return $out;
}

/**
 * Contenu v2 reconstruit depuis le formulaire complet (clés connues uniquement ; l'assainissement final est
 * fait par ak_site_save_draft). Le modèle n'est jamais lu du formulaire : il ne change que par « Choisir ce modèle ».
 */
function akse_content_from_post(array $p, array $draft): array
{
    $d = is_array($p['design'] ?? null) ? $p['design'] : [];
    $dd = $draft['design'];
    $logo_mode = akse_str($d['logo_mode'] ?? '');
    if (!in_array($logo_mode, ['org', 'image', 'none'], true)) $logo_mode = !empty($dd['hide_logo']) ? 'none' : ($dd['logo_image_id'] ? 'image' : 'org');
    $design = [
        'template' => $dd['template'],
        'palette'  => akse_str($d['palette'] ?? '') !== '' ? akse_str($d['palette']) : $dd['palette'],
        'primary'  => akse_str($d['primary'] ?? '') !== '' ? akse_str($d['primary']) : $dd['primary'],
        'accent'   => akse_str($d['accent'] ?? '') !== '' ? akse_str($d['accent']) : $dd['accent'],
        'font'     => akse_str($d['font'] ?? '') !== '' ? akse_str($d['font']) : $dd['font'],
        'logo_image_id' => $logo_mode === 'image' ? akse_str($d['logo_image_id'] ?? '') : null,
        'hide_logo' => $logo_mode === 'none',
        'short_name' => akse_str($d['short_name'] ?? ''),
    ];
    $h = is_array($p['hero'] ?? null) ? $p['hero'] : [];
    $hero = [];
    foreach (['kicker', 'title', 'subtitle', 'image_id', 'cta', 'cta_label', 'cta_url', 'cta2', 'cta2_label'] as $k) $hero[$k] = akse_str($h[$k] ?? '');

    $meta = ak_site_section_meta();
    $sections = [];
    $secs = is_array($p['sec'] ?? null) ? $p['sec'] : [];
    ksort($secs, SORT_NUMERIC);
    foreach ($secs as $s) {
        if (!is_array($s)) continue;
        $type = akse_str($s['type'] ?? '');
        if (!isset($meta[$type])) continue;
        $row = ['id' => akse_str($s['id'] ?? ''), 'type' => $type, 'title' => akse_str($s['title'] ?? ''),
                'intro' => akse_str($s['intro'] ?? ''), 'visible' => akse_str($s['visible'] ?? '1') !== '0'];
        switch ($type) {
            case 'presentation':
                $row['text'] = akse_str($s['text'] ?? '');
                $row['image_id'] = akse_str($s['image_id'] ?? '');
                $row['points'] = array_values(array_filter(array_map('akse_str', is_array($s['points'] ?? null) ? $s['points'] : []), static fn($v) => trim($v) !== ''));
                break;
            case 'evenements':
                $row['limit'] = (int)akse_str($s['limit'] ?? '6');
                break;
            case 'projets':
                $row['project_ids'] = array_values(array_filter(is_array($s['project_ids'] ?? null) ? $s['project_ids'] : [], static fn($v) => is_string($v) && ctype_digit($v)));
                break;
            case 'adhesion':
            case 'don':
                $cid = akse_str($s['campaign_id'] ?? '');
                $row['campaign_id'] = ctype_digit($cid) && (int)$cid > 0 ? (int)$cid : null;
                $row['text'] = akse_str($s['text'] ?? '');
                break;
            case 'contact':
                foreach (['email', 'phone', 'adresse'] as $k) $row[$k] = akse_str($s[$k] ?? '');
                $row['map'] = akse_str($s['map'] ?? '1') !== '0';
                break;
            default:
                $row['items'] = akse_items($s['items'] ?? null, array_keys($meta[$type]['item_fields']));
        }
        $sections[] = $row;
    }
    $reseaux = [];
    $res = is_array($p['reseaux'] ?? null) ? $p['reseaux'] : [];
    foreach (array_keys(ak_site_social_hosts()) as $k) $reseaux[$k] = akse_str($res[$k] ?? '');
    $legal = is_array($p['legal'] ?? null) ? $p['legal'] : [];
    $seo = is_array($p['seo'] ?? null) ? $p['seo'] : [];
    return [
        'v' => 2, 'design' => $design, 'hero' => $hero, 'sections' => $sections, 'reseaux' => $reseaux,
        'legal' => ['directeur_publication' => akse_str($legal['directeur_publication'] ?? ''), 'email_contact' => akse_str($legal['email_contact'] ?? '')],
        'seo' => ['title' => akse_str($seo['title'] ?? ''), 'description' => akse_str($seo['description'] ?? '')],
    ];
}

/** Message qui suit un changement de modèle. */
function akse_template_msg(array $before, array $after, bool $online): string
{
    $m = ak_site_template($after['design']['template'] ?? null);
    $msg = 'Modèle « ' . $m['name'] . ' » appliqué au brouillon. Tout votre contenu est conservé : textes, images, sections et réglages.';
    if (($before['design']['palette'] ?? '') !== ($after['design']['palette'] ?? '')) $msg .= ' Les couleurs « ' . ($m['palettes'][0]['label'] ?? '') . ' » du modèle ont été appliquées : vous pouvez en choisir d’autres dans « Apparence ».';
    if ($online) $msg .= ' Votre site en ligne ne change qu’après « Publier les modifications ».';
    return $msg;
}

// ── Écritures ───────────────────────────────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $csrf_ok = function_exists('check_csrf') ? check_csrf($_POST['csrf_token'] ?? '')
        : (is_string($_POST['csrf_token'] ?? null) && $csrf !== '' && hash_equals($csrf, (string)$_POST['csrf_token']));
    if (!$csrf_ok) { http_response_code(419); exit('Jeton de sécurité invalide. Rechargez la page et réessayez.'); }
    if (function_exists('ak_rate_limit') && !ak_rate_limit('site_save', 120, 3600, 'u' . $uid)) {
        akse_back('Trop de modifications en peu de temps. Réessayez dans un moment.', false);
    }
    if (!$tables || !$site) akse_back('Votre structure n’a pas encore de site.', false);
    if ($readonly) akse_back(function_exists('akc_readonly_message') ? akc_readonly_message() : 'Votre espace est en accès limité : le site ne peut plus être modifié.', false);

    $action = akse_str($_POST['action'] ?? '');
    $online = ($site['status'] ?? '') === 'online';
    $org = aksite_org($pdo, $org_id) ?: [];

    if (in_array($action, ['save', 'template', 'suggest'], true)) {
        $draft = ak_site_get_draft($pdo, $site, $org);
        $from_form = $action === 'save';
        if ($from_form && akse_str($_POST['_fin'] ?? '') !== '1') {
            // Formulaire tronqué (trop de champs pour le serveur, envoi interrompu) : on n'écrit rien.
            akse_back('Le formulaire est arrivé incomplet : rien n’a été enregistré. Rechargez la page, puis enregistrez en plusieurs fois (retirez les lignes vides inutiles).', false);
        }
        $content = $from_form ? akse_content_from_post($_POST, $draft) : $draft;
        $op = $from_form ? akse_str($_POST['op'] ?? '') : '';
        $tpl = akse_str($_POST['modele'] ?? '');
        if ($action === 'template' || ($from_form && $tpl !== '')) $op = 'template';
        if ($action === 'suggest') $op = 'suggest';
        $ret = akse_str($_POST['retour'] ?? '');
        $anchor = preg_match('/^[a-z0-9-]{1,40}$/', $ret) ? $ret : '';
        $open = '';
        $msg_ops = '';
        $n = count($content['sections']);
        $limit = ak_site_section_limit();

        if ($op === 'template') {
            if (!in_array($tpl, AK_SITE_TEMPLATE_IDS, true)) akse_back('Choisissez un des modèles proposés.', false, [], 'modele');
            $before = $content;
            $content = ak_site_apply_template($content, $tpl);
            $msg_ops = akse_template_msg($before, $content, $online);
            $anchor = 'modele';
        } elseif ($op === 'suggest') {
            $r = ak_site_add_suggested_sections($content, (string)$content['design']['template']);
            $content = $r['content'];
            $added = (int)$r['added'];
            $msg_ops = $added > 0 ? ($added . ' section' . ($added > 1 ? 's' : '') . ' suggérée' . ($added > 1 ? 's' : '') . ' ajoutée' . ($added > 1 ? 's' : '') . ' à la fin : complétez-les avec vos propres informations (une section vide n’apparaît pas sur le site).')
                : 'Aucune section à ajouter : les sections suggérées par ce modèle sont déjà présentes (ou le maximum de ' . $limit . ' sections est atteint).';
            $anchor = 'sections';
        } elseif ($op === 'add') {
            $nt = akse_str($_POST['new_type'] ?? '');
            $types = ak_site_section_types();
            if (!isset($types[$nt])) akse_back('Choisissez le type de section à ajouter.', false, [], 'ajout-section', 'ajout');
            if ($n >= $limit) akse_back('Votre site compte déjà ' . $limit . ' sections, le maximum.', false, [], 'ajout-section', 'ajout');
            $new = ak_site_new_section($nt, $content);
            $content['sections'][] = $new;
            $msg_ops = 'Section « ' . $types[$nt] . ' » ajoutée en bas de la liste.';
            $anchor = 'sec-' . $new['id'];
            $open = $new['id'];
        } elseif (preg_match('/^(up|down|del|toggle):(\d{1,2})$/', $op, $m)) {
            $i = (int)$m[2];
            if ($i < $n) {
                $sid = (string)$content['sections'][$i]['id'];
                if ($m[1] === 'del') {
                    array_splice($content['sections'], $i, 1);
                    $msg_ops = 'Section supprimée.';
                    $anchor = 'sections';
                } elseif ($m[1] === 'toggle') {
                    $content['sections'][$i]['visible'] = empty($content['sections'][$i]['visible']);
                    $msg_ops = $content['sections'][$i]['visible'] ? 'Section affichée sur le site.' : 'Section masquée : elle est gardée mais n’apparaît plus sur le site.';
                    $anchor = 'sec-' . $sid;
                } elseif ($m[1] === 'up' && $i > 0) {
                    [$content['sections'][$i - 1], $content['sections'][$i]] = [$content['sections'][$i], $content['sections'][$i - 1]];
                    $msg_ops = 'Section montée.';
                    $anchor = 'sec-' . $sid;
                } elseif ($m[1] === 'down' && $i < $n - 1) {
                    [$content['sections'][$i + 1], $content['sections'][$i]] = [$content['sections'][$i], $content['sections'][$i + 1]];
                    $msg_ops = 'Section descendue.';
                    $anchor = 'sec-' . $sid;
                }
            }
        }

        $cols = $from_form ? ['seo_indexable' => !empty($_POST['seo_indexable']) ? 1 : 0] : [];
        $r = ak_site_save_draft($pdo, $site, $content, $uid, $cols);
        if (!$r['ok']) akse_back('L’enregistrement a échoué. Réessayez dans un instant.', false, [], $anchor);
        if ($op === 'preview') {
            // « Aperçu » : enregistre puis ouvre l'aperçu du brouillon (dans l'onglet ouvert par le bouton).
            if ($r['errors']) $_SESSION['flash_site'] = ['type' => 'err', 'msg' => 'Brouillon enregistré. Certains éléments ont été ignorés :', 'list' => array_slice($r['errors'], 0, 20), 'open' => '', 'at' => ''];
            header('Location: ' . ak_site_preview_url($site), true, 303);
            exit;
        }
        if ($op === 'add' || $op === '' || preg_match('/^(up|down|toggle):/', $op)) {
            if ($open === '' && strpos($anchor, 'sec-') === 0) $open = substr($anchor, 4);
        }
        $msg = $msg_ops !== '' ? ($from_form ? 'Brouillon enregistré. ' : '') . $msg_ops : 'Brouillon enregistré.';
        if ($online && $op !== 'template') $msg .= ' Pensez à « Publier les modifications » pour les mettre en ligne.';
        if ($r['errors']) akse_back($msg . ' Certains éléments ont été ignorés :', false, array_values(array_unique($r['errors'])), $anchor, $open, true);
        akse_back($msg, true, [], $anchor, $open, true);
    }
    if ($action === 'publish') {
        $r = ak_site_publish($pdo, $org_id, $uid);
        akse_back($r['ok'] ? 'Modifications publiées : elles sont visibles sur votre site.' : $r['error'], $r['ok']);
    }
    if ($action === 'slug') {
        $r = ak_site_change_slug($pdo, $org_id, strtolower(trim(akse_str($_POST['slug'] ?? ''))), $uid);
        akse_back($r['ok'] ? 'Adresse du site enregistrée.' : $r['error'], $r['ok'], [], 'adresse');
    }
    if ($action === 'delete_image') {
        $r = ak_site_image_delete($pdo, $org_id, (int)($_POST['image_id'] ?? 0), $uid);
        akse_back($r['ok'] ? 'Image supprimée.' : $r['error'], $r['ok'], [], 'images');
    }
    akse_back('Action inconnue.', false);
}

// ── Lecture ───────────────────────────────────────────────────────────────────────────────────
$flash = $_SESSION['flash_site'] ?? null;
unset($_SESSION['flash_site']);
$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v_css = (int)@filemtime(__DIR__ . '/assets/site-editor.css');
$v_js = (int)@filemtime(__DIR__ . '/assets/site-editor.js');

$billing_label = '';
if ($site && function_exists('ak_site_billing_get')) {
    try {
        $billing = ak_site_billing_get($pdo, $org_id);
        if ($billing && function_exists('ak_site_billing_status_label')) $billing_label = (string)ak_site_billing_status_label($billing);
    } catch (Throwable $ex) { $billing_label = ''; }
}

render_head('Site internet');
render_sidebar('mon-asso-site');
?>
<main class="main">
<link rel="stylesheet" href="/assets/site-editor.css?v=<?= $v_css ?>">
<div class="ms">

<?php if ($flash && !empty($flash['msg'])): ?>
  <div class="ms-flash<?= ($flash['type'] ?? '') === 'err' ? ' err' : '' ?>" role="<?= ($flash['type'] ?? '') === 'err' ? 'alert' : 'status' ?>">
    <?= $e($flash['msg']) ?>
    <?php if (!empty($flash['list'])): ?><ul><?php foreach ((array)$flash['list'] as $l): ?><li><?= $e($l) ?></li><?php endforeach; ?></ul><?php endif; ?>
  </div>
<?php endif; ?>

<?php if (!$tables): ?>
  <div class="ms-top"><div><h1>🌐 Site internet</h1></div></div>
  <div class="ms-panel"><h2>Option indisponible</h2><p class="ms-help" style="margin:0">Cette option n’est pas encore disponible.</p></div>

<?php elseif (!$site): ?>
<?php
    // Présentation de l'option (aucune commande). Prix pour l'administrateur seulement.
    $price = null;
    if ($is_admin && function_exists('ak_site_option_price')) { try { $price = ak_site_option_price($pdo); } catch (Throwable $ex) { $price = null; } }
    $sellable = $price !== null ? !empty($price['sellable']) : aksite_option_sellable($pdo);
    $elig = null;
    if ($is_admin && function_exists('ak_site_order_eligibility')) { try { $elig = ak_site_order_eligibility($pdo, $org_id); } catch (Throwable $ex) { $elig = null; } }
    $offer_tpls = ak_site_templates();
?>
  <div class="ms-top"><div><h1>🌐 Site internet</h1><p class="ms-sub">Un site vitrine professionnel pour votre structure, créé et tenu à jour depuis Assokit.</p></div></div>
  <div class="ms-panel ms-offer ak-upsell">
    <h2>Votre site internet, géré depuis Assokit</h2>
    <ul>
      <li>5 modèles professionnels au choix (sport, culture, solidarité, jeunesse et loisirs, fédération ou entreprise), modifiables sans aucune compétence technique.</li>
      <li>Vos couleurs, votre logo, vos textes et vos photos ; vous choisissez les sections à afficher et leur ordre. Adapté au téléphone.</li>
      <li>Vos prochains événements, vos projets et vos campagnes d’adhésion ou de dons s’affichent d’eux-mêmes.</li>
      <li>Le site est préparé avec vous par l’équipe Assokit, puis vous le modifiez quand vous voulez ; hébergé par Assokit.</li>
      <li>Mentions légales générées à partir de vos informations ; aucun cookie de mesure d’audience.</li>
    </ul>
    <p class="ms-small" style="margin:0 0 6px;font-weight:600">Voir les modèles en démonstration (contenu fictif) :</p>
    <ul class="ms-offer-tpls" aria-label="Démonstrations des 5 modèles">
      <?php foreach ($offer_tpls as $tid => $tm): ?>
        <li><a href="<?= $e(ak_site_demo_url($tid)) ?>" target="_blank" rel="noopener"><?= $e($tm['name']) ?></a> <span class="ms-small">— <?= $e($tm['target']) ?></span></li>
      <?php endforeach; ?>
    </ul>
    <?php if (!$is_admin): ?>
      <p class="ms-help" style="margin:0">L’administrateur de votre structure peut commander l’option.</p>
    <?php elseif (!$sellable): ?>
      <p class="ms-help" style="margin:0">L’option n’est pas proposée pour le moment.</p>
    <?php else: ?>
      <?php if ($price && !empty($price['label'])): ?>
        <p class="ms-price"><?= $e($price['label']) ?></p>
        <?php if (!empty($price['commitment'])): ?><p class="ms-small" style="margin:0 0 6px"><?= $e(ucfirst((string)$price['commitment'])) ?>.</p><?php endif; ?>
        <p class="ms-small" style="margin:0 0 14px">Nom de domaine personnel non inclus. <a href="/cgu#option-site-internet">Conditions de l’option</a></p>
      <?php endif; ?>
      <?php if ($elig && empty($elig['ok']) && ($elig['code'] ?? '') === 'trial'): ?>
        <p class="ms-help" style="margin:0 0 10px">Disponible dès que vous choisissez une formule payante.</p>
        <a class="btn btn-ghost" href="/mon-asso-plan#formules">Voir les formules</a>
      <?php elseif ($elig && empty($elig['ok']) && ($elig['code'] ?? '') !== 'already'): ?>
        <p class="ms-help" style="margin:0"><?= $e($elig['message'] ?? 'La commande n’est pas possible pour le moment.') ?></p>
      <?php else: ?>
        <a class="btn btn-primary" href="/mon-asso-plan-site">Commander mon site</a>
      <?php endif; ?>
    <?php endif; ?>
  </div>

<?php else: ?>
<?php
    $org = aksite_org($pdo, $org_id) ?: [];
    $draft = ak_site_get_draft($pdo, $site, $org);
    $design = $draft['design'];
    $tpl_id = (string)$design['template'];
    $templates = ak_site_templates();
    $tpl = ak_site_template($tpl_id);
    $images = ak_site_images_map($pdo, $org_id);
    $missing = ak_site_legal_missing($pdo, $org_id, $draft);
    // Textes d'exemple des modèles encore présents (publication refusée tant qu'ils restent)
    $todo = ak_site_placeholder_report($draft);
    $todo_sids = array_fill_keys(array_column($todo, 'sid'), true);
    $status = (string)$site['status'];
    $is_public = ak_site_is_public($pdo, $site);
    $public_url = ak_site_public_url($site);
    $preview_url = ak_site_preview_url($site);
    $types = ak_site_section_types();
    $meta = ak_site_section_meta();
    $limit = ak_site_section_limit();
    $hero = $draft['hero'];
    $sections = $draft['sections'];
    $reseaux = $draft['reseaux'];
    $legal = $draft['legal'];
    $seo = $draft['seo'];
    $is_tpe = (string)($org['org_type'] ?? '') === 'tpe';
    $projects = ak_site_shareable_projects($pdo, $org_id);
    $camps = ['adhesion' => ak_site_campaigns($pdo, $org_id, false), 'don' => ak_site_campaigns($pdo, $org_id, true)];
    $upcoming = count(ak_site_auto_events($pdo, $org_id, 12));
    $dis = $readonly ? ' disabled' : '';
    $open_sid = (string)($flash['open'] ?? '');
    $report = ak_site_design_report($design);
    $palettes = ak_site_palettes($tpl_id, $org);
    $fonts = ak_site_fonts();
    $own_pal_ids = array_column($tpl['palettes'], 'id');
    $org_logo = (string)($org['logo_path'] ?? '');
    $org_logo_ok = preg_match('#^/uploads/asso-logos/[A-Za-z0-9._-]+\.(png|jpe?g|webp)$#i', $org_logo) && is_file(__DIR__ . $org_logo);
    $logo_mode = !empty($design['hide_logo']) ? 'none' : (!empty($design['logo_image_id']) ? 'image' : 'org');
    $usage_labels = ['hero' => 'Bandeau', 'galerie' => 'Galerie', 'other' => 'Illustration', 'equipe' => 'Portrait', 'logo' => 'Logo', 'partenaire' => 'Logo partenaire'];
    $sample = function_exists('ak_site_template_sample') ? ak_site_template_sample($tpl_id) : ['sections' => []];
    $present_types = array_flip(array_map(static fn($s) => (string)$s['type'], $sections));
    $suggest_missing = [];
    foreach ($sample['sections'] ?? [] as $ss) {
        $t = (string)($ss['type'] ?? '');
        if (isset($types[$t]) && !isset($present_types[$t]) && !in_array($t, $suggest_missing, true)) $suggest_missing[] = $t;
    }
    // Modèle de la version en ligne (contenu publié en v2), pour signaler un changement non publié
    $live = aksite_decode($site['content_live'] ?? null);
    $live_tpl = is_array($live['design'] ?? null) ? aksite_template_id($live['design']['template'] ?? null) : null;

    /** Liste déroulante d'images (avec vignette de l'image choisie, mise à jour par le script). */
    $img_select = static function (string $name, $current, string $id, string $none = 'Aucune image') use ($images, $e, $usage_labels): string {
        $cur = (int)$current;
        $h = '<div class="ms-imgpick"><select class="in" id="' . $e($id) . '" name="' . $e($name) . '" data-imgpick><option value="">' . $e($none) . '</option>';
        foreach ($images as $iid => $im) {
            $u = (string)($im['usage_kind'] ?? '');
            $lbl = 'Image n° ' . $iid . (isset($usage_labels[$u]) ? ' · ' . $usage_labels[$u] : '') . (trim((string)$im['alt']) !== '' ? ' — ' . mb_substr((string)$im['alt'], 0, 40) : '');
            $h .= '<option value="' . (int)$iid . '" data-src="' . $e($im['path']) . '"' . ($cur === (int)$iid ? ' selected' : '') . '>' . $e($lbl) . '</option>';
        }
        $h .= '</select>';
        $h .= isset($images[$cur]) ? '<img class="ms-imgpick-thumb" src="' . $e($images[$cur]['path']) . '" alt="" width="48" height="48">' : '<span class="ms-imgpick-thumb ms-imgpick-none" aria-hidden="true"></span>';
        return $h . '</div>';
    };
    /** Un champ texte simple avec son libellé. */
    $field = static function (string $label, string $name, string $id, $value, int $max, array $o = []) use ($e): string {
        $type = $o['type'] ?? 'text';
        $attrs = ' class="in" id="' . $e($id) . '" name="' . $e($name) . '"' . ($max > 0 ? ' maxlength="' . $max . '"' : '')
               . (isset($o['ph']) ? ' placeholder="' . $e($o['ph']) . '"' : '') . (!empty($o['counter']) ? ' data-counter' : '')
               . (isset($o['auto']) ? ' autocomplete="' . $e($o['auto']) . '"' : '') . (isset($o['inputmode']) ? ' inputmode="' . $e($o['inputmode']) . '"' : '');
        $h = '<div class="ms-field"><label class="f" for="' . $e($id) . '">' . $e($label) . '</label>';
        if ($type === 'textarea') $h .= '<textarea' . $attrs . ' rows="' . (int)($o['rows'] ?? 4) . '">' . $e($value) . '</textarea>';
        else $h .= '<input type="' . $e($type) . '"' . $attrs . ' value="' . $e($value) . '">';
        if (isset($o['help'])) $h .= '<p class="ms-small ms-fhelp">' . $e($o['help']) . '</p>';
        return $h . '</div>';
    };
    /** Section vide (non affichée sur le site) : raison en français, '' si elle s'affiche. */
    $empty_reason = static function (array $s) use ($pdo, $org_id, $upcoming, $projects, $is_tpe): string {
        $items = is_array($s['items'] ?? null) ? $s['items'] : [];
        switch ((string)$s['type']) {
            case 'presentation': return trim((string)$s['text']) === '' ? 'Ajoutez un texte pour que cette section apparaisse.' : '';
            case 'chiffres':
                foreach ($items as $it) if (($it['value'] ?? '') !== '' && ($it['label'] ?? '') !== '') return '';
                return 'Aucun chiffre complet (valeur et libellé) : la section n’apparaît pas encore.';
            case 'evenements': return $upcoming === 0 ? 'Aucun événement public à venir : la section est masquée pour l’instant, elle apparaîtra d’elle-même.' : '';
            case 'projets':
                foreach ((array)($s['project_ids'] ?? []) as $pid) if (isset($projects[(int)$pid])) return '';
                return 'Aucun projet avec une page publique n’est choisi.';
            case 'adhesion':
            case 'don':
                $don = $s['type'] === 'don';
                if ($don && $is_tpe) return 'Le don en ligne n’est pas proposé aux entreprises : cette section ne s’affiche pas.';
                $c = !empty($s['campaign_id']) ? ak_site_auto_campaign($pdo, $org_id, (int)$s['campaign_id'], $don)
                    : (function_exists('ak_site_auto_campaign_pick') ? ak_site_auto_campaign_pick($pdo, $org_id, $don) : null);
                return $c ? '' : 'Aucune campagne ' . ($don ? 'de dons' : 'd’adhésion') . ' ouverte avec un lien public : la section est masquée pour l’instant.';
            case 'contact':
                return (($s['email'] ?? '') === '' && ($s['phone'] ?? '') === '' && trim((string)($s['adresse'] ?? '')) === '') ? 'Ajoutez un e-mail, un téléphone ou une adresse.' : '';
            default:
                return $items ? '' : 'Aucun élément : la section n’apparaît pas encore sur le site.';
        }
    };
    $pill_class = $status === 'online' ? 'on' : ($status === 'offline' ? 'off' : 'draft');
    $item_labels = [
        'title' => 'Titre', 'text' => 'Texte', 'image_id' => 'Image', 'link' => 'Lien (https://…)', 'link_label' => 'Texte du lien',
        'value' => 'Valeur (ex. : 250, 15 ans)', 'label' => 'Libellé', 'jours' => 'Jours', 'heures' => 'Heures', 'lieu' => 'Lieu',
        'nom' => 'Nom du lieu', 'adresse' => 'Adresse', 'name' => 'Nom', 'role' => 'Rôle ou fonction', 'caption' => 'Légende',
        'quote' => 'Témoignage', 'author' => 'Auteur', 'url' => 'Site internet (https://…)', 'q' => 'Question', 'a' => 'Réponse',
    ];
    $item_noun = ['activites' => 'Activité', 'chiffres' => 'Chiffre', 'horaires' => 'Créneau', 'lieux' => 'Lieu', 'equipe' => 'Membre',
                  'galerie' => 'Photo', 'temoignages' => 'Témoignage', 'partenaires' => 'Partenaire', 'faq' => 'Question'];
    $multiline = ['text' => 1, 'adresse' => 1, 'quote' => 1, 'a' => 1];
    $placeholders = ['jours' => 'Mardi et jeudi', 'heures' => '18 h – 20 h', 'label' => 'Ex. : adhérents', 'value' => '250'];
    $hero_ctas = ['none' => 'Aucun bouton', 'contact' => 'Nous contacter (section Contact)', 'adhesion' => 'Adhérer (section Adhésion)',
                  'don' => 'Faire un don (section Don)', 'evenements' => 'Nos événements (section Événements)',
                  'activites' => 'Nos activités (section Activités)', 'lien' => 'Lien personnalisé (adresse ci-dessous)'];
    if ($is_tpe) unset($hero_ctas['don']);
?>
  <div class="ms-top">
    <div>
      <h1>🌐 Site internet</h1>
      <p class="ms-sub">
        <span class="ms-pill <?= $pill_class ?>"><?= $e(ak_site_status_label($site)) ?></span>
        <span class="ms-pill">Modèle : <?= $e($tpl['name']) ?></span>
        <?php if ($billing_label !== ''): ?><span class="ms-pill"><?= $e($billing_label) ?></span><?php endif; ?>
      </p>
    </div>
    <div class="ms-actions">
      <a class="btn btn-ghost" href="<?= $e($preview_url) ?>" target="_blank" rel="noopener">Aperçu du brouillon</a>
      <?php if ($is_public): ?><a class="btn btn-ghost" href="<?= $e($public_url) ?>" target="_blank" rel="noopener">Voir mon site</a><?php endif; ?>
      <?php if ($is_admin): ?><a class="btn btn-ghost" href="/mon-asso-plan#site-internet">Gérer l’abonnement de l’option</a><?php endif; ?>
    </div>
  </div>

  <?php if ($readonly): ?>
    <div class="ms-warn"><?= $e(function_exists('akc_readonly_message') ? akc_readonly_message() : 'Votre espace est en accès limité.') ?> Le site reste consultable, mais il ne peut plus être modifié.</div>
  <?php endif; ?>

  <div class="ms-panel" id="publication">
    <h2>Publication</h2>
    <?php if ($status === 'draft'): ?>
      <p class="ms-help" style="margin:0">Votre site sera mis en ligne par l’équipe Assokit. Préparez votre contenu ci-dessous et consultez l’aperçu à tout moment : rien n’est visible du public avant la mise en ligne.</p>
    <?php elseif ($status === 'online'): ?>
      <p class="ms-help">Votre site est en ligne à l’adresse <a href="<?= $e($public_url) ?>" target="_blank" rel="noopener"><?= $e(preg_replace('#^https://#', '', $public_url)) ?></a>. Vos modifications restent dans le brouillon jusqu’à ce que vous les publiiez.</p>
      <?php if ($live_tpl !== null && $live_tpl !== $tpl_id): ?><p class="ms-small">Votre site en ligne utilise encore le modèle « <?= $e(ak_site_template($live_tpl)['name']) ?> » : publiez pour passer au modèle « <?= $e($tpl['name']) ?> ».</p><?php endif; ?>
      <?php if (!empty($site['published_at'])): ?><p class="ms-small">Dernière publication : <?= $e(date('d/m/Y à H:i', strtotime((string)$site['published_at']))) ?>.</p><?php endif; ?>
      <form method="post" action="/mon-asso-site" class="ms-inline-form" data-guard>
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="publish">
        <button type="submit" class="btn btn-primary"<?= ($readonly || $missing || $todo) ? ' disabled' : '' ?>>Publier les modifications</button>
        <?php if ($missing): ?><span class="ms-small">Complétez d’abord vos informations légales.</span><?php elseif ($todo): ?><span class="ms-small">Remplacez d’abord les textes d’exemple.</span><?php endif; ?>
      </form>
    <?php else: ?>
      <?php $reason = (string)($site['offline_reason'] ?? ''); ?>
      <p class="ms-help" style="margin:0"><?php
        if ($reason === 'unpaid') echo 'Votre site est hors ligne : le paiement de l’option est en attente. Il sera remis en ligne dès la régularisation.';
        elseif ($reason === 'founder') echo 'Votre site a été suspendu par l’équipe Assokit. Écrivez-nous pour en savoir plus.';
        elseif ($reason === 'ended') echo 'L’option Site internet est terminée : votre site n’est plus en ligne.';
        elseif ($reason === 'org_closed') echo 'Votre espace est fermé : le site n’est plus en ligne.';
        else echo 'Votre site est hors ligne.';
      ?> Son contenu est conservé.</p>
    <?php endif; ?>
  </div>

  <?php if ($missing): ?>
    <div class="ms-warn">
      <strong>Complétez vos informations légales</strong> : elles sont obligatoires pour publier le site (mentions légales).
      <ul><?php foreach ($missing as $m): ?><li><?= $e($m) ?></li><?php endforeach; ?></ul>
      <p style="margin:8px 0 0"><a href="#legal">Informations légales du site</a> · <a href="/parametres?tab=organisation">Paramètres de la structure</a></p>
    </div>
  <?php endif; ?>

  <?php if ($todo): ?>
    <div class="ms-warn">
      <strong>Textes d’exemple à remplacer</strong> : ces parties contiennent encore les consignes du modèle (« Présentez ici… », « Nom du groupe »…). Remplacez-les par vos propres textes ou masquez la section : elles ne sont jamais montrées au public et la publication est bloquée tant qu’elles restent.
      <ul><?php foreach ($todo as $t): ?><li><a href="#<?= $t['sid'] === 'hero' ? 'bandeau' : 'sec-' . $e($t['sid']) ?>"><?= $e($t['label']) ?></a></li><?php endforeach; ?></ul>
    </div>
  <?php endif; ?>

  <nav class="ms-toc" aria-label="Étapes de l’éditeur">
    <ol>
      <li><a href="#modele">Modèle</a></li><li><a href="#apparence">Apparence</a></li><li><a href="#bandeau">Bandeau</a></li>
      <li><a href="#sections">Sections</a></li><li><a href="#reseaux">Réseaux</a></li><li><a href="#referencement">Référencement</a></li>
      <li><a href="#legal">Légal</a></li><li><a href="#adresse">Adresse</a></li><li><a href="#images">Images</a></li>
    </ol>
  </nav>

  <form method="post" action="/mon-asso-site" id="contenu-site" class="ms-form" data-editor>
    <?php /* Bouton par défaut (touche Entrée) : enregistrer simplement, jamais « Choisir ce modèle ». */ ?>
    <button type="submit" class="ms-default-submit" tabindex="-1" aria-hidden="true">Enregistrer</button>
    <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="retour" value="" data-retour>
    <fieldset class="ms-fs"<?= $dis ?>>
    <legend class="ms-sr">Contenu du site</legend>

    <!-- 1. Modèle -->
    <section class="ms-panel" id="modele" aria-labelledby="h-modele">
      <h2 id="h-modele"><span class="ms-step">1</span> Modèle</h2>
      <p class="ms-help">Choisissez la présentation de votre site. Vous pouvez changer de modèle à tout moment : <strong>tout votre contenu est conservé</strong> (textes, images, sections). Testez d’abord avec « Voir mon site avec ce modèle ».</p>
      <ul class="ms-tpls">
        <?php foreach ($templates as $tid => $tm):
            $thumb_ok = is_file(__DIR__ . $tm['thumb']);
            $p0 = $tm['palettes'][0];
            $cur = $tid === $tpl_id;
        ?>
        <li class="ms-tpl<?= $cur ? ' is-current' : '' ?>">
          <div class="ms-tpl-thumb">
            <?php if ($thumb_ok): ?>
              <img src="<?= $e($tm['thumb']) ?>?v=<?= (int)@filemtime(__DIR__ . $tm['thumb']) ?>" alt="Aperçu du modèle <?= $e($tm['name']) ?>" width="480" height="320" loading="lazy">
            <?php else: ?>
              <span class="ms-tpl-swatch" style="background:linear-gradient(135deg, <?= $e($p0['primary']) ?> 0 60%, <?= $e($p0['accent']) ?> 60% 100%)" aria-hidden="true"></span>
            <?php endif; ?>
            <?php if ($cur): ?><span class="ms-badge">Modèle actuel</span><?php endif; ?>
          </div>
          <div class="ms-tpl-body">
            <h3><?= $e($tm['name']) ?></h3>
            <p class="ms-tpl-target"><?= $e($tm['target']) ?></p>
            <p class="ms-small"><?= $e($tm['tagline']) ?></p>
            <div class="ms-tpl-actions">
              <?php if ($cur): ?>
                <span class="ms-tpl-chosen">✓ Utilisé par votre brouillon</span>
              <?php else: ?>
                <button type="submit" class="btn btn-primary ms-tpl-choose" name="modele" value="<?= $e($tid) ?>" formnovalidate data-tpl-name="<?= $e($tm['name']) ?>">Choisir ce modèle<span class="ms-sr"> « <?= $e($tm['name']) ?> »</span></button>
              <?php endif; ?>
              <div class="ms-tpl-links">
                <a href="<?= $e(ak_site_demo_url($tid)) ?>" target="_blank" rel="noopener">Voir la démo<span class="ms-sr"> du modèle <?= $e($tm['name']) ?> (nouvel onglet)</span></a>
                <a href="<?= $e(ak_site_preview_url($site, $tid)) ?>" target="_blank" rel="noopener">Voir mon site avec ce modèle<span class="ms-sr"> (<?= $e($tm['name']) ?>, nouvel onglet)</span></a>
              </div>
            </div>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
      <p class="ms-small" style="margin:12px 0 0">La démo montre le modèle avec un contenu fictif ; « Voir mon site avec ce modèle » montre votre brouillon enregistré, sans rien changer.</p>
    </section>

    <!-- 2. Apparence -->
    <section class="ms-panel" id="apparence" aria-labelledby="h-apparence"
             data-design data-bg="<?= $e($tpl['bg']) ?>" data-bg-alt="<?= $e($tpl['bg_alt']) ?>" data-dark="<?= !empty($tpl['dark']) ? '1' : '0' ?>"
             data-own="<?= $e(implode(',', $own_pal_ids)) ?>">
      <h2 id="h-apparence"><span class="ms-step">2</span> Apparence</h2>
      <p class="ms-help">Couleurs, police et logo de votre site. Les couleurs du texte sont ajustées automatiquement pour rester lisibles.</p>

      <fieldset class="ms-group">
        <legend>Couleurs</legend>
        <div class="ms-palettes">
          <?php foreach ($palettes as $pal): $pid = 'pal-' . $pal['id']; ?>
            <div class="ms-pal">
              <input type="radio" name="design[palette]" id="<?= $e($pid) ?>" value="<?= $e($pal['id']) ?>" data-primary="<?= $e($pal['primary']) ?>" data-accent="<?= $e($pal['accent']) ?>"<?= $design['palette'] === $pal['id'] ? ' checked' : '' ?>>
              <label for="<?= $e($pid) ?>">
                <span class="ms-dots" aria-hidden="true"><span style="background:<?= $e($pal['primary']) ?>"></span><span style="background:<?= $e($pal['accent']) ?>"></span></span>
                <span><?= $e($pal['id'] === 'structure' ? 'Couleurs de ma structure' : $pal['label']) ?></span>
              </label>
            </div>
          <?php endforeach; ?>
          <div class="ms-pal">
            <input type="radio" name="design[palette]" id="pal-custom" value="custom"<?= $design['palette'] === 'custom' ? ' checked' : '' ?>>
            <label for="pal-custom"><span class="ms-dots ms-dots-custom" aria-hidden="true"><span></span><span></span></span><span>Personnalisée</span></label>
          </div>
        </div>
        <?php if (!aksite_hex($org['branding_primary_color'] ?? null)): ?>
          <p class="ms-small">« Couleurs de ma structure » apparaît ici quand vos couleurs sont renseignées dans <a href="/parametres?tab=organisation">Paramètres › Organisation</a>.</p>
        <?php endif; ?>
        <div class="ms-colors">
          <div><label class="f" for="ms-c1">Couleur principale</label><input type="color" id="ms-c1" name="design[primary]" value="<?= $e(strtolower($design['primary'])) ?>" data-color="primary"></div>
          <div><label class="f" for="ms-c2">Couleur d’accent (boutons)</label><input type="color" id="ms-c2" name="design[accent]" value="<?= $e(strtolower($design['accent'])) ?>" data-color="accent"></div>
          <p class="ms-small">Ces deux couleurs sont utilisées avec « Personnalisée ». Choisir une palette les remplace.</p>
        </div>
        <div class="ms-contrast" data-contrast aria-live="polite">
          <ul class="ms-ratios">
            <li data-r="on_primary">Texte sur la couleur principale : <strong><?= $e(aksite_ratio_fr($report['ratios']['on_primary'])) ?></strong> <span><?= $report['ratios']['on_primary'] >= 4.5 ? '✓ lisible' : '✗ insuffisant' ?></span></li>
            <li data-r="primary_on_bg">Couleur principale en texte sur le fond : <strong><?= $e(aksite_ratio_fr($report['ratios']['primary_on_bg'])) ?></strong> <span><?= $report['adjusted']['primary'] ? '⚠ ajustée automatiquement pour les textes' : '✓ lisible' ?></span></li>
            <li data-r="on_accent">Texte sur la couleur d’accent : <strong><?= $e(aksite_ratio_fr($report['ratios']['on_accent'])) ?></strong> <span><?= $report['ratios']['on_accent'] >= 4.5 ? '✓ lisible' : '✗ insuffisant' ?></span></li>
            <li data-r="accent_on_bg">Couleur d’accent en texte sur le fond : <strong><?= $e(aksite_ratio_fr($report['ratios']['accent_on_bg'])) ?></strong> <span><?= $report['adjusted']['accent'] ? '⚠ ajustée automatiquement pour les textes' : '✓ lisible' ?></span></li>
          </ul>
          <div class="ms-contrast-warn" data-warnings<?= $report['warnings'] ? '' : ' hidden' ?>>
            <?php foreach ($report['warnings'] as $w): ?><p>⚠️ <?= $e($w) ?></p><?php endforeach; ?>
          </div>
          <p class="ms-small" style="margin:6px 0 0">Contraste minimal recommandé : 4,5:1 (norme d’accessibilité AA).</p>
        </div>
      </fieldset>

      <fieldset class="ms-group">
        <legend>Police des titres et du texte</legend>
        <div class="ms-fonts">
          <?php foreach ($fonts as $fid => $f): ?>
            <div class="ms-font">
              <input type="radio" name="design[font]" id="font-<?= $e($fid) ?>" value="<?= $e($fid) ?>"<?= $design['font'] === $fid ? ' checked' : '' ?>>
              <label for="font-<?= $e($fid) ?>"><span class="ms-aa" style="font-family:<?= $e($f['head']) ?>" aria-hidden="true">Aa</span><span><?= $e($f['label']) ?><?= $fid === $tpl['default_font'] ? ' <small>(conseillée)</small>' : '' ?></span></label>
            </div>
          <?php endforeach; ?>
        </div>
      </fieldset>

      <fieldset class="ms-group">
        <legend>Logo</legend>
        <div class="ms-radios">
          <label class="ms-check"><input type="radio" name="design[logo_mode]" value="org"<?= $logo_mode === 'org' ? ' checked' : '' ?>>
            Logo de ma structure<?= $org_logo_ok ? '' : ' (aucun logo enregistré : le nom s’affiche)' ?>
            <?php if ($org_logo_ok): ?><img class="ms-logo-prev" src="<?= $e($org_logo) ?>" alt="" height="28"><?php endif; ?></label>
          <label class="ms-check"><input type="radio" name="design[logo_mode]" value="image" data-logo-image<?= $logo_mode === 'image' ? ' checked' : '' ?>> Une image du site (envoyée avec l’usage « Logo »)</label>
          <div class="ms-indent"><label class="f" for="ms-logo-img">Image du logo</label><?= $img_select('design[logo_image_id]', $design['logo_image_id'], 'ms-logo-img', 'Choisir une image') ?></div>
          <label class="ms-check"><input type="radio" name="design[logo_mode]" value="none"<?= $logo_mode === 'none' ? ' checked' : '' ?>> Pas de logo (le nom de la structure seul)</label>
        </div>
        <?= $field('Nom court affiché dans l’en-tête (facultatif)', 'design[short_name]', 'ms-short-name', (string)($design['short_name'] ?? ''), 40, ['ph' => mb_substr((string)($org['name'] ?? ''), 0, 40, 'UTF-8'), 'counter' => true,
              'help' => mb_strlen((string)($org['name'] ?? ''), 'UTF-8') > 36 ? 'Le nom de votre structure est long : un nom court ou un sigle rend l’en-tête plus lisible. Le nom complet reste dans le pied de page et les mentions légales.' : 'Par exemple un sigle. Le nom complet reste dans le pied de page et les mentions légales.']) ?>
      </fieldset>
    </section>

    <!-- 3. Bandeau -->
    <section class="ms-panel" id="bandeau" aria-labelledby="h-bandeau">
      <h2 id="h-bandeau"><span class="ms-step">3</span> Bandeau d’accueil</h2>
      <p class="ms-help">Le haut de votre site : une courte mention, un titre, une phrase d’accroche, une image et jusqu’à deux boutons.</p>
      <div class="ms-row">
        <?= $field('Petite mention au-dessus du titre (facultatif)', 'hero[kicker]', 'ms-h-kicker', $hero['kicker'], 80, ['ph' => 'Ex. : Association sportive depuis 1987']) ?>
        <?= $field('Titre', 'hero[title]', 'ms-h-title', $hero['title'], 120, ['ph' => (string)($org['name'] ?? ''), 'counter' => true, 'help' => 'Un titre court (60 caractères au plus) a plus d’impact : la taille du texte est réduite au-delà.']) ?>
      </div>
      <?= $field('Phrase d’accroche', 'hero[subtitle]', 'ms-h-sub', $hero['subtitle'], 300, ['type' => 'textarea', 'rows' => 3, 'counter' => true]) ?>
      <div class="ms-field"><label class="f" for="ms-h-img">Image du bandeau</label><?= $img_select('hero[image_id]', $hero['image_id'], 'ms-h-img') ?>
        <p class="ms-small ms-fhelp">Grande image horizontale (envoyée avec l’usage « Bandeau »). Sans image, le bandeau prend vos couleurs.</p></div>
      <fieldset class="ms-group">
        <legend>Boutons du bandeau</legend>
        <div class="ms-row">
          <div class="ms-field"><label class="f" for="ms-h-cta">Bouton principal</label>
            <select class="in" id="ms-h-cta" name="hero[cta]">
              <?php foreach ($hero_ctas as $k => $l): ?><option value="<?= $e($k) ?>"<?= $hero['cta'] === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
            </select></div>
          <?= $field('Texte du bouton principal (facultatif)', 'hero[cta_label]', 'ms-h-ctal', $hero['cta_label'], 40, ['ph' => 'Texte par défaut']) ?>
        </div>
        <?= $field('Adresse du lien personnalisé', 'hero[cta_url]', 'ms-h-ctau', $hero['cta_url'], 300, ['type' => 'url', 'ph' => 'https://', 'help' => 'Seulement si le bouton principal est « Lien personnalisé ». Adresse complète commençant par https://.']) ?>
        <div class="ms-row">
          <div class="ms-field"><label class="f" for="ms-h-cta2">Second bouton</label>
            <select class="in" id="ms-h-cta2" name="hero[cta2]">
              <?php foreach ($hero_ctas as $k => $l): if ($k === 'lien') continue; ?><option value="<?= $e($k) ?>"<?= $hero['cta2'] === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
            </select></div>
          <?= $field('Texte du second bouton (facultatif)', 'hero[cta2_label]', 'ms-h-cta2l', $hero['cta2_label'], 40, ['ph' => 'Texte par défaut']) ?>
        </div>
        <p class="ms-small" style="margin:0">Un bouton qui renvoie vers une section absente ou vide n’est pas affiché.</p>
      </fieldset>
    </section>

    <!-- 4. Sections -->
    <section class="ms-panel" id="sections" aria-labelledby="h-sections">
      <h2 id="h-sections"><span class="ms-step">4</span> Sections</h2>
      <p class="ms-help">Elles s’affichent sur votre site dans cet ordre. Une section masquée ou vide n’apparaît pas. <?= (int)$limit ?> sections au plus (<?= count($sections) ?> actuellement).</p>

      <?php if (!$sections): ?><p class="ms-small">Aucune section pour l’instant : ajoutez-en ci-dessous, ou ajoutez d’un clic les sections suggérées par le modèle.</p><?php endif; ?>
      <ol class="ms-secs">
      <?php foreach ($sections as $i => $s):
          $t = (string)$s['type'];
          $sid = (string)$s['id'];
          $p = 'sec[' . $i . ']';
          $fid = 'f-' . $sid;
          $mt = $meta[$t];
          $vis = !empty($s['visible']);
          $why = $empty_reason($s);
          $is_open = $open_sid === $sid || count($sections) <= 3;
          $title_show = trim((string)$s['title']) !== '' ? (string)$s['title'] : ak_site_default_section_title($t);
      ?>
        <li class="ms-sec<?= $vis ? '' : ' is-hidden' ?>" id="sec-<?= $e($sid) ?>">
          <div class="ms-sec-head">
            <div class="ms-sec-name">
              <span class="ms-sec-num"><?= $i + 1 ?></span>
              <div><strong><?= $e($title_show) ?></strong><span class="ms-small"> · <?= $e($mt['label']) ?></span>
                <div class="ms-sec-state">
                  <?php if (!$vis): ?><span class="ms-pill off">Masquée</span><?php elseif ($why !== ''): ?><span class="ms-pill draft">Vide : non affichée</span><?php else: ?><span class="ms-pill on">Affichée</span><?php endif; ?>
                  <?php if ($vis && isset($todo_sids[$sid])): ?><span class="ms-pill draft">À compléter : texte d’exemple</span><?php endif; ?>
                </div>
              </div>
            </div>
            <div class="ms-sec-tools">
              <button class="btn btn-ghost ms-btn-s" type="submit" name="op" value="toggle:<?= $i ?>" formnovalidate><?= $vis ? 'Masquer' : 'Afficher' ?><span class="ms-sr"> la section <?= $e($title_show) ?></span></button>
              <?php if ($i > 0): ?><button class="btn btn-ghost ms-btn-s" type="submit" name="op" value="up:<?= $i ?>" formnovalidate><span aria-hidden="true">↑ </span>Monter<span class="ms-sr"> la section <?= $e($title_show) ?></span></button><?php endif; ?>
              <?php if ($i < count($sections) - 1): ?><button class="btn btn-ghost ms-btn-s" type="submit" name="op" value="down:<?= $i ?>" formnovalidate><span aria-hidden="true">↓ </span>Descendre<span class="ms-sr"> la section <?= $e($title_show) ?></span></button><?php endif; ?>
              <button class="btn btn-ghost ms-btn-s ms-danger" type="submit" name="op" value="del:<?= $i ?>" formnovalidate data-confirm="Supprimer la section « <?= $e($title_show) ?> » et son contenu ?">Supprimer<span class="ms-sr"> la section <?= $e($title_show) ?></span></button>
            </div>
          </div>
          <?php if ($why !== '' && $vis): ?><p class="ms-small ms-why"><?= $e($why) ?></p><?php endif; ?>
          <input type="hidden" name="<?= $p ?>[id]" value="<?= $e($sid) ?>">
          <input type="hidden" name="<?= $p ?>[type]" value="<?= $e($t) ?>">
          <input type="hidden" name="<?= $p ?>[visible]" value="<?= $vis ? '1' : '0' ?>">
          <details class="ms-sec-body"<?= $is_open ? ' open' : '' ?>>
            <summary>Modifier le contenu<span class="ms-sr"> de la section <?= $e($title_show) ?></span></summary>
            <p class="ms-small ms-meta-help"><?= $e($mt['help']) ?></p>
            <div class="ms-row">
              <?= $field('Titre de la section', $p . '[title]', $fid . '-title', $s['title'], 120, ['ph' => ak_site_default_section_title($t)]) ?>
            </div>
            <?= $field('Introduction (facultatif)', $p . '[intro]', $fid . '-intro', $s['intro'], 400, ['type' => 'textarea', 'rows' => 2]) ?>

            <?php if ($t === 'presentation'): ?>
              <?= $field('Texte', $p . '[text]', $fid . '-text', $s['text'], 5000, ['type' => 'textarea', 'rows' => 7, 'counter' => true]) ?>
              <div class="ms-field"><label class="f" for="<?= $e($fid) ?>-img">Image</label><?= $img_select($p . '[image_id]', $s['image_id'], $fid . '-img') ?></div>
              <fieldset class="ms-group"><legend>Points forts (6 au plus, facultatif)</legend>
                <div class="ms-row">
                  <?php for ($j = 0; $j < 6; $j++): ?>
                    <div class="ms-field"><label class="f" for="<?= $e($fid) ?>-pt<?= $j ?>">Point fort <?= $j + 1 ?></label>
                      <input class="in" id="<?= $e($fid) ?>-pt<?= $j ?>" name="<?= $p ?>[points][<?= $j ?>]" maxlength="120" value="<?= $e($s['points'][$j] ?? '') ?>"></div>
                  <?php endfor; ?>
                </div>
              </fieldset>

            <?php elseif ($t === 'evenements'): ?>
              <div class="ms-row"><div class="ms-field"><label class="f" for="<?= $e($fid) ?>-lim">Nombre maximum d’événements</label>
                <input class="in" type="number" id="<?= $e($fid) ?>-lim" min="1" max="12" name="<?= $p ?>[limit]" value="<?= (int)($s['limit'] ?? 6) ?>"></div></div>
              <p class="ms-small" style="margin:0">Les événements publiés comme publics dans Assokit apparaissent d’eux-mêmes (<?= (int)$upcoming ?> à venir en ce moment).</p>

            <?php elseif ($t === 'projets'): $sel = array_flip(array_map('intval', (array)($s['project_ids'] ?? []))); ?>
              <?php if (!$projects): ?>
                <p class="ms-small" style="margin:0">Aucun projet n’a encore de page publique. Créez un lien de partage depuis la fiche d’un projet pour pouvoir l’afficher ici.</p>
              <?php else: ?>
                <fieldset class="ms-group"><legend>Projets à afficher (12 au plus)</legend>
                  <?php foreach ($projects as $pid => $pr): ?>
                    <label class="ms-check"><input type="checkbox" name="<?= $p ?>[project_ids][]" value="<?= (int)$pid ?>"<?= isset($sel[$pid]) ? ' checked' : '' ?>> <?= $e($pr['name']) ?></label>
                  <?php endforeach; ?>
                </fieldset>
              <?php endif; ?>

            <?php elseif ($t === 'adhesion' || $t === 'don'): $cl = $camps[$t]; $cur = (int)($s['campaign_id'] ?? 0); ?>
              <div class="ms-field"><label class="f" for="<?= $e($fid) ?>-camp">Campagne</label>
                <select class="in" id="<?= $e($fid) ?>-camp" name="<?= $p ?>[campaign_id]">
                  <option value="">Automatique : la campagne ouverte la plus récente</option>
                  <?php foreach ($cl as $cid => $c): ?><option value="<?= (int)$cid ?>"<?= $cur === (int)$cid ? ' selected' : '' ?>><?= $e($c['name']) ?></option><?php endforeach; ?>
                </select>
                <?php if (!$cl): ?><p class="ms-small ms-fhelp">Aucune campagne <?= $t === 'don' ? 'de dons' : 'd’adhésion' ?> : créez-la dans Cotisations pour l’afficher ici.</p><?php endif; ?>
              </div>
              <?= $field('Texte d’accroche (facultatif)', $p . '[text]', $fid . '-ctext', $s['text'], 600, ['type' => 'textarea', 'rows' => 3, 'help' => 'Sans texte, la description de la campagne est affichée.']) ?>

            <?php elseif ($t === 'contact'): ?>
              <div class="ms-row">
                <?= $field('E-mail', $p . '[email]', $fid . '-email', $s['email'], 191, ['type' => 'email', 'auto' => 'email']) ?>
                <?= $field('Téléphone', $p . '[phone]', $fid . '-phone', $s['phone'], 30, ['type' => 'tel', 'auto' => 'tel']) ?>
              </div>
              <?= $field('Adresse', $p . '[adresse]', $fid . '-adr', $s['adresse'], 300, ['type' => 'textarea', 'rows' => 3]) ?>
              <input type="hidden" name="<?= $p ?>[map]" value="0">
              <label class="ms-check"><input type="checkbox" name="<?= $p ?>[map]" value="1"<?= !empty($s['map']) ? ' checked' : '' ?>> Ajouter un lien « Voir sur la carte » (OpenStreetMap, aucun service chargé sur votre site)</label>

            <?php else:
                $fields = $mt['item_fields'];
                $items = is_array($s['items'] ?? null) ? $s['items'] : [];
                $max = (int)$mt['max_items'];
                $blank = max(0, min($max - count($items), $t === 'galerie' ? 3 : 2));
                $noun = $item_noun[$t] ?? 'Élément';
                $render_item = static function (int $j, array $it, bool $existing) use ($fields, $p, $fid, $e, $field, $img_select, $item_labels, $multiline, $placeholders, $noun): string {
                    $pre = $p . '[items][' . $j . ']';
                    $id0 = $fid . '-' . $j;
                    $h = '<fieldset class="ms-item" data-row><legend>' . $e($noun . ' ' . ($j + 1)) . '</legend><div class="ms-row">';
                    foreach ($fields as $k => $len) {
                        if ($k === 'image_id') {
                            $h .= '<div class="ms-field"><label class="f" for="' . $e($id0 . '-img') . '">' . $e($item_labels[$k]) . '</label>' . $img_select($pre . '[image_id]', $it['image_id'] ?? null, $id0 . '-img') . '</div>';
                        } elseif (isset($multiline[$k])) {
                            continue;
                        } else {
                            $type = in_array($k, ['link', 'url'], true) ? 'url' : 'text';
                            $h .= $field($item_labels[$k] ?? $k, $pre . '[' . $k . ']', $id0 . '-' . $k, (string)($it[$k] ?? ''), (int)$len, ['type' => $type] + ($type === 'url' ? ['ph' => 'https://'] : []) + (isset($placeholders[$k]) ? ['ph' => $placeholders[$k]] : []));
                        }
                    }
                    $h .= '</div>';
                    foreach ($fields as $k => $len) {
                        if (isset($multiline[$k])) $h .= $field($item_labels[$k] ?? $k, $pre . '[' . $k . ']', $id0 . '-' . $k, (string)($it[$k] ?? ''), (int)$len, ['type' => 'textarea', 'rows' => $k === 'a' || $k === 'quote' ? 3 : 2]);
                    }
                    if ($existing) $h .= '<label class="ms-check ms-del"><input type="checkbox" name="' . $e($pre . '[_del]') . '" value="1"> Retirer cet élément à l’enregistrement</label>';
                    return $h . '</fieldset>';
                };
            ?>
              <?php if ($t === 'temoignages'): ?><p class="ms-note">Uniquement de vrais témoignages, avec l’accord de leur auteur. N’inventez jamais une citation.</p><?php endif; ?>
              <?php if ($t === 'chiffres'): ?><p class="ms-note">Uniquement des chiffres vrais et vérifiables.</p><?php endif; ?>
              <?php if ($t === 'galerie' || $t === 'equipe' || $t === 'partenaires'): ?><p class="ms-small">Envoyez d’abord les images dans « <a href="#images">Images</a> » (usage « <?= $t === 'galerie' ? 'Galerie' : ($t === 'equipe' ? 'Portrait' : 'Logo partenaire') ?> »), puis choisissez-les ici.</p><?php endif; ?>
              <?php foreach ($items as $j => $it): ?>
                <?= $render_item($j, $it, true) ?>
              <?php endforeach; ?>
              <?php if ($blank > 0): ?>
                <details class="ms-more"<?= !$items ? ' open' : '' ?>>
                  <summary>Ajouter <?= $blank > 1 ? 'des éléments' : 'un élément' ?> (<?= count($items) ?> / <?= $max ?>)</summary>
                  <?php for ($j = count($items); $j < count($items) + $blank; $j++): ?>
                    <?= $render_item($j, [], false) ?>
                  <?php endfor; ?>
                  <p class="ms-small">Enregistrez pour obtenir d’autres lignes vides. Les lignes laissées vides sont ignorées.</p>
                </details>
              <?php elseif ($max > 0): ?>
                <p class="ms-small">Maximum atteint (<?= $max ?>).</p>
              <?php endif; ?>
            <?php endif; ?>
          </details>
        </li>
      <?php endforeach; ?>
      </ol>

      <?php if (count($sections) < $limit):
          $default_type = 'presentation';
          foreach ($meta as $k => $mt) { if (!isset($present_types[$k]) && !($k === 'don' && $is_tpe)) { $default_type = $k; break; } }
      ?>
      <details class="ms-add" id="ajout-section"<?= !$sections || $open_sid === 'ajout' ? ' open' : '' ?>>
        <summary class="btn btn-ghost">＋ Ajouter une section</summary>
        <fieldset class="ms-group">
          <legend>Type de section à ajouter</legend>
          <div class="ms-types">
            <?php foreach ($meta as $k => $mt): if ($k === 'don' && $is_tpe) continue; ?>
              <div class="ms-type">
                <input type="radio" name="new_type" id="nt-<?= $e($k) ?>" value="<?= $e($k) ?>"<?= $k === $default_type ? ' checked' : '' ?>>
                <label for="nt-<?= $e($k) ?>"><strong><?= $e($mt['label']) ?></strong><?= isset($present_types[$k]) ? ' <small>(déjà présente)</small>' : '' ?><span class="ms-small"><?= $e($mt['help']) ?></span></label>
              </div>
            <?php endforeach; ?>
          </div>
          <button class="btn btn-primary" type="submit" name="op" value="add" formnovalidate>Ajouter cette section</button>
        </fieldset>
      </details>
      <?php else: ?>
        <p class="ms-small">Maximum de <?= (int)$limit ?> sections atteint : supprimez-en une pour en ajouter une autre.</p>
      <?php endif; ?>

      <div class="ms-suggest">
        <?php if ($suggest_missing): ?>
          <p class="ms-small" style="margin:0 0 8px">Le modèle « <?= $e($tpl['name']) ?> » suggère aussi : <?= $e(implode(', ', array_map(static fn($t) => $types[$t], $suggest_missing))) ?>. Elles sont ajoutées vides, avec des conseils : rien n’est inventé à votre place.</p>
          <button class="btn btn-ghost" type="submit" name="op" value="suggest" formnovalidate>Ajouter les sections suggérées par ce modèle</button>
        <?php else: ?>
          <p class="ms-small" style="margin:0">Toutes les sections suggérées par le modèle « <?= $e($tpl['name']) ?> » sont présentes.</p>
        <?php endif; ?>
      </div>
    </section>

    <!-- 5. Réseaux -->
    <section class="ms-panel" id="reseaux" aria-labelledby="h-reseaux">
      <h2 id="h-reseaux"><span class="ms-step">5</span> Réseaux sociaux</h2>
      <p class="ms-help">Adresses complètes commençant par https://. Laissez vide ce que vous n’utilisez pas.</p>
      <div class="ms-row">
        <?php foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'x' => 'X (Twitter)', 'site_web' => 'Autre site'] as $k => $l): ?>
          <?= $field($l, 'reseaux[' . $k . ']', 'ms-r-' . $k, $reseaux[$k] ?? '', 300, ['type' => 'url', 'ph' => 'https://']) ?>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- 6. Référencement -->
    <section class="ms-panel" id="referencement" aria-labelledby="h-seo">
      <h2 id="h-seo"><span class="ms-step">6</span> Référencement</h2>
      <p class="ms-help">Ce que les moteurs de recherche et les réseaux sociaux affichent de votre site. Laissez vide pour utiliser le titre du bandeau et votre présentation.</p>
      <?= $field('Titre de la page (70 caractères au plus)', 'seo[title]', 'ms-seo-t', $seo['title'], 70, ['counter' => true, 'ph' => trim(($hero['title'] !== '' ? $hero['title'] : (string)($org['name'] ?? '')))]) ?>
      <?= $field('Description (160 caractères au plus)', 'seo[description]', 'ms-seo-d', $seo['description'], 160, ['type' => 'textarea', 'rows' => 2, 'counter' => true, 'help' => 'Une ou deux phrases qui donnent envie de cliquer.']) ?>
      <label class="ms-check"><input type="checkbox" name="seo_indexable" value="1"<?= !empty($site['seo_indexable']) ? ' checked' : '' ?>> Visible dans les moteurs de recherche</label>
    </section>

    <!-- 7. Informations légales -->
    <section class="ms-panel" id="legal" aria-labelledby="h-legal">
      <h2 id="h-legal"><span class="ms-step">7</span> Informations légales</h2>
      <p class="ms-help">Elles complètent les mentions légales générées à partir des informations de votre structure (nom, adresse, RNA ou SIREN : <a href="/parametres?tab=organisation">Paramètres › Organisation</a>).</p>
      <div class="ms-row">
        <?= $field('Directeur ou directrice de la publication', 'legal[directeur_publication]', 'ms-l-dir', $legal['directeur_publication'] ?? '', 120, ['ph' => 'Prénom Nom, présidente']) ?>
        <?= $field('E-mail de contact', 'legal[email_contact]', 'ms-l-mail', $legal['email_contact'] ?? '', 191, ['type' => 'email', 'auto' => 'email']) ?>
      </div>
    </section>

    <?php if (!$readonly): ?>
    <details class="ms-panel ms-live" data-live>
      <summary>Aperçu intégré du brouillon enregistré</summary>
      <?php /* Chargé seulement à l'ouverture (script) ; sans script : lien vers l'aperçu. */ ?>
      <iframe data-src="<?= $e($preview_url) ?>" title="Aperçu du brouillon de votre site" hidden></iframe>
      <p class="ms-small" data-live-fallback><a href="<?= $e($preview_url) ?>" target="_blank" rel="noopener">Ouvrir l’aperçu du brouillon dans un nouvel onglet</a></p>
    </details>
    <?php endif; ?>

    <div class="ms-sticky">
      <button type="submit" class="btn btn-primary">Enregistrer le brouillon</button>
      <button type="submit" class="btn btn-ghost" name="op" value="preview" formtarget="_blank" formnovalidate>Aperçu<span class="ms-sr"> : enregistrer puis ouvrir dans un nouvel onglet</span></button>
      <span class="ms-small ms-saved" data-saved><?= ($flash && (string)($flash['at'] ?? '') !== '') ? 'Brouillon enregistré à ' . $e($flash['at']) : '' ?></span>
    </div>
    </fieldset>
    <input type="hidden" name="_fin" value="1">
  </form>

  <div class="ms-panel" id="adresse">
    <h2><span class="ms-step">8</span> Adresse du site</h2>
    <?php if (empty($site['first_online_at'])): ?>
      <p class="ms-help">Votre site sera publié à l’adresse <strong><?= $e(preg_replace('#^https://#', '', rtrim(AK_SITE_BASE_URL, '/'))) ?>/site/<?= $e($site['slug']) ?></strong>. Vous pouvez la changer jusqu’à la mise en ligne : lettres minuscules sans accent, chiffres et tirets.</p>
      <form method="post" action="/mon-asso-site" class="ms-row ms-align-end" data-guard>
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="slug">
        <div class="ms-field"><label class="f" for="ms-slug">Adresse</label><input class="in" id="ms-slug" name="slug" value="<?= $e($site['slug']) ?>" maxlength="40" pattern="[a-z0-9][a-z0-9\-]{1,38}[a-z0-9]" required<?= $dis ?>></div>
        <div class="ms-field"><button type="submit" class="btn btn-ghost"<?= $dis ?>>Changer l’adresse</button></div>
      </form>
    <?php else: ?>
      <p class="ms-help" style="margin:0">Adresse : <strong><?= $e(preg_replace('#^https://#', '', $public_url)) ?></strong>. Elle ne peut plus être modifiée depuis cette page : écrivez-nous si vous devez la changer.</p>
    <?php endif; ?>
  </div>

  <div class="ms-panel" id="images">
    <h2><span class="ms-step">9</span> Images</h2>
    <p class="ms-help">JPEG, PNG ou WebP, 5 Mo au plus par image, 80 images (80 Mo) au plus. Elles sont redimensionnées selon leur usage et leurs métadonnées (lieu de prise de vue…) sont retirées. N’envoyez que des images que vous avez le droit de diffuser, et des photos de personnes avec leur accord.</p>
    <?php if (!$readonly): ?>
    <form method="post" action="/mon-asso-site-image" enctype="multipart/form-data" class="ms-row ms-align-end" data-guard>
      <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
      <input type="hidden" name="MAX_FILE_SIZE" value="5242880">
      <div class="ms-field"><label class="f" for="ms-file">Image</label><input class="in" id="ms-file" type="file" name="image" accept="image/jpeg,image/png,image/webp" required></div>
      <div class="ms-field"><label class="f" for="ms-usage">Usage</label>
        <select class="in" id="ms-usage" name="usage">
          <option value="other">Illustration (activité, présentation)</option>
          <option value="hero">Bandeau (grande image horizontale)</option>
          <option value="galerie">Galerie photos</option>
          <option value="equipe">Portrait (équipe)</option>
          <option value="logo">Logo de la structure (transparence gardée)</option>
          <option value="partenaire">Logo d’un partenaire (transparence gardée)</option>
        </select></div>
      <div class="ms-field"><label class="f" for="ms-alt">Description (pour l’accessibilité)</label><input class="in" id="ms-alt" name="alt" maxlength="200" placeholder="Ex. : atelier de couture du samedi"></div>
      <div class="ms-field"><button type="submit" class="btn btn-ghost">Envoyer l’image</button></div>
    </form>
    <?php endif; ?>
    <?php if (!$images): ?>
      <p class="ms-small" style="margin:0">Aucune image pour l’instant.</p>
    <?php else: ?>
      <ul class="ms-imgs">
        <?php foreach ($images as $iid => $im): $u = (string)($im['usage_kind'] ?? ''); ?>
        <li class="ms-img">
          <img src="<?= $e($im['path']) ?>" alt="<?= $e($im['alt'] ?? '') ?>" loading="lazy" width="<?= (int)$im['width'] ?>" height="<?= (int)$im['height'] ?>">
          <div>
            <strong>Image n° <?= (int)$iid ?></strong><?= isset($usage_labels[$u]) ? ' · ' . $e($usage_labels[$u]) : '' ?><br>
            <span class="ms-small"><?= (int)$im['width'] ?> × <?= (int)$im['height'] ?> px</span>
            <?php if (trim((string)$im['alt']) === ''): ?><br><span class="ms-small">Sans description</span><?php endif; ?>
            <?php if (!$readonly): ?>
            <form method="post" action="/mon-asso-site" class="ms-img-del" data-guard>
              <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
              <input type="hidden" name="action" value="delete_image">
              <input type="hidden" name="image_id" value="<?= (int)$iid ?>">
              <button type="submit" class="btn btn-ghost ms-btn-s" data-confirm="Supprimer l’image n° <?= (int)$iid ?> ? Elle disparaîtra des sections qui l’utilisent.">Supprimer<span class="ms-sr"> l’image n° <?= (int)$iid ?></span></button>
            </form>
            <?php endif; ?>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
  <script src="/assets/site-editor.js?v=<?= $v_js ?>" defer></script>
<?php endif; ?>
</div>
</main>
<?php render_foot(); ?>
