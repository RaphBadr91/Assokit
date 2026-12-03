<?php
/**
 * api/app-ai-report.php — « Signaler cette réponse » : un texte produit par l'IA est envoyé au
 * support d'Assokit sous forme de ticket (support_tickets / support_messages, comme Plus › Support).
 *
 * Règles des stores : Google Play (contenu généré par l'IA : l'utilisateur doit pouvoir signaler
 * un contenu choquant ou faux sans quitter l'app) et Apple 1.2 (moyen de signaler un contenu).
 * Appelé par l'app (écrans natifs : Coach IA, cockpit, analyse des factures, lecture d'une facture,
 * brouillon d'e-mail) et par le site (ai-report-widget.php : Copilote, « Aujourd'hui », Coach,
 * Communication IA, documents rédigés, brouillons de la boîte mail).
 *
 * Entrée JSON : { csrf, source, excerpt, reason?, page? }
 *   - source  : écran d'origine (liste fermée ci-dessous, sinon « autre ») ;
 *   - excerpt : le texte signalé, 2 000 caractères au plus (au-delà, coupé) ;
 *   - reason  : motif facultatif, 1 000 caractères au plus ;
 *   - page    : chemin de la page du site (« /coach-ia »), facultatif.
 * Sortie : { ok:true, ticket_id, message } ou { ok:false, error, message }.
 *
 * Session et CSRF : _app-write-boot.php (401 'auth', 403 'csrf'). Le ticket est toujours rattaché
 * à l'association de la session (un org_id envoyé est ignoré). 20 signalements par heure et par
 * compte au plus (429 'too_many'). Reste ouvert en accès limité (AK_APP_WRITE_READONLY_OK) : il ne
 * crée rien dans l'espace de l'association.
 */
define('AK_APP_WRITE_READONLY_OK', 1);
require __DIR__ . '/_app-write-boot.php';   // session, compte actif, CSRF, $pdo, $user, $uid, $org_id, $input

const AK_AI_REPORT_MAX_EXCERPT = 2000;
const AK_AI_REPORT_MAX_REASON  = 1000;
const AK_AI_REPORT_PER_HOUR    = 20;
const AK_AI_REPORT_TITLE       = 'Signalement d’une réponse de l’IA';

$sources = [
    'coach'          => 'Coach IA (bilan de la semaine)',
    'copilote'       => 'Copilote IA (réponse à une question)',
    'factures'       => 'Analyse IA des factures',
    'statistiques'   => 'Cockpit : analyse IA des chiffres',
    'scan-facture'   => 'Lecture IA d’une facture photographiée',
    'mail-brouillon' => 'Brouillon d’e-mail rédigé par l’IA',
    'aujourdhui'     => 'Suggestions « Aujourd’hui »',
    'communication'  => 'Communication IA',
    'relance'        => 'Brouillon de relance rédigé par l’IA',
    'document'       => 'Document rédigé par l’IA',
    'projet'         => 'Assistant IA d’un projet',
    'autre'          => 'Autre contenu produit par l’IA',
];

// Texte reçu : chaîne seulement, caractères de contrôle retirés (sauf retours à la ligne), espaces resserrés
$clean = static function ($v, int $max): string {
    if (!is_string($v)) return '';
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $v);
    if ($v === null) return '';                       // UTF-8 invalide
    $v = preg_replace('/[ \t]+/u', ' ', $v);
    $v = trim(preg_replace("/\n{3,}/u", "\n\n", (string) $v));
    if (mb_strlen($v) > $max) $v = rtrim(mb_substr($v, 0, $max - 1)) . '…';
    return $v;
};

$source = is_string($input['source'] ?? null) ? strtolower(trim($input['source'])) : '';
if (!isset($sources[$source])) $source = 'autre';
$excerpt = $clean($input['excerpt'] ?? '', AK_AI_REPORT_MAX_EXCERPT);
$reason  = $clean($input['reason'] ?? '', AK_AI_REPORT_MAX_REASON);
$page    = is_string($input['page'] ?? null) ? trim($input['page']) : '';
$page    = preg_match('#^/[A-Za-z0-9/_.\-]{0,150}$#', $page) ? $page : '';

if ($excerpt === '') app_fail(422, 'invalid', 'Aucun texte à signaler.');

// Plateforme, pour l'équipe qui examine (agent « AssokitApp » ; Android l'ajoute à son agent)
$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
$is_app = function_exists('ak_is_mobile_app') ? ak_is_mobile_app() : (stripos($ua, 'AssokitApp') !== false);
$is_ios = $is_app && (function_exists('ak_is_ios_app') ? ak_is_ios_app() : (bool) preg_match('/iPhone|iPad|iPod/i', $ua));
$where  = $is_app ? ('l’application ' . ($is_ios ? 'iPhone' : (stripos($ua, 'Android') !== false ? 'Android' : 'mobile'))) : 'le site';

try {
    // Limite : 20 signalements par heure et par compte (comptés en base : exact, sans fichier temporaire)
    $st = $pdo->prepare("SELECT COUNT(*) FROM support_tickets
                          WHERE created_by_user_id = ? AND title LIKE ? AND created_at > (NOW() - INTERVAL 1 HOUR)");
    $st->execute([$uid, AK_AI_REPORT_TITLE . '%']);
    if ((int) $st->fetchColumn() >= AK_AI_REPORT_PER_HOUR) {
        app_fail(429, 'too_many', 'Vous avez envoyé beaucoup de signalements en peu de temps. Réessayez dans une heure, ou écrivez au support.');
    }

    ob_start();
    require_once __DIR__ . '/../support-helper.php';
    @require_once __DIR__ . '/../sa-permissions.php';
    @require_once __DIR__ . '/../resend-helper.php';
    ob_end_clean();

    $title = mb_substr(AK_AI_REPORT_TITLE . ' — ' . $sources[$source], 0, 190);
    $body  = 'Réponse de l’IA signalée depuis ' . $where . ".\n\n"
           . 'Écran : ' . $sources[$source] . "\n"
           . ($page !== '' ? 'Page : ' . $page . "\n" : '')
           . 'Signalé le ' . date('d/m/Y à H:i') . "\n\n"
           . "Texte signalé :\n« " . $excerpt . " »"
           . ($reason !== '' ? "\n\nMotif indiqué : " . $reason : "\n\nAucun motif indiqué.");

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO support_tickets
                (org_id, created_by_user_id, title, category, priority, status,
                 last_message_at, last_message_by, created_at)
            VALUES (?, ?, ?, 'other', 'high', 'open', NOW(), 'org', NOW())
        ")->execute([$org_id, $uid, $title]);
        $ticket_id = (int) $pdo->lastInsertId();
        $pdo->prepare("
            INSERT INTO support_messages
                (ticket_id, author_user_id, author_side, body, read_by_org, created_at)
            VALUES (?, ?, 'org', ?, 1, NOW())
        ")->execute([$ticket_id, $uid, $body]);
        if (function_exists('support_log_event')) support_log_event($ticket_id, $uid, 'created');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    // Alerte au support d'Assokit (e-mail + cloche), comme un ticket écrit dans Plus › Support
    try {
        if (function_exists('support_notify_new_message')) support_notify_new_message($ticket_id, $uid, 'org', $body);
    } catch (Throwable $e) {
        error_log('[api/app-ai-report] notify: ' . $e->getMessage());
    }
    // Espace de démonstration (DEMO F, démos commerciales) : les e-mails d'une session de démo sont
    // simulés (demo-guard.php), donc l'alerte ci-dessus ne part pas, et le ticket est effacé à la
    // remise à zéro. Un signalement fait là (souvent par un examinateur Apple ou Google) doit quand
    // même arriver à l'équipe : e-mail direct au support, « [DEMO] » dans l'objet, texte complet
    // dans le message (il ne renvoie pas au ticket).
    try {
        @require_once __DIR__ . '/../demo-guard.php';
        // Plafond : au plus 5 e-mails [DEMO] par espace et par heure (identifiants de démo publics)
        $ak_demo_recent = 0;
        try {
            $c = $pdo->prepare("SELECT COUNT(*) FROM support_tickets WHERE org_id = ? AND title LIKE ? AND created_at > NOW() - INTERVAL 1 HOUR");
            $c->execute([$org_id, AK_AI_REPORT_TITLE . '%']);
            $ak_demo_recent = (int) $c->fetchColumn();
        } catch (Throwable $e) {}
        if ($ak_demo_recent <= 5 && function_exists('ak_is_demo_org') && ak_is_demo_org($org_id) && function_exists('send_transactional_email')) {
            $org_name = '';
            try {
                $so = $pdo->prepare("SELECT name FROM organizations WHERE id = ?");
                $so->execute([$org_id]);
                $org_name = (string) $so->fetchColumn();
            } catch (Throwable $e) {}
            $h = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            $html = '<h2>Signalement d’une réponse de l’IA — espace de démonstration</h2>'
                  . '<p><strong>Espace :</strong> ' . $h($org_name !== '' ? $org_name : ('organisation #' . $org_id)) . ' (démo)</p>'
                  . '<p><strong>Compte :</strong> ' . $h($user['email'] ?? ('utilisateur #' . $uid)) . '</p>'
                  . '<p><strong>Ticket :</strong> #' . (int) $ticket_id . ', effacé à la prochaine remise à zéro de la démo : tout est recopié ici.</p>'
                  . '<p>' . nl2br($h($body)) . '</p>';
            ak_demo_public_form_mail(true);   // va seulement à l'équipe Assokit, jamais à un tiers
            try {
                $sent = send_transactional_email(
                    defined('AK_SUPPORT_EMAIL') ? AK_SUPPORT_EMAIL : 'contact@assokit.fr',
                    mb_substr('[DEMO] ' . $title, 0, 200),
                    $html,
                    ['tag' => 'ai_report_demo']
                );
                if (empty($sent['success'])) error_log('[api/app-ai-report] demo mail: ' . ($sent['error'] ?? 'échec'));
            } finally {
                ak_demo_public_form_mail(false);
            }
        }
    } catch (Throwable $e) {
        error_log('[api/app-ai-report] demo mail: ' . $e->getMessage());
    }

    echo json_encode(['ok' => true, 'ticket_id' => $ticket_id,
        'message' => 'Merci, notre équipe va examiner cette réponse. Vous suivez ce signalement dans '
                   . ($is_app ? 'Plus › Support.' : 'vos tickets de support.')], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[api/app-ai-report] ' . $e->getMessage());
    app_fail(500, 'server', 'Signalement non envoyé pour le moment. Réessayez dans un instant.');
}
