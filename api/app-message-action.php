<?php
/**
 * api/app-message-action.php — Modération d'un message depuis l'app (appui long) et le site.
 *
 * Règle 1.2 d'Apple (contenus des utilisateurs) et règle équivalente de Google Play : chaque
 * utilisateur doit pouvoir signaler un message, masquer les messages d'une personne, et un
 * administrateur doit pouvoir retirer un message.
 *
 *   kind = channel (défaut) : message d'un canal ou d'une conversation privée (channel_messages)
 *   kind = project          : message d'une discussion de projet (project_messages), isolé par
 *                             l'association du projet (projects → folders.org_id)
 *
 *   action = report : ouvre un ticket de support pré-rempli (canal ou projet, message, auteur,
 *                     extrait), dans les mêmes tables et avec la même alerte au support que
 *                     support-nouveau.php (Plus › Support). Le support d'Assokit le reçoit
 *                     comme tout ticket, et l'association le voit dans sa liste de tickets.
 *   action = delete : suppression douce (deleted_at). Canal : MÊMES RÈGLES que l'action « delete »
 *                     d'action-message-canal.php (l'auteur, ou un administrateur, sauf les messages
 *                     des agents de la mairie sur le canal « Suivi · Mairie »). Projet : l'auteur,
 *                     un administrateur ou un coordinateur (action-message.php, action delete).
 *   action = hide_author / unhide_author : « Masquer les messages de cette personne », par compte
 *                     (table user_hidden_authors, moderation-helpers.php), appliqué aux canaux, aux
 *                     messages privés et aux discussions de projet, sur le site et dans l'app.
 *                     Entrée : author_id (ou message_id + kind). unhide_author sans author_id :
 *                     tout réafficher.
 *   action = accept_cgu : enregistre l'acceptation des Conditions générales (tolérance zéro),
 *                     exigée avant d'écrire (api/app-send-message.php).
 *
 * L'app masque aussi localement (expo-secure-store) : les deux listes s'additionnent.
 *
 * Entrée JSON : { action, kind?, message_id?, author_id?, reason?, csrf }. Sortie : { ok, message }.
 */
require __DIR__ . '/_app-write-boot.php';   // session, compte actif, CSRF, $pdo, $user, $uid, $org_id, $input
@require_once __DIR__ . '/../rate-limit-helper.php';
require_once __DIR__ . '/../moderation-helpers.php';

$action     = (string) ($input['action'] ?? '');
$kind       = (string) ($input['kind'] ?? 'channel');
$message_id = (int) ($input['message_id'] ?? 0);

if (!in_array($action, ['report', 'delete', 'hide_author', 'unhide_author', 'accept_cgu'], true)) app_fail(422, 'invalid', 'Action inconnue.');
if (!in_array($kind, ['channel', 'project'], true)) app_fail(422, 'invalid', 'Type de message inconnu.');

// Conditions générales : rien d'autre à vérifier
if ($action === 'accept_cgu') {
    ak_cgu_accept($pdo, $uid);
    echo json_encode(['ok' => true, 'message' => 'Merci. Vous avez accepté les Conditions générales.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Réafficher (une personne ou toutes)
if ($action === 'unhide_author') {
    ak_unhide_author($pdo, $uid, max(0, (int) ($input['author_id'] ?? 0)));
    echo json_encode(['ok' => true, 'message' => 'Les messages sont de nouveau affichés.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Masquer une personne désignée directement (sans message)
if ($action === 'hide_author' && $message_id <= 0) {
    $r = ak_hide_author($pdo, $user, (int) ($input['author_id'] ?? 0));
    if ($r === 'self') app_fail(422, 'invalid', 'Vous ne pouvez pas masquer vos propres messages.');
    if ($r !== 'ok') app_fail($r === 'unavailable' ? 503 : 404, $r, $r === 'unavailable' ? 'Action indisponible pour le moment.' : 'Personne introuvable.');
    echo json_encode(['ok' => true, 'message' => 'Vous ne verrez plus les messages de cette personne. Vous pouvez les réafficher à tout moment.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($message_id <= 0) app_fail(422, 'invalid', 'Message manquant.');
// Discussions de projet : un suiveur (financeur externe) peut y accéder pour les projets qu'il suit
if ($kind === 'channel' && function_exists('is_follower') && is_follower()) app_fail(403, 'forbidden', 'La messagerie interne est réservée aux membres de l\'association.');

if (function_exists('ak_rate_limit_or_die')) {
    ak_rate_limit_or_die($action === 'report' ? 'app_msg_report' : 'app_msg_delete', $action === 'report' ? 10 : 60, 3600, (string) $uid);
}

try {
    if ($kind === 'project') {
        // Message d'une discussion de projet de l'association de la session (projects → folders.org_id)
        $st = $pdo->prepare("
            SELECT pm.id, pm.author_id AS user_id, pm.content, pm.created_at, pm.project_id,
                   p.name AS project_name, u.first_name, u.last_name
            FROM project_messages pm
            JOIN projects p ON p.id = pm.project_id
            JOIN folders f ON f.id = p.folder_id
            LEFT JOIN users u ON u.id = pm.author_id
            WHERE pm.id = ? AND f.org_id = ?" . ak_pm_alive_sql($pdo, 'pm') . "
            LIMIT 1
        ");
        $st->execute([$message_id, $org_id]);
        $msg = $st->fetch(PDO::FETCH_ASSOC);
        // Suiveur : seulement les projets qu'il suit (comme projet.php)
        if ($msg && function_exists('follower_can_access_project') && !follower_can_access_project((int) $msg['project_id'])) $msg = false;
        if (!$msg) app_fail(404, 'not_found', 'Ce message n’existe plus.');
    } else {
        // Le message, son canal (de l'association de la session) et son auteur
        $st = $pdo->prepare("
            SELECT cm.id, cm.user_id, cm.content, cm.created_at, cm.channel_id,
                   c.name AS channel_name, c.type AS channel_type, c.org_id, c.is_mairie_channel,
                   u.first_name, u.last_name, u.org_id AS author_org_id
            FROM channel_messages cm
            JOIN channels c ON c.id = cm.channel_id
            LEFT JOIN users u ON u.id = cm.user_id
            WHERE cm.id = ? AND cm.deleted_at IS NULL AND c.org_id = ? AND c.is_archived = 0
            LIMIT 1
        ");
        $st->execute([$message_id, $org_id]);
        $msg = $st->fetch(PDO::FETCH_ASSOC);
        if (!$msg) app_fail(404, 'not_found', 'Ce message n’existe plus.');

        // Canal privé : réservé à ses membres, comme la lecture (api/app-channel-messages.php)
        if ($msg['channel_type'] === 'private') {
            $m = $pdo->prepare("SELECT 1 FROM channel_members WHERE channel_id = ? AND user_id = ? LIMIT 1");
            $m->execute([(int) $msg['channel_id'], $uid]);
            if (!$m->fetchColumn() && ($user['role'] ?? '') !== 'admin') app_fail(403, 'forbidden', 'Vous n’avez pas accès à ce canal.');
        }
    }

    if ($action === 'hide_author') {
        $r = ak_hide_author($pdo, $user, (int) $msg['user_id']);
        if ($r === 'self') app_fail(422, 'invalid', 'Vous ne pouvez pas masquer vos propres messages.');
        if ($r !== 'ok') app_fail($r === 'unavailable' ? 503 : 404, $r, $r === 'unavailable' ? 'Action indisponible pour le moment.' : 'Personne introuvable.');
        echo json_encode(['ok' => true, 'message' => 'Vous ne verrez plus les messages de cette personne. Vous pouvez les réafficher à tout moment.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete' && $kind === 'project') {
        // Mêmes règles qu'action-message.php (action delete) : auteur, administrateur ou coordinateur
        $r = ak_pm_delete($pdo, $user, $message_id, $org_id);
        if ($r === 'permission') app_fail(403, 'permission', 'Seuls l’auteur du message, un administrateur et un coordinateur peuvent le supprimer.');
        if ($r !== 'ok') app_fail($r === 'unavailable' ? 503 : 404, $r, $r === 'unavailable' ? 'Suppression indisponible pour le moment.' : 'Ce message n’existe plus.');
        echo json_encode(['ok' => true, 'message' => 'Message supprimé.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete') {
        // Mêmes règles qu'action-message-canal.php (action delete)
        $is_admin = (($user['role'] ?? '') === 'admin');
        $is_mairie_agent_msg = !empty($msg['is_mairie_channel']) && (int) ($msg['author_org_id'] ?? 0) !== $org_id;
        $can_delete = ((int) $msg['user_id'] === $uid) || ($is_admin && !$is_mairie_agent_msg);
        if (!$can_delete) app_fail(403, 'permission', 'Seuls l’auteur du message et un administrateur peuvent le supprimer.');
        // Suppression douce : on garde l'historique pour les comptes rendus IA passés, comme le site
        $pdo->prepare("UPDATE channel_messages SET deleted_at = NOW() WHERE id = ?")->execute([$message_id]);
        echo json_encode(['ok' => true, 'message' => 'Message supprimé.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ---- report : ticket de support pré-rempli ----
    if ((int) $msg['user_id'] === $uid) app_fail(422, 'invalid', 'Vous ne pouvez pas signaler votre propre message.');
    ob_start();
    require_once __DIR__ . '/../support-helper.php';
    @require_once __DIR__ . '/../sa-permissions.php';
    @require_once __DIR__ . '/../resend-helper.php';
    ob_end_clean();

    $author  = trim(trim((string) ($msg['first_name'] ?? '')) . ' ' . trim((string) ($msg['last_name'] ?? '')));
    $excerpt = trim(preg_replace('/\s+/u', ' ', (string) $msg['content']));
    if (mb_strlen($excerpt) > 500) $excerpt = mb_substr($excerpt, 0, 497) . '…';
    $reason  = trim((string) ($input['reason'] ?? ''));
    if (mb_strlen($reason) > 1000) $reason = mb_substr($reason, 0, 1000);
    $where   = $kind === 'project'
        ? 'Projet : ' . (string) ($msg['project_name'] ?? '') . ' (identifiant ' . (int) $msg['project_id'] . ', discussion du projet)'
        : 'Canal : ' . (string) ($msg['channel_name'] ?? '') . ' (identifiant ' . (int) $msg['channel_id'] . ')';
    $from_web = (($input['source'] ?? '') === 'web');   // bouton « Signaler » du site (messages.php, projet.php)

    $title = mb_substr('Signalement d’un message — ' . ($kind === 'project'
        ? 'projet « ' . (string) ($msg['project_name'] ?? '') . ' »'
        : '#' . (string) ($msg['channel_name'] ?? '')), 0, 190);
    $body  = 'Message signalé depuis ' . ($from_web ? 'le site' : 'l\'application') . ".\n\n"
           . $where . "\n"
           . 'Message : identifiant ' . (int) $msg['id'] . ', écrit le ' . date('d/m/Y à H:i', strtotime((string) $msg['created_at']) ?: time()) . "\n"
           . 'Auteur : ' . ($author !== '' ? $author : 'inconnu') . ' (compte ' . (int) $msg['user_id'] . ")\n\n"
           . "Extrait :\n« " . $excerpt . " »"
           . ($reason !== '' ? "\n\nMotif indiqué : " . $reason : '');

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
        error_log('[api/app-message-action] notify: ' . $e->getMessage());
    }

    echo json_encode(['ok' => true, 'ticket_id' => $ticket_id,
        'message' => 'Merci. Le message est signalé à l’équipe Assokit, qui l’examine. Vous suivez ce signalement dans '
                   . ($from_web ? 'vos tickets de support (/support-tickets).' : 'Plus › Support.')], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[api/app-message-action] ' . $e->getMessage());
    app_fail(500, 'server', 'Action impossible pour le moment. Réessayez dans un instant.');
}
