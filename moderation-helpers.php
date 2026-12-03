<?php
/**
 * ============================================================
 * ASSOKIT — Modération des contenus des utilisateurs
 * ============================================================
 * Règle 1.2 d'Apple et politique Google Play « contenu généré par les utilisateurs » :
 *   - signaler un message (canaux, messages privés, discussions de projet) : ticket de support
 *     pré-rempli, voir api/app-message-action.php ;
 *   - supprimer un message : son auteur, ou un administrateur (canaux) / un administrateur ou
 *     un coordinateur (discussions de projet) ;
 *   - « Masquer les messages de cette personne » : liste par compte (user_hidden_authors),
 *     réversible, appliquée sur le site et dans l'app ;
 *   - accepter les Conditions générales (tolérance zéro) avant d'écrire (users.cgu_accepted_at).
 *
 * Schéma : migrations/2026-12-07-moderation.sql. S'il manque (code mis en ligne avant la
 * migration), ak_mod_schema() applique les mêmes instructions idempotentes, au plus une fois par
 * heure ; si elles échouent (droits SQL), tout continue sans le filtre concerné, sans erreur 500.
 * ============================================================
 */

if (!function_exists('ak_mod_schema')) {

/** Instructions de la migration 2026-12-07-moderation.sql (sans les mises à jour de données). */
function ak_mod_ddl(): array
{
    return [
        "ALTER TABLE project_messages ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL DEFAULT NULL",
        "ALTER TABLE project_messages ADD COLUMN IF NOT EXISTS deleted_by_user_id BIGINT NULL DEFAULT NULL",
        "CREATE TABLE IF NOT EXISTS user_hidden_authors (
            user_id BIGINT NOT NULL, hidden_user_id BIGINT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, hidden_user_id), KEY idx_uha_hidden (hidden_user_id)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS cgu_accepted_at DATETIME NULL DEFAULT NULL",
    ];
}

/**
 * Ce qui est disponible en base : ['pm_deleted' => bool, 'hidden' => bool, 'cgu' => bool].
 * Lu une fois par requête.
 */
function ak_mod_schema(PDO $pdo): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $read = function () use ($pdo): array {
        $out = ['pm_deleted' => false, 'hidden' => false, 'cgu' => false];
        $rows = $pdo->query("
            SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND (
                   (TABLE_NAME = 'project_messages'    AND COLUMN_NAME = 'deleted_at')
                OR (TABLE_NAME = 'user_hidden_authors' AND COLUMN_NAME = 'hidden_user_id')
                OR (TABLE_NAME = 'users'               AND COLUMN_NAME = 'cgu_accepted_at'))
        ")->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as [$t, $c]) {
            if ($t === 'project_messages') $out['pm_deleted'] = true;
            elseif ($t === 'user_hidden_authors') $out['hidden'] = true;
            elseif ($t === 'users') $out['cgu'] = true;
        }
        return $out;
    };
    try {
        $cache = $read();
    } catch (Throwable $e) {
        return $cache = ['pm_deleted' => false, 'hidden' => false, 'cgu' => false];
    }
    if (in_array(false, $cache, true)) {
        // Migration pas encore passée : on l'applique (au plus une tentative par heure)
        $flag = rtrim(sys_get_temp_dir(), '/') . '/ak-mod-schema-' . md5(__DIR__) . '.try';
        if (!is_file($flag) || filemtime($flag) < time() - 3600) {
            @touch($flag);
            try {
                foreach (ak_mod_ddl() as $sql) $pdo->exec($sql);
                $cache = $read();
            } catch (Throwable $e) {
                error_log('[moderation] schéma : ' . $e->getMessage() . ' — passer migrations/2026-12-07-moderation.sql');
            }
        }
    }
    return $cache;
}

// ------------------------------------------------------------------
// Discussions de projet : suppression douce
// ------------------------------------------------------------------

/** Filtre SQL « message non supprimé » (vide si la colonne manque). */
function ak_pm_alive_sql(PDO $pdo, string $alias = 'm'): string
{
    if (!ak_mod_schema($pdo)['pm_deleted']) return '';
    $p = $alias !== '' ? preg_replace('/[^a-z0-9_]/i', '', $alias) . '.' : '';
    return " AND {$p}deleted_at IS NULL";
}

/** Qui peut supprimer un message de projet : son auteur, un administrateur ou un coordinateur de l'association. */
function ak_pm_can_delete(array $user, int $author_id): bool
{
    if ((int)($user['id'] ?? 0) > 0 && (int)$user['id'] === $author_id) return true;
    return in_array((string)($user['role'] ?? ''), ['admin', 'coordinator'], true);
}

/**
 * Supprime (doucement) un message de projet de l'association $org_id, si $user en a le droit.
 * Retour : 'ok' | 'not_found' | 'permission' | 'unavailable'.
 */
function ak_pm_delete(PDO $pdo, array $user, int $message_id, int $org_id): string
{
    if (!ak_mod_schema($pdo)['pm_deleted']) return 'unavailable';
    $st = $pdo->prepare("
        SELECT pm.id, pm.author_id, pm.project_id
        FROM project_messages pm
        JOIN projects p ON p.id = pm.project_id
        JOIN folders f ON f.id = p.folder_id
        WHERE pm.id = ? AND f.org_id = ? AND pm.deleted_at IS NULL
        LIMIT 1
    ");
    $st->execute([$message_id, $org_id]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return 'not_found';
    // Suiveur (financeur externe) : seulement les projets qu'il suit
    if (function_exists('follower_can_access_project') && !follower_can_access_project((int)$m['project_id'])) return 'not_found';
    if (!ak_pm_can_delete($user, (int)$m['author_id'])) return 'permission';
    $pdo->prepare("UPDATE project_messages SET deleted_at = NOW(), deleted_by_user_id = ? WHERE id = ?")
        ->execute([(int)$user['id'], $message_id]);
    return 'ok';
}

/** Messages de projet supprimés récemment (pour retirer les bulles déjà affichées chez les autres). */
function ak_pm_recently_deleted_ids(PDO $pdo, int $project_id, int $up_to_id, int $minutes = 30): array
{
    if ($up_to_id <= 0 || !ak_mod_schema($pdo)['pm_deleted']) return [];
    try {
        $st = $pdo->prepare("SELECT id FROM project_messages
                             WHERE project_id = ? AND id <= ? AND deleted_at IS NOT NULL
                               AND deleted_at >= DATE_SUB(NOW(), INTERVAL " . max(1, (int)$minutes) . " MINUTE)");
        $st->execute([$project_id, $up_to_id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return [];
    }
}

// ------------------------------------------------------------------
// « Masquer les messages de cette personne »
// ------------------------------------------------------------------

/** Filtre SQL excluant les auteurs masqués par $viewer_id (vide si la table manque). */
function ak_hidden_authors_sql(PDO $pdo, int $viewer_id, string $author_col): string
{
    if ($viewer_id <= 0 || !ak_mod_schema($pdo)['hidden']) return '';
    $col = preg_replace('/[^a-z0-9_.]/i', '', $author_col);
    return " AND {$col} NOT IN (SELECT uha.hidden_user_id FROM user_hidden_authors uha WHERE uha.user_id = " . (int)$viewer_id . ")";
}

/** Auteurs masqués par $viewer_id : [id => 'Prénom Nom']. */
function ak_hidden_authors(PDO $pdo, int $viewer_id): array
{
    if ($viewer_id <= 0 || !ak_mod_schema($pdo)['hidden']) return [];
    try {
        $st = $pdo->prepare("SELECT uha.hidden_user_id, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS name
                             FROM user_hidden_authors uha LEFT JOIN users u ON u.id = uha.hidden_user_id
                             WHERE uha.user_id = ? ORDER BY uha.created_at ASC");
        $st->execute([$viewer_id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $name]) $out[(int)$id] = (string)$name !== '' ? (string)$name : 'Compte supprimé';
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Masque les messages de $target_id pour $viewer_id. La personne doit appartenir à la même
 * association, ou être un agent de la mairie rattachée (canal « Suivi · Mairie »).
 * Retour : 'ok' | 'self' | 'not_found' | 'unavailable'.
 */
function ak_hide_author(PDO $pdo, array $viewer, int $target_id): string
{
    $vid = (int)($viewer['id'] ?? 0);
    if ($target_id <= 0) return 'not_found';
    if ($target_id === $vid) return 'self';
    if (!ak_mod_schema($pdo)['hidden']) return 'unavailable';
    $st = $pdo->prepare("SELECT id, org_id, parent_org_id FROM users WHERE id = ? LIMIT 1");
    $st->execute([$target_id]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t) return 'not_found';
    $same_org = (int)$t['org_id'] > 0 && (int)$t['org_id'] === (int)($viewer['org_id'] ?? 0);
    if (!$same_org && empty($t['parent_org_id'])) return 'not_found';
    $pdo->prepare("INSERT IGNORE INTO user_hidden_authors (user_id, hidden_user_id, created_at) VALUES (?, ?, NOW())")
        ->execute([$vid, $target_id]);
    return 'ok';
}

/** Réaffiche les messages d'une personne ($target_id > 0) ou de toutes ($target_id = 0). */
function ak_unhide_author(PDO $pdo, int $viewer_id, int $target_id = 0): bool
{
    if ($viewer_id <= 0 || !ak_mod_schema($pdo)['hidden']) return false;
    if ($target_id > 0) {
        $pdo->prepare("DELETE FROM user_hidden_authors WHERE user_id = ? AND hidden_user_id = ?")->execute([$viewer_id, $target_id]);
    } else {
        $pdo->prepare("DELETE FROM user_hidden_authors WHERE user_id = ?")->execute([$viewer_id]);
    }
    return true;
}

// ------------------------------------------------------------------
// Conditions générales (tolérance zéro) avant d'écrire
// ------------------------------------------------------------------

/**
 * Le compte a-t-il accepté les Conditions générales ?
 * - cgu_accepted_at renseigné (case cochée à l'activation du compte, dans la messagerie, ou
 *   migration pour les créateurs d'association et les comptes de démonstration) ;
 * - créateur de l'association par l'inscription (/signup, case « J'accepte les CGU »
 *   obligatoire) : la date est alors enregistrée ici, une fois ;
 * - colonne absente (migration impossible) : on ne bloque personne.
 */
function ak_cgu_accepted(PDO $pdo, int $user_id): bool
{
    if ($user_id <= 0) return false;
    if (!ak_mod_schema($pdo)['cgu']) return true;
    try {
        $st = $pdo->prepare("SELECT u.cgu_accepted_at, u.email,
                                    (SELECT o.id FROM organizations o WHERE o.created_by_user_id = u.id LIMIT 1) AS created_org
                             FROM users u WHERE u.id = ? LIMIT 1");
        $st->execute([$user_id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return false;
        if (!empty($r['cgu_accepted_at'])) return true;
        $demo = (bool)preg_match('/@demo-f\.assokit\.fr$/i', (string)$r['email']) || strcasecmp((string)$r['email'], 'demo-review@assokit.fr') === 0;
        if (!empty($r['created_org']) || $demo) {
            ak_cgu_accept($pdo, $user_id);
            return true;
        }
        return false;
    } catch (Throwable $e) {
        error_log('[moderation] cgu : ' . $e->getMessage());
        return true;
    }
}

/** Enregistre l'acceptation des Conditions générales (la première date est gardée). */
function ak_cgu_accept(PDO $pdo, int $user_id): bool
{
    if ($user_id <= 0 || !ak_mod_schema($pdo)['cgu']) return false;
    $pdo->prepare("UPDATE users SET cgu_accepted_at = NOW() WHERE id = ? AND cgu_accepted_at IS NULL")->execute([$user_id]);
    return true;
}

/** Texte du refus quand le compte n'a pas encore accepté (app et AJAX). */
function ak_cgu_required_message(): string
{
    return 'Avant d’écrire, acceptez les Conditions générales d’utilisation d’Assokit (assokit.fr/cgu) : '
         . 'aucun contenu abusif, haineux, harcelant ou illégal n’est toléré (tolérance zéro) : il est retiré '
         . 'et son auteur peut être exclu. Pour les accepter, ouvrez une fois la messagerie sur le site '
         . '(assokit.fr/messages), cochez la case, puis revenez ici.';
}

/**
 * Encadré « Acceptez les Conditions générales » à la place de la zone de saisie (site, WebView de
 * l'app). Le formulaire est traité par action-message-canal.php (action accept_cgu), qui revient sur $back.
 */
function ak_cgu_accept_box_html(string $csrf, string $back): string
{
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<form method="POST" action="/action-message-canal" class="ak-cgu-box" style="border:1px solid #FDE68A;background:#FFFBEB;border-radius:12px;padding:14px 16px;font-size:13.5px;line-height:1.5;color:#44403C;margin:0;">'
        . '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '">'
        . '<input type="hidden" name="action" value="accept_cgu">'
        . '<input type="hidden" name="back" value="' . $e($back) . '">'
        . '<div style="font-weight:650;color:#92400E;margin-bottom:6px;">Avant d’écrire : les règles de la messagerie</div>'
        . '<label style="display:flex;gap:10px;align-items:flex-start;cursor:pointer;">'
        . '<input type="checkbox" name="accept_cgu" value="1" required style="margin-top:3px;width:18px;height:18px;flex-shrink:0;">'
        . '<span>J’accepte les <a href="/cgu" target="_blank" rel="noopener" style="color:#047857;text-decoration:underline;">Conditions générales d’utilisation</a>. '
        . 'Aucun contenu abusif, haineux, harcelant ou illégal n’est toléré : il est retiré et son auteur peut être exclu (tolérance zéro). '
        . 'Chaque message peut être signalé à l’équipe Assokit.</span></label>'
        . '<button type="submit" style="margin-top:10px;background:#059669;color:#fff;border:0;border-radius:9px;padding:9px 16px;font:inherit;font-weight:600;cursor:pointer;">Accepter et écrire</button>'
        . '</form>';
}

/** Chemin de retour sûr (relatif au site) pour les formulaires de modération. */
function ak_mod_safe_back(string $back, string $default = '/messages'): string
{
    $back = trim($back);
    if ($back === '' || $back[0] !== '/' || str_starts_with($back, '//') || preg_match('/[\r\n\\\\]/', $back)) return $default;
    if (!preg_match('#^/(messages|projet)(/|\?|$|\.php)#', $back)) return $default;
    return $back;
}

}
