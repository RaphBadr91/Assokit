<?php
/**
 * site.php — Page publique du site internet d'une association (option « Site internet Assokit »).
 * ------------------------------------------------------------------------------------------------
 * Adresses (réécrites par .htaccess) :
 *   /site/<adresse>                    → site.php?slug=<adresse>
 *   /site/<adresse>/mentions-legales   → site.php?slug=<adresse>&page=mentions
 *   domaine personnel actif            → site.php (résolution par le nom d'hôte exact)
 *   <adresse>.assokit.fr               → site.php?host_slug=<adresse> (seulement si AK_SITE_SUBDOMAINS_LIVE)
 *   ?apercu=1                          → brouillon, pour l'administrateur ou le coordinateur de CETTE
 *                                        association et l'équipe Assokit ; ignoré pour tout autre visiteur.
 *   ?apercu=1&modele=<id>              → brouillon rendu dans un autre modèle (essai, rien n'est enregistré) ;
 *                                        « modele » n'est lu QU'EN APERÇU AUTORISÉ et validé contre le registre.
 *
 * Ce que la page garantit :
 *   - seule la version PUBLIÉE (content_live) est montrée au public ; un brouillon ne l'est jamais ;
 *   - aucun JavaScript, aucune police externe, aucune mesure d'audience, aucun formulaire ; CSP stricte
 *     envoyée par PHP ; tous les textes sont échappés (texte brut, nl2br(htmlspecialchars(...))) ;
 *   - rendu par le modèle choisi (site-render.php : vue + AkSiteRender ; gabarits site-templates/) ;
 *   - codes de réponse : 404 (adresse inconnue, site en préparation), 503 + Retry-After (suspendu,
 *     impayé, association suspendue par l'équipe), 410 (option terminée, association fermée) ; textes au
 *     nom de l'association, sans aucun prix ni invitation à acheter Assokit ;
 *   - Cache-Control « public, max-age=300 » seulement si aucune session n'est ouverte et qu'aucun cookie
 *     n'est en attente d'envoi ; sinon « private » (un cache partagé ne doit jamais garder un cookie de
 *     session). Aperçu : « private, no-store » ;
 *   - n'utilise PAS render_public_head (qui renvoie l'appli vers /connexion et ajoute la mesure d'audience
 *     et l'identité Assokit) ; dans l'appli (agent AssokitApp), « Site réalisé avec Assokit » est un texte
 *     sans lien.
 * Cette page n'ouvre jamais de session elle-même (elle ne lit la session que pour l'aperçu).
 * ------------------------------------------------------------------------------------------------
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/site-helpers.php';
require_once __DIR__ . '/site-render.php';

/** Politique de cache selon la présence d'une session ou d'un cookie en attente (K11). */
function aksp_cache_control(int $max_age): string
{
    $cookie = false;
    foreach (headers_list() as $h) {
        if (stripos($h, 'Set-Cookie:') === 0) { $cookie = true; break; }
    }
    $private = $cookie || session_status() === PHP_SESSION_ACTIVE;
    return ($private ? 'private' : 'public') . ', max-age=' . $max_age;
}

/** En-têtes communs (CSP appliquée, Referrer-Policy, type). */
function aksp_headers(int $code, string $cache, string $robots = ''): void
{
    if (headers_sent()) return;
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; upgrade-insecure-requests");
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Content-Type-Options: nosniff');
    // En-têtes posés par session_start (limiteur « nocache ») : seule la politique ci-dessous fait foi.
    header_remove('Expires');
    header_remove('Pragma');
    header('Cache-Control: ' . $cache);
    if ($robots !== '') header('X-Robots-Tag: ' . $robots);
}

/** Page d'erreur sobre, au nom de l'association quand elle est connue ; jamais de prix ni d'invitation. */
function aksp_error(int $code, string $kind, ?string $org_name = null): void
{
    $titles = [
        'unknown'     => ['Page introuvable', 'Cette adresse ne correspond à aucun site.'],
        'draft'       => ['Site en préparation', 'Ce site est en préparation. Revenez bientôt !'],
        'unavailable' => ['Site momentanément indisponible', 'Ce site est momentanément indisponible. Merci de revenir un peu plus tard.'],
        'gone'        => ['Site fermé', 'Ce site n’est plus en ligne.'],
    ];
    [$title, $text] = $titles[$kind] ?? $titles['unknown'];
    aksp_headers($code, $code === 503 ? 'no-store' : aksp_cache_control(60), 'noindex, nofollow');
    if ($code === 503) header('Retry-After: 86400');
    $name = $org_name !== null && trim($org_name) !== '' ? trim($org_name) : '';
    $h = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . $h($name !== '' ? $title . ' · ' . $name : $title) . '</title>'
       . '<link rel="stylesheet" href="/assets/site.css?v=' . (int)@filemtime(__DIR__ . '/assets/site.css') . '">'
       . '</head><body class="s-error"><main class="s-error-box">'
       . ($name !== '' ? '<p class="s-error-org">' . $h($name) . '</p>' : '')
       . '<h1>' . $h($title) . '</h1><p>' . $h($text) . '</p>'
       . '</main></body></html>';
    exit;
}

/** Redirection permanente (adresse ancienne ou non canonique). */
function aksp_redirect(string $url): void
{
    if (!headers_sent()) {
        header_remove('Expires');
        header_remove('Pragma');
        header('Cache-Control: ' . aksp_cache_control(300));
        header('Location: ' . $url, true, 301);
    }
    exit;
}

$pdo_ok = isset($pdo) && $pdo instanceof PDO;
if (!$pdo_ok || !ak_site_tables_ready($pdo)) aksp_error(404, 'unknown');

$page = (($_GET['page'] ?? '') === 'mentions') ? 'mentions' : 'home';
$slug = is_string($_GET['slug'] ?? null) ? trim((string)$_GET['slug']) : '';
$host_slug = (AK_SITE_SUBDOMAINS_LIVE && is_string($_GET['host_slug'] ?? null)) ? trim((string)$_GET['host_slug']) : '';

$site = null;
if ($slug !== '') {
    $site = ak_site_by_slug($pdo, $slug);
} elseif ($host_slug !== '') {
    $site = ak_site_by_slug($pdo, $host_slug);
} else {
    $site = ak_site_by_host($pdo, (string)($_SERVER['HTTP_HOST'] ?? ''));
}
if (!$site) aksp_error(404, 'unknown');

$org_id = (int)$site['org_id'];
$org = aksite_org($pdo, $org_id) ?: [];

// Aperçu : seul cas où la session est lue. Réservé à l'administrateur ou au coordinateur de CETTE
// association (incarnation comprise) et aux comptes plateforme ; ignoré pour tout autre visiteur.
$is_preview = false;
if (isset($_GET['apercu']) && $_GET['apercu'] !== '0' && session_status() === PHP_SESSION_ACTIVE && function_exists('current_user')) {
    $viewer = current_user();
    if (is_array($viewer)) {
        $is_platform = function_exists('ak_user_is_platform') ? ak_user_is_platform($viewer)
            : (!empty($viewer['is_super_admin']) || !empty($viewer['is_founder']) || !empty($viewer['is_platform_admin']));
        $is_preview = $is_platform
            || ((int)($viewer['org_id'] ?? 0) === $org_id && in_array((string)($viewer['role'] ?? ''), ['admin', 'coordinator'], true));
    }
}

// Essai d'un autre modèle : seulement en aperçu autorisé, identifiant validé contre le registre.
$preview_tpl = null;
if ($is_preview && is_string($_GET['modele'] ?? null) && in_array($_GET['modele'], AK_SITE_TEMPLATE_IDS, true)) {
    $preview_tpl = (string)$_GET['modele'];
}
$preview_qs = $is_preview ? '?apercu=1' . ($preview_tpl !== null ? '&modele=' . $preview_tpl : '') : '';

$canonical = ak_site_public_url($site);
$mentions_canonical = ak_site_mentions_url($site);
$suffix = $page === 'mentions' ? 'mentions' : 'home';

// Ancienne adresse : 301 vers l'adresse actuelle.
if (!empty($site['_redirect'])) {
    aksp_redirect(($suffix === 'mentions' ? $mentions_canonical : $canonical) . $preview_qs);
}
// Domaine personnel (ou sous-domaine) en service : une seule adresse publique (hors aperçu, servi sur assokit.fr).
$canon_host = strtolower((string)parse_url($canonical, PHP_URL_HOST));
$req_host = aksite_normalize_host((string)($_SERVER['HTTP_HOST'] ?? ''));
if (!$is_preview && $canon_host !== aksite_base_host() && $req_host !== '' && $req_host !== $canon_host) {
    aksp_redirect($suffix === 'mentions' ? $mentions_canonical : $canonical);
}

// Contenu servi
if ($is_preview) {
    $content = aksite_decode($site['content_draft'] ?? null);
    $cache = 'private, no-store';
    $code = 200;
} else {
    $state = aksite_public_state($pdo, $site);
    if ($state['code'] !== 200) {
        aksp_error($state['code'], $state['kind'], $state['kind'] === 'unknown' ? null : (string)($org['name'] ?? ''));
    }
    $content = aksite_decode($site['content_live'] ?? null);
    if (!$content) aksp_error(404, 'draft', (string)($org['name'] ?? ''));
    // Demande d'aperçu sans droit : version publiée, jamais gardée par un cache partagé (sinon un
    // responsable connecté pourrait recevoir cette copie au lieu de son brouillon).
    $cache = isset($_GET['apercu']) ? 'private, no-store' : aksp_cache_control(300);
    $code = 200;
}
// Défense en profondeur : le contenu est réassaini au rendu (liste blanche, images de l'association).
// (Un contenu v1 est converti ici en v2 : modèle Horizon, couleurs actuelles du site, sans republication.)
$content = ak_site_sanitize_content($content, $pdo, $org_id, $sanitize_errors, ['site' => $site, 'org' => $org]);

// Liens internes du site (chemins sur l'hôte qui sert la page)
if ($canon_host !== aksite_base_host() && !$is_preview) {
    $home_href = '/';
    $mentions_href = '/mentions-legales';
} else {
    $home_href = '/site/' . rawurlencode((string)$site['slug']);
    $mentions_href = $home_href . '/mentions-legales';
}
if ($is_preview) {
    $home_href .= $preview_qs;
    $mentions_href .= $preview_qs;
}

$in_app = function_exists('ak_is_mobile_app') ? ak_is_mobile_app()
    : (stripos((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'AssokitApp') !== false);

// Compteur de vues silencieux (page d'accueil publique seulement)
if (!$is_preview && $page === 'home' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    try { $pdo->prepare('UPDATE org_sites SET view_count = view_count + 1 WHERE id = ?')->execute([(int)$site['id']]); } catch (Throwable $e) {}
}

$base_abs = rtrim($canon_host !== aksite_base_host() && $canon_host !== '' ? 'https://' . $canon_host : AK_SITE_BASE_URL, '/');
$V = ak_site_view_model($pdo, $site, $org, $content, [
    'page' => $page, 'is_preview' => $is_preview, 'is_demo' => false, 'in_app' => $in_app,
    'template_override' => $preview_tpl, 'home_href' => $home_href, 'mentions_href' => $mentions_href,
    'canonical' => $canonical, 'mentions_canonical' => $mentions_canonical, 'base_abs' => $base_abs,
]);
$R = new AkSiteRender($V);

aksp_headers($code, $cache, $V['seo']['robots']);
require __DIR__ . '/_site-template.php';
