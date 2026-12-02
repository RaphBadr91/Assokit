<?php
/**
 * mon-asso-site-image.php — Envoi d'une image pour le site internet de l'association (POST multipart).
 * ------------------------------------------------------------------------------------------------
 * Réservé à l'administrateur et au coordinateur de l'association (incarnation par l'équipe Assokit
 * comprise), jamais dans l'appli (ak_block_billing_page). L'association est TOUJOURS celle de la session.
 *
 * Contrôles, dans l'ordre : méthode POST, jeton CSRF, quota d'envois (30 par heure), site existant,
 * accès limité, erreur d'envoi, 5 Mo au plus, type réel (finfo) PUIS lecture de l'image (getimagesize) :
 * JPEG, PNG ou WebP seulement (ni GIF ni SVG), 40 mégapixels au plus ; quota de 80 images ou 80 Mo par site.
 *
 * L'original n'est JAMAIS stocké : l'image est décodée puis ré-encodée par GD (métadonnées EXIF, GPS et
 * tout contenu caché supprimés). Largeur maximale selon l'usage choisi : hero (bandeau) 1600 px, galerie
 * 1200 px, other (illustration) 800 px, equipe (portrait) 600 px, logo 512 px, partenaire 400 px ; WebP
 * qualité 82 si le serveur sait l'écrire, sinon JPEG qualité 85. La transparence n'est gardée (PNG) que
 * pour un logo ou un logo de partenaire ; les autres images sont posées sur fond blanc. L'usage est
 * enregistré (colonne usage_kind) seulement si la colonne existe (migration 2026-12-06-site-modeles.sql).
 * Nom aléatoire de 32 caractères hexadécimaux dans uploads/sites/<org_id>/ (dossier qui ne
 * sert que des images : uploads/sites/.htaccess). Sans GD : refus avec message.
 * Réponse : redirection 303 vers /mon-asso-site#images avec un message.
 * ------------------------------------------------------------------------------------------------
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-layout.php';
require_once __DIR__ . '/site-helpers.php';
if (!function_exists('akc_readonly') && is_file(__DIR__ . '/plan-controls.php')) require_once __DIR__ . '/plan-controls.php';

require_login();
if (function_exists('ak_billing_hidden') && ak_billing_hidden()) ak_block_billing_page('/dashboard');

$user = current_user();
$org_id = (int)($user['org_id'] ?? 0);
$uid = (int)($user['id'] ?? 0);
$role = (string)($user['role'] ?? '');

/** Retour vers l'éditeur avec un message. */
function aksi_back(string $msg, bool $ok = false): void
{
    $_SESSION['flash_site'] = ['type' => $ok ? 'ok' : 'err', 'msg' => $msg];
    header('Location: /mon-asso-site#images', true, 303);
    exit;
}

if ($org_id <= 0 || !in_array($role, ['admin', 'coordinator'], true)) {
    http_response_code(403);
    exit('Accès réservé à l’administrateur et au coordinateur de la structure.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /mon-asso-site', true, 303);
    exit;
}
$csrf_expected = (string)(function_exists('csrf_token') ? csrf_token() : ($_SESSION['csrf_token'] ?? ''));
$csrf_ok = function_exists('check_csrf') ? check_csrf($_POST['csrf_token'] ?? '')
    : (is_string($_POST['csrf_token'] ?? null) && $csrf_expected !== '' && hash_equals($csrf_expected, (string)$_POST['csrf_token']));
if (!$csrf_ok) {
    // Fichier trop gros pour PHP (post_max_size) : $_POST est vide, le jeton aussi.
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) aksi_back('Image trop lourde : 5 Mo au plus.');
    http_response_code(419);
    exit('Jeton de sécurité invalide. Rechargez la page et réessayez.');
}
if (function_exists('ak_rate_limit') && !ak_rate_limit('site_img', 30, 3600, 'u' . $uid)) {
    aksi_back('Trop d’envois en peu de temps. Réessayez dans un moment.');
}
if (!ak_site_tables_ready($pdo)) aksi_back('Cette option n’est pas encore disponible.');
$site = ak_site_get($pdo, $org_id);
if (!$site) aksi_back('Votre structure n’a pas encore de site.');
if (function_exists('akc_readonly') && akc_readonly($pdo, $org_id)) {
    aksi_back(function_exists('akc_readonly_message') ? akc_readonly_message() : 'Votre espace est en accès limité.');
}
if (!function_exists('imagecreatetruecolor') || !function_exists('getimagesize')) {
    aksi_back('L’envoi d’images est indisponible sur le serveur pour le moment. Écrivez-nous si le problème persiste.');
}

$f = $_FILES['image'] ?? null;
if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) aksi_back('Choisissez une image à envoyer.');
switch ((int)$f['error']) {
    case UPLOAD_ERR_OK: break;
    case UPLOAD_ERR_INI_SIZE: case UPLOAD_ERR_FORM_SIZE: aksi_back('Image trop lourde : 5 Mo au plus.');
    case UPLOAD_ERR_NO_FILE: aksi_back('Choisissez une image à envoyer.');
    default: aksi_back('L’envoi a échoué. Réessayez.');
}
$tmp = (string)$f['tmp_name'];
if ($tmp === '' || !is_uploaded_file($tmp)) aksi_back('L’envoi a échoué. Réessayez.');
$size = (int)@filesize($tmp);
if ($size <= 0) aksi_back('Le fichier est vide.');
if ($size > 5 * 1024 * 1024) aksi_back('Image trop lourde : 5 Mo au plus.');

// Type réel du contenu (jamais l'extension ni le type annoncé par le navigateur)
$allowed = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];
$mime = '';
if (class_exists('finfo')) {
    $fi = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$fi->file($tmp);
}
if (!isset($allowed[$mime])) aksi_back('Format refusé : envoyez une photo JPEG, PNG ou WebP.');
$info = @getimagesize($tmp);
if (!$info || (int)$info[2] !== $allowed[$mime]) aksi_back('Ce fichier n’est pas une image lisible.');
[$w, $h] = [(int)$info[0], (int)$info[1]];
if ($w <= 0 || $h <= 0) aksi_back('Ce fichier n’est pas une image lisible.');
if ($w * $h > 40000000) aksi_back('Image trop grande : 40 mégapixels au plus.');
if ($mime === 'image/webp' && !function_exists('imagecreatefromwebp')) aksi_back('Le format WebP n’est pas pris en charge sur le serveur : envoyez un JPEG ou un PNG.');

// Quota : 80 images ou 80 Mo par site
try {
    $st = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(bytes), 0) AS b FROM org_site_images WHERE org_id = ? AND deleted_at IS NULL');
    $st->execute([$org_id]);
    $q = $st->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'b' => 0];
} catch (Throwable $e) {
    aksi_back('Cette option n’est pas encore disponible.');
}
if ((int)$q['n'] >= 80) aksi_back('Votre site compte déjà 80 images : supprimez-en une avant d’en ajouter une autre.');
if ((int)$q['b'] >= 80 * 1024 * 1024) aksi_back('Les images de votre site occupent déjà 80 Mo : supprimez-en avant d’en ajouter.');

// Décodage
@ini_set('memory_limit', '512M');
$src = false;
try {
    if ($mime === 'image/jpeg') $src = @imagecreatefromjpeg($tmp);
    elseif ($mime === 'image/png') $src = @imagecreatefrompng($tmp);
    else $src = @imagecreatefromwebp($tmp);
} catch (Throwable $e) {
    $src = false;
}
if (!$src) aksi_back('Ce fichier n’est pas une image lisible.');

// Orientation des photos de téléphone (EXIF), appliquée avant de retirer les métadonnées
if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
    $exif = @exif_read_data($tmp);
    $o = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;
    $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
    if ($rot !== 0) {
        $r = @imagerotate($src, $rot, 0);
        if ($r) { imagedestroy($src); $src = $r; [$w, $h] = [imagesx($src), imagesy($src)]; }
    }
}

// Redimensionnement selon l'usage (jamais agrandie) et ré-encodage
$usages = ['hero' => 1600, 'galerie' => 1200, 'other' => 800, 'equipe' => 600, 'logo' => 512, 'partenaire' => 400];
$usage = is_string($_POST['usage'] ?? null) && isset($usages[$_POST['usage']]) ? (string)$_POST['usage'] : 'other';
$max_w = $usages[$usage];
$keep_alpha = in_array($usage, ['logo', 'partenaire'], true);
$nw = min($w, $max_w);
$nh = max(1, (int)round($h * $nw / $w));
$dst = imagecreatetruecolor($nw, $nh);
imagealphablending($dst, false);
imagesavealpha($dst, true);
imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
imagedestroy($src);

// Transparence ? (logo ou partenaire, PNG ou WebP avec canal alpha) : échantillonnage de l'image réduite
$has_alpha = false;
if ($keep_alpha && $mime !== 'image/jpeg') {
    $step = max(1, (int)floor(sqrt(($nw * $nh) / 40000)));
    for ($y = 0; $y < $nh && !$has_alpha; $y += $step) {
        for ($x = 0; $x < $nw; $x += $step) {
            if (((imagecolorat($dst, $x, $y) >> 24) & 0x7F) > 0) { $has_alpha = true; break; }
        }
    }
}
if ($has_alpha) {
    $ext = 'png'; $out_mime = 'image/png';
} elseif (function_exists('imagewebp')) {
    $ext = 'webp'; $out_mime = 'image/webp';
} else {
    $ext = 'jpg'; $out_mime = 'image/jpeg';
}
if (!$has_alpha) {
    // Fond blanc pour un format sans transparence
    $flat = imagecreatetruecolor($nw, $nh);
    imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
    imagecopy($flat, $dst, 0, 0, 0, 0, $nw, $nh);
    imagedestroy($dst);
    $dst = $flat;
}

$dir = __DIR__ . '/uploads/sites/' . $org_id;
if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
    imagedestroy($dst);
    aksi_back('L’image n’a pas pu être enregistrée. Réessayez dans un instant.');
}
$name = bin2hex(random_bytes(16)) . '.' . $ext;
$dest = $dir . '/' . $name;
$ok = false;
if ($ext === 'webp') $ok = @imagewebp($dst, $dest, 82);
elseif ($ext === 'jpg') { imageinterlace($dst, true); $ok = @imagejpeg($dst, $dest, 85); }
else $ok = @imagepng($dst, $dest, 6);
imagedestroy($dst);
if (!$ok || !is_file($dest)) {
    @unlink($dest);
    aksi_back('L’image n’a pas pu être enregistrée. Réessayez dans un instant.');
}
@chmod($dest, 0644);
$bytes = (int)filesize($dest);
$alt = aksite_text($_POST['alt'] ?? '', 200);
$path = '/uploads/sites/' . $org_id . '/' . $name;
// Colonne usage_kind (migration 2026-12-06) : écrite seulement si elle existe ; aucune erreur sinon.
$has_usage_col = false;
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'org_site_images' AND COLUMN_NAME = 'usage_kind'");
    $st->execute();
    $has_usage_col = (int)$st->fetchColumn() > 0;
} catch (Throwable $e) {
    $has_usage_col = false;
}
try {
    if ($has_usage_col) {
        $pdo->prepare('INSERT INTO org_site_images (org_id, site_id, path, width, height, bytes, mime, alt, usage_kind, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$org_id, (int)$site['id'], $path, $nw, $nh, $bytes, $out_mime, $alt !== '' ? $alt : null, $usage]);
    } else {
        $pdo->prepare('INSERT INTO org_site_images (org_id, site_id, path, width, height, bytes, mime, alt, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$org_id, (int)$site['id'], $path, $nw, $nh, $bytes, $out_mime, $alt !== '' ? $alt : null]);
    }
    $img_id = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    @unlink($dest);
    error_log('[site] image : ' . $e->getMessage());
    aksi_back('L’image n’a pas pu être enregistrée. Réessayez dans un instant.');
}
ak_site_log($pdo, (int)$site['id'], $org_id, $uid, 'image_added', ['image_id' => $img_id, 'bytes' => $bytes, 'usage' => $usage]);
$where = ['hero' => 'dans le bandeau', 'galerie' => 'dans la section Galerie', 'equipe' => 'dans la section Équipe', 'logo' => 'dans Apparence › Logo',
          'partenaire' => 'dans la section Partenaires', 'other' => 'dans une section (présentation, activités…)'][$usage];
aksi_back('Image n° ' . $img_id . ' ajoutée. Choisissez-la ' . $where . ', puis enregistrez.', true);
