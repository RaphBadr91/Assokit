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
 * Avec site : éditeur du BROUILLON en formulaires classiques (aucun JavaScript nécessaire) : bandeau,
 * sections ordonnées (ajout, suppression, déplacement par boutons), réseaux, informations légales,
 * couleurs, images (envoi par /mon-asso-site-image), adresse (modifiable avant la première mise en ligne).
 * Publication : brouillon → « Votre site sera mis en ligne par l'équipe Assokit » ; en ligne →
 * « Publier les modifications » (mentions légales complètes exigées) ; hors ligne → message selon la raison.
 * Accès limité (akc_readonly) : lecture seule.
 *
 * POST (jeton CSRF, 60 actions par heure et par personne, redirection 303 avec message) :
 *   action=save          enregistre le brouillon (+ op=add|up:N|down:N|del:N pour les sections)
 *   action=publish       publie le brouillon (site déjà en ligne)
 *   action=slug          change l'adresse (avant la première mise en ligne)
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

/** Redirection 303 vers l'éditeur avec un message. */
function akse_back(string $msg, bool $ok = true, array $list = [], string $anchor = ''): void
{
    $_SESSION['flash_site'] = ['type' => $ok ? 'ok' : 'err', 'msg' => $msg, 'list' => $list];
    header('Location: /mon-asso-site' . ($anchor !== '' ? '#' . $anchor : ''), true, 303);
    exit;
}

/** Contenu reconstruit depuis le formulaire (clés connues uniquement). */
function akse_content_from_post(array $p): array
{
    $str = static fn($v): string => is_string($v) ? $v : '';
    $hero = is_array($p['hero'] ?? null) ? $p['hero'] : [];
    $out = [
        'v' => 1,
        'hero' => ['title' => $str($hero['title'] ?? ''), 'subtitle' => $str($hero['subtitle'] ?? ''),
                   'image_id' => $str($hero['image_id'] ?? ''), 'cta' => $str($hero['cta'] ?? 'none')],
        'sections' => [],
        'reseaux' => [],
        'legal' => [],
    ];
    $secs = is_array($p['sec'] ?? null) ? $p['sec'] : [];
    ksort($secs, SORT_NUMERIC);
    foreach ($secs as $s) {
        if (!is_array($s)) continue;
        $type = $str($s['type'] ?? '');
        $row = ['type' => $type, 'title' => $str($s['title'] ?? '')];
        $items = is_array($s['items'] ?? null) ? $s['items'] : [];
        ksort($items, SORT_NUMERIC);
        $pick = static function (array $items, array $keys) use ($str): array {
            $o = [];
            foreach ($items as $it) {
                if (!is_array($it)) continue;
                $r = [];
                foreach ($keys as $k) $r[$k] = $str($it[$k] ?? '');
                $o[] = $r;
            }
            return $o;
        };
        switch ($type) {
            case 'presentation': $row['text'] = $str($s['text'] ?? ''); break;
            case 'activites':    $row['items'] = $pick($items, ['title', 'text', 'image_id']); break;
            case 'horaires':     $row['items'] = $pick($items, ['label', 'jours', 'heures', 'lieu']); break;
            case 'lieux':        $row['items'] = $pick($items, ['nom', 'adresse']); break;
            case 'evenements':   $row['enabled'] = $str($s['enabled'] ?? '0'); $row['limit'] = (int)($s['limit'] ?? 6); break;
            case 'projets':
                $row['enabled'] = $str($s['enabled'] ?? '0');
                $row['project_ids'] = array_values(array_filter(is_array($s['project_ids'] ?? null) ? $s['project_ids'] : [], 'is_string'));
                break;
            case 'adhesion': case 'don':
                $row['enabled'] = $str($s['enabled'] ?? '0'); $row['campaign_id'] = (int)($s['campaign_id'] ?? 0); break;
            case 'contact':
                $row['email'] = $str($s['email'] ?? ''); $row['phone'] = $str($s['phone'] ?? ''); $row['adresse'] = $str($s['adresse'] ?? ''); break;
            default: continue 2;
        }
        $out['sections'][] = $row;
    }
    $res = is_array($p['reseaux'] ?? null) ? $p['reseaux'] : [];
    foreach (array_keys(ak_site_social_hosts()) as $k) $out['reseaux'][$k] = $str($res[$k] ?? '');
    $legal = is_array($p['legal'] ?? null) ? $p['legal'] : [];
    $out['legal'] = ['directeur_publication' => $str($legal['directeur_publication'] ?? ''), 'email_contact' => $str($legal['email_contact'] ?? '')];
    return $out;
}

// ── Écritures ───────────────────────────────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $csrf_ok = function_exists('check_csrf') ? check_csrf($_POST['csrf_token'] ?? '')
        : (is_string($_POST['csrf_token'] ?? null) && hash_equals((string)$_SESSION['csrf_token'], (string)$_POST['csrf_token']));
    if (!$csrf_ok) { http_response_code(419); exit('Jeton de sécurité invalide. Rechargez la page et réessayez.'); }
    if (function_exists('ak_rate_limit') && !ak_rate_limit('site_save', 60, 3600, 'u' . $uid)) {
        akse_back('Trop de modifications en peu de temps. Réessayez dans un moment.', false);
    }
    if (!$tables || !$site) akse_back('Votre structure n’a pas encore de site.', false);
    if ($readonly) akse_back(function_exists('akc_readonly_message') ? akc_readonly_message() : 'Votre espace est en accès limité : le site ne peut plus être modifié.', false);

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        $in = akse_content_from_post($_POST);
        // Opérations sur les sections (avant assainissement, sur l'ordre du formulaire)
        $op = (string)($_POST['op'] ?? '');
        $anchor = 'contenu-site';
        $types = ak_site_section_types();
        if ($op === 'add') {
            $nt = (string)($_POST['new_type'] ?? '');
            if (!isset($types[$nt])) akse_back('Choisissez le type de section à ajouter.', false, [], 'ajout-section');
            if (count($in['sections']) >= 12) akse_back('Votre site compte déjà 12 sections, le maximum.', false, [], 'ajout-section');
            $new = ['type' => $nt, 'title' => ''];
            if (in_array($nt, ['evenements', 'projets', 'adhesion', 'don'], true)) $new['enabled'] = '1';
            if ($nt === 'evenements') $new['limit'] = 6;
            $in['sections'][] = $new;
            $anchor = 'sec-' . (count($in['sections']) - 1);
        } elseif (preg_match('/^(up|down|del):(\d{1,2})$/', $op, $m)) {
            $i = (int)$m[2];
            $n = count($in['sections']);
            if ($i < $n) {
                if ($m[1] === 'del') { array_splice($in['sections'], $i, 1); $anchor = 'contenu-site'; }
                elseif ($m[1] === 'up' && $i > 0) { [$in['sections'][$i - 1], $in['sections'][$i]] = [$in['sections'][$i], $in['sections'][$i - 1]]; $anchor = 'sec-' . ($i - 1); }
                elseif ($m[1] === 'down' && $i < $n - 1) { [$in['sections'][$i + 1], $in['sections'][$i]] = [$in['sections'][$i], $in['sections'][$i + 1]]; $anchor = 'sec-' . ($i + 1); }
            }
        }
        $errors = [];
        $content = ak_site_sanitize_content($in, $pdo, $org_id, $errors);
        $hex = static fn($v): ?string => (is_string($v) && preg_match('/^#[0-9A-Fa-f]{6}$/', $v)) ? strtoupper($v) : null;
        $cp = $hex($_POST['color_primary'] ?? null) ?? ($site['color_primary'] ?: null);
        $cs = $hex($_POST['color_secondary'] ?? null) ?? ($site['color_secondary'] ?: null);
        $seo = !empty($_POST['seo_indexable']) ? 1 : 0;
        try {
            $pdo->prepare('UPDATE org_sites SET content_draft = ?, color_primary = ?, color_secondary = ?, seo_indexable = ?,
                                  draft_updated_at = NOW(), draft_updated_by = ?, updated_at = NOW() WHERE id = ? AND org_id = ?')
                ->execute([aksite_encode($content), $cp, $cs, $seo, $uid, (int)$site['id'], $org_id]);
        } catch (Throwable $e) {
            error_log('[site] enregistrement : ' . $e->getMessage());
            akse_back('L’enregistrement a échoué. Réessayez dans un instant.', false);
        }
        $msg = $op === '' ? 'Brouillon enregistré.' : 'Brouillon enregistré et sections mises à jour.';
        if ($site['status'] === 'online') $msg .= ' Pensez à « Publier les modifications » pour les mettre en ligne.';
        if ($errors) akse_back($msg . ' Certains éléments ont été ignorés :', false, array_values(array_unique($errors)), $anchor);
        akse_back($msg, true, [], $anchor);
    }
    if ($action === 'publish') {
        $r = ak_site_publish($pdo, $org_id, $uid);
        akse_back($r['ok'] ? 'Modifications publiées : elles sont visibles sur votre site.' : $r['error'], $r['ok']);
    }
    if ($action === 'slug') {
        $r = ak_site_change_slug($pdo, $org_id, strtolower(trim((string)($_POST['slug'] ?? ''))), $uid);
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

$billing = null;
$billing_label = '';
if ($site && function_exists('ak_site_billing_get')) {
    try {
        $billing = ak_site_billing_get($pdo, $org_id);
        if ($billing && function_exists('ak_site_billing_status_label')) $billing_label = (string)ak_site_billing_status_label($billing);
    } catch (Throwable $ex) { $billing = null; }
}

render_head('Site internet');
render_sidebar('mon-asso-site');
?>
<main class="main">
<style>
  .ms{max-width:980px}
  .ms-top{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px}
  .ms-top h1{font-size:23px;margin:0 0 4px}
  .ms-sub{color:var(--ink-3,#5F6D66);font-size:14px;margin:0}
  .ms-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
  .ms-panel{background:#fff;border:1px solid var(--line,#E7EEEA);border-radius:16px;padding:20px;margin-bottom:16px;scroll-margin-top:80px}
  .ms-panel h2{font-size:17px;margin:0 0 4px}
  .ms-panel p.ms-help{color:var(--ink-3,#5F6D66);font-size:13.5px;margin:0 0 14px}
  .ms-flash{border:1px solid #A7F3D0;background:#ECFDF5;color:#065F46;border-radius:11px;padding:12px 15px;margin-bottom:16px;font-size:14px}
  .ms-flash.err{background:#FEF2F2;border-color:#FECACA;color:#991B1B}
  .ms-flash ul{margin:6px 0 0 18px;padding:0}
  .ms-warn{border:1px solid #FCD34D;background:#FFFBEB;color:#78350F;border-radius:12px;padding:14px 16px;margin-bottom:16px;font-size:14px}
  .ms-warn ul{margin:6px 0 0 18px;padding:0}
  .ms-pill{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;font-weight:600;border-radius:999px;padding:4px 10px;background:#F1F5F3;color:#2F3E37;margin:2px 4px 2px 0}
  .ms-pill.on{background:#DCFCE7;color:#166534}
  .ms-pill.off{background:#FEE2E2;color:#991B1B}
  .ms-pill.draft{background:#FEF3C7;color:#92400E}
  .ms label.f{display:block;font-size:12.5px;font-weight:600;color:var(--ink-2,#45544D);margin:0 0 5px}
  .ms .in{width:100%;padding:10px 12px;border:1px solid var(--line,#E7EEEA);border-radius:10px;font:inherit;font-size:14px;margin-bottom:12px;background:#fff}
  .ms textarea.in{min-height:110px;resize:vertical}
  .ms .in:focus{outline:2px solid #05966933;border-color:#059669}
  .ms-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:0 12px}
  .ms-sec{border:1px solid var(--line,#E7EEEA);border-radius:14px;padding:16px;margin-bottom:12px;background:#FBFCFB;scroll-margin-top:80px}
  .ms-sec-head{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px}
  .ms-sec-head strong{font-size:14.5px}
  .ms-sec-tools{display:flex;gap:6px;flex-wrap:wrap}
  .ms-item{border-top:1px dashed var(--line,#E7EEEA);padding-top:10px;margin-top:4px}
  .ms-check{display:flex;align-items:center;gap:8px;font-size:14px;margin-bottom:10px}
  .ms-imgs{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px}
  .ms-img{border:1px solid var(--line,#E7EEEA);border-radius:12px;overflow:hidden;background:#fff;font-size:12.5px}
  .ms-img img{width:100%;height:100px;object-fit:cover;display:block;background:#F1F5F3}
  .ms-img div{padding:8px}
  .ms-small{font-size:12.5px;color:var(--ink-3,#5F6D66)}
  .ms-btn-s{padding:6px 10px!important;font-size:12.5px!important}
  .ms-colors{display:flex;gap:18px;flex-wrap:wrap;align-items:flex-end}
  .ms-colors input[type=color]{width:56px;height:40px;border:1px solid var(--line,#E7EEEA);border-radius:10px;padding:2px;background:#fff}
  .ms-sticky{position:sticky;bottom:0;background:linear-gradient(180deg,rgba(255,255,255,0),#fff 30%);padding:14px 0 6px;display:flex;gap:10px;flex-wrap:wrap}
  .ms-offer ul{margin:8px 0 14px 18px;padding:0;font-size:14px;color:var(--ink-2,#45544D)}
  .ms-price{font-size:18px;font-weight:700;margin:6px 0 2px}
  @media (max-width:520px){.ms-panel{padding:16px}.ms-sec{padding:12px}}
</style>
<div class="ms">

<?php if ($flash && !empty($flash['msg'])): ?>
  <div class="ms-flash<?= ($flash['type'] ?? '') === 'err' ? ' err' : '' ?>" role="status">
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
?>
  <div class="ms-top"><div><h1>🌐 Site internet</h1><p class="ms-sub">Un site vitrine pour votre structure, tenu à jour depuis Assokit.</p></div></div>
  <div class="ms-panel ms-offer ak-upsell">
    <h2>Votre site internet, géré depuis Assokit</h2>
    <ul>
      <li>Une page claire et adaptée au téléphone : présentation, activités, horaires, lieux, contact.</li>
      <li>Vos prochains événements, vos projets et vos campagnes d’adhésion ou de dons s’affichent d’eux-mêmes.</li>
      <li>Le site est préparé avec vous par l’équipe Assokit, puis vous le modifiez quand vous voulez.</li>
      <li>Mentions légales générées à partir de vos informations ; aucun cookie de mesure d’audience.</li>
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
    $draft = aksite_decode($site['content_draft'] ?? null) ?: aksite_default_content($pdo, $org_id);
    $draft = ak_site_sanitize_content($draft, $pdo, $org_id);
    $org = aksite_org($pdo, $org_id) ?: [];
    $images = ak_site_images_map($pdo, $org_id);
    $missing = ak_site_legal_missing($pdo, $org_id, $draft);
    $colors = ak_site_colors($site, $org);
    $status = (string)$site['status'];
    $is_public = ak_site_is_public($pdo, $site);
    $public_url = ak_site_public_url($site);
    $types = ak_site_section_types();
    $hero = $draft['hero'];
    $sections = $draft['sections'];
    $reseaux = $draft['reseaux'];
    $legal = $draft['legal'];
    $projects = ak_site_shareable_projects($pdo, $org_id);
    $camps_adh = ak_site_campaigns($pdo, $org_id, false);
    $camps_don = ak_site_campaigns($pdo, $org_id, true);
    $upcoming = count(ak_site_auto_events($pdo, $org_id, 12));
    $dis = $readonly ? ' disabled' : '';
    $img_select = static function (string $name, $current) use ($images, $e, $dis): string {
        $h = '<select class="in" name="' . $e($name) . '"' . $dis . '><option value="">Aucune image</option>';
        foreach ($images as $id => $im) {
            $lbl = 'Image n° ' . $id . (trim((string)$im['alt']) !== '' ? ' — ' . mb_substr((string)$im['alt'], 0, 40) : '');
            $h .= '<option value="' . (int)$id . '"' . ((int)$current === (int)$id ? ' selected' : '') . '>' . $e($lbl) . '</option>';
        }
        return $h . '</select>';
    };
    $pill_class = $status === 'online' ? 'on' : ($status === 'offline' ? 'off' : 'draft');
?>
  <div class="ms-top">
    <div>
      <h1>🌐 Site internet</h1>
      <p class="ms-sub">
        <span class="ms-pill <?= $pill_class ?>"><?= $e(ak_site_status_label($site)) ?></span>
        <?php if ($billing_label !== ''): ?><span class="ms-pill"><?= $e($billing_label) ?></span><?php endif; ?>
      </p>
    </div>
    <div class="ms-actions">
      <a class="btn btn-ghost" href="<?= $e(ak_site_preview_url($site)) ?>" target="_blank" rel="noopener">Aperçu du brouillon</a>
      <?php if ($is_public): ?><a class="btn btn-ghost" href="<?= $e($public_url) ?>" target="_blank" rel="noopener">Voir mon site</a><?php endif; ?>
      <?php if ($is_admin): ?><a class="btn btn-ghost" href="/mon-asso-plan#site-internet">Gérer l’abonnement de l’option</a><?php endif; ?>
    </div>
  </div>

  <?php if ($readonly): ?>
    <div class="ms-warn"><?= $e(function_exists('akc_readonly_message') ? akc_readonly_message() : 'Votre espace est en accès limité.') ?> Le site reste consultable, mais il ne peut plus être modifié.</div>
  <?php endif; ?>

  <div class="ms-panel">
    <h2>Publication</h2>
    <?php if ($status === 'draft'): ?>
      <p class="ms-help" style="margin:0">Votre site sera mis en ligne par l’équipe Assokit. Préparez votre contenu ci-dessous et consultez l’aperçu à tout moment : rien n’est visible du public avant la mise en ligne.</p>
    <?php elseif ($status === 'online'): ?>
      <p class="ms-help">Votre site est en ligne à l’adresse <a href="<?= $e($public_url) ?>" target="_blank" rel="noopener"><?= $e(preg_replace('#^https://#', '', $public_url)) ?></a>. Vos modifications restent dans le brouillon jusqu’à ce que vous les publiiez.</p>
      <?php if (!empty($site['published_at'])): ?><p class="ms-small">Dernière publication : <?= $e(date('d/m/Y à H:i', strtotime((string)$site['published_at']))) ?>.</p><?php endif; ?>
      <form method="post" action="/mon-asso-site" style="margin:0">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="publish">
        <button type="submit" class="btn btn-primary"<?= ($readonly || $missing) ? ' disabled' : '' ?>>Publier les modifications</button>
        <?php if ($missing): ?><span class="ms-small">&nbsp;Complétez d’abord vos informations légales.</span><?php endif; ?>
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
      <p style="margin:8px 0 0"><a href="/parametres?tab=organisation">Ouvrir les paramètres de la structure</a></p>
    </div>
  <?php endif; ?>

  <div class="ms-panel" id="adresse">
    <h2>Adresse du site</h2>
    <?php if (empty($site['first_online_at'])): ?>
      <p class="ms-help">Votre site sera publié à l’adresse <strong><?= $e(preg_replace('#^https://#', '', rtrim(AK_SITE_BASE_URL, '/'))) ?>/site/<?= $e($site['slug']) ?></strong>. Vous pouvez la changer jusqu’à la mise en ligne : lettres minuscules sans accent, chiffres et tirets.</p>
      <form method="post" action="/mon-asso-site" class="ms-row" style="align-items:end">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="slug">
        <div><label class="f" for="ms-slug">Adresse</label><input class="in" id="ms-slug" name="slug" value="<?= $e($site['slug']) ?>" maxlength="40" pattern="[a-z0-9][a-z0-9\-]{1,38}[a-z0-9]" required<?= $dis ?>></div>
        <div><button type="submit" class="btn btn-ghost" style="margin-bottom:12px"<?= $dis ?>>Changer l’adresse</button></div>
      </form>
    <?php else: ?>
      <p class="ms-help" style="margin:0">Adresse : <strong><?= $e(preg_replace('#^https://#', '', $public_url)) ?></strong>. Elle ne peut plus être modifiée depuis cette page : écrivez-nous si vous devez la changer.</p>
    <?php endif; ?>
  </div>

  <form method="post" action="/mon-asso-site" id="contenu-site">
    <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="save">
    <fieldset style="border:0;padding:0;margin:0;min-width:0"<?= $dis ?>>

    <div class="ms-panel">
      <h2>Bandeau d’accueil</h2>
      <p class="ms-help">Le haut de votre site : un titre, une phrase d’accroche, une image et un bouton.</p>
      <label class="f" for="ms-h-title">Titre</label>
      <input class="in" id="ms-h-title" name="hero[title]" maxlength="120" value="<?= $e($hero['title']) ?>" placeholder="<?= $e($org['name'] ?? '') ?>">
      <label class="f" for="ms-h-sub">Phrase d’accroche</label>
      <textarea class="in" id="ms-h-sub" name="hero[subtitle]" maxlength="300" style="min-height:70px"><?= $e($hero['subtitle']) ?></textarea>
      <div class="ms-row">
        <div><label class="f">Image du bandeau</label><?= $img_select('hero[image_id]', $hero['image_id']) ?></div>
        <div><label class="f" for="ms-h-cta">Bouton</label>
          <select class="in" id="ms-h-cta" name="hero[cta]">
            <?php foreach (['none' => 'Aucun bouton', 'contact' => 'Nous contacter (section Contact)', 'adhesion' => 'Adhérer (section Adhésion)', 'don' => 'Faire un don (section Don)'] as $k => $l): ?>
              <option value="<?= $e($k) ?>"<?= $hero['cta'] === $k ? ' selected' : '' ?>><?= $e($l) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
    </div>

    <div class="ms-panel">
      <h2>Sections</h2>
      <p class="ms-help">Elles s’affichent dans cet ordre. Une section vide n’apparaît pas sur le site. 12 sections au plus.</p>
      <?php foreach ($sections as $i => $s): $t = (string)$s['type']; $p = 'sec[' . $i . ']'; ?>
      <div class="ms-sec" id="sec-<?= $i ?>">
        <div class="ms-sec-head">
          <strong><?= $e(($i + 1) . '. ' . ($types[$t] ?? $t)) ?></strong>
          <div class="ms-sec-tools">
            <?php if ($i > 0): ?><button class="btn btn-ghost ms-btn-s" type="submit" name="op" value="up:<?= $i ?>" formnovalidate>↑ Monter</button><?php endif; ?>
            <?php if ($i < count($sections) - 1): ?><button class="btn btn-ghost ms-btn-s" type="submit" name="op" value="down:<?= $i ?>" formnovalidate>↓ Descendre</button><?php endif; ?>
            <button class="btn btn-ghost ms-btn-s" type="submit" name="op" value="del:<?= $i ?>" formnovalidate>Supprimer</button>
          </div>
        </div>
        <input type="hidden" name="<?= $p ?>[type]" value="<?= $e($t) ?>">
        <label class="f">Titre de la section</label>
        <input class="in" name="<?= $p ?>[title]" maxlength="120" value="<?= $e($s['title'] ?? '') ?>" placeholder="<?= $e(ak_site_default_section_title($t)) ?>">
        <?php if ($t === 'presentation'): ?>
          <label class="f">Texte</label>
          <textarea class="in" name="<?= $p ?>[text]" maxlength="5000" style="min-height:160px"><?= $e($s['text'] ?? '') ?></textarea>
        <?php elseif ($t === 'activites'): $items = $s['items'] ?? []; $rows = min(12, count($items) + 2); ?>
          <p class="ms-small">Videz les champs d’une activité pour la retirer. 12 activités au plus.</p>
          <?php for ($j = 0; $j < $rows; $j++): $it = $items[$j] ?? ['title' => '', 'text' => '', 'image_id' => null]; ?>
          <div class="ms-item">
            <div class="ms-row">
              <div><label class="f">Activité <?= $j + 1 ?></label><input class="in" name="<?= $p ?>[items][<?= $j ?>][title]" maxlength="120" value="<?= $e($it['title']) ?>"></div>
              <div><label class="f">Image</label><?= $img_select($p . '[items][' . $j . '][image_id]', $it['image_id']) ?></div>
            </div>
            <textarea class="in" name="<?= $p ?>[items][<?= $j ?>][text]" maxlength="1500" style="min-height:70px" placeholder="Description"><?= $e($it['text']) ?></textarea>
          </div>
          <?php endfor; ?>
        <?php elseif ($t === 'horaires'): $items = $s['items'] ?? []; $rows = min(20, count($items) + 2); ?>
          <p class="ms-small">Une ligne par créneau. Videz une ligne pour la retirer.</p>
          <?php for ($j = 0; $j < $rows; $j++): $it = $items[$j] ?? ['label' => '', 'jours' => '', 'heures' => '', 'lieu' => '']; ?>
          <div class="ms-row ms-item">
            <div><label class="f">Activité</label><input class="in" name="<?= $p ?>[items][<?= $j ?>][label]" maxlength="120" value="<?= $e($it['label']) ?>"></div>
            <div><label class="f">Jours</label><input class="in" name="<?= $p ?>[items][<?= $j ?>][jours]" maxlength="120" value="<?= $e($it['jours']) ?>" placeholder="Mardi et jeudi"></div>
            <div><label class="f">Heures</label><input class="in" name="<?= $p ?>[items][<?= $j ?>][heures]" maxlength="120" value="<?= $e($it['heures']) ?>" placeholder="18 h – 20 h"></div>
            <div><label class="f">Lieu</label><input class="in" name="<?= $p ?>[items][<?= $j ?>][lieu]" maxlength="200" value="<?= $e($it['lieu']) ?>"></div>
          </div>
          <?php endfor; ?>
        <?php elseif ($t === 'lieux'): $items = $s['items'] ?? []; $rows = min(10, count($items) + 1); ?>
          <?php for ($j = 0; $j < $rows; $j++): $it = $items[$j] ?? ['nom' => '', 'adresse' => '']; ?>
          <div class="ms-row ms-item">
            <div><label class="f">Nom du lieu</label><input class="in" name="<?= $p ?>[items][<?= $j ?>][nom]" maxlength="120" value="<?= $e($it['nom']) ?>"></div>
            <div><label class="f">Adresse</label><input class="in" name="<?= $p ?>[items][<?= $j ?>][adresse]" maxlength="300" value="<?= $e($it['adresse']) ?>"></div>
          </div>
          <?php endfor; ?>
        <?php elseif ($t === 'evenements'): ?>
          <input type="hidden" name="<?= $p ?>[enabled]" value="0">
          <label class="ms-check"><input type="checkbox" name="<?= $p ?>[enabled]" value="1"<?= !empty($s['enabled']) ? ' checked' : '' ?>> Afficher mes prochains événements publics</label>
          <div class="ms-row"><div><label class="f">Nombre maximum</label><input class="in" type="number" min="1" max="12" name="<?= $p ?>[limit]" value="<?= (int)($s['limit'] ?? 6) ?>"></div></div>
          <p class="ms-small" style="margin:0">Les événements publiés comme publics apparaissent d’eux-mêmes (<?= $upcoming ?> à venir en ce moment).</p>
        <?php elseif ($t === 'projets'): $sel = array_flip(array_map('intval', $s['project_ids'] ?? [])); ?>
          <input type="hidden" name="<?= $p ?>[enabled]" value="0">
          <label class="ms-check"><input type="checkbox" name="<?= $p ?>[enabled]" value="1"<?= !empty($s['enabled']) ? ' checked' : '' ?>> Afficher les projets choisis</label>
          <?php if (!$projects): ?>
            <p class="ms-small" style="margin:0">Aucun projet n’a encore de page publique. Créez un lien de partage depuis la fiche d’un projet pour pouvoir l’afficher ici.</p>
          <?php else: ?>
            <p class="ms-small">Projets qui ont un lien de partage public (12 au plus) :</p>
            <?php foreach ($projects as $pid => $pr): ?>
              <label class="ms-check"><input type="checkbox" name="<?= $p ?>[project_ids][]" value="<?= (int)$pid ?>"<?= isset($sel[$pid]) ? ' checked' : '' ?>> <?= $e($pr['name']) ?></label>
            <?php endforeach; ?>
          <?php endif; ?>
        <?php elseif ($t === 'adhesion' || $t === 'don'): $camps = $t === 'don' ? $camps_don : $camps_adh; $cur = (int)($s['campaign_id'] ?? 0); ?>
          <input type="hidden" name="<?= $p ?>[enabled]" value="0">
          <label class="ms-check"><input type="checkbox" name="<?= $p ?>[enabled]" value="1"<?= !empty($s['enabled']) ? ' checked' : '' ?>> Afficher le lien <?= $t === 'don' ? 'de don' : 'd’adhésion' ?> en ligne</label>
          <?php if (!$camps): ?>
            <p class="ms-small" style="margin:0">Aucune campagne <?= $t === 'don' ? 'de dons' : 'd’adhésion' ?> : créez-la dans Cotisations pour l’afficher ici.</p>
          <?php else: ?>
            <label class="f">Campagne</label>
            <select class="in" name="<?= $p ?>[campaign_id]">
              <option value="0">Choisir une campagne</option>
              <?php foreach ($camps as $cid => $c): ?><option value="<?= (int)$cid ?>"<?= $cur === (int)$cid ? ' selected' : '' ?>><?= $e($c['name']) ?></option><?php endforeach; ?>
            </select>
            <?php if ($cur > 0 && !ak_site_auto_campaign($pdo, $org_id, $cur, $t === 'don')): ?>
              <p class="ms-small" style="margin:0">Cette campagne n’apparaîtra sur le site que lorsqu’elle sera ouverte et que son lien public aura été créé.</p>
            <?php endif; ?>
          <?php endif; ?>
        <?php elseif ($t === 'contact'): ?>
          <div class="ms-row">
            <div><label class="f">E-mail</label><input class="in" type="email" name="<?= $p ?>[email]" maxlength="191" value="<?= $e($s['email'] ?? '') ?>"></div>
            <div><label class="f">Téléphone</label><input class="in" name="<?= $p ?>[phone]" maxlength="30" value="<?= $e($s['phone'] ?? '') ?>"></div>
          </div>
          <label class="f">Adresse</label>
          <textarea class="in" name="<?= $p ?>[adresse]" maxlength="300" style="min-height:60px"><?= $e($s['adresse'] ?? '') ?></textarea>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>

      <?php if (count($sections) < 12): ?>
      <div class="ms-row" id="ajout-section" style="align-items:end;scroll-margin-top:80px">
        <div><label class="f" for="ms-new">Ajouter une section</label>
          <select class="in" id="ms-new" name="new_type">
            <?php foreach ($types as $k => $l): ?><option value="<?= $e($k) ?>"><?= $e($l) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div><button class="btn btn-ghost" type="submit" name="op" value="add" style="margin-bottom:12px" formnovalidate>+ Ajouter</button></div>
      </div>
      <?php endif; ?>
    </div>

    <div class="ms-panel">
      <h2>Réseaux sociaux</h2>
      <p class="ms-help">Adresses complètes commençant par https://. Laissez vide ce que vous n’utilisez pas.</p>
      <div class="ms-row">
        <?php foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'x' => 'X (Twitter)', 'site_web' => 'Autre site'] as $k => $l): ?>
          <div><label class="f"><?= $e($l) ?></label><input class="in" type="url" name="reseaux[<?= $e($k) ?>]" maxlength="300" placeholder="https://" value="<?= $e($reseaux[$k] ?? '') ?>"></div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="ms-panel">
      <h2>Informations légales</h2>
      <p class="ms-help">Elles complètent les mentions légales générées à partir des informations de votre structure (nom, adresse, RNA ou SIREN : <a href="/parametres?tab=organisation">Paramètres › Organisation</a>).</p>
      <div class="ms-row">
        <div><label class="f">Directeur ou directrice de la publication</label><input class="in" name="legal[directeur_publication]" maxlength="120" value="<?= $e($legal['directeur_publication'] ?? '') ?>" placeholder="Prénom Nom, présidente"></div>
        <div><label class="f">E-mail de contact</label><input class="in" type="email" name="legal[email_contact]" maxlength="191" value="<?= $e($legal['email_contact'] ?? '') ?>"></div>
      </div>
    </div>

    <div class="ms-panel">
      <h2>Apparence</h2>
      <div class="ms-colors">
        <div><label class="f" for="ms-c1">Couleur principale</label><input type="color" id="ms-c1" name="color_primary" value="<?= $e(strtolower($colors['primary'])) ?>"></div>
        <div><label class="f" for="ms-c2">Couleur d’accent</label><input type="color" id="ms-c2" name="color_secondary" value="<?= $e(strtolower($colors['secondary'])) ?>"></div>
        <label class="ms-check" style="margin:0 0 8px"><input type="checkbox" name="seo_indexable" value="1"<?= !empty($site['seo_indexable']) ? ' checked' : '' ?>> Visible dans les moteurs de recherche</label>
      </div>
      <p class="ms-small" style="margin:10px 0 0">La couleur du texte posé sur ces couleurs est choisie automatiquement pour rester lisible.</p>
    </div>

    <div class="ms-sticky">
      <button type="submit" class="btn btn-primary">Enregistrer le brouillon</button>
      <a class="btn btn-ghost" href="<?= $e(ak_site_preview_url($site)) ?>" target="_blank" rel="noopener">Aperçu</a>
    </div>
    </fieldset>
  </form>

  <div class="ms-panel" id="images">
    <h2>Images</h2>
    <p class="ms-help">JPEG, PNG ou WebP, 5 Mo au plus par image, 40 images au plus. Elles sont redimensionnées et leurs métadonnées (lieu de prise de vue…) sont retirées. N’envoyez que des images que vous avez le droit de diffuser.</p>
    <?php if (!$readonly): ?>
    <form method="post" action="/mon-asso-site-image" enctype="multipart/form-data" class="ms-row" style="align-items:end">
      <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
      <input type="hidden" name="MAX_FILE_SIZE" value="5242880">
      <div><label class="f" for="ms-file">Image</label><input class="in" id="ms-file" type="file" name="image" accept="image/jpeg,image/png,image/webp" required></div>
      <div><label class="f" for="ms-usage">Usage</label>
        <select class="in" id="ms-usage" name="usage"><option value="other">Activité ou illustration</option><option value="hero">Image du bandeau (grand format)</option></select></div>
      <div><label class="f" for="ms-alt">Description (pour l’accessibilité)</label><input class="in" id="ms-alt" name="alt" maxlength="200" placeholder="Ex. : atelier de couture du samedi"></div>
      <div><button type="submit" class="btn btn-ghost" style="margin-bottom:12px">Envoyer l’image</button></div>
    </form>
    <?php endif; ?>
    <?php if (!$images): ?>
      <p class="ms-small" style="margin:0">Aucune image pour l’instant.</p>
    <?php else: ?>
      <div class="ms-imgs">
        <?php foreach ($images as $id => $im): ?>
        <div class="ms-img">
          <img src="<?= $e($im['path']) ?>" alt="<?= $e($im['alt'] ?? '') ?>" loading="lazy">
          <div>
            <strong>Image n° <?= (int)$id ?></strong><br>
            <span class="ms-small"><?= (int)$im['width'] ?> × <?= (int)$im['height'] ?> px</span>
            <?php if (!$readonly): ?>
            <form method="post" action="/mon-asso-site" style="margin:6px 0 0">
              <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
              <input type="hidden" name="action" value="delete_image">
              <input type="hidden" name="image_id" value="<?= (int)$id ?>">
              <button type="submit" class="btn btn-ghost ms-btn-s">Supprimer</button>
            </form>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>
</div>
</main>
<?php render_foot(); ?>
