<?php
/**
 * ============================================================
 * ASSOKIT — Compteur des clics de l'écran « Assokit est disponible sur Google Play » (apps-stores.php)
 * ============================================================
 * Appelé par le script de l'écran et du bandeau (navigator.sendBeacon, POST /apps-stores-clic) :
 *   p = android | ios, s = ecran | bandeau, a = affiche | telecharger | continuer | fermer
 * Ajoute 1 au compteur total et à celui du mois dans assokit_reglages. AUCUNE donnée personnelle n'est
 * enregistrée (ni adresse IP, ni agent, ni compte, ni cookie). Réponse toujours vide (204).
 * Lecture : /usr/local/bin/php cli-apps-stores.php --etat
 * Ignoré : application (AssokitApp), robots, autre origine, valeurs inconnues, interrupteur éteint, plus de
 * 300 appels par heure depuis une même adresse (réseaux mobiles partagés) (rate-limit-helper.php, fichier temporaire, jamais en base).
 * Aucune session n'est ouverte ni aucun cookie posé par cette adresse.
 * ============================================================
 */
if (PHP_SAPI === 'cli') exit;

$done = static function (int $code = 204): void {
    if (!headers_sent()) {
        header_remove('Set-Cookie');
        header_remove('Expires');
        header_remove('Pragma');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        http_response_code($code);
    }
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); $done(405); }

require_once __DIR__ . '/apps-stores.php';

$p = (string)($_POST['p'] ?? '');
$s = (string)($_POST['s'] ?? '');
$a = (string)($_POST['a'] ?? '');
if (!ak_stores_event_ok($p, $s, $a)) $done();

$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if (ak_stores_platform($ua) !== $p) $done();             // application, robot, ordinateur ou autre plateforme

// Même origine seulement (le script de la page) : en-tête Sec-Fetch-Site, sinon Origin
$site = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
if ($site !== '' && $site !== 'same-origin') $done();
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && strcasecmp((string)parse_url($origin, PHP_URL_HOST), (string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))) !== 0) $done();

if (is_file(__DIR__ . '/rate-limit-helper.php')) {
    require_once __DIR__ . '/rate-limit-helper.php';
    if (function_exists('ak_rate_limit') && !ak_rate_limit('apps_stores_clic', 300, 3600)) $done();
}

// Base de données sans session : config.php ouvre normalement la session (et poserait un cookie à un visiteur
// anonyme). Ici, aucun cookie de session n'est lu ni envoyé, et la session éventuellement ouverte est abandonnée.
@ini_set('session.use_cookies', '0');
@ini_set('session.use_only_cookies', '1');
@ini_set('session.use_trans_sid', '0');
@ini_set('session.cache_limiter', '');
ob_start();
try {
    require_once __DIR__ . '/config.php';
} catch (Throwable $e) {
    ob_end_clean();
    $done();
}
ob_end_clean();
if (session_status() === PHP_SESSION_ACTIVE) { @session_abort(); }

if (isset($pdo) && $pdo instanceof PDO) {
    // Interrupteur éteint depuis : rien n'est compté
    ak_stores_state(true);
    $state = ak_stores_state();
    if (!empty($state[$p])) ak_stores_count($pdo, $p, $s, $a);
}
$done();
