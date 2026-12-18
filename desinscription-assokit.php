<?php
/**
 * desinscription-assokit.php — /desinscription-assokit?t={org.email.signature}
 * Public, sans connexion, sans en-tête commercial ni prix.
 *
 * Désinscription des « offres et récapitulatifs » d'Assokit (rappels d'essai, récapitulatif du mois,
 * présentation des formules) envoyés aux administrateurs d'associations clientes (marketing-helpers.php,
 * ak_marketing_send). L'adresse est retirée pour toutes les associations qu'elle administre.
 * Les e-mails liés au compte (factures, sécurité, préavis contractuels) continuent.
 *
 * GET affiche une confirmation (les antivirus de messagerie ouvrent les liens tout seuls) ;
 * POST désinscrit ou réinscrit, y compris le POST « List-Unsubscribe=One-Click » des messageries
 * (réponse 200 en texte brut). Lien signé HMAC (ak_marketing_unsub_token), sans date d'expiration.
 * À ne pas confondre avec /desinscription (prospects, envois groupés d'une association).
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/marketing-helpers.php';

$esc = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$token = (string) ($_GET['t'] ?? '');
$p = $token !== '' ? ak_marketing_unsub_parse($token) : null;
$ok = $p !== null;
$error = false;
$flash = '';
$is_out = false;
$email_masked = '';

if ($ok) {
    [$local, $domain] = array_pad(explode('@', $p['email'], 2), 2, '');
    $email_masked = mb_substr($local, 0, 2) . str_repeat('•', max(1, min(6, mb_strlen($local) - 2))) . '@' . $domain;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $one_click = isset($_POST['List-Unsubscribe']);
        $resub = !$one_click && (($_POST['action'] ?? '') === 'resubscribe');
        $done = ak_marketing_optout_set($pdo, $p['email'], !$resub, $one_click ? 'one_click' : 'link', $p['org_id']);
        if ($one_click) {
            http_response_code($done ? 200 : 500);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo $done ? 'OK' : 'ERREUR';
            exit;
        }
        if (!$done) $error = true;
        elseif ($resub) $flash = 'C’est noté : vous recevez de nouveau les offres et récapitulatifs d’Assokit.';
    }
    $is_out = ak_marketing_opted_out($pdo, $p['email']);
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['List-Unsubscribe'])) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'LIEN INVALIDE';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$action = '/desinscription-assokit?t=' . rawurlencode($token);
?><!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Désinscription des e-mails d’Assokit</title>
<style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#F0FDF4;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:20px 16px;color:#0F172A;box-sizing:border-box}
.card{background:#fff;border:1px solid #E2E8F0;border-radius:18px;max-width:460px;width:100%;padding:34px 28px;text-align:center;box-shadow:0 12px 40px rgba(5,150,105,.10);box-sizing:border-box}
h1{font-size:21px;margin:14px 0 10px;line-height:1.3}p{color:#475569;line-height:1.6;font-size:15px;margin:0 0 10px}a{color:#059669;font-weight:600;text-decoration:none}
.small{font-size:13.5px}.flash{background:#ECFDF5;border:1px solid #A7F3D0;color:#065F46;border-radius:10px;padding:10px 12px;font-size:14px;margin-bottom:12px}
.err{background:#FEF2F2;border:1px solid #FECACA;color:#991B1B;border-radius:10px;padding:10px 12px;font-size:14px;margin-bottom:12px}
button{font:inherit;font-weight:600;border-radius:10px;padding:11px 20px;cursor:pointer;margin-top:10px}
.btn-main{background:#059669;color:#fff;border:0}.btn-ghost{background:#fff;color:#475569;border:1px solid #CBD5E1}</style>
</head><body>
<main class="card">
<?php if ($ok): ?>
  <?php if ($error): ?><div class="err">Votre demande n’a pas pu être enregistrée. Réessayez dans un instant, ou écrivez-nous à <a href="mailto:contact@assokit.fr">contact@assokit.fr</a>.</div><?php endif; ?>
  <?php if ($flash !== ''): ?><div class="flash"><?= $esc($flash) ?></div><?php endif; ?>
  <?php if ($is_out): ?>
    <div style="font-size:42px;" aria-hidden="true">✅</div>
    <h1>C’est fait, vous êtes désinscrit·e</h1>
    <p>L’adresse <strong><?= $esc($email_masked) ?></strong> ne recevra plus les offres et récapitulatifs d’Assokit, pour aucune des associations que vous administrez.</p>
    <p class="small">Les e-mails liés à votre compte continuent de vous parvenir : factures, sécurité et informations importantes sur votre abonnement.</p>
    <form method="POST" action="<?= $esc($action) ?>">
      <input type="hidden" name="action" value="resubscribe">
      <button type="submit" class="btn-ghost">C’était une erreur : me réabonner</button>
    </form>
  <?php else: ?>
    <div style="font-size:42px;" aria-hidden="true">✉️</div>
    <h1>Ne plus recevoir les offres et récapitulatifs d’Assokit ?</h1>
    <p>L’adresse <strong><?= $esc($email_masked) ?></strong> ne recevra plus nos rappels de fin d’essai, le récapitulatif de votre mois ni la présentation de nos formules.</p>
    <p class="small">Les e-mails liés à votre compte continueront de vous parvenir : factures, sécurité et informations importantes sur votre abonnement.</p>
    <form method="POST" action="<?= $esc($action) ?>">
      <input type="hidden" name="action" value="unsubscribe">
      <button type="submit" class="btn-main">Me désinscrire</button>
    </form>
  <?php endif; ?>
<?php else: ?>
  <div style="font-size:42px;" aria-hidden="true">↩️</div>
  <h1>Lien invalide ou incomplet</h1>
  <p>Nous n’avons pas pu lire ce lien de désinscription. Il a peut-être été coupé par votre messagerie.</p>
  <p>Écrivez-nous à <a href="mailto:contact@assokit.fr">contact@assokit.fr</a> : nous vous retirons à la main.</p>
<?php endif; ?>
<p class="small" style="margin-top:18px;">L’équipe Assokit</p>
</main>
</body></html>
