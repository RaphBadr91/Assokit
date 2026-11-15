<?php
/**
 * _site-template.php — Gabarit HTML du site public d'une association (inclus par site.php uniquement ;
 * refusé au web par .htaccess, règle « _….php »).
 * ------------------------------------------------------------------------------------------------
 * Reçoit de site.php : $pdo, $site, $org, $org_id, $content (assaini), $page ('home'|'mentions'),
 * $is_preview, $canonical, $mentions_canonical, $home_href, $mentions_href, $in_app, $robots.
 * Texte brut partout : tout passe par htmlspecialchars (et nl2br pour les textes longs). Aucun script
 * exécutable : seul le bloc de données JSON-LD (type application/ld+json, non exécuté) est émis.
 * ------------------------------------------------------------------------------------------------
 */
if (!isset($site, $content, $pdo) || basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === '_site-template.php') {
    http_response_code(404);
    exit;
}

$e  = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$nl = static fn($s): string => nl2br(htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);

$org_name = trim((string)($org['name'] ?? '')) !== '' ? trim((string)$org['name']) : 'Notre association';
$colors   = ak_site_colors($site, $org);
$images   = ak_site_images_map($pdo, $org_id);
$hero     = is_array($content['hero'] ?? null) ? $content['hero'] : [];
$sections = is_array($content['sections'] ?? null) ? $content['sections'] : [];
$reseaux  = is_array($content['reseaux'] ?? null) ? $content['reseaux'] : [];
$legal    = is_array($content['legal'] ?? null) ? $content['legal'] : [];
$base_abs = rtrim($canon_host !== aksite_base_host() && $canon_host !== '' ? 'https://' . $canon_host : AK_SITE_BASE_URL, '/');

$img_tag = static function (?int $id, string $class, string $fallback_alt, bool $lazy = true) use ($images, $e): string {
    if (!$id || !isset($images[$id])) return '';
    $im = $images[$id];
    $alt = trim((string)($im['alt'] ?? '')) !== '' ? (string)$im['alt'] : $fallback_alt;
    return '<img class="' . $e($class) . '" src="' . $e($im['path']) . '" alt="' . $e($alt) . '"'
         . ((int)$im['width'] > 0 ? ' width="' . (int)$im['width'] . '" height="' . (int)$im['height'] . '"' : '')
         . ($lazy ? ' loading="lazy"' : '') . ' decoding="async">';
};
$date_fr = static function (?string $d, bool $with_time = true): string {
    $ts = $d ? strtotime($d) : false;
    if (!$ts) return '';
    $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    $s = $jours[(int)date('w', $ts)] . ' ' . (int)date('j', $ts) . ' ' . $mois[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts);
    if ($with_time && date('H:i', $ts) !== '00:00') $s .= ' à ' . date('G', $ts) . ' h ' . date('i', $ts);
    return $s;
};


// Préparation des sections (données automatiques en lecture seule) ; une section vide n'est pas affichée.
$blocks = [];
$cta_targets = ['adhesion' => '', 'don' => '', 'contact' => ''];
foreach ($sections as $i => $s) {
    $type = (string)($s['type'] ?? '');
    $title = trim((string)($s['title'] ?? '')) !== '' ? (string)$s['title'] : ak_site_default_section_title($type);
    $b = ['type' => $type, 'title' => $title, 'id' => 's-' . $type . '-' . ($i + 1), 's' => $s];
    switch ($type) {
        case 'presentation':
            if (trim((string)($s['text'] ?? '')) === '') continue 2;
            break;
        case 'activites': case 'horaires': case 'lieux':
            if (empty($s['items'])) continue 2;
            break;
        case 'evenements':
            if (empty($s['enabled'])) continue 2;
            $b['events'] = ak_site_auto_events($pdo, $org_id, (int)($s['limit'] ?? 6));
            if (!$b['events']) continue 2;
            break;
        case 'projets':
            if (empty($s['enabled'])) continue 2;
            $b['projects'] = ak_site_auto_projects($pdo, $org_id, (array)($s['project_ids'] ?? []));
            if (!$b['projects']) continue 2;
            break;
        case 'adhesion': case 'don':
            if (empty($s['enabled'])) continue 2;
            $b['campaign'] = ak_site_auto_campaign($pdo, $org_id, isset($s['campaign_id']) ? (int)$s['campaign_id'] : null, $type === 'don');
            if (!$b['campaign']) continue 2;
            if ($cta_targets[$type] === '') $cta_targets[$type] = $b['campaign']['url'];
            break;
        case 'contact':
            if (trim((string)($s['email'] ?? '') . ($s['phone'] ?? '') . ($s['adresse'] ?? '')) === '') continue 2;
            if ($cta_targets['contact'] === '') $cta_targets['contact'] = '#' . $b['id'];
            break;
        default:
            continue 2;
    }
    $blocks[] = $b;
}

// Bouton du bandeau
$cta = (string)($hero['cta'] ?? 'none');
$cta_labels = ['adhesion' => 'Adhérer', 'don' => 'Faire un don', 'contact' => 'Nous contacter'];
$cta_href = ($cta !== 'none' && isset($cta_targets[$cta])) ? $cta_targets[$cta] : '';

// Tête : titre, description, image de partage
$hero_title = trim((string)($hero['title'] ?? '')) !== '' ? (string)$hero['title'] : $org_name;
$desc_src = trim((string)($hero['subtitle'] ?? ''));
if ($desc_src === '') {
    foreach ($blocks as $b) if ($b['type'] === 'presentation') { $desc_src = (string)$b['s']['text']; break; }
}
if ($desc_src === '') $desc_src = 'Site de ' . $org_name . '.';
$desc = preg_replace('/\s+/u', ' ', $desc_src);
if (mb_strlen($desc, 'UTF-8') > 160) $desc = rtrim(mb_substr($desc, 0, 157, 'UTF-8')) . '…';
$page_title = $page === 'mentions' ? 'Mentions légales · ' . $org_name : ($hero_title !== $org_name ? $hero_title . ' · ' . $org_name : $org_name);
$hero_img_id = isset($hero['image_id']) ? (int)$hero['image_id'] : 0;
$og_image = ($hero_img_id && isset($images[$hero_img_id])) ? $base_abs . $images[$hero_img_id]['path'] : '';

// Logo de l'association (fichier servi directement, jamais un SVG)
$logo = '';
$lp = (string)($org['logo_path'] ?? '');
if (preg_match('#^/uploads/asso-logos/[A-Za-z0-9._-]+\.(png|jpe?g|webp)$#i', $lp) && is_file(__DIR__ . $lp)) $logo = $lp;

// Contact principal (JSON-LD, pied de page)
$contact = null;
foreach ($sections as $s) if (($s['type'] ?? '') === 'contact') { $contact = $s; break; }

// JSON-LD : NGO pour une association (ou type absent), Organization sinon
$ld = ['@context' => 'https://schema.org', '@type' => in_array((string)($org['org_type'] ?? ''), ['', 'asso'], true) ? 'NGO' : 'Organization',
       'name' => $org_name, 'url' => $canonical];
if ($desc_src !== '') $ld['description'] = $desc;
if ($logo !== '') $ld['logo'] = $base_abs . $logo;
if ($contact && ($contact['email'] ?? '') !== '') $ld['email'] = (string)$contact['email'];
if ($contact && ($contact['phone'] ?? '') !== '') $ld['telephone'] = (string)$contact['phone'];
$street = trim((string)($org['billing_address_street'] ?? ''));
$city = trim((string)($org['billing_address_city'] ?? ''));
if ($street !== '' && $city !== '') {
    $ld['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $street, 'postalCode' => trim((string)($org['billing_address_zip'] ?? '')),
                      'addressLocality' => $city, 'addressCountry' => trim((string)($org['billing_address_country'] ?? '')) ?: 'FR'];
}
if ($reseaux) $ld['sameAs'] = array_values($reseaux);
$ld_json = json_encode($ld, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$social_labels = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube',
                  'tiktok' => 'TikTok', 'x' => 'X (Twitter)', 'site_web' => 'Autre site'];
$nav = [];
if ($page === 'home') foreach ($blocks as $b) $nav[] = [$b['id'], $b['title']];
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($page_title) ?></title>
<meta name="description" content="<?= $e($page === 'mentions' ? 'Mentions légales du site de ' . $org_name . '.' : $desc) ?>">
<?php if ($robots !== ''): ?><meta name="robots" content="<?= $e($robots) ?>">
<?php endif; ?>
<link rel="canonical" href="<?= $e($page === 'mentions' ? $mentions_canonical : $canonical) ?>">
<meta property="og:type" content="website">
<meta property="og:locale" content="fr_FR">
<meta property="og:site_name" content="<?= $e($org_name) ?>">
<meta property="og:title" content="<?= $e($page === 'mentions' ? 'Mentions légales · ' . $org_name : $hero_title) ?>">
<meta property="og:description" content="<?= $e($desc) ?>">
<meta property="og:url" content="<?= $e($page === 'mentions' ? $mentions_canonical : $canonical) ?>">
<?php if ($og_image !== ''): ?><meta property="og:image" content="<?= $e($og_image) ?>">
<?php endif; ?>
<link rel="stylesheet" href="/assets/site.css?v=1">
<style>:root{--s-primary:<?= $colors['primary'] ?>;--s-on-primary:<?= $colors['on_primary'] ?>;--s-secondary:<?= $colors['secondary'] ?>;--s-on-secondary:<?= $colors['on_secondary'] ?>}</style>
<?php if ($page === 'home'): ?>
<script type="application/ld+json"><?= $ld_json ?></script>
<?php endif; ?>
</head>
<body class="s-body<?= $is_preview ? ' s-is-preview' : '' ?>">
<?php if ($is_preview): ?>
<div class="s-preview" role="status">Aperçu — non publié. Seuls les responsables de la structure voient cette version.</div>
<?php endif; ?>
<a class="s-skip" href="#contenu">Aller au contenu</a>

<header class="s-header">
  <div class="s-wrap s-header-in">
    <a class="s-brand" href="<?= $e($home_href) ?>">
      <?php if ($logo !== ''): ?><img class="s-logo" src="<?= $e($logo) ?>" alt="" width="40" height="40"><?php endif; ?>
      <span><?= $e($org_name) ?></span>
    </a>
    <?php if ($nav): ?>
    <nav class="s-nav-desk" aria-label="Sections du site">
      <ul><?php foreach ($nav as [$id, $label]): ?><li><a href="#<?= $e($id) ?>"><?= $e($label) ?></a></li><?php endforeach; ?></ul>
    </nav>
    <details class="s-nav-mob">
      <summary>Menu</summary>
      <nav aria-label="Sections du site (mobile)">
        <ul><?php foreach ($nav as [$id, $label]): ?><li><a href="#<?= $e($id) ?>"><?= $e($label) ?></a></li><?php endforeach; ?></ul>
      </nav>
    </details>
    <?php endif; ?>
  </div>
</header>

<main id="contenu">
<?php if ($page === 'mentions'): ?>
<?php
    // Mentions légales générées à partir des informations de l'association.
    $L = [];
    if (!function_exists('pub_legal_identity') && is_file(__DIR__ . '/includes-public.php')) require_once __DIR__ . '/includes-public.php';
    if (function_exists('pub_legal_identity')) { try { $L = pub_legal_identity(); } catch (Throwable $ex) { $L = []; } }
    $addr_lines = array_filter([
        $street,
        trim((string)($org['billing_address_complement'] ?? '')),
        trim(trim((string)($org['billing_address_zip'] ?? '')) . ' ' . $city),
    ]);
    $legal_name = trim((string)($org['legal_name'] ?? '')) !== '' ? (string)$org['legal_name'] : $org_name;
    $legal_mail = (string)($legal['email_contact'] ?? '');
?>
  <section class="s-section s-legal">
    <div class="s-wrap s-narrow">
      <h1>Mentions légales</h1>

      <h2>Éditeur du site</h2>
      <p><strong><?= $e($legal_name) ?></strong><?php if (trim((string)($org['legal_form'] ?? '')) !== ''): ?>, <?= $e($org['legal_form']) ?><?php endif; ?></p>
      <?php if ($addr_lines): ?><p><?= implode('<br>', array_map($e, $addr_lines)) ?></p><?php endif; ?>
      <ul>
        <?php if (trim((string)($org['rna_number'] ?? '')) !== ''): ?><li>Numéro RNA : <?= $e($org['rna_number']) ?></li><?php endif; ?>
        <?php if (trim((string)($org['siret'] ?? '')) !== ''): ?><li>SIRET : <?= $e($org['siret']) ?></li>
        <?php elseif (trim((string)($org['siren'] ?? '')) !== ''): ?><li>SIREN : <?= $e($org['siren']) ?></li><?php endif; ?>
        <?php if ($legal_mail !== ''): ?><li>Contact : <a href="mailto:<?= $e($legal_mail) ?>"><?= $e($legal_mail) ?></a></li><?php endif; ?>
      </ul>

      <h2>Directeur de la publication</h2>
      <p><?= trim((string)($legal['directeur_publication'] ?? '')) !== '' ? $e($legal['directeur_publication']) : 'Le représentant légal de ' . $e($legal_name) . '.' ?></p>

      <h2>Prestataire technique</h2>
      <p>Ce site est réalisé et mis à jour au moyen du service Assokit<?php if (!empty($L['name'])): ?>, édité par <?= $e($L['name']) ?><?= !empty($L['form']) ? ', ' . $e($L['form']) : '' ?><?php endif; ?>.
      <?php if (!empty($L['address'])): ?><br><?= $e($L['address']) ?><?php endif; ?>
      <?php if (!empty($L['siren'])): ?><br>SIREN : <?= $e($L['siren']) ?><?= !empty($L['rcs']) ? ' · ' . $e($L['rcs']) : '' ?><?php endif; ?>
      <?php if (!empty($L['email'])): ?><br>Contact : <?= $e($L['email']) ?><?php endif; ?></p>

      <h2>Hébergement</h2>
      <p>O2Switch<br>Chemin des Pardiaux, 63000 Clermont-Ferrand, France<br>Téléphone : 04 44 44 60 40</p>

      <h2>Données personnelles</h2>
      <p>Ce site ne contient aucun formulaire, aucun outil de mesure d’audience ni aucune publicité. En dehors des journaux techniques tenus par l’hébergeur pour la sécurité du service, il ne collecte aucune donnée personnelle sur ses visiteurs. Les liens vers les pages d’événement, d’adhésion ou de don ouvrent des pages qui précisent leurs propres conditions.</p>
      <?php if ($legal_mail !== ''): ?><p>Pour toute question sur les données que <?= $e($legal_name) ?> détient à votre sujet, ou pour exercer vos droits, écrivez à <a href="mailto:<?= $e($legal_mail) ?>"><?= $e($legal_mail) ?></a>.</p><?php endif; ?>

      <h2>Contenu</h2>
      <p>Les textes et les images publiés sur ce site sont sous la responsabilité de <?= $e($legal_name) ?>.</p>

      <p class="s-back"><a href="<?= $e($home_href) ?>">← Retour à l’accueil du site</a></p>
    </div>
  </section>
<?php else: ?>
  <section class="s-hero<?= $hero_img_id && isset($images[$hero_img_id]) ? ' s-hero--img' : '' ?>">
    <?= $img_tag($hero_img_id ?: null, 's-hero-img', '', false) ?>
    <div class="s-wrap s-hero-in">
      <h1><?= $e($hero_title) ?></h1>
      <?php if (trim((string)($hero['subtitle'] ?? '')) !== ''): ?><p class="s-hero-sub"><?= $nl($hero['subtitle']) ?></p><?php endif; ?>
      <?php if ($cta_href !== ''): ?><p><a class="s-btn s-btn--hero" href="<?= $e($cta_href) ?>"><?= $e($cta_labels[$cta] ?? '') ?></a></p><?php endif; ?>
    </div>
  </section>

<?php foreach ($blocks as $n => $b): $s = $b['s']; ?>
  <section class="s-section s-section--<?= $e($b['type']) ?><?= $n % 2 ? ' s-alt' : '' ?>" id="<?= $e($b['id']) ?>">
    <div class="s-wrap">
      <h2><?= $e($b['title']) ?></h2>
<?php switch ($b['type']):
      case 'presentation': ?>
      <div class="s-text"><p><?= $nl($s['text']) ?></p></div>
<?php break; case 'activites': ?>
      <div class="s-grid">
        <?php foreach ($s['items'] as $it): ?>
        <article class="s-card">
          <?= $img_tag(isset($it['image_id']) ? (int)$it['image_id'] : null, 's-card-img', (string)($it['title'] ?? '')) ?>
          <div class="s-card-body">
            <?php if (($it['title'] ?? '') !== ''): ?><h3><?= $e($it['title']) ?></h3><?php endif; ?>
            <?php if (($it['text'] ?? '') !== ''): ?><p><?= $nl($it['text']) ?></p><?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
<?php break; case 'horaires': ?>
      <div class="s-table-wrap">
        <table class="s-table">
          <thead><tr><th scope="col">Activité</th><th scope="col">Jours</th><th scope="col">Heures</th><th scope="col">Lieu</th></tr></thead>
          <tbody>
          <?php foreach ($s['items'] as $it): ?>
            <tr><td data-l="Activité"><?= $e($it['label']) ?></td><td data-l="Jours"><?= $e($it['jours']) ?></td><td data-l="Heures"><?= $e($it['heures']) ?></td><td data-l="Lieu"><?= $e($it['lieu']) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
<?php break; case 'lieux': ?>
      <ul class="s-places">
        <?php foreach ($s['items'] as $it): ?>
        <li>
          <?php if ($it['nom'] !== ''): ?><strong><?= $e($it['nom']) ?></strong><?php endif; ?>
          <?php if ($it['adresse'] !== ''): ?><span><?= $nl($it['adresse']) ?></span>
          <a class="s-link" href="https://www.openstreetmap.org/search?query=<?= $e(rawurlencode(preg_replace('/\s+/u', ' ', (string)$it['adresse']))) ?>" rel="noopener noreferrer">Voir sur la carte</a><?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
<?php break; case 'evenements': ?>
      <ul class="s-events">
        <?php foreach ($b['events'] as $ev): ?>
        <li>
          <p class="s-event-date"><?= $e($date_fr($ev['start_date'])) ?></p>
          <h3><a href="<?= $e($ev['url']) ?>"><?= $e($ev['title']) ?></a></h3>
          <?php if (trim((string)($ev['location'] ?? '')) !== ''): ?><p class="s-muted"><?= $e($ev['location']) ?></p><?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
<?php break; case 'projets': ?>
      <div class="s-grid">
        <?php foreach ($b['projects'] as $p): $pd = preg_replace('/\s+/u', ' ', strip_tags((string)$p['description'])); ?>
        <article class="s-card"><div class="s-card-body">
          <h3><?= $e($p['name']) ?></h3>
          <?php if ($pd !== ''): ?><p><?= $e(mb_strlen($pd, 'UTF-8') > 220 ? rtrim(mb_substr($pd, 0, 217, 'UTF-8')) . '…' : $pd) ?></p><?php endif; ?>
          <p><a class="s-link" href="<?= $e($p['url']) ?>">Découvrir le projet</a></p>
        </div></article>
        <?php endforeach; ?>
      </div>
<?php break; case 'adhesion': case 'don': $c = $b['campaign']; ?>
      <div class="s-callout">
        <p class="s-callout-title"><?= $e($c['name']) ?></p>
        <?php if (trim($c['description']) !== ''): ?><p><?= $nl(mb_substr(trim($c['description']), 0, 600, 'UTF-8')) ?></p><?php endif; ?>
        <p><a class="s-btn" href="<?= $e($c['url']) ?>"><?= $b['type'] === 'don' ? 'Faire un don' : 'Adhérer en ligne' ?></a></p>
      </div>
<?php break; case 'contact': ?>
      <ul class="s-contact">
        <?php if (($s['email'] ?? '') !== ''): ?><li><span class="s-muted">E-mail</span><a href="mailto:<?= $e($s['email']) ?>"><?= $e($s['email']) ?></a></li><?php endif; ?>
        <?php if (($s['phone'] ?? '') !== '' && preg_replace('/[^0-9+]/', '', (string)$s['phone']) !== ''): ?><li><span class="s-muted">Téléphone</span><a href="tel:<?= $e(preg_replace('/[^0-9+]/', '', (string)$s['phone'])) ?>"><?= $e($s['phone']) ?></a></li><?php endif; ?>
        <?php if (($s['adresse'] ?? '') !== ''): ?><li><span class="s-muted">Adresse</span><span><?= $nl($s['adresse']) ?></span>
          <a class="s-link" href="https://www.openstreetmap.org/search?query=<?= $e(rawurlencode(preg_replace('/\s+/u', ' ', (string)$s['adresse']))) ?>" rel="noopener noreferrer">Voir sur la carte</a></li><?php endif; ?>
      </ul>
<?php break; endswitch; ?>
    </div>
  </section>
<?php endforeach; ?>
<?php if (!$blocks && trim((string)($hero['subtitle'] ?? '')) === ''): ?>
  <section class="s-section"><div class="s-wrap"><p class="s-muted">Ce site est en cours de rédaction.</p></div></section>
<?php endif; ?>
<?php endif; ?>
</main>

<footer class="s-footer">
  <div class="s-wrap s-footer-in">
    <div>
      <p class="s-footer-name"><?= $e($org_name) ?></p>
      <?php if ($reseaux): ?>
      <ul class="s-social" aria-label="Réseaux sociaux">
        <?php foreach ($reseaux as $k => $u): ?><li><a href="<?= $e($u) ?>" rel="noopener noreferrer"><?= $e($social_labels[$k] ?? $k) ?></a></li><?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>
    <p class="s-footer-links">
      <a href="<?= $e($mentions_href) ?>">Mentions légales</a>
      <span aria-hidden="true">·</span>
      <?php if ($in_app): ?><span>Site réalisé avec Assokit</span><?php else: ?><a href="https://assokit.fr" rel="noopener">Site réalisé avec Assokit</a><?php endif; ?>
    </p>
  </div>
</footer>
</body>
</html>
