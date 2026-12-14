<?php
/**
 * api/app-account.php — Infos du compte + org pour l'ecran Parametres natif. JSON.
 * NE MODIFIE PAS le site.
 */
// Compte relu en base : désactivé, supprimé ou introuvable → session fermée, 401 'auth'
// (plus de repli sur $_SESSION['user_id'] / $_SESSION['org_id']). Expose $user, $uid, $org_id.
require_once __DIR__ . '/_app-read-boot.php';

try {
    $st = $pdo->prepare("SELECT first_name, last_name, email, phone, city, role, is_founder, is_platform_admin FROM users WHERE id = ? LIMIT 1");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC) ?: [];

    $org_name = ''; $org_logo = null;
    try {
        $st = $pdo->prepare("SELECT name, logo_path FROM organizations WHERE id = ? LIMIT 1");
        $st->execute([$org_id]);
        $o = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $org_name = (string) ($o['name'] ?? '');
        $lp = trim((string) ($o['logo_path'] ?? ''));
        if ($lp !== '') $org_logo = (strpos($lp, 'http') === 0) ? $lp : 'https://assokit.fr/' . ltrim($lp, '/');
    } catch (Throwable $e) {}

    // Mêmes règles que le site (ak_account_delete_blocker) : Fondateur, seul administrateur de l'association…
    $delete_blocked = function_exists('ak_account_delete_blocker') ? ak_account_delete_blocker($pdo, $uid)
        : ((!empty($u['is_founder']) || !empty($u['is_platform_admin'])) ? 'Contactez le support.' : '');
    // Seul compte de l'association : dans l'app, la suppression reste possible et ferme l'espace
    // de l'association (api/app-delete-account.php, Apple 5.1.1 v). La fiche de confirmation le dit.
    $delete_note = null;
    if ($delete_blocked !== '' && function_exists('ak_account_sole_org') && ak_account_sole_org($pdo, $uid) > 0) {
        $delete_blocked = '';
        $delete_note = 'Vous êtes le seul compte de « ' . ($org_name !== '' ? $org_name : 'votre association') . ' » : '
            . 'supprimer votre compte ferme aussi son espace Assokit. Ses données sont conservées 30 jours '
            . '(export sur demande à ' . (defined('AK_SUPPORT_EMAIL') ? AK_SUPPORT_EMAIL : 'contact@assokit.fr') . '), '
            . 'puis supprimées, sauf les pièces comptables (10 ans).';
        // Demande d'espace de l'app iPhone refusée : la suppression la retire (ak_signup_review_withdraw)
        try {
            require_once __DIR__ . '/../signup-review-helpers.php';
            $st = $pdo->prepare('SELECT * FROM organizations WHERE id = ? LIMIT 1');
            $st->execute([ak_account_sole_org($pdo, $uid)]);
            if (ak_signup_review_refused($pdo, $st->fetch(PDO::FETCH_ASSOC) ?: [])) {
                $delete_note = 'Votre demande de création d’espace n’a pas été validée : supprimer votre compte la retire, '
                    . 'et les informations transmises avec la demande sont effacées.';
            }
        } catch (Throwable $e) {}
    }
    if ($delete_blocked === '' && !empty($_SESSION['impersonation_target_user_id'])) {
        $delete_blocked = 'Suppression impossible pendant une incarnation.';
        $delete_note = null;
    }
    $can_delete = ($delete_blocked === '');

    // Association suspendue (motif renseigné : ak_org_access, app-context.php) : ses réglages (logo,
    // infos de l'organisation) répondent 403 'org_suspended'. Les entrées « Logo » et « Infos de
    // l'organisation » de l'appli dépendent de is_admin : elles disparaissent au lieu de renvoyer à
    // l'écran de suspension. Fondateur / super-admin : jamais coupés par l'état d'une association.
    $org_suspended = $org_id > 0 && function_exists('ak_org_access') && ak_org_access($pdo, $org_id) === 'suspended'
        && !(function_exists('ak_user_is_platform') && ak_user_is_platform($user));

    // Carte « Ma formule » (api/_app-plan.php) : nom de la formule, résumé SANS prix, fonctions incluses,
    // compteurs du mois (gestionnaires seulement), états particuliers. Jamais de prix, de bouton de
    // paiement ni de « Passer à… » (règle Apple 3.1.1). Choix du Fondateur : la carte est aussi
    // envoyée à l'app iPhone, information seulement, mais sans rien de l'essai (ni « Essai Pro »,
    // ni date de fin, ni état « essai ») : un compte à rebours sans moyen de prolonger l'accès dans
    // l'app est ce que la règle 3.1.1 sanctionne. Retour en arrière : remettre la condition
    // !ak_is_ios_app() ici et !IOS_SIGNUP_REQUEST dans mobile/App.js (NativeSettings).
    $plan_card = null;
    if ($org_id > 0) {
        try {
            require_once __DIR__ . '/_app-plan.php';
            $is_manager = in_array((string) ($u['role'] ?? ''), ['admin', 'coordinator', 'referent'], true);
            $plan_card = app_plan_card($pdo, $org_id, $is_manager);
            if (is_array($plan_card) && function_exists('ak_is_mobile_app') && ak_is_mobile_app()) {
                $plan_card['states'] = array_values(array_filter((array) ($plan_card['states'] ?? []),
                    fn($st) => (string) ($st['tone'] ?? '') !== 'trial'));
                $trial_row = (string) ($plan_card['slug'] ?? '') === 'pro-essai' || stripos((string) ($plan_card['name'] ?? ''), 'essai') !== false;
                if (!empty($plan_card['trial'])) {
                    // Pendant l'essai : ni « Essai Pro » ni « Pro » (les limites affichées sont celles de l'essai,
                    // pas celles de Pro) : un nom neutre (« VOTRE FORMULE · Formule actuelle »), comme la carte du site dans l'appli
                    $plan_card['name'] = 'Formule actuelle';
                } elseif ($trial_row) {
                    // Essai terminé ou suspendu : l'association n'a plus de formule à présenter ; aucune carte
                    // (comme l'accueil, qui n'affiche alors aucun nom de formule)
                    $plan_card = null;
                }
                if (is_array($plan_card)) $plan_card['trial'] = false;
            }
        } catch (Throwable $e) {
            error_log('[api/app-account] formule : ' . get_class($e));
            $plan_card = null;
        }
    }
    // Revue App Store / Google Play (règles Apple 3.1.1 et 3.1.3(f), paiements Google Play) : dans l'app
    // (iPhone et Android) et pour les comptes de démo, aucune carte « Votre formule » (nom de l'offre,
    // fonctions incluses, compteurs « 5 sur 1 000 »). L'appli n'affiche alors ni la carte ni sa carte
    // de secours, car api/app-dashboard.php renvoie aussi plan_label vide.
    if (function_exists('ak_billing_hidden') && ak_billing_hidden()) $plan_card = null;

    // Site internet de la structure (option du site web, lots C et D, appels protégés) : gestionnaires seulement,
    // et seulement si une commande existe. Information NEUTRE, la même sur iPhone et Android : un état (en ligne,
    // en préparation, hors ligne) et l'adresse publique quand le site est en ligne ; jamais de prix, d'achat,
    // d'engagement, de résiliation, de date de fin, d'essai ni d'invitation (règle Apple 3.1.1). Champ ajouté :
    // les versions publiées de l'appli l'ignorent.
    $site_info = null;
    if ($org_id > 0 && in_array((string) ($u['role'] ?? ''), ['admin', 'coordinator', 'referent'], true)) {
        try {
            if (!function_exists('ak_site_billing_get') && is_file(__DIR__ . '/../site-billing-helpers.php')) require_once __DIR__ . '/../site-billing-helpers.php';
            if (!function_exists('ak_site_get') && is_file(__DIR__ . '/../site-helpers.php')) require_once __DIR__ . '/../site-helpers.php';
            $sb = function_exists('ak_site_billing_get') ? ak_site_billing_get($pdo, $org_id) : null;
            $ss = $sb && function_exists('ak_site_tables_ready') && ak_site_tables_ready($pdo) && function_exists('ak_site_get') ? ak_site_get($pdo, $org_id) : null;
            if ($sb && $ss) {
                $s_status = in_array((string) ($ss['status'] ?? ''), ['online', 'offline'], true) ? (string) $ss['status'] : 'draft';
                // Option arrêtée sur un site jamais mis en ligne : rien à montrer
                $closed = in_array((string) ($sb['status'] ?? ''), ['ended', 'abandoned'], true);
                if (!($closed && $s_status === 'draft')) {
                    $s_url = $s_status === 'online' && function_exists('ak_site_public_url') ? ak_site_public_url($ss) : '';
                    $s_label = ['online' => 'En ligne', 'offline' => 'Hors ligne', 'draft' => 'En préparation'][$s_status];
                    $site_info = ['status' => $s_status, 'status_label' => $s_label, 'url' => $s_url !== '' ? $s_url : null];
                    if (is_array($plan_card)) {
                        $s_short = $s_url !== '' ? ' (' . preg_replace('#^https?://(www\.)?#', '', rtrim($s_url, '/')) . ')' : '';
                        $plan_card['states'] = array_values((array) ($plan_card['states'] ?? []));
                        $plan_card['states'][] = ['tone' => 'info', 'text' => 'Site internet de votre structure : ' . mb_strtolower($s_label) . $s_short . '.'];
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[api/app-account] site : ' . get_class($e));
            $site_info = null;
        }
    }

    $out = [
        'ok' => true,
        'plan' => $plan_card,
        'account' => [
            'first_name' => (string) ($u['first_name'] ?? ''),
            'last_name'  => (string) ($u['last_name'] ?? ''),
            'email'      => (string) ($u['email'] ?? ''),
            'phone'      => (string) ($u['phone'] ?? ''),
            'city'       => (string) ($u['city'] ?? ''),
            'role'       => (string) ($u['role'] ?? 'member'),
            'can_delete' => $can_delete,
            // Raison du refus, à afficher sous le bouton grisé (null si la suppression est possible)
            'delete_blocked_reason' => $can_delete ? null : $delete_blocked,
            // Seul compte de l'association : ce que la suppression ferme en plus (null sinon)
            'delete_note' => $can_delete ? $delete_note : null,
        ],
        // Agent de collectivité (aucune association) : jamais administrateur d'une association,
        // même si son users.role vaut « admin ».
        'org' => ['name' => $org_name, 'logo' => $org_logo,
                  'is_admin' => $org_id > 0 && (($u['role'] ?? '') === 'admin') && !$org_suspended,
                  'suspended' => $org_suspended],
    ];
    if ($site_info !== null) $out['site'] = $site_info;   // clé absente sans commande (appli publiée inchangée)
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[api/app-account] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'server']);
}
