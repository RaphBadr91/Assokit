<?php
/**
 * ============================================================
 * ASSOKIT — Déconnexion
 * ============================================================
 * Détruit la session et redirige vers la page de connexion.
 * v2 : track le logout avant destruction (Fondateur audit)
 * ============================================================
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/app-context.php'; // ak_is_mobile_app()

// === Incarnation en cours : clôturée (journal d'audit), la déconnexion est celle du Fondateur ===
if (!empty($_SESSION['impersonation_target_user_id'])) {
    require_once __DIR__ . '/impersonation-helpers.php';
    stop_impersonation(false);
}

// === Notifications push de l'app ===
// Déconnexion depuis l'app : le téléphone ne doit plus recevoir les notifications du compte.
// L'app précise son jeton (?push_token=…) : seul CE téléphone est retiré, même si la session a
// déjà expiré (le jeton est unique et seul l'appareil le connaît). L'app envoie aussi ce jeton
// quand une page du site mène à /deconnexion (lien intercepté, version 2026-12 et suivantes).
// Sans jeton :
// - iPhone (notifications refusées sur ce téléphone) : rien n'est retiré ;
// - app Android, quelle que soit sa version (notifications refusées, anciennes versions qui
//   n'envoient jamais push_token) : TOUS les jetons Android du compte sont retirés, autres
//   téléphones Android compris ; ils sont réenregistrés au prochain retour dans l'app. Gardé
//   ainsi : l'agent utilisateur (AssokitApp/1.0) ne distingue pas ces anciennes versions, dont
//   le téléphone recevrait sinon encore les notifications du compte après déconnexion.
// Un navigateur ne touche à rien.
$__uid = (int)($_SESSION['user_id'] ?? 0);
$__push_token = trim((string)($_POST['push_token'] ?? ($_GET['push_token'] ?? '')));
$__token_ok = (bool)preg_match('/^Expo(nent)?PushToken\[[^\]\s]{8,200}\]$/', $__push_token);
try {
    if ($__uid > 0 && empty($_SESSION['impersonation_target_user_id'])) {
        if ($__token_ok) {
            $pdo->prepare("DELETE FROM asso_push_tokens WHERE user_id = ? AND token = ?")->execute([$__uid, $__push_token]);
        } elseif ($__push_token === '' && ak_is_mobile_app() && !ak_is_ios_app()) {
            $pdo->prepare("DELETE FROM asso_push_tokens WHERE user_id = ? AND platform = 'android'")->execute([$__uid]);
        }
    } elseif ($__uid <= 0 && $__token_ok) {
        // Session déjà expirée (ou délai de l'app dépassé) : le téléphone se désinscrit quand même
        $pdo->prepare("DELETE FROM asso_push_tokens WHERE token = ?")->execute([$__push_token]);
    }
} catch (Throwable $e) {
    // Table absente (aucun appareil enregistré) : rien à retirer
}

// === Tracking activité (Fondateur audit) ===
// IMPORTANT : à appeler AVANT de détruire la session. Après les jetons push : ce fichier vérifie
// aussi l'accès de la session (ak_session_guard) et ferme tout de suite celle d'un compte désactivé.
if (file_exists(__DIR__ . '/activity-tracker.php')) {
    require_once __DIR__ . '/activity-tracker.php';
    if (function_exists('activity_log_logout')) {
        activity_log_logout();
    }
}

// Vide les données de session
$_SESSION = [];

// Supprime le cookie de session
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

// Détruit la session côté serveur
session_destroy();

// Redirige vers la page de connexion
header('Location: /connexion.php');
exit;
