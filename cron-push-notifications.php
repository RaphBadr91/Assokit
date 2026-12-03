<?php
/**
 * cron-push-notifications.php — Envoie les notifications push (Expo) vers l'app mobile.
 * A lancer regulierement (ex: toutes les 5 minutes) via cron O2switch.
 * App-only : lit user_notifications + asso_push_tokens, envoie via l'API push Expo.
 * Données de chaque push : url (lien de la notification), notif_id (l'appli la marque lue au tap)
 * et target, la même cible que la liste de l'appli (notification-targets.php). Push regroupée :
 * target « notifications » (la liste).
 * NE MODIFIE PAS le site (aucune ecriture dans les tables du site).
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/notification-targets.php';
require_once __DIR__ . '/cron-lots.php';

// php-cgi (/usr/bin/php sur O2Switch) : PHP_SAPI vaut « cgi-fcgi », sans REQUEST_METHOD ; c'est aussi la ligne de commande
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD']) && !(defined('CRON_TOKEN') && CRON_TOKEN !== '' && is_string($_GET['cron_key'] ?? null) && hash_equals((string)CRON_TOKEN, $_GET['cron_key']))) {
    // Protection minimale si appele en HTTP
    http_response_code(403);
    exit('CLI only');
}

// Adresse de l'API push Expo (AK_EXPO_PUSH_URL : banc de test uniquement, jamais posée en production)
function expo_push_url(string $action = 'send'): string {
    $send = getenv('AK_EXPO_PUSH_URL') ?: 'https://exp.host/--/api/v2/push/send';
    return $action === 'send' ? $send : preg_replace('#/send$#', '/' . $action, $send);
}

/**
 * Envoie un lot de messages à Expo. Renvoie la réponse décodée ; en cas d'erreur passagère
 * (Expo injoignable, code 0, 429 ou 5xx, réponse illisible) : ['failed' => true] et une ligne
 * dans error_log — l'appelant n'avance alors PAS le curseur, le message repart au passage suivant.
 * Requête refusée pour de bon (4xx) : journalisée, non retentée (sinon renvoyée toutes les 5 min).
 */
function expo_push_send(array $messages, string $action = 'send'): array {
    if (empty($messages)) return [];
    $ch = curl_init(expo_push_url($action));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($action === 'send' ? array_values($messages) : $messages),
        CURLOPT_CONNECTTIMEOUT => 5,   // Expo injoignable : échec en 5 s, pas 30 s par jeton
        CURLOPT_TIMEOUT => 30,
    ]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $j = json_decode((string) $res, true);
    if ($code === 0 || $code === 429 || $code >= 500) {
        error_log("[cron-push] Expo $action HTTP $code " . mb_substr($err !== '' ? $err : (string) $res, 0, 200));
        return ['failed' => true];
    }
    if ($code >= 400) {
        error_log("[cron-push] Expo $action refusé HTTP $code " . mb_substr((string) $res, 0, 300));
        return is_array($j) ? $j : [];
    }
    if (!is_array($j) || !array_key_exists('data', $j)) {
        error_log("[cron-push] Expo $action réponse illisible HTTP $code " . mb_substr((string) $res, 0, 200));
        return ['failed' => true];
    }
    return $j;
}

/** Garde les identifiants des tickets Expo (accusés de réception lus au passage suivant). */
function expo_push_keep_tickets(PDO $pdo, array $resp, array $tokenIds): void {
    if (empty($resp['data']) || !is_array($resp['data'])) return;
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO asso_push_tickets (ticket_id, token_id, sent_at) VALUES (?, ?, NOW())");
        foreach (array_values($resp['data']) as $i => $d) {
            if (($d['status'] ?? '') === 'ok' && !empty($d['id']) && isset($tokenIds[$i])) {
                $ins->execute([mb_substr((string) $d['id'], 0, 64), (int) $tokenIds[$i]]);
            }
        }
    } catch (Throwable $e) { error_log('[cron-push tickets] ' . $e->getMessage()); }
}

// Table absente => rien a faire
try {
    $pdo->query("SELECT 1 FROM asso_push_tokens LIMIT 1");
} catch (Throwable $e) {
    echo "asso_push_tokens absente, rien a faire.\n";   // echo : STDOUT n'existe pas hors CLI (appel ?cron_key=)
    exit;
}

// Une seule exécution à la fois : sinon deux passages qui se chevauchent (Expo lent) envoient
// chaque notification deux fois. Verrou préfixé du nom de la base (cron-lots.php), libéré à la fin.
if (!ak_lot_demarrer($pdo, 'push-notifications', ['secondes' => 3600, 'max' => 1000000])) exit(0);

// Tickets Expo : relus 15 min plus tard (getReceipts). Sur iPhone, une app désinstallée
// (DeviceNotRegistered) ou une clé APNs absente/expirée (InvalidCredentials) n'apparaît que là.
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS asso_push_tickets (
            ticket_id VARCHAR(64) NOT NULL PRIMARY KEY,
            token_id INT NOT NULL,
            sent_at DATETIME NOT NULL,
            KEY idx_sent (sent_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Throwable $e) { error_log('[cron-push tickets] ' . $e->getMessage()); }

// Jetons des comptes encore actifs. Compte désactivé, supprimé ou disparu : son téléphone ne
// doit plus rien recevoir (extraits de messages sur l'écran verrouillé) — le jeton est retiré ;
// l'appli le réenregistre à la prochaine connexion si le compte est réactivé.
$tokens = $pdo->query("
    SELECT t.id, t.user_id, t.token, t.last_pushed_notif_id,
           CASE WHEN u.id IS NOT NULL AND u.is_active = 1 AND (u.deleted_at IS NULL OR u.deleted_at = '')
                THEN 1 ELSE 0 END AS user_alive
    FROM asso_push_tokens t
    LEFT JOIN users u ON u.id = t.user_id
")->fetchAll(PDO::FETCH_ASSOC);
$sent = 0; $dead = []; $failed = 0; $expoDown = false;

foreach ($tokens as $tk) {
    if (empty($tk['user_alive'])) { $dead[] = (int) $tk['id']; continue; }
    $uid = (int) $tk['user_id'];
    $last = (int) $tk['last_pushed_notif_id'];

    // Nouvelles notifications non lues depuis le dernier envoi
    $st = $pdo->prepare("
        SELECT id, notification_type, title, body, link_url, created_at
        FROM user_notifications
        WHERE user_id = ? AND id > ? AND is_read = 0
        ORDER BY id ASC LIMIT 10
    ");
    $st->execute([$uid, $last]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // Avancer le curseur au-dela de toutes les notifs (lues incluses) pour ne pas re-scanner
    $maxSt = $pdo->prepare("SELECT COALESCE(MAX(id),0) FROM user_notifications WHERE user_id = ?");
    $maxSt->execute([$uid]);
    $maxId = (int) $maxSt->fetchColumn();

    if ($rows) {
        $messages = [];
        if (count($rows) <= 3) {
            // Cible calculée pour CE compte (cockpit : Fondateur / super-admin seulement)
            $viewer = ak_notif_viewer_by_id($pdo, $uid);
            foreach ($rows as $r) {
                $messages[] = [
                    'to'    => $tk['token'],
                    'title' => (string) ($r['title'] ?: 'Assokit'),
                    'body'  => (string) ($r['body'] ?: ''),
                    'sound' => 'default',
                    'data'  => ak_notif_push_data($pdo, $r, $viewer),
                ];
            }
        } else {
            // Regroupe si beaucoup : le tap ouvre la liste des notifications
            $messages[] = [
                'to'    => $tk['token'],
                'title' => 'Assokit',
                'body'  => count($rows) . ' nouvelles notifications',
                'sound' => 'default',
                'data'  => ['url' => '/notifications', 'target' => ['screen' => 'notifications', 'label' => 'Voir les notifications']],
            ];
        }
        $resp = expo_push_send($messages);
        // Expo injoignable ou en erreur passagère : on s'arrête là (un délai par jeton sinon). Curseurs
        // inchangés pour ce jeton et les suivants : tout repart au passage suivant (5 min)
        if (!empty($resp['failed'])) { $failed += count($messages); $expoDown = true; break; }
        $sent += count($messages);
        expo_push_keep_tickets($pdo, $resp, array_fill(0, count($messages), (int) $tk['id']));

        // Detecte les tokens morts (DeviceNotRegistered). Toute autre erreur d'envoi (InvalidCredentials =
        // clé Apple APNs absente dans Expo, MessageTooBig…) est journalisée : sinon notification perdue en silence
        if (!empty($resp['data']) && is_array($resp['data'])) {
            foreach ($resp['data'] as $d) {
                if (!is_array($d) || ($d['status'] ?? '') !== 'error') continue;
                $kind = (string) ($d['details']['error'] ?? '');
                if ($kind === 'DeviceNotRegistered') {
                    $dead[] = (int) $tk['id'];
                } else {
                    error_log('[cron-push ticket] ' . ($kind !== '' ? $kind : '?') . ' ' . mb_substr((string) ($d['message'] ?? ''), 0, 200));
                }
            }
        }
    }

    if ($maxId > $last) {
        $pdo->prepare("UPDATE asso_push_tokens SET last_pushed_notif_id = ? WHERE id = ?")->execute([$maxId, (int) $tk['id']]);
    }
}

// Nettoyage des tokens morts
if ($dead) {
    $in = implode(',', array_map('intval', array_unique($dead)));
    $pdo->exec("DELETE FROM asso_push_tokens WHERE id IN ($in)");
}

/* ------------------------------------------------------------------ */
/*  RELANCES AUTOMATIQUES (proactives)                                 */
/*  Ex: rappeler au responsable d'un projet actif SANS facture         */
/*  d'ajouter ses factures. Throttle : 1 rappel / semaine / projet.    */
/* ------------------------------------------------------------------ */
$reminders = 0;
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS asso_push_reminder_log (
            user_id INT NOT NULL,
            reminder_key VARCHAR(80) NOT NULL,
            last_sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, reminder_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Projets actifs, avec responsable disposant d'un token, et 0 facture ; association ni
    // supprimée, ni résiliée, ni suspendue (l'utilisateur ne pourrait plus rien ajouter)
    $q = $pdo->query("
        SELECT p.id AS pid, p.name AS pname, p.referent_id AS uid, t.token AS token, t.id AS tid, f.org_id AS org_id
        FROM projects p
        JOIN folders f ON p.folder_id = f.id
        JOIN organizations o ON o.id = f.org_id
                    AND o.deleted_at IS NULL
                    AND COALESCE(o.status, '') NOT IN ('cancelled', 'suspended')
        JOIN asso_push_tokens t ON t.user_id = p.referent_id
        JOIN users u ON u.id = p.referent_id
                    AND u.org_id = f.org_id
                    AND u.is_active = 1
                    AND (u.deleted_at IS NULL OR u.deleted_at = '')
        WHERE p.status IN ('active','warning')
          AND (p.archived_at IS NULL OR p.archived_at = '0000-00-00 00:00:00')
          AND (f.archived_at IS NULL OR f.archived_at = '0000-00-00 00:00:00')
          AND p.referent_id IS NOT NULL AND p.referent_id > 0
          AND NOT EXISTS (SELECT 1 FROM project_invoices pi WHERE pi.project_id = p.id)
    ");
    // Expo injoignable : relances ni envoyées ni notées au carnet (reprises au passage suivant)
    $rows = ($q && !$expoDown) ? $q->fetchAll(PDO::FETCH_ASSOC) : [];

    $chk = $pdo->prepare("SELECT last_sent_at FROM asso_push_reminder_log WHERE user_id = ? AND reminder_key = ?");
    $ins = $pdo->prepare("INSERT INTO asso_push_reminder_log (user_id, reminder_key, last_sent_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE last_sent_at = NOW()");

    // Association en accès limité (lecture seule) : pas de relance non plus
    $apiPlan = __DIR__ . '/api/_app-plan.php';
    if (is_file($apiPlan)) { try { require_once $apiPlan; } catch (Throwable $e) {} }
    $roCache = [];

    // Tous les téléphones du compte reçoivent la relance ; le carnet est écrit une fois par (compte, projet)
    $rmsgs = []; $rtids = []; $logged = [];
    foreach ($rows as $r) {
        $oid = (int) $r['org_id'];
        if (!array_key_exists($oid, $roCache)) {
            $roCache[$oid] = function_exists('app_plan_readonly') ? app_plan_readonly($pdo, $oid) : false;
        }
        if ($roCache[$oid]) continue;
        $key = 'inv:' . (int) $r['pid'];
        $lk = (int) $r['uid'] . '|' . $key;
        if (!isset($logged[$lk])) {
            $chk->execute([(int) $r['uid'], $key]);
            $lastSent = $chk->fetchColumn();
            $logged[$lk] = !($lastSent && (time() - strtotime((string) $lastSent)) < 7 * 86400); // throttle 7 jours
        }
        if (!$logged[$lk]) continue;
        $rmsgs[] = [
            'to'    => $r['token'],
            'title' => '📸 ' . (string) $r['pname'],
            'body'  => 'Pensez à ajouter vos factures pour suivre le budget de ce projet.',
            'sound' => 'default',
            'data'  => ['url' => '/projet/' . (int) $r['pid']],
        ];
        $rtids[] = (int) $r['tid'];
    }
    foreach ($logged as $lk => $todo) {
        if (!$todo) continue;
        [$luid, $lkey] = explode('|', $lk, 2);
        $ins->execute([(int) $luid, $lkey]);
    }
    foreach (array_chunk($rmsgs, 90, true) as $chunk) {
        $resp = expo_push_send(array_values($chunk));
        if (!empty($resp['failed'])) continue;   // relance perdue cette semaine : sans gravité
        $reminders += count($chunk);
        $tids = array_values(array_intersect_key($rtids, $chunk));
        expo_push_keep_tickets($pdo, $resp, $tids);
        foreach (array_values(is_array($resp['data'] ?? null) ? $resp['data'] : []) as $i => $d) {
            if (!is_array($d) || ($d['status'] ?? '') !== 'error') continue;
            $kind = (string) ($d['details']['error'] ?? '');
            if ($kind === 'DeviceNotRegistered') {
                if (isset($tids[$i])) $pdo->prepare("DELETE FROM asso_push_tokens WHERE id = ?")->execute([$tids[$i]]);
            } else {
                error_log('[cron-push ticket] ' . ($kind !== '' ? $kind : '?') . ' ' . mb_substr((string) ($d['message'] ?? ''), 0, 200));
            }
        }
    }
} catch (Throwable $e) {
    error_log('[cron-push reminders] ' . $e->getMessage());
}

/* ------------------------------------------------------------------ */
/*  ACCUSÉS DE RÉCEPTION (getReceipts) des tickets de plus de 15 min   */
/* ------------------------------------------------------------------ */
$receiptDead = 0; $receiptErrors = 0;
try {
    $tq = $pdo->query("SELECT ticket_id, token_id FROM asso_push_tickets
                       WHERE sent_at < NOW() - INTERVAL 15 MINUTE ORDER BY sent_at LIMIT 3000");
    $tickets = ($tq && !$expoDown) ? $tq->fetchAll(PDO::FETCH_KEY_PAIR) : [];   // Expo injoignable : au passage suivant
    foreach (array_chunk($tickets, 300, true) as $chunk) {
        $resp = expo_push_send(['ids' => array_map('strval', array_keys($chunk))], 'getReceipts');
        if (!empty($resp['failed']) || !isset($resp['data']) || !is_array($resp['data'])) break;   // repris au passage suivant
        foreach ($resp['data'] as $tid => $rc) {
            if (($rc['status'] ?? '') !== 'error') continue;
            $kind = (string) ($rc['details']['error'] ?? '');
            if ($kind === 'DeviceNotRegistered' && isset($chunk[$tid])) {
                $pdo->prepare("DELETE FROM asso_push_tokens WHERE id = ?")->execute([(int) $chunk[$tid]]);
                $receiptDead++;
            } else {
                // InvalidCredentials = clé APNs (iPhone) ou FCM (Android) absente ou révoquée : AUCUNE push n'arrive
                $receiptErrors++;
                error_log('[cron-push receipt] ' . $kind . ' ' . mb_substr((string) ($rc['message'] ?? ''), 0, 200));
            }
        }
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $pdo->prepare("DELETE FROM asso_push_tickets WHERE ticket_id IN ($in)")->execute(array_map('strval', array_keys($chunk)));
    }
    // Expo garde les accusés 24 h : au-delà, inutile de les demander
    $pdo->exec("DELETE FROM asso_push_tickets WHERE sent_at < NOW() - INTERVAL 1 DAY");
} catch (Throwable $e) {
    error_log('[cron-push receipts] ' . $e->getMessage());
}

ak_lot_terminer($pdo);
echo "Push envoyes: $sent — en attente (Expo indisponible): $failed" . ($expoDown ? ' (passage interrompu, repris dans 5 min)' : '') . " — relances: $reminders — tokens morts supprimes: " . (count(array_unique($dead)) + $receiptDead)
    . ($receiptErrors ? " — erreurs d'accusés: $receiptErrors (voir error_log)" : '') . "\n";
