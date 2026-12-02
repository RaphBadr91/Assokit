<?php
/**
 * site-demo.php — Démonstration publique d'un modèle de site (option « Site internet Assokit »).
 * ------------------------------------------------------------------------------------------------
 * Adresse : /site-demo.php?modele=<id> (elan | scene | lien | eveil | horizon) ; &page=mentions pour la
 * page « Mentions légales » d'exemple. Identifiant inconnu : 404.
 *
 * Contenu FICTIF d'illustration (site-templates/<id>/demo.php), signalé par un bandeau « Démonstration —
 * contenu fictif » ; jamais écrit dans un site. Aucune base, aucune session, aucun cookie (config.php n'est
 * PAS chargé) ; mêmes en-têtes de sécurité que site.php (CSP stricte, aucun JavaScript) ; noindex,
 * nofollow ; Cache-Control public, max-age=3600.
 * ------------------------------------------------------------------------------------------------
 */
require_once __DIR__ . '/site-helpers.php';
require_once __DIR__ . '/site-render.php';

$tpl = is_string($_GET['modele'] ?? null) ? (string)$_GET['modele'] : '';
$page = (($_GET['page'] ?? '') === 'mentions') ? 'mentions' : 'home';

$send = static function (int $code, string $cache): void {
    if (headers_sent()) return;
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; upgrade-insecure-requests");
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Content-Type-Options: nosniff');
    header_remove('Expires');
    header_remove('Pragma');
    header('Cache-Control: ' . $cache);
    header('X-Robots-Tag: noindex, nofollow');
};

if (!in_array($tpl, AK_SITE_TEMPLATE_IDS, true)) {
    $send(404, 'public, max-age=300');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow"><title>Modèle introuvable</title>'
       . '<link rel="stylesheet" href="/assets/site.css?v=' . (int)@filemtime(__DIR__ . '/assets/site.css') . '">'
       . '</head><body class="s-error"><main class="s-error-box"><h1>Modèle introuvable</h1>'
       . '<p>Ce modèle de site n’existe pas.</p></main></body></html>';
    exit;
}

$demo = ak_site_template_demo($tpl);
$m = ak_site_template($tpl);
$content = $demo['content'];
if (!$content) {
    // Démonstration absente : contenu d'exemple du modèle (textes neutres), au pire le squelette par défaut.
    $sample = ak_site_template_sample($tpl);
    $content = ['v' => 2, 'design' => ['template' => $tpl, 'palette' => $m['palettes'][0]['id']],
                'hero' => ['kicker' => $sample['hero']['kicker'], 'title' => '', 'subtitle' => $sample['hero']['subtitle'], 'cta' => 'contact'],
                'sections' => $sample['sections'] ?: [['type' => 'presentation', 'text' => 'Présentez ici votre structure en quelques phrases.']]];
}
$content['v'] = 2;
$content['design'] = (is_array($content['design'] ?? null) ? $content['design'] : []);
$content['design']['template'] = $tpl;
if (!isset($content['design']['palette'])) $content['design']['palette'] = $m['palettes'][0]['id'];

// Assainissement complet (sans base) : seules les images d'illustration de la démonstration sont admises.
$content = aksite_sanitize($content, null, 0, $ignored, ['image_ids' => array_fill_keys(array_keys($demo['images']), true),
                                                          'site' => ['theme' => $tpl], 'org' => []]);

$in_app = stripos((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'AssokitApp') !== false;
$self = '/site-demo.php?modele=' . $tpl;
$site = ['id' => 0, 'org_id' => 0, 'slug' => '', 'seo_indexable' => 0];
$org = ['id' => 0, 'name' => $demo['org_name'], 'org_type' => 'asso'];

$V = ak_site_view_model(null, $site, $org, $content, [
    'page' => $page, 'is_preview' => false, 'is_demo' => true, 'in_app' => $in_app, 'template_override' => null,
    'home_href' => $self, 'mentions_href' => $self . '&page=mentions',
    'canonical' => rtrim(AK_SITE_BASE_URL, '/') . $self, 'mentions_canonical' => rtrim(AK_SITE_BASE_URL, '/') . $self . '&page=mentions',
    'base_abs' => rtrim(AK_SITE_BASE_URL, '/'), 'images' => $demo['images'], 'demo' => $demo,
]);
$R = new AkSiteRender($V);

$send(200, 'public, max-age=3600');
require __DIR__ . '/_site-template.php';
