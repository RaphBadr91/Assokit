<?php
/**
 * ============================================================
 * ASSOKIT — Messages (canaux type Slack)
 * ============================================================
 * Page principale de messagerie :
 *   - Sidebar gauche : liste des canaux accessibles
 *   - Zone principale : messages du canal sélectionné
 *   - Actions admin : créer/gérer canaux
 * ============================================================
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-layout.php';
require_once __DIR__ . '/notification-helpers.php';
// Modération (règle 1.2 d'Apple, politique Google Play) : signaler, masquer une personne, CGU
require_once __DIR__ . '/moderation-helpers.php';

require_login();
$current = current_user();
$org_id = (int)$current['org_id'];
if ($org_id <= 0) { header('Location: /dashboard'); exit; }  // compte sans association (agent de collectivité) : pas d'« org 0 » partagée
$user_id = (int)$current['id'];
$is_admin = ($current['role'] === 'admin');
$is_coord = ($current['role'] === 'coordinator');
$is_admin_or_coord = $is_admin || $is_coord;

// Suiveurs (financeurs externes) : la messagerie interne de l'association ne les concerne pas
// (entrée masquée dans le menu, aucune notification) — ils ne voient que les projets qu'ils suivent.
if (is_follower()) {
    header('Location: /projets');
    exit;
}

// Admin nommé après le rattachement à une mairie : il rejoint le canal « Suivi · Mairie »
if ($is_admin && is_file(__DIR__ . '/includes-mairie-channels.php')) {
    require_once __DIR__ . '/includes-mairie-channels.php';
    if (function_exists('sync_mairie_channels_for_org_admin')) {
        try { sync_mairie_channels_for_org_admin($pdo, $user_id, $org_id); }
        catch (Throwable $e) { error_log('[messages] sync mairie : ' . $e->getMessage()); }
    }
}

// ==========================================================
// Message interne (/messages?user={id}, lien « Message interne » de la fiche adhérent) :
// ouvre la conversation privée à deux, ou la crée (canal privé « dm-{min}-{max} »)
// ==========================================================
if (!empty($_GET['user']) && empty($_GET['c'])) {
    $dm_target_id = (int)$_GET['user'];
    if ($dm_target_id === $user_id) {
        header('Location: /messages');
        exit;
    }
    // Destinataire : même association, actif, non supprimé, pas suiveur (sans accès à la messagerie)
    $st = $pdo->prepare("SELECT id, first_name, last_name FROM users
                         WHERE id = ? AND org_id = ? AND is_active = 1 AND deleted_at IS NULL
                           AND (role IS NULL OR role <> 'follower') LIMIT 1");
    $st->execute([$dm_target_id, $org_id]);
    $dm_target = $st->fetch();
    if (!$dm_target) {
        header('Location: /messages?error=dm_user');
        exit;
    }
    $dm_pair = [min($user_id, $dm_target_id), max($user_id, $dm_target_id)];
    $dm_base_slug = 'dm-' . $dm_pair[0] . '-' . $dm_pair[1];

    // Conversation existante : canal privé « dm-… » actif dont les deux personnes sont les seuls membres
    $st = $pdo->prepare("
        SELECT c.slug FROM channels c
        WHERE c.org_id = ? AND c.type = 'private' AND c.is_archived = 0
          AND (c.slug = ? OR c.slug LIKE ?)
          AND (SELECT COUNT(*) FROM channel_members cm WHERE cm.channel_id = c.id) = 2
          AND EXISTS (SELECT 1 FROM channel_members cm WHERE cm.channel_id = c.id AND cm.user_id = ?)
          AND EXISTS (SELECT 1 FROM channel_members cm WHERE cm.channel_id = c.id AND cm.user_id = ?)
        ORDER BY c.id ASC LIMIT 1
    ");
    $st->execute([$org_id, $dm_base_slug, $dm_base_slug . '-%', $dm_pair[0], $dm_pair[1]]);
    $dm_slug = $st->fetchColumn();

    if (!$dm_slug) {
        try {
            $pdo->beginTransaction();
            // Slug libre (une ancienne conversation archivée garde le sien)
            $dm_slug = $dm_base_slug;
            $check = $pdo->prepare("SELECT id FROM channels WHERE org_id = ? AND slug = ?");
            for ($n = 2; ; $n++) {
                $check->execute([$org_id, $dm_slug]);
                if (!$check->fetch()) break;
                $dm_slug = $dm_base_slug . '-' . $n;
            }
            $pos_stmt = $pdo->prepare("SELECT COALESCE(MAX(position), 0) + 1 FROM channels WHERE org_id = ?");
            $pos_stmt->execute([$org_id]);
            $dm_name = mb_substr(trim($current['first_name'] . ' ' . $current['last_name']) . ' · '
                       . trim($dm_target['first_name'] . ' ' . $dm_target['last_name']), 0, 120);
            $pdo->prepare("INSERT INTO channels (org_id, created_by, name, slug, description, icon, color_theme, type, position, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, 'gray', 'private', ?, NOW())")
                ->execute([$org_id, $user_id, $dm_name, $dm_slug, 'Conversation privée', '💬', (int)$pos_stmt->fetchColumn()]);
            $dm_channel_id = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT INTO channel_members (channel_id, user_id, role) VALUES (?, ?, ?)");
            $ins->execute([$dm_channel_id, $user_id, 'moderator']);
            $ins->execute([$dm_channel_id, $dm_target_id, 'member']);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[messages] conversation privée : ' . $e->getMessage());
            header('Location: /messages?error=dm_user');
            exit;
        }
    }
    header('Location: /messages?c=' . urlencode((string)$dm_slug));
    exit;
}

// « Masquer les messages de cette personne » : liste du compte (réversible, voir la colonne des canaux)
$hidden_authors = ak_hidden_authors($pdo, $user_id);
$hidden_sql_cm = ak_hidden_authors_sql($pdo, $user_id, 'cm.user_id');

// ==========================================================
// Charger tous les canaux accessibles à l'utilisateur
// ==========================================================
// - Canaux publics / annonces : visibles par tous les membres de l'org
// - Canaux privés : visibles uniquement si l'utilisateur est dans channel_members
$stmt = $pdo->prepare("
    SELECT c.*,
           (SELECT COUNT(*) FROM channel_messages cm WHERE cm.channel_id = c.id AND cm.deleted_at IS NULL) AS msg_count,
           (SELECT MAX(id) FROM channel_messages WHERE channel_id = c.id AND deleted_at IS NULL) AS last_msg_id,
           (SELECT last_read_message_id FROM channel_reads WHERE channel_id = c.id AND user_id = ?) AS last_read_id
    FROM channels c
    WHERE c.org_id = ?
      AND c.is_archived = 0
      AND (
        c.type IN ('public', 'announce')
        OR EXISTS (SELECT 1 FROM channel_members cm WHERE cm.channel_id = c.id AND cm.user_id = ?)
      )
    ORDER BY c.position ASC, c.name ASC
");
$stmt->execute([$user_id, $org_id, $user_id]);
$channels = $stmt->fetchAll();

// ==========================================================
// Déterminer le canal actif
// ==========================================================
$active_slug = $_GET['c'] ?? null;
$active_channel = null;
if ($active_slug) {
    foreach ($channels as $c) {
        if ($c['slug'] === $active_slug) { $active_channel = $c; break; }
    }
} elseif (!empty($_GET['channel'])) {
    // Liens envoyés par la mairie (/messages?channel={id}) : même résolution, parmi les canaux accessibles
    foreach ($channels as $c) {
        if ((int)$c['id'] === (int)$_GET['channel']) { $active_channel = $c; $active_slug = $c['slug']; break; }
    }
}
if (!$active_channel && !empty($channels)) {
    $active_channel = $channels[0];
    $active_slug = $active_channel['slug'];
}

// ==========================================================
// Marquer comme lu + charger les messages du canal actif
// ==========================================================
$messages = [];
$last_loaded_id = 0;
if ($active_channel) {
    // Charger les 100 derniers messages (les plus récents), affichés dans l'ordre chronologique
    $stmt = $pdo->prepare("
        SELECT cm.*, u.first_name, u.last_name, u.role, u.avatar_color,
               u.parent_org_id AS author_parent_org_id, u.org_id AS author_org_id,
               rcm.content AS reply_to_content,
               rcm.deleted_at AS reply_to_deleted,
               rcm.user_id AS reply_to_user_id,
               ru.first_name AS reply_to_first_name,
               ru.last_name AS reply_to_last_name
        FROM channel_messages cm
        JOIN users u ON cm.user_id = u.id
        LEFT JOIN channel_messages rcm ON cm.reply_to_message_id = rcm.id
        LEFT JOIN users ru ON rcm.user_id = ru.id
        WHERE cm.channel_id = ?
          AND cm.deleted_at IS NULL" . $hidden_sql_cm . "
        ORDER BY cm.created_at DESC, cm.id DESC
        LIMIT 100
    ");
    $stmt->execute([$active_channel['id']]);
    $messages = array_reverse($stmt->fetchAll());

    // Messages de personnes masquées dans ce canal (bandeau « N messages masqués · Réafficher »)
    $hidden_in_channel = 0;
    if ($hidden_authors) {
        $hq = $pdo->prepare("SELECT COUNT(*) FROM channel_messages WHERE channel_id = ? AND deleted_at IS NULL
                             AND user_id IN (" . implode(',', array_map('intval', array_keys($hidden_authors))) . ")");
        $hq->execute([$active_channel['id']]);
        $hidden_in_channel = (int)$hq->fetchColumn();
    }

    // Marquer le canal comme lu jusqu'à son dernier message (même repère que le compteur de non-lus)
    if (!empty($messages)) {
        $last_loaded_id = max(array_map('intval', array_column($messages, 'id')));
        $last_id = max($last_loaded_id, (int)($active_channel['last_msg_id'] ?? 0));
        $pdo->prepare("
            INSERT INTO channel_reads (channel_id, user_id, last_read_message_id, last_read_at)
            VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE last_read_message_id = GREATEST(COALESCE(last_read_message_id, 0), VALUES(last_read_message_id)), last_read_at = NOW()
        ")->execute([$active_channel['id'], $user_id, $last_id]);
    }
    // Canal lu : ses notifications (messages, mentions) sont soldées, et seulement elles
    ak_channel_notifs_mark_read($pdo, $user_id, $active_channel);
}

// ==========================================================
// Admins : canaux archivés (à restaurer) et canaux privés dont ils ne sont pas membres
// (sinon un canal passé en privé sans membres devient introuvable)
// ==========================================================
$admin_other_channels = [];
if ($is_admin) {
    try {
        $stmt = $pdo->prepare("
            SELECT c.* FROM channels c
            WHERE c.org_id = ?
              AND (c.is_archived = 1
                   OR (c.type = 'private' AND NOT EXISTS (SELECT 1 FROM channel_members cm WHERE cm.channel_id = c.id AND cm.user_id = ?)))
            ORDER BY c.is_archived ASC, c.name ASC
        ");
        $stmt->execute([$org_id, $user_id]);
        foreach ($stmt->fetchAll() as $c) {
            // Le canal « Suivi · Mairie » est géré par Assokit (rattachement de la mairie), pas depuis ici
            if (!empty($c['is_mairie_channel'])) continue;
            // Conversations privées à deux (« Message interne ») : elles ne regardent que leurs participants
            if (empty($c['is_archived']) && preg_match('/^dm-\d+-\d+(-\d+)?$/', (string)$c['slug'])) continue;
            $admin_other_channels[] = $c;
        }
    } catch (Throwable $e) {
        $admin_other_channels = [];
    }
}

// Bandeau de retour après une action (création, modification, archivage…)
$flash_ok = null;
$flash_err = null;
if (isset($_GET['created']))       $flash_ok = 'Canal créé.';
elseif (isset($_GET['updated']))   $flash_ok = 'Canal mis à jour.';
elseif (isset($_GET['archived']))  $flash_ok = 'Canal archivé. Vous pouvez le restaurer depuis « Canaux archivés ou privés », sous la liste des canaux.';
elseif (isset($_GET['restored']))  $flash_ok = 'Canal restauré.';
elseif (isset($_GET['deleted']))   $flash_ok = isset($_GET['c']) ? 'Message supprimé.' : 'Canal supprimé.';
elseif (isset($_GET['hidden']))    $flash_ok = 'Vous ne verrez plus les messages de cette personne (canaux, messages privés, discussions de projet). Vous pouvez les réafficher depuis « Personnes masquées », sous la liste des canaux.';
elseif (isset($_GET['unhidden']))  $flash_ok = 'Les messages sont de nouveau affichés.';
$errors_map = [
    'not_admin'     => 'Cette action est réservée aux administrateurs.',
    'csrf'          => 'Session expirée, veuillez réessayer.',
    'notfound'      => 'Canal ou message introuvable.',
    'invalid'       => 'Informations manquantes ou invalides.',
    'no_write'      => 'Vous ne pouvez pas écrire dans ce canal.',
    'too_long'      => 'Message trop long (8 000 caractères maximum).',
    'permission'    => 'Vous ne pouvez pas supprimer ce message.',
    'mairie_locked' => 'Ce canal de suivi avec la mairie est géré par Assokit : il ne peut pas être modifié, archivé ni supprimé.',
    'dm_user'       => 'Impossible d’ouvrir une conversation avec cette personne : elle n’a pas (ou plus) accès à la messagerie.',
    'cgu'           => 'Acceptez d’abord les Conditions générales (case ci-dessous) pour écrire.',
];
if (!empty($_GET['error'])) $flash_err = $errors_map[$_GET['error']] ?? 'Une erreur est survenue.';

// ==========================================================
// [NEW] Charger les membres mentionnables (pour autocomplete @)
// ==========================================================
$mention_targets = [];
if ($active_channel) {
    try {
        if ($active_channel['type'] === 'private') {
            // Canal privé : seulement les membres du canal + admins
            $stmt = $pdo->prepare("
                SELECT DISTINCT u.id, u.first_name, u.last_name, u.role, u.avatar_color
                FROM users u
                WHERE u.is_active = 1 AND u.org_id = :org_id
                  AND (u.deleted_at IS NULL OR u.deleted_at = '')
                  AND (u.role IS NULL OR u.role <> 'follower')
                  AND (
                      u.id IN (SELECT user_id FROM channel_members WHERE channel_id = :cid)
                      OR u.role = 'admin'
                  )
                ORDER BY u.first_name ASC
            ");
            $stmt->execute([':org_id' => $org_id, ':cid' => $active_channel['id']]);
        } else {
            // Canal public/annonces : tous les membres actifs de l'org (hors suiveurs, sans accès à la messagerie)
            $stmt = $pdo->prepare("
                SELECT id, first_name, last_name, role, avatar_color
                FROM users
                WHERE is_active = 1 AND org_id = ?
                  AND (deleted_at IS NULL OR deleted_at = '')
                  AND (role IS NULL OR role <> 'follower')
                ORDER BY first_name ASC
            ");
            $stmt->execute([$org_id]);
        }
        $mention_targets = $stmt->fetchAll();
    } catch (Throwable $e) {
        $mention_targets = [];
    }
}

// ==========================================================
// Déterminer si l'utilisateur peut écrire dans ce canal
// ==========================================================
$can_write = false;
if ($active_channel) {
    if ($active_channel['type'] === 'announce') {
        // Annonces : admin et coordinateur uniquement
        $can_write = $is_admin_or_coord;
    } elseif ($active_channel['type'] === 'private') {
        // Privé : membre du canal ou admin
        if ($is_admin) {
            $can_write = true;
        } else {
            $check = $pdo->prepare("SELECT id FROM channel_members WHERE channel_id = ? AND user_id = ?");
            $check->execute([$active_channel['id'], $user_id]);
            $can_write = (bool)$check->fetch();
        }
    } else {
        // Public : tout le monde peut écrire
        $can_write = true;
    }
}

// Conditions générales (tolérance zéro) acceptées avant d'écrire : encadré à la place de la saisie
$cgu_ok = !$can_write || ak_cgu_accepted($pdo, $user_id);

// ==========================================================
// Helpers
// ==========================================================
function channel_type_icon($type) {
    if ($type === 'private') return '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';
    if ($type === 'announce') return '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>';
    return '<span style="font-size: 13px;">#</span>';
}

function user_avatar_color($color) {
    $colors = [
        'blue' => '#4F80BD',
        'purple' => '#7F77DD',
        'amber' => '#EF9F27',
        'pink' => '#D77CA0',
        'teal' => '#2AAE89',
        'green' => '#059669',
        'red' => '#B91C1C',
        'gray' => '#78716C',
    ];
    return $colors[$color] ?? '#78716C';
}

function format_msg_time($datetime) {
    $ts = strtotime($datetime);
    $today = strtotime(date('Y-m-d'));
    $yesterday = strtotime('-1 day', $today);

    if ($ts >= $today) return date('H:i', $ts);
    if ($ts >= $yesterday) return 'Hier ' . date('H:i', $ts);
    return date('d/m/Y H:i', $ts);
}

function format_day_separator($datetime) {
    $ts = strtotime($datetime);
    $today = strtotime(date('Y-m-d'));
    $yesterday = strtotime('-1 day', $today);
    $ts_day = strtotime(date('Y-m-d', $ts));

    if ($ts_day === $today) return "Aujourd'hui";
    if ($ts_day === $yesterday) return "Hier";

    $days = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];
    $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return $days[(int)date('N', $ts) - 1] . ' ' . (int)date('j', $ts) . ' ' . $months[(int)date('n', $ts) - 1];
}

// Formatage minimal markdown (gras et italique uniquement, le reste échappé)
function format_msg_content($content) {
    $safe = htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // **gras**
    $safe = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $safe);
    // *italique*
    $safe = preg_replace('/(?<!\*)\*([^\*\s][^\*]*?)\*(?!\*)/', '<em>$1</em>', $safe);
    // @mentions surlignées (NEW)
    $safe = preg_replace_callback(
        '/(@[a-zA-ZÀ-ÿ][a-zA-ZÀ-ÿ\.\-]+)/u',
        function($m) {
            return '<span style="background:var(--ai-light,#EEF2FF); color:var(--ai-dark,#4338CA); padding:1px 6px; border-radius:5px; font-weight:600;">' . $m[1] . '</span>';
        },
        $safe
    );
    // Liens bruts cliquables
    $safe = preg_replace('#(https?://[^\s<]+)#i', '<a href="$1" target="_blank" rel="noopener" style="color:var(--acc);text-decoration:underline;">$1</a>', $safe);
    return $safe;
}

render_head('Messages' . ($active_channel ? ' · ' . $active_channel['name'] : ''));
render_sidebar('messages');
?>

<main class="main">

  <nav class="crumbs">
    <a href="/dashboard">Dashboard</a>
    <span class="sep">›</span>
    <span class="current">Messages<?php if ($active_channel): ?> <span class="sep">›</span> <?= h($active_channel['name']) ?><?php endif; ?></span>
  </nav>

  <?php if ($flash_err): ?>
    <div class="alert alert-error"><?= h($flash_err) ?></div>
  <?php elseif ($flash_ok): ?>
    <div class="alert alert-success">✅ <?= h($flash_ok) ?></div>
  <?php endif; ?>

  <div class="msg-layout">

    <!-- ========== SIDEBAR CANAUX ========== -->
    <aside class="msg-channels">
      <div class="msg-channels-head">
        <div class="msg-channels-title">Canaux</div>
        <button type="button" class="msg-close" aria-label="Fermer la liste des canaux" title="Fermer"
          onclick="document.querySelector('.msg-channels').classList.remove('mobile-open')">✕</button>
        <?php if ($is_admin): ?>
          <a href="/nouveau-canal" class="msg-btn-new-channel" title="Créer un canal">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
          </a>
        <?php endif; ?>
      </div>

      <div class="msg-channels-list">
        <?php if (empty($channels)): ?>
          <div style="padding: 20px; text-align: center; color: var(--ink-3); font-size: 12.5px;">
            Aucun canal pour l'instant.
            <?php if ($is_admin): ?>
              <br><a href="/nouveau-canal" style="color: var(--acc); font-weight: 500;">Créer le premier canal</a>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <?php foreach ($channels as $c):
            $is_active = ($active_channel && $c['id'] == $active_channel['id']);
            $unread = 0;
            if (!empty($c['last_msg_id']) && (empty($c['last_read_id']) || $c['last_msg_id'] > $c['last_read_id'])) {
                // Compter les non-lus
                $stmt_u = $pdo->prepare("SELECT COUNT(*) FROM channel_messages cm WHERE cm.channel_id = ? AND cm.id > ? AND cm.user_id != ? AND cm.deleted_at IS NULL" . $hidden_sql_cm);
                $stmt_u->execute([$c['id'], (int)($c['last_read_id'] ?? 0), $user_id]);
                $unread = (int)$stmt_u->fetchColumn();
            }
          ?>
          <a href="/messages?c=<?= h($c['slug']) ?>" class="msg-channel-link <?= $is_active ? 'active' : '' ?>">
            <span class="msg-channel-icon"><?= h($c['icon'] ?: '#') ?></span>
            <span class="msg-channel-name"><?= h($c['name']) ?></span>
            <?php if ($c['type'] !== 'public'): ?>
              <span class="msg-channel-type-icon" title="<?= $c['type'] === 'private' ? 'Privé' : 'Annonces' ?>">
                <?= channel_type_icon($c['type']) ?>
              </span>
            <?php endif; ?>
            <?php if ($unread > 0 && !$is_active): ?>
              <span class="msg-channel-badge"><?= $unread > 99 ? '99+' : $unread ?></span>
            <?php endif; ?>
          </a>
          <?php endforeach; ?>
        <?php endif; ?>

        <?php if (!empty($hidden_authors)): ?>
          <details class="msg-channels-other msg-hidden-people"<?= isset($_GET['hidden']) ? ' open' : '' ?>>
            <summary>Personnes masquées (<?= count($hidden_authors) ?>)</summary>
            <?php foreach ($hidden_authors as $ha_id => $ha_name): ?>
              <form method="POST" action="/action-message-canal" class="msg-hidden-row">
                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="unhide_author">
                <input type="hidden" name="author_id" value="<?= (int)$ha_id ?>">
                <input type="hidden" name="back" value="/messages<?= $active_slug ? '?c=' . h(urlencode((string)$active_slug)) : '' ?>">
                <span class="msg-channel-name"><?= h($ha_name) ?></span>
                <button type="submit" class="msg-hidden-btn" title="Réafficher les messages de <?= h($ha_name) ?>">Réafficher</button>
              </form>
            <?php endforeach; ?>
          </details>
        <?php endif; ?>

        <?php if (!empty($admin_other_channels)): ?>
          <details class="msg-channels-other"<?= isset($_GET['archived']) ? ' open' : '' ?>>
            <summary>Canaux archivés ou privés (<?= count($admin_other_channels) ?>)</summary>
            <?php foreach ($admin_other_channels as $oc): ?>
              <a href="/canal/<?= h($oc['slug']) ?>/parametres" class="msg-channel-link" title="Ouvrir les paramètres du canal">
                <span class="msg-channel-icon"><?= h($oc['icon'] ?: '#') ?></span>
                <span class="msg-channel-name"><?= h($oc['name']) ?></span>
                <span class="msg-channel-type-icon"><?= !empty($oc['is_archived']) ? 'archivé' : '🔒 sans vous' ?></span>
              </a>
            <?php endforeach; ?>
          </details>
        <?php endif; ?>
      </div>
    </aside>

    <!-- ========== ZONE CHAT ========== -->
    <section class="msg-main">

      <?php if (!$active_channel): ?>
        <div class="msg-empty">
          <div class="msg-empty-icon" style="color:#64748B"><?= ak_icon('message', 44, '1.5') ?></div>
          <div class="msg-empty-title">Aucun canal sélectionné</div>
          <div class="msg-empty-desc">Sélectionnez un canal dans la colonne de gauche pour voir les messages.</div>
        </div>
      <?php else: ?>

        <!-- Header du canal -->
        <header class="msg-head">
          <button type="button" class="btn btn-ghost msg-toggle" aria-label="Afficher les canaux" title="Canaux" onclick="document.querySelector('.msg-channels').classList.toggle('mobile-open')" style="padding:8px 10px; margin-right:8px;">☰</button>
          <div class="msg-head-icon"><?= h($active_channel['icon'] ?: '💬') ?></div>
          <div class="msg-head-info">
            <div class="msg-head-name">
              <?= h($active_channel['name']) ?>
              <?php if ($active_channel['type'] === 'private'): ?>
                <span style="font-size: 11px; color: var(--ink-3); font-weight: 400; padding: 2px 6px; background: var(--bg-2); border-radius: 4px;">🔒 Privé</span>
              <?php elseif ($active_channel['type'] === 'announce'): ?>
                <span style="font-size: 11px; color: var(--ink-3); font-weight: 400; padding: 2px 6px; background: var(--bg-2); border-radius: 4px;">📣 Annonces</span>
              <?php endif; ?>
            </div>
            <?php if (!empty($active_channel['description'])): ?>
              <div class="msg-head-desc"><?= h($active_channel['description']) ?></div>
            <?php endif; ?>
          </div>
          <div class="msg-head-actions">
            <?php if ($is_admin): ?>
              <a href="/canal/<?= h($active_channel['slug']) ?>/parametres" class="msg-head-btn" title="Paramètres du canal">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
              Paramètres
              </a>
            <?php endif; ?>
          </div>
        </header>

        <!-- Liste des messages -->
        <div class="msg-list" id="msgList">
          <?php if (!empty($hidden_in_channel)): ?>
            <div class="msg-day-sep msg-hidden-note">
              <span class="msg-day-sep-label"><?= (int)$hidden_in_channel ?> message<?= $hidden_in_channel > 1 ? 's' : '' ?> de personnes masquées
                · <a href="#" onclick="var d=document.querySelector('.msg-hidden-people'); if(d){d.open=true; d.scrollIntoView({block:'center'}); document.querySelector('.msg-channels').classList.add('mobile-open');} return false;">Réafficher</a></span>
            </div>
          <?php endif; ?>
          <?php if (empty($messages)): ?>
            <div class="msg-empty">
              <div class="msg-empty-icon"><?= h($active_channel['icon'] ?: '💬') ?></div>
              <div class="msg-empty-title">Bienvenue dans <?= h($active_channel['name']) ?> !</div>
              <div class="msg-empty-desc">Aucun message pour l'instant. Soyez le premier à écrire quelque chose.</div>
            </div>
          <?php else:
            if ((int)($active_channel['msg_count'] ?? 0) > count($messages)): ?>
            <div class="msg-day-sep">
              <span class="msg-day-sep-label">Seuls les <?= count($messages) ?> messages les plus récents sont affichés</span>
            </div>
          <?php endif;
            $last_day = null;
            foreach ($messages as $msg):
              $msg_day = date('Y-m-d', strtotime($msg['created_at']));
              if ($msg_day !== $last_day):
                $last_day = $msg_day;
          ?>
            <div class="msg-day-sep">
              <span class="msg-day-sep-label"><?= h(format_day_separator($msg['created_at'])) ?></span>
            </div>
          <?php endif; ?>

            <div class="msg-item" data-msg-id="<?= (int)$msg['id'] ?>">
              <div class="msg-avatar" style="background: <?= user_avatar_color($msg['avatar_color'] ?? 'gray') ?>">
                <?= h(strtoupper(mb_substr($msg['first_name'], 0, 1) . mb_substr($msg['last_name'], 0, 1))) ?>
              </div>
              <div class="msg-body">
                <div class="msg-header">
                  <span class="msg-author"><?= h($msg['first_name'] . ' ' . $msg['last_name']) ?></span>
                  <?php if (!empty($msg['author_parent_org_id'])): ?>
                    <span class="msg-author-role mairie">Mairie</span>
                  <?php elseif ($msg['role'] === 'admin'): ?>
                    <span class="msg-author-role">admin</span>
                  <?php elseif ($msg['role'] === 'coordinator'): ?>
                    <span class="msg-author-role">coord</span>
                  <?php endif; ?>
                  <span class="msg-time"><?= h(format_msg_time($msg['created_at'])) ?></span>
                  <?php if ($msg['is_edited']): ?>
                    <span class="msg-edited">(modifié)</span>
                  <?php endif; ?>
                </div>
                <?php if (!empty($msg['reply_to_message_id']) && isset($hidden_authors[(int)($msg['reply_to_user_id'] ?? 0)])): ?>
                  <div class="msg-quote msg-quote-deleted">↩ Message masqué</div>
                <?php elseif (!empty($msg['reply_to_message_id']) && !empty($msg['reply_to_content']) && empty($msg['reply_to_deleted'])): ?>
                  <div class="msg-quote" onclick="scrollToMsg(<?= (int)$msg['reply_to_message_id'] ?>)" title="Voir le message d'origine">
                    <div class="msg-quote-author">↩ <?= h(trim(($msg['reply_to_first_name'] ?? '') . ' ' . ($msg['reply_to_last_name'] ?? ''))) ?></div>
                    <div class="msg-quote-content"><?= h(mb_substr($msg['reply_to_content'], 0, 120)) ?><?= mb_strlen($msg['reply_to_content']) > 120 ? '…' : '' ?></div>
                  </div>
                <?php elseif (!empty($msg['reply_to_message_id'])): ?>
                  <div class="msg-quote msg-quote-deleted">↩ Message supprime</div>
                <?php endif; ?>
                <div class="msg-content"><?= format_msg_content($msg['content']) ?></div>
              </div>

              <div class="msg-actions-inline">
                <button type="button" class="msg-action-btn"
                        onclick='setReplyTo(<?= (int)$msg["id"] ?>, <?= htmlspecialchars(json_encode(trim($msg["first_name"] . " " . $msg["last_name"])), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode(mb_substr($msg["content"], 0, 120)), ENT_QUOTES) ?>)'
                        title="Repondre">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/></svg>
                </button>
                <?php if ((int)$msg['user_id'] !== $user_id): ?>
                  <button type="button" class="msg-action-btn" data-mod="report" title="Signaler ce message" aria-label="Signaler ce message">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>
                  </button>
                  <button type="button" class="msg-action-btn" data-mod="hide" data-author-id="<?= (int)$msg['user_id'] ?>" data-author="<?= h(trim($msg['first_name'] . ' ' . $msg['last_name'])) ?>" title="Masquer les messages de cette personne" aria-label="Masquer les messages de cette personne">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                  </button>
                <?php endif; ?>
                <?php
                  // Canal « Suivi · Mairie » : les messages des agents de la mairie ne sont supprimables que par leur auteur
                  $msg_from_mairie = !empty($active_channel['is_mairie_channel']) && (int)($msg['author_org_id'] ?? 0) !== $org_id;
                  if ($msg['user_id'] == $user_id || ($is_admin && !$msg_from_mairie)): ?>
                  <form method="POST" action="/action-message-canal" style="margin:0;display:inline;"
                        onsubmit="return confirm('Supprimer ce message ?');">
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="message_id" value="<?= (int)$msg['id'] ?>">
                    <input type="hidden" name="channel_slug" value="<?= h($active_channel['slug']) ?>">
                    <button type="submit" class="msg-action-btn danger" title="Supprimer">
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/></svg>
                    </button>
                  </form>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; endif; ?>
        </div>

        <!-- Zone d'envoi -->
        <div class="msg-compose">
          <?php if (!$can_write): ?>
            <?php if ($active_channel['type'] === 'announce'): ?>
              <div class="msg-compose-announce-notice">📣 Ce canal est en mode « Annonces ». Seuls les admins et coordinateurs peuvent y écrire.</div>
            <?php else: ?>
              <div class="msg-compose-announce-notice">🔒 Vous n'êtes pas membre de ce canal privé.</div>
            <?php endif; ?>
          <?php elseif (!$cgu_ok): ?>
            <?= ak_cgu_accept_box_html((string)($_SESSION['csrf_token'] ?? ''), '/messages?c=' . urlencode((string)$active_channel['slug'])) ?>
          <?php else: ?>
            <form method="POST" action="/action-message-canal" class="msg-compose-form" id="composeForm">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="action" value="send">
              <input type="hidden" name="channel_id" value="<?= (int)$active_channel['id'] ?>">
              <input type="hidden" name="channel_slug" value="<?= h($active_channel['slug']) ?>">
              
              <div id="replyPreview" class="msg-reply-preview" style="display:none;">
                <div class="msg-reply-preview-info">
                  <span class="msg-reply-preview-icon">↩</span>
                  <div style="flex:1;min-width:0;">
                    <div class="msg-reply-preview-author">Repondre a <span id="replyPreviewAuthor"></span></div>
                    <div class="msg-reply-preview-content" id="replyPreviewContent"></div>
                  </div>
                </div>
                <button type="button" onclick="clearReplyTo()" class="msg-reply-preview-close" title="Annuler">✕</button>
              </div>
              <input type="hidden" name="reply_to_message_id" id="replyToMessageId" value="">

              <textarea name="content" class="msg-compose-input" id="composeInput"
                        placeholder="Écrire dans #<?= h($active_channel['name']) ?>… Tape @ pour mentionner"
                        rows="1" required maxlength="8000" autocomplete="off"></textarea>
              <button type="submit" class="msg-compose-send" id="sendBtn">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                Envoyer
              </button>
            </form>
            
            <!-- Dropdown autocomplete @mentions (position fixed, calculé en JS) -->
            <div id="canalMentionDropdown" style="display:none; position:fixed; background:#fff; border:1px solid #e5e7eb; border-radius:10px; box-shadow:0 -4px 24px rgba(0,0,0,0.12); max-height:280px; overflow-y:auto; z-index:9999; min-width:280px;">
              <div style="font-size:11px; color:#6B7280; padding:10px 12px 6px; font-weight:600; text-transform:uppercase; letter-spacing:0.04em; border-bottom:1px solid #f3f4f6;">
                👥 Mentionner un membre
              </div>
              <div id="canalMentionList"></div>
            </div>
            
            <!-- Données JSON pour autocomplete -->
            <script id="canalMentionDataJson" type="application/json"><?= json_encode(array_map(function($u) {
                return [
                    'id' => (int)$u['id'],
                    'first' => $u['first_name'],
                    'last' => $u['last_name'],
                    'name' => trim($u['first_name'] . ' ' . $u['last_name']),
                    'role' => $u['role'],
                    'color' => $u['avatar_color'] ?? 'blue',
                    'initials' => mb_strtoupper(mb_substr($u['first_name'], 0, 1) . mb_substr($u['last_name'], 0, 1)),
                    'tag' => mb_strtolower($u['first_name']),
                ];
            }, $mention_targets), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
            
            <div class="msg-compose-hint">
              Appuyez sur <kbd style="padding:1px 5px;background:var(--bg-2);border:1px solid var(--border);border-radius:3px;font-size:10px;">Entrée</kbd> pour envoyer · <kbd style="padding:1px 5px;background:var(--bg-2);border:1px solid var(--border);border-radius:3px;font-size:10px;">Maj+Entrée</kbd> pour une nouvelle ligne · **gras** *italique* · @prenom pour mentionner
            </div>
          <?php endif; ?>
        </div>

      <?php endif; ?>

    </section>
  </div>

</main>

<script>
// Auto-scroll vers le bas au chargement
(function() {
  var list = document.getElementById('msgList');
  if (list) list.scrollTop = list.scrollHeight;
})();

// Auto-resize du textarea
var input = document.getElementById('composeInput');
// Texte en cours d'envoi gardé le temps de l'aller-retour : si l'envoi est refusé
// (session expirée, droits…), il est remis dans la zone de saisie au lieu d'être perdu.
var DRAFT_KEY = 'ak_msg_draft_<?= $active_channel ? (int)$active_channel['id'] : 0 ?>';
function saveDraft() {
  try { if (input && input.value.trim()) sessionStorage.setItem(DRAFT_KEY, input.value); } catch (e) {}
}
if (input) {
  input.addEventListener('input', function() {
    this.style.height = 'auto';
    this.style.height = Math.min(this.scrollHeight, 150) + 'px';
  });
  var draft = null;
  try { draft = sessionStorage.getItem(DRAFT_KEY); sessionStorage.removeItem(DRAFT_KEY); } catch (e) {}
  if (draft && <?= $flash_err ? 'true' : 'false' ?> && !input.value) {
    input.value = draft;
    input.style.height = Math.min(input.scrollHeight, 150) + 'px';
  }
  var composeForm = document.getElementById('composeForm');
  if (composeForm) composeForm.addEventListener('submit', saveDraft);
  input.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' && !e.shiftKey) {
      // Ne pas soumettre si le dropdown @mention est ouvert
      var dropdown = document.getElementById('canalMentionDropdown');
      if (dropdown && dropdown.style.display === 'block') {
        return; // Le handler du dropdown gère
      }
      e.preventDefault();
      var form = document.getElementById('composeForm');
      if (form && this.value.trim()) { saveDraft(); form.submit(); }
    }
  });
  input.focus();
}

// ============================================================
// AUTOCOMPLETE @MENTIONS DANS LES CANAUX
// ============================================================
(function() {
    var inputEl = document.getElementById('composeInput');
    var dropdown = document.getElementById('canalMentionDropdown');
    var listEl = document.getElementById('canalMentionList');
    var dataEl = document.getElementById('canalMentionDataJson');
    if (!inputEl || !dropdown || !listEl || !dataEl) return;
    
    var members = [];
    try { members = JSON.parse(dataEl.textContent || '[]'); } catch (e) { return; }
    if (!members.length) return;
    
    var COLORS = {
        'blue': '#3B82F6', 'purple': '#8B5CF6', 'amber': '#F59E0B',
        'pink': '#EC4899', 'teal': '#14B8A6', 'green': '#10B981',
        'red': '#EF4444', 'indigo': '#6366F1'
    };
    var ROLE_LABELS = {
        'admin': '🛡️ Admin', 'coordinator': '🧭 Coord',
        'referent': '🎯 Référent', 'member': '👤 Membre',
        'follower': '👀 Suiveur'
    };
    
    var currentSearch = '';
    var currentMatchStart = -1;
    var selectedIdx = 0;
    var filtered = [];
    
    function detectMentionContext() {
        var pos = inputEl.selectionStart;
        var text = inputEl.value;
        var beforeCursor = text.substring(0, pos);
        var match = beforeCursor.match(/(?:^|\s)@([a-zA-ZÀ-ÿ\.\-]*)$/u);
        if (match) {
            return { search: match[1], start: pos - match[1].length - 1 };
        }
        return null;
    }
    
    function escapeHtml(s) {
        var div = document.createElement('div');
        div.textContent = s;
        return div.innerHTML;
    }
    
    function positionDropdown() {
        // Position du dropdown : au-dessus du textarea, aligné à gauche
        var rect = inputEl.getBoundingClientRect();
        dropdown.style.left = rect.left + 'px';
        dropdown.style.bottom = (window.innerHeight - rect.top + 6) + 'px';
        dropdown.style.maxWidth = Math.min(rect.width, 360) + 'px';
        dropdown.style.minWidth = Math.min(rect.width, 280) + 'px';
    }
    
    function renderDropdown() {
        if (!filtered.length) { dropdown.style.display = 'none'; return; }
        var html = '';
        filtered.forEach(function(m, idx) {
            var color = COLORS[m.color] || '#3B82F6';
            var isActive = idx === selectedIdx;
            html += '<div class="mention-item" data-idx="' + idx + '" style="display:flex; align-items:center; gap:10px; padding:9px 12px; cursor:pointer;' +
                'background:' + (isActive ? '#F3F4F6' : 'transparent') + ';' +
                'border-left:3px solid ' + (isActive ? color : 'transparent') + ';">' +
                '<span style="width:30px; height:30px; border-radius:50%; background:' + color + '; color:#fff; display:inline-flex; align-items:center; justify-content:center; font-size:11px; font-weight:600; flex-shrink:0;">' + 
                escapeHtml(m.initials || '?') + '</span>' +
                '<div style="flex:1; min-width:0;">' +
                '<div style="font-size:13px; font-weight:500; color:#111827; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">' +
                escapeHtml(m.name) + '</div>' +
                '<div style="font-size:11px; color:#6B7280; margin-top:1px;">@' + escapeHtml(m.tag) + ' · ' + (ROLE_LABELS[m.role] || m.role) + '</div>' +
                '</div>' +
                '</div>';
        });
        listEl.innerHTML = html;
        dropdown.style.display = 'block';
        positionDropdown();
        
        // Utilisation de mousedown au lieu de click pour intercepter AVANT le blur du textarea
        // Délégation : listeners attachés au parent qui ne change pas
        if (!listEl._akMentionBound) {
            listEl._akMentionBound = true;
            listEl.addEventListener('mouseover', function(e) {
                var item = e.target.closest('.mention-item');
                if (!item) return;
                var idx = parseInt(item.dataset.idx);
                if (idx === selectedIdx) return;
                selectedIdx = idx;
                listEl.querySelectorAll('.mention-item').forEach(function(el, i) {
                    el.style.background = (i === selectedIdx) ? '#F3F4F6' : 'transparent';
                });
            });
            listEl.addEventListener('mousedown', function(e) {
                var item = e.target.closest('.mention-item');
                if (!item) return;
                e.preventDefault();
                e.stopPropagation();
                selectedIdx = parseInt(item.dataset.idx);
                insertMention();
            });
        }
    }
    
    function filterMembers(search) {
        var s = (search || '').toLowerCase();
        if (!s) return members.slice(0, 8);
        return members.filter(function(m) {
            return m.tag.toLowerCase().indexOf(s) === 0 
                || m.name.toLowerCase().indexOf(s) >= 0;
        }).slice(0, 8);
    }
    
    function updateAutocomplete() {
        var ctx = detectMentionContext();
        if (!ctx) {
            dropdown.style.display = 'none';
            currentMatchStart = -1;
            return;
        }
        currentSearch = ctx.search;
        currentMatchStart = ctx.start;
        filtered = filterMembers(currentSearch);
        selectedIdx = 0;
        renderDropdown();
    }
    
    function insertMention() {
        if (!filtered.length || currentMatchStart < 0) return;
        var member = filtered[selectedIdx];
        if (!member) return;
        
        var text = inputEl.value;
        var pos = inputEl.selectionStart;
        var before = text.substring(0, currentMatchStart);
        var after = text.substring(pos);
        var insertion = '@' + member.tag + ' ';
        inputEl.value = before + insertion + after;
        var newPos = currentMatchStart + insertion.length;
        
        dropdown.style.display = 'none';
        currentMatchStart = -1;
        
        // Replacer le focus + curseur
        setTimeout(function() {
            inputEl.focus();
            inputEl.setSelectionRange(newPos, newPos);
            // Trigger resize
            inputEl.dispatchEvent(new Event('input'));
        }, 10);
    }
    
    inputEl.addEventListener('input', updateAutocomplete);
    inputEl.addEventListener('click', updateAutocomplete);
    inputEl.addEventListener('keyup', function(e) {
        if (['ArrowDown', 'ArrowUp', 'Enter', 'Escape', 'Tab'].indexOf(e.key) >= 0) return;
        updateAutocomplete();
    });
    
    inputEl.addEventListener('keydown', function(e) {
        if (dropdown.style.display !== 'block') return;
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            selectedIdx = (selectedIdx + 1) % filtered.length;
            renderDropdown();
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            selectedIdx = (selectedIdx - 1 + filtered.length) % filtered.length;
            renderDropdown();
        } else if (e.key === 'Enter' || e.key === 'Tab') {
            if (filtered.length > 0) {
                e.preventDefault();
                e.stopPropagation();
                insertMention();
            }
        } else if (e.key === 'Escape') {
            e.preventDefault();
            dropdown.style.display = 'none';
            currentMatchStart = -1;
        }
    }, true);
    
    // Repositionner au scroll/resize
    window.addEventListener('scroll', function() {
        if (dropdown.style.display === 'block') positionDropdown();
    }, true);
    window.addEventListener('resize', function() {
        if (dropdown.style.display === 'block') positionDropdown();
    });
    
    document.addEventListener('mousedown', function(e) {
        if (!dropdown.contains(e.target) && e.target !== inputEl) {
            dropdown.style.display = 'none';
        }
    });
})();

</script>

<?php render_foot(); ?>

<!-- [reply-to] CSS + JS injectes -->
<style>
.msg-quote {
  display: block;
  background: #F3F4F6;
  border-left: 3px solid #10B981;
  padding: 6px 10px;
  border-radius: 6px;
  margin-bottom: 6px;
  cursor: pointer;
  font-size: 12px;
  transition: background 0.15s;
  max-width: 480px;
}
.msg-quote:hover { background: #E5E7EB; }
.msg-quote-author { font-weight: 600; color: #065F46; margin-bottom: 2px; font-size: 11px; }
.msg-quote-content { color: #6B7280; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.msg-quote-deleted { color: #6B7280; font-style: italic; border-left-color: #D1D5DB; }
.msg-reply-preview {
  display: flex !important;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  background: #ECFDF5;
  border-left: 3px solid #10B981;
  padding: 8px 12px;
  margin-bottom: 8px;
  border-radius: 8px;
}
.msg-reply-preview[style*="none"] { display: none !important; }
.msg-reply-preview-info { display: flex; gap: 8px; flex: 1; min-width: 0; align-items: center; }
.msg-reply-preview-icon { color: #10B981; font-size: 18px; flex-shrink: 0; font-weight: 700; }
.msg-reply-preview-author { font-size: 11px; font-weight: 600; color: #065F46; }
.msg-reply-preview-content { font-size: 12px; color: #6B7280; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 500px; }
.msg-reply-preview-close { padding: 4px 10px; background: transparent; border: none; color: #6B7280; cursor: pointer; font-size: 16px; border-radius: 4px; line-height: 1; }
.msg-reply-preview-close:hover { background: #fff; color: #ef4444; }
.msg-item.highlight { animation: msg-flash 1.8s ease-out; border-radius: 8px; }
.msg-channels-other { margin-top: 14px; border-top: 1px solid var(--border); padding-top: 10px; }
.msg-channels-other summary { cursor: pointer; font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3); padding: 4px 10px; }
.msg-channels-other .msg-channel-link { opacity: .8; }
.msg-channels-other .msg-channel-type-icon { font-size: 10.5px; white-space: nowrap; }
.msg-hidden-row { display: flex; align-items: center; gap: 8px; padding: 6px 10px; margin: 0; }
.msg-hidden-row .msg-channel-name { flex: 1; min-width: 0; font-size: 12.5px; color: var(--ink-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.msg-hidden-btn { background: none; border: 1px solid var(--border); border-radius: 7px; padding: 3px 8px; font: inherit; font-size: 11.5px; color: var(--ink-2); cursor: pointer; }
.msg-hidden-btn:hover { background: var(--bg-2); }
.msg-hidden-note a { color: var(--acc); text-decoration: underline; }
@keyframes msg-flash {
  0%, 100% { background: transparent; }
  20%, 60% { background: #FEF3C7; }
}

/* ============================================================
   MESSAGES 2.0 — surcouche premium Liquid Glass (maquette)
   ============================================================ */
.msg-channels{background:var(--glass)!important;backdrop-filter:blur(22px) saturate(1.5);-webkit-backdrop-filter:blur(22px) saturate(1.5);border:1px solid var(--glass-border)!important;border-radius:var(--radius-lg,18px)!important;box-shadow:var(--shadow-card)}
.msg-channels-title{font-size:11px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:var(--ink-3)}
.msg-channel-link{border-radius:11px;font-weight:500}
.msg-channel-link.active{background:var(--acc-light)!important;color:var(--acc-dark)!important;font-weight:650}
.msg-main{background:var(--glass)!important;backdrop-filter:blur(22px) saturate(1.5);-webkit-backdrop-filter:blur(22px) saturate(1.5);border:1px solid var(--glass-border)!important;border-radius:var(--radius-lg,18px)!important;box-shadow:var(--shadow-card)}
.msg-head-name{font-weight:700}
.msg-author{font-weight:650}
.msg-author-role{font-size:10px;font-weight:700;background:var(--bg-2);color:var(--ink-3);border-radius:6px;padding:2px 7px}
.msg-author-role.mairie{background:#FEF3C7;color:#92400E}
.msg-quote{background:var(--bg-2);border-left:3px solid var(--brand-2,#10B981);border-radius:0 10px 10px 0}
.msg-quote:hover{background:var(--bg-3)}
.msg-quote-author{color:var(--brand-ink,#065F46)}
.msg-quote-content{color:var(--ink-2)}
.msg-compose-input{border:1.5px solid var(--acc,#059669)!important;border-radius:14px!important;box-shadow:0 0 0 4px var(--acc-light,rgba(5,150,105,.12))}
.msg-compose-send{background:linear-gradient(140deg,#10B981,#059669)!important;border:0!important;border-radius:12px!important;box-shadow:0 10px 22px -8px rgba(5,150,105,.6)!important}
</style>
<script>
function setReplyTo(msgId, author, content) {
  document.getElementById('replyToMessageId').value = msgId;
  document.getElementById('replyPreviewAuthor').textContent = author;
  document.getElementById('replyPreviewContent').textContent = content;
  document.getElementById('replyPreview').style.display = 'flex';
  var ta = document.getElementById('composeInput');
  if (ta) ta.focus();
}
// Modération (règle 1.2 d'Apple, contenus des utilisateurs) : « Signaler » ouvre un ticket de support
// pré-rempli (api/app-message-action.php, même parcours que l'appui long dans l'app) ; « Masquer les
// messages de cette personne » est enregistré pour le compte (action-message-canal.php, réversible).
var AK_MSG_CSRF = <?= json_encode((string)($_SESSION['csrf_token'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
var AK_MSG_BACK = <?= json_encode('/messages' . (!empty($active_slug) ? '?c=' . rawurlencode((string)$active_slug) : ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
document.addEventListener('click', function (e) {
  var btn = e.target.closest ? e.target.closest('.msg-action-btn[data-mod]') : null;
  if (!btn || btn.disabled) return;
  var item = btn.closest('.msg-item');
  var id = item ? parseInt(item.getAttribute('data-msg-id'), 10) : 0;
  if (!id) return;
  if (btn.getAttribute('data-mod') === 'report') {
    if (!confirm('Signaler ce message à l’équipe Assokit ?\n\nLe message, son auteur et le canal lui sont transmis pour examen. Vous suivez le signalement dans vos tickets de support.')) return;
    btn.disabled = true;
    fetch('/api/app-message-action.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ action: 'report', kind: 'channel', message_id: id, source: 'web', csrf: AK_MSG_CSRF })
    }).then(function (r) { return r.json(); }).then(function (d) {
      alert((d && d.message) || (d && d.ok ? 'Message signalé.' : 'Signalement impossible pour le moment.'));
      if (!(d && d.ok)) btn.disabled = false;
    }).catch(function () { btn.disabled = false; alert('Signalement impossible pour le moment. Réessayez dans un instant.'); });
  } else if (btn.getAttribute('data-mod') === 'hide') {
    var who = btn.getAttribute('data-author') || 'cette personne';
    if (!confirm('Masquer les messages de ' + who + ' ?\n\nVous ne verrez plus ses messages dans les canaux, les messages privés et les discussions de projet. Vous pourrez les réafficher depuis « Personnes masquées », sous la liste des canaux.')) return;
    var f = document.createElement('form');
    f.method = 'POST'; f.action = '/action-message-canal'; f.style.display = 'none';
    [['csrf_token', AK_MSG_CSRF], ['action', 'hide_author'], ['author_id', btn.getAttribute('data-author-id') || '0'], ['back', AK_MSG_BACK]].forEach(function (kv) {
      var i = document.createElement('input'); i.type = 'hidden'; i.name = kv[0]; i.value = kv[1]; f.appendChild(i);
    });
    document.body.appendChild(f); f.submit();
  }
});
function clearReplyTo() {
  document.getElementById('replyToMessageId').value = '';
  document.getElementById('replyPreview').style.display = 'none';
}
function scrollToMsg(msgId) {
  var el = document.querySelector('[data-msg-id="' + msgId + '"]');
  if (!el) return;
  el.scrollIntoView({ behavior: 'smooth', block: 'center' });
  el.classList.add('highlight');
  setTimeout(function() { el.classList.remove('highlight'); }, 1800);
}
</script>

<?php if ($active_channel): ?>
<script>
(function() {
  const channelId = <?= (int)$active_channel['id'] ?>;
  const selfUserId = <?= (int)$user_id ?>;
  let lastId = <?= (int)$last_loaded_id ?>;
  let pollTimer = null;
  const POLL_INTERVAL_ACTIVE = 4000;
  const POLL_INTERVAL_IDLE = 30000;
  const msgList = document.getElementById('msgList');
  if (!msgList) return;

  const AVATAR_COLORS = {
    'blue': '#4F80BD', 'purple': '#7F77DD', 'amber': '#EF9F27', 'pink': '#D77CA0',
    'teal': '#2AAE89', 'green': '#059669', 'red': '#B91C1C', 'gray': '#78716C'
  };

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }

  function formatContent(content) {
    let safe = escapeHtml(content);
    safe = safe.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    safe = safe.replace(/(?<!\*)\*([^\*\s][^\*]*?)\*(?!\*)/g, '<em>$1</em>');
    safe = safe.replace(/(@[a-zA-ZÀ-ÿ][a-zA-ZÀ-ÿ.\-]+)/gu, '<span style="background:#DBEAFE; color:#1E40AF; padding:1px 6px; border-radius:4px; font-weight:500;">$1</span>');
    safe = safe.replace(/(https?:\/\/[^\s<]+)/gi, '<a href="$1" target="_blank" rel="noopener" style="color:var(--acc);text-decoration:underline;">$1</a>');
    return safe;
  }

  function isScrolledToBottom() {
    return (msgList.scrollHeight - msgList.scrollTop - msgList.clientHeight) < 80;
  }

  function appendMessage(m) {
    if (document.querySelector('[data-msg-id="' + m.id + '"]')) return;
    const avatarColor = AVATAR_COLORS[m.avatar_color] || '#78716C';
    const roleBadge = (m.role_class === 'mairie') ? '<span class="msg-author-role mairie">Mairie</span>'
                    : (m.author_role === 'admin') ? '<span class="msg-author-role">admin</span>'
                    : (m.author_role === 'coordinator') ? '<span class="msg-author-role">coord</span>' : '';
    const editedBadge = m.is_edited ? '<span class="msg-edited">(modifié)</span>' : '';
    // Messages d'autrui : Signaler / Masquer cette personne (mêmes boutons que les messages chargés)
    const modBtns = m.is_self ? '' :
      '<div class="msg-actions-inline">' +
        '<button type="button" class="msg-action-btn" data-mod="report" title="Signaler ce message" aria-label="Signaler ce message"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg></button>' +
        '<button type="button" class="msg-action-btn" data-mod="hide" data-author-id="' + (parseInt(m.user_id, 10) || 0) + '" data-author="' + escapeHtml(m.author_name) + '" title="Masquer les messages de cette personne" aria-label="Masquer les messages de cette personne"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button>' +
      '</div>';

    const div = document.createElement('div');
    div.className = 'msg-item';
    div.dataset.msgId = m.id;
    div.innerHTML =
      '<div class="msg-avatar" style="background:' + avatarColor + '">' + escapeHtml(m.avatar_initials) + '</div>' +
      '<div class="msg-body">' +
        '<div class="msg-header">' +
          '<span class="msg-author">' + escapeHtml(m.author_name) + '</span>' +
          roleBadge +
          '<span class="msg-time">' + escapeHtml(m.time_short) + '</span>' +
          editedBadge +
        '</div>' +
        '<div class="msg-content">' + formatContent(m.content) + '</div>' +
      '</div>' + modBtns;

    const empty = msgList.querySelector('.msg-empty');
    if (empty) empty.remove();
    msgList.appendChild(div);
  }

  // seen : la page est à l'écran. Onglet en arrière-plan (seen=0), les messages reçus
  // ne sont pas comptés comme lus ; au retour sur l'onglet (seen=1), tout ce qui est
  // affiché l'est, avec les notifications du canal.
  async function poll(seen) {
    try {
      const wasAtBottom = isScrolledToBottom();
      const seenParam = document.hidden ? '&seen=0' : (seen ? '&seen=1' : '');
      const res = await fetch('/api-channel-messages?channel_id=' + channelId + '&since=' + lastId + seenParam, {
        credentials: 'same-origin',
        cache: 'no-cache',
      });
      if (!res.ok) return;
      const data = await res.json();
      if (!data.ok || !data.messages || data.messages.length === 0) return;

      data.messages.forEach(appendMessage);
      lastId = data.last_id;
      if (wasAtBottom) msgList.scrollTop = msgList.scrollHeight;
    } catch (e) {
      console.warn('[polling]', e);
    }
  }

  function startPolling(interval) {
    if (pollTimer) clearInterval(pollTimer);
    pollTimer = setInterval(function() { poll(false); }, interval);
  }

  msgList.scrollTop = msgList.scrollHeight;
  startPolling(POLL_INTERVAL_ACTIVE);
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) startPolling(POLL_INTERVAL_IDLE);
    else { poll(true); startPolling(POLL_INTERVAL_ACTIVE); }
  });
  setTimeout(function() { poll(false); }, 1000);
})();
</script>
<?php endif; ?>
