<?php
/**
 * ============================================================
 * ASSOKIT — Socle des e-mails commerciaux d'Assokit aux associations clientes
 * ============================================================
 * Rappels d'essai, récapitulatif du mois, présentation des formules… : tout e-mail d'Assokit
 * qui invite une association à s'abonner (ou qui lui fait le récapitulatif de son mois) passe
 * par ak_marketing_send(). Les e-mails liés au compte (factures, sécurité, prélèvement à venir,
 * préavis contractuel de lecture seule) n'y passent pas : ils partent toujours.
 *
 *  1. Garde (ak_marketing_mail_allowed / ak_marketing_block_reason) : jamais d'e-mail commercial
 *     ni de prix vers un compte de démonstration ou d'examen (Apple, Google), une association de
 *     démonstration ou qui en contient un, une adresse désinscrite (ou opposée à la prospection),
 *     une demande d'espace iPhone en attente, une association suspendue ou fermée.
 *  2. Désinscription (RGPD / LCEN) : lien signé HMAC vers /desinscription-assokit (sans connexion)
 *     dans le pied de chaque e-mail, et en-têtes List-Unsubscribe (désinscription en un clic depuis
 *     Gmail, Outlook, Yahoo…). Catégorie unique « offres et récapitulatifs ».
 *  3. Rythme : au plus UN e-mail commercial par mois et par association hors calendrier d'essai
 *     (réservation dans cron_envois, job « marketing », clé « mois:AAAA-MM »). Chaque e-mail parti,
 *     essai compris, est noté dans marketing_envois.
 *  4. Chiffres réels du mois (ak_org_month_facts / ak_orgs_month_facts) : requêtes datées, groupées,
 *     en lecture seule ; seulement les compteurs supérieurs à zéro ; brouillons et annulés exclus.
 *
 * Migration : migrations/2026-12-18-emails-assokit-opposition.sql (tables marketing_optouts et
 * marketing_envois). Sans elle, la page de désinscription crée sa table elle-même, et la garde
 * refuse tout envoi hors calendrier d'essai (réservation du mois impossible à noter).
 * ============================================================
 */

require_once __DIR__ . '/demo-guard.php';
require_once __DIR__ . '/trial-helpers.php';      // ak_db_columns
@require_once __DIR__ . '/resend-helper.php';      // send_transactional_email, ak_optout_secret

if (!defined('AK_MKT_CATEGORY')) define('AK_MKT_CATEGORY', 'offres');
if (!defined('AK_MKT_UNSUB_URL')) define('AK_MKT_UNSUB_URL', 'https://assokit.fr/desinscription-assokit');

// ------------------------------------------------------------------
// Outils
// ------------------------------------------------------------------

if (!function_exists('ak_mkt_norm_email')) {
    /** Adresse en minuscules, sans espaces ni « Nom <adresse> ». */
    function ak_mkt_norm_email(string $email): string {
        $email = trim($email);
        if (preg_match('/<([^>]+)>/', $email, $m)) $email = trim($m[1]);
        return strtolower($email);
    }
}

if (!function_exists('ak_mkt_month_ok')) {
    /** 'AAAA-MM' valide ? */
    function ak_mkt_month_ok(string $month): bool {
        return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month);
    }
}

// ------------------------------------------------------------------
// 1. Garde
// ------------------------------------------------------------------

if (!function_exists('ak_marketing_block_reason')) {
    /**
     * Pourquoi cet e-mail commercial ne doit PAS partir (null = il peut partir).
     * Lecture seule. Refuse, dans l'ordre :
     *   - adresse invalide, adresse de démonstration (ak_demo_address), compte de démonstration ou
     *     d'examen (ak_demo_protected_account : demo@, apple.review@, demo-review@, comptes @demo-f),
     *     toute adresse interne @assokit.fr ;
     *   - requête web dans l'app ou une session de démonstration (ak_billing_hidden, ak_demo_session) ;
     *   - association inconnue, supprimée, fermée (cancelled), suspendue avec un motif (demande
     *     d'espace iPhone en attente, retirée, suspension à la main), validation en attente ou refusée ;
     *   - association de démonstration (ak_is_demo_org, slugs demo / demo-… / df-suivie-… /
     *     focus-point-…) ou qui contient un compte de démonstration ou d'examen ;
     *   - destinataire qui n'est pas un administrateur actif de l'association ;
     *   - adresse désinscrite (marketing_optouts) ou opposée à la prospection (asso_prospects
     *     au statut « unsubscribed »).
     * Erreur de lecture : refus (on n'envoie jamais « à l'aveugle »).
     */
    function ak_marketing_block_reason(PDO $pdo, int $org_id, string $email, array $opts = []): ?string {
        // $opts['optout'] = false : e-mail lié au compte ou au contrat (préavis de lecture seule…) : mêmes
        // exclusions (démos, comptes d'examen, demandes en attente…) SAUF l'opposition aux offres.
        $check_optout = ($opts['optout'] ?? true) !== false;
        $email = ak_mkt_norm_email($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return 'adresse invalide';

        // --- Adresse ---
        if (ak_demo_address($email)) return 'adresse de démonstration';
        if (ak_demo_protected_account(['email' => $email])) return 'compte de démonstration ou d’examen';
        if (!defined('AK_APPLE_REVIEW_EMAIL') && is_file(__DIR__ . '/app-context.php')) require_once __DIR__ . '/app-context.php';
        if (defined('AK_APPLE_REVIEW_EMAIL') && strcasecmp($email, AK_APPLE_REVIEW_EMAIL) === 0) return 'compte d’examen';
        $dom = substr(strrchr($email, '@') ?: '', 1);
        if ($dom === 'assokit.fr' || substr($dom, -strlen('.assokit.fr')) === '.assokit.fr') return 'adresse interne Assokit';

        // --- Requête web venue de l'app, ou session de démonstration ---
        if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
            if (function_exists('ak_billing_hidden') && ak_billing_hidden()) return 'application mobile ou compte d’examen';
            if (ak_demo_session()) return 'session de démonstration';
        }

        // --- Association ---
        if ($org_id <= 0) return 'association inconnue';
        $oc = ak_db_columns($pdo, 'organizations');
        if (!$oc) return 'association illisible';
        $sel = ['id', 'status'];
        foreach (['slug', 'deleted_at', 'suspended_reason', 'validation_status'] as $c) $sel[] = isset($oc[$c]) ? $c : "NULL AS $c";
        try {
            $st = $pdo->prepare("SELECT " . implode(', ', $sel) . " FROM organizations WHERE id = ?");
            $st->execute([$org_id]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return 'association illisible'; }
        if (!$o) return 'association inconnue';
        if (!empty($o['deleted_at'])) return 'association supprimée';
        if (ak_is_demo_org($org_id)) return 'association de démonstration';
        $slug = strtolower((string) $o['slug']);
        if ($slug === 'demo' || preg_match('/^(demo-|df-suivie-|focus-point-)/', $slug)) return 'association de démonstration';
        if ((string) $o['status'] === 'cancelled') return 'association fermée';
        if (trim((string) $o['suspended_reason']) !== '') return 'association suspendue ou demande d’espace en attente';
        if (in_array((string) $o['validation_status'], ['pending_founder', 'rejected'], true)) return 'demande d’espace en attente ou refusée';

        // --- Comptes de l'association ---
        try {
            // Compte de démonstration ou d'examen dans l'association (supprimé ou non) : association de démo
            $st = $pdo->prepare("SELECT email FROM users WHERE org_id = ? AND email LIKE '%assokit.fr'");
            $st->execute([$org_id]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $e) {
                $e = ak_mkt_norm_email((string) $e);
                $d = substr(strrchr($e, '@') ?: '', 1);
                if (ak_demo_address($e) || ak_demo_protected_account(['email' => $e])
                    || $d === 'assokit.fr' || substr($d, -strlen('.assokit.fr')) === '.assokit.fr') {
                    return 'association contenant un compte de démonstration ou d’examen';
                }
            }
            // Destinataire : administrateur actif de cette association (le pied de l'e-mail le dit)
            $uc = ak_db_columns($pdo, 'users');
            $st = $pdo->prepare("SELECT COUNT(*) FROM users WHERE org_id = ? AND LOWER(email) = ? AND role = 'admin'"
                . (isset($uc['is_active']) ? " AND is_active = 1" : "")
                . (isset($uc['deleted_at']) ? " AND deleted_at IS NULL" : ""));
            $st->execute([$org_id, $email]);
            if ((int) $st->fetchColumn() === 0) return 'destinataire qui n’administre pas l’association';
        } catch (Throwable $e) { return 'comptes illisibles'; }

        // --- Opposition ---
        if (!$check_optout) return null;
        if (ak_marketing_opted_out($pdo, $email)) return 'adresse désinscrite des offres et récapitulatifs';
        if (ak_db_columns($pdo, 'asso_prospects')) {
            try {
                $st = $pdo->prepare("SELECT COUNT(*) FROM asso_prospects WHERE email = ? AND status = 'unsubscribed'");
                $st->execute([$email]);
                // Sauf réinscription explicite aux offres et récapitulatifs (page /desinscription-assokit) : la
                // prospection, elle, reste coupée (asso_prospects n'est jamais remis à zéro)
                if ((int) $st->fetchColumn() > 0 && !ak_marketing_resubscribed($pdo, $email)) return 'adresse opposée à la prospection';
            } catch (Throwable $e) { return 'opposition illisible'; }
        }
        return null;
    }
}

if (!function_exists('ak_marketing_demo_org_reason')) {
    /**
     * L'association est-elle une démonstration ou un espace d'examen ? Motif, ou null. Lecture seule, mêmes règles
     * que la garde ci-dessus (ak_is_demo_org, slugs demo / demo-… / df-suivie-… / focus-point-…, compte de
     * démonstration ou d'examen, adresse @assokit.fr). Erreur de lecture : motif (dans le doute, c'est une démo).
     */
    function ak_marketing_demo_org_reason(PDO $pdo, int $org_id): ?string {
        if ($org_id <= 0) return 'association inconnue';
        if (ak_is_demo_org($org_id)) return 'association de démonstration';
        try {
            $st = $pdo->prepare("SELECT slug FROM organizations WHERE id = ?");
            $st->execute([$org_id]);
            $slug = strtolower((string) $st->fetchColumn());
            if ($slug === 'demo' || preg_match('/^(demo-|df-suivie-|focus-point-)/', $slug)) return 'association de démonstration (' . $slug . ')';
            // Comme la garde : seuls les comptes @assokit.fr (démonstration, examen Apple/Google, @demo-f…) font d'une
            // association une démo ; une simple adresse fictive d'un membre (exemple.test…) ne suffit pas
            $st = $pdo->prepare("SELECT email FROM users WHERE org_id = ? AND email LIKE '%assokit.fr'");
            $st->execute([$org_id]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $e) {
                $e = ak_mkt_norm_email((string) $e);
                $d = substr(strrchr($e, '@') ?: '', 1);
                if (ak_demo_address($e) || ak_demo_protected_account(['email' => $e])
                    || (defined('AK_APPLE_REVIEW_EMAIL') && strcasecmp($e, (string) AK_APPLE_REVIEW_EMAIL) === 0)
                    || $d === 'assokit.fr' || substr($d, -strlen('.assokit.fr')) === '.assokit.fr') {
                    return 'association contenant un compte de démonstration ou d’examen (' . $e . ')';
                }
            }
        } catch (Throwable $e) {
            return 'association illisible';
        }
        return null;
    }
}

if (!function_exists('ak_marketing_mail_allowed')) {
    /** Cet e-mail commercial peut-il partir vers cette adresse, pour cette association ? */
    function ak_marketing_mail_allowed(PDO $pdo, int $org_id, string $email): bool {
        return ak_marketing_block_reason($pdo, $org_id, $email) === null;
    }
}

if (!function_exists('ak_marketing_recipients')) {
    /**
     * Administrateurs actifs de l'association à qui un e-mail commercial peut partir (garde appliquée) :
     * [['email' => …, 'first_name' => …], …]. Vide si aucun.
     */
    function ak_marketing_recipients(PDO $pdo, int $org_id): array {
        $uc = ak_db_columns($pdo, 'users');
        try {
            $st = $pdo->prepare("SELECT email, first_name FROM users WHERE org_id = ? AND role = 'admin'"
                . (isset($uc['is_active']) ? " AND is_active = 1" : "")
                . (isset($uc['deleted_at']) ? " AND deleted_at IS NULL" : "") . " ORDER BY id");
            $st->execute([$org_id]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return []; }
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $e = ak_mkt_norm_email((string) $r['email']);
            if (isset($seen[$e])) continue;
            $seen[$e] = true;
            if (ak_marketing_mail_allowed($pdo, $org_id, $e)) $out[] = ['email' => $e, 'first_name' => (string) $r['first_name']];
        }
        return $out;
    }
}

// ------------------------------------------------------------------
// 2. Opposition et lien de désinscription
// ------------------------------------------------------------------

if (!function_exists('ak_marketing_optout_table_ensure')) {
    /** Même définition que la migration : une désinscription n'est jamais perdue faute de table. */
    function ak_marketing_optout_table_ensure(PDO $pdo): bool {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS marketing_optouts (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                email VARCHAR(190) NOT NULL,
                categorie VARCHAR(20) NOT NULL DEFAULT 'offres',
                org_id INT UNSIGNED NULL DEFAULT NULL,
                source VARCHAR(40) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_mkt_optout (email, categorie),
                KEY idx_mkt_optout_org (org_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            return true;
        } catch (Throwable $e) {
            error_log('[ak_marketing] table marketing_optouts : ' . get_class($e));
            return false;
        }
    }
}

if (!function_exists('ak_marketing_opted_out')) {
    /** Adresse désinscrite des offres et récapitulatifs ? (table absente : personne ne l'est encore) */
    function ak_marketing_opted_out(PDO $pdo, string $email): bool {
        if (!ak_db_columns($pdo, 'marketing_optouts')) return false;
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_optouts WHERE email = ? AND categorie = ?");
            $st->execute([ak_mkt_norm_email($email), AK_MKT_CATEGORY]);
            return (int) $st->fetchColumn() > 0;
        } catch (Throwable $e) {
            return true;   // illisible : on n'écrit pas
        }
    }
}

if (!function_exists('ak_marketing_resubscribed')) {
    /**
     * L'adresse s'est-elle réinscrite elle-même aux offres et récapitulatifs (bouton « me réabonner » de
     * /desinscription-assokit, ligne marketing_optouts de catégorie « reinscrit ») ? Une désinscription ultérieure
     * l'efface. Table absente ou illisible : non.
     */
    function ak_marketing_resubscribed(PDO $pdo, string $email): bool {
        if (!ak_db_columns($pdo, 'marketing_optouts')) return false;
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_optouts WHERE email = ? AND categorie = 'reinscrit'");
            $st->execute([ak_mkt_norm_email($email)]);
            return (int) $st->fetchColumn() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ak_marketing_optout_set')) {
    /**
     * Désinscrit ($optout = true) ou réinscrit une adresse des offres et récapitulatifs d'Assokit
     * (toutes associations confondues). $source : 'link', 'one_click', 'support'… ; $org_id : trace.
     */
    function ak_marketing_optout_set(PDO $pdo, string $email, bool $optout, string $source = 'link', int $org_id = 0): bool {
        $email = ak_mkt_norm_email($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !ak_marketing_optout_table_ensure($pdo)) return false;
        try {
            if ($optout) {
                $pdo->prepare("INSERT IGNORE INTO marketing_optouts (email, categorie, org_id, source, created_at) VALUES (?, ?, ?, ?, NOW())")
                    ->execute([mb_substr($email, 0, 190), AK_MKT_CATEGORY, $org_id > 0 ? $org_id : null, mb_substr($source, 0, 40)]);
                $pdo->prepare("DELETE FROM marketing_optouts WHERE email = ? AND categorie = 'reinscrit'")->execute([$email]);
                // Un désabonnement vaut partout : les campagnes du Fondateur (fondateur-emailing-helpers.php) et la
                // séquence de prospection (cron-prospect-send.php) ne lisent que asso_prospects.status. Les lignes de
                // la même adresse y passent donc à « unsubscribed » (une adresse en erreur reste « bounced »). Une
                // réinscription ci-dessous ne les touche pas : on ne réabonne jamais quelqu'un à la prospection.
                if (ak_db_columns($pdo, 'asso_prospects')) {
                    try {
                        $pdo->prepare("UPDATE asso_prospects SET status = 'unsubscribed', next_send_at = NULL
                                       WHERE LOWER(email) = ? AND status NOT IN ('unsubscribed', 'bounced')")->execute([$email]);
                    } catch (Throwable $e) {
                        try {   // ancienne table sans next_send_at
                            $pdo->prepare("UPDATE asso_prospects SET status = 'unsubscribed' WHERE LOWER(email) = ? AND status NOT IN ('unsubscribed', 'bounced')")->execute([$email]);
                        } catch (Throwable $e2) { error_log('[ak_marketing] opposition prospection : ' . get_class($e2)); }
                    }
                }
            } else {
                $pdo->prepare("DELETE FROM marketing_optouts WHERE email = ? AND categorie = ?")->execute([$email, AK_MKT_CATEGORY]);
                // Réinscription explicite : notée, pour que l'opposition à la prospection posée par la désinscription
                // (asso_prospects « unsubscribed », jamais levée) ne bloque plus les offres et récapitulatifs
                $pdo->prepare("INSERT IGNORE INTO marketing_optouts (email, categorie, org_id, source, created_at) VALUES (?, 'reinscrit', ?, ?, NOW())")
                    ->execute([mb_substr($email, 0, 190), $org_id > 0 ? $org_id : null, mb_substr($source, 0, 40)]);
            }
            return true;
        } catch (Throwable $e) {
            error_log('[ak_marketing] désinscription : ' . get_class($e));
            return false;
        }
    }
}

if (!function_exists('ak_marketing_unsub_token')) {
    /**
     * Jeton « org.email.signature » du lien de désinscription ('' sans secret : aucun lien, donc aucun
     * envoi). Secret : ak_optout_secret() (resend-helper.php, déjà utilisé par /desinscription), avec un
     * préfixe propre : un jeton des envois groupés d'une association ne vaut rien ici, et inversement.
     */
    function ak_marketing_unsub_token(int $org_id, string $email): string {
        $secret = function_exists('ak_optout_secret') ? ak_optout_secret() : '';
        $email = ak_mkt_norm_email($email);
        if ($secret === '' || $org_id <= 0 || $email === '') return '';
        $sig = substr(hash_hmac('sha256', 'akmkt|' . AK_MKT_CATEGORY . '|' . $org_id . '|' . $email, $secret), 0, 24);
        return $org_id . '.' . rtrim(strtr(base64_encode($email), '+/', '-_'), '=') . '.' . $sig;
    }
}

if (!function_exists('ak_marketing_unsub_url')) {
    /** https://assokit.fr/desinscription-assokit?t=… (null sans secret). */
    function ak_marketing_unsub_url(int $org_id, string $email): ?string {
        $t = ak_marketing_unsub_token($org_id, $email);
        return $t === '' ? null : AK_MKT_UNSUB_URL . '?t=' . $t;
    }
}

if (!function_exists('ak_marketing_unsub_parse')) {
    /** Vérifie un jeton : ['org_id' => int, 'email' => string] ou null. */
    function ak_marketing_unsub_parse(string $token): ?array {
        $token = trim($token);
        if (!preg_match('/^(\d+)\.([A-Za-z0-9_-]{4,400})\.([a-f0-9]{24})$/', $token, $m)) return null;
        $email = base64_decode(strtr($m[2], '-_', '+/'), true);
        if ($email === false || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
        $expected = ak_marketing_unsub_token((int) $m[1], $email);
        if ($expected === '' || !hash_equals($expected, $token)) return null;
        return ['org_id' => (int) $m[1], 'email' => ak_mkt_norm_email($email)];
    }
}

if (!function_exists('ak_marketing_headers')) {
    /** En-têtes List-Unsubscribe (désinscription en un clic depuis la messagerie). [] sans secret. */
    function ak_marketing_headers(int $org_id, string $email): array {
        $url = ak_marketing_unsub_url($org_id, $email);
        if (!$url) return [];
        return ['List-Unsubscribe' => '<' . $url . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
    }
}

if (!function_exists('ak_marketing_footer_html')) {
    /**
     * Pied commun des e-mails commerciaux (HTML, '' sans secret) :
     * « Vous recevez cet e-mail parce que vous administrez <Nom> sur Assokit. Me désinscrire… »
     * À passer tel quel en $footer_html d'email_wrap() ; ak_marketing_send() l'ajoute lui-même.
     */
    function ak_marketing_footer_html(int $org_id, string $email, string $org_name): string {
        $url = ak_marketing_unsub_url($org_id, $email);
        if (!$url) return '';
        $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $name = trim($org_name) !== '' ? '<strong>' . $h(trim($org_name)) . '</strong>' : 'votre association';
        return 'Vous recevez cet e-mail parce que vous administrez ' . $name . ' sur Assokit.<br>'
             . '<a href="' . $h($url) . '" style="color:#64748B;text-decoration:underline;">Me désinscrire</a>'
             . ' des offres et récapitulatifs d’Assokit. Les e-mails liés à votre compte (factures, sécurité) continueront de vous parvenir.';
    }
}

if (!function_exists('ak_marketing_inject_footer')) {
    /**
     * Ajoute le pied à un e-mail déjà mis en page : sous le pied d'ak_email_template_wrap()
     * (repère « <!-- Footer --> »), sinon juste avant </body>, sinon à la fin.
     */
    function ak_marketing_inject_footer(string $html, string $footer_html): string {
        if ($footer_html === '') return $html;
        $row = '<tr><td style="padding:0 30px 20px;background:#f8fafc;text-align:center;font-size:11.5px;line-height:1.6;color:#64748B;">'
             . $footer_html . '</td></tr>';
        $p = strpos($html, '<!-- Footer -->');
        if ($p !== false) {
            $end = strpos($html, '</tr>', $p);
            if ($end !== false) return substr($html, 0, $end + 5) . "\n        " . $row . substr($html, $end + 5);
        }
        $div = '<div style="max-width:600px;margin:0 auto;padding:12px 20px 24px;text-align:center;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;font-size:11.5px;line-height:1.6;color:#64748B;">'
             . $footer_html . '</div>';
        $b = strripos($html, '</body>');
        return $b !== false ? substr($html, 0, $b) . $div . "\n" . substr($html, $b) : $html . $div;
    }
}

// ------------------------------------------------------------------
// 3. Rythme et journal
// ------------------------------------------------------------------

if (!function_exists('ak_marketing_month_slot')) {
    /**
     * Place de l'e-mail commercial du mois (hors calendrier d'essai) pour cette association.
     * Prend la place si elle est libre (cron_envois, job « marketing », clé « mois:AAAA-MM ») ;
     * sinon, accepte seulement le même $kind déjà parti ce mois-ci (autre administrateur de la même
     * association). Table absente ou erreur : refus.
     */
    function ak_marketing_month_slot(PDO $pdo, int $org_id, string $kind, ?string $month = null): bool {
        $month = $month ?? date('Y-m');
        if ($org_id <= 0 || !ak_mkt_month_ok($month)) return false;
        try {
            $st = $pdo->prepare("INSERT IGNORE INTO cron_envois (job, org_id, cle) VALUES ('marketing', ?, ?)");
            $st->execute([$org_id, 'mois:' . $month]);
            if ($st->rowCount() === 1) return true;
            if (!ak_db_columns($pdo, 'marketing_envois')) return false;
            $st = $pdo->prepare("SELECT SUM(kind = ?) AS meme, SUM(kind <> ?) AS autre FROM marketing_envois
                                 WHERE org_id = ? AND mois = ? AND calendrier <> 'essai'");
            $st->execute([$kind, $kind, $org_id, $month]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            return (int) ($r['autre'] ?? 0) === 0 && (int) ($r['meme'] ?? 0) > 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ak_marketing_month_release')) {
    /** Rend la place du mois si rien n'est parti (panne d'envoi) : le prochain passage réessaiera. */
    function ak_marketing_month_release(PDO $pdo, int $org_id, ?string $month = null): void {
        $month = $month ?? date('Y-m');
        try {
            if (ak_db_columns($pdo, 'marketing_envois')) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_envois WHERE org_id = ? AND mois = ? AND calendrier <> 'essai'");
                $st->execute([$org_id, $month]);
                if ((int) $st->fetchColumn() > 0) return;
            }
            $pdo->prepare("DELETE FROM cron_envois WHERE job = 'marketing' AND org_id = ? AND cle = ?")->execute([$org_id, 'mois:' . $month]);
        } catch (Throwable $e) {}
    }
}

if (!function_exists('ak_marketing_sent_count')) {
    /** Nombre d'e-mails commerciaux partis vers l'association ce mois-là ($calendrier : 'essai', 'mensuel'… ou null = tous). */
    function ak_marketing_sent_count(PDO $pdo, int $org_id, ?string $month = null, ?string $calendrier = null): int {
        $month = $month ?? date('Y-m');
        if (!ak_db_columns($pdo, 'marketing_envois')) return 0;
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_envois WHERE org_id = ? AND mois = ?" . ($calendrier !== null ? " AND calendrier = ?" : ""));
            $st->execute($calendrier !== null ? [$org_id, $month, $calendrier] : [$org_id, $month]);
            return (int) $st->fetchColumn();
        } catch (Throwable $e) { return 0; }
    }
}

if (!function_exists('ak_marketing_last_sent_at')) {
    /** Date du dernier e-mail commercial parti vers l'association ('AAAA-MM-JJ HH:MM:SS'), ou null. */
    function ak_marketing_last_sent_at(PDO $pdo, int $org_id): ?string {
        if (!ak_db_columns($pdo, 'marketing_envois')) return null;
        try {
            $st = $pdo->prepare("SELECT MAX(sent_at) FROM marketing_envois WHERE org_id = ?");
            $st->execute([$org_id]);
            $v = $st->fetchColumn();
            return $v ? (string) $v : null;
        } catch (Throwable $e) { return null; }
    }
}

if (!function_exists('ak_marketing_envois_table_ensure')) {
    /**
     * Crée la table marketing_envois si elle manque (même définition que la migration
     * 2026-12-18-emails-assokit-opposition.sql, CREATE TABLE IF NOT EXISTS : la migration reste relançable).
     * Entre le déploiement et la migration, les e-mails d'essai partis restent ainsi notés (règle des 7 jours de
     * cron-mois-assokit.php, compteurs de cli-relances-achat.php).
     */
    function ak_marketing_envois_table_ensure(PDO $pdo): bool {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS marketing_envois (
                id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                org_id      INT UNSIGNED NOT NULL,
                email       VARCHAR(190) NOT NULL,
                kind        VARCHAR(40)  NOT NULL,
                calendrier  VARCHAR(16)  NOT NULL DEFAULT 'mensuel',
                mois        CHAR(7)      NOT NULL,
                resend_id   VARCHAR(100) NULL DEFAULT NULL,
                sent_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_mkt_envoi_org (org_id, sent_at),
                KEY idx_mkt_envoi_mois (mois, calendrier),
                KEY idx_mkt_envoi_email (email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            return true;
        } catch (Throwable $e) {
            error_log('[ak_marketing] table marketing_envois : ' . get_class($e));
            return false;
        }
    }
}

if (!function_exists('ak_marketing_journal')) {
    /** Note un e-mail commercial parti (table absente : créée, puis nouvel essai ; sinon simple error_log). */
    function ak_marketing_journal(PDO $pdo, int $org_id, string $email, string $kind, string $calendrier, ?string $resend_id = null): void {
        $args = [$org_id, mb_substr(ak_mkt_norm_email($email), 0, 190), mb_substr($kind, 0, 40), mb_substr($calendrier, 0, 16),
                 date('Y-m'), $resend_id !== null ? mb_substr($resend_id, 0, 100) : null];
        $sql = "INSERT INTO marketing_envois (org_id, email, kind, calendrier, mois, resend_id, sent_at) VALUES (?, ?, ?, ?, ?, ?, NOW())";
        try {
            $pdo->prepare($sql)->execute($args);
        } catch (Throwable $e) {
            // Table absente (déploiement fait, migration pas encore passée) : créée, puis une seule nouvelle tentative
            $retry = $e instanceof PDOException && (string)$e->getCode() === '42S02' && ak_marketing_envois_table_ensure($pdo);
            if ($retry) {
                try { $pdo->prepare($sql)->execute($args); return; } catch (Throwable $e2) { $e = $e2; }
            }
            error_log('[ak_marketing] journal : ' . get_class($e));
        }
    }
}

// ------------------------------------------------------------------
// 4. Envoi
// ------------------------------------------------------------------

if (!function_exists('ak_marketing_send')) {
    /**
     * Envoie UN e-mail commercial d'Assokit à un administrateur d'une association.
     *   $html : e-mail complet déjà mis en page (ak_email_template_wrap ou email_wrap) ; le pied de
     *           désinscription y est ajouté ici (ne pas l'ajouter soi-même, sauf avec 'footer' => false).
     *   $opts : 'kind'       (obligatoire) type d'e-mail, [a-z0-9_-], ex. 'essai-j7', 'mois-recap' ;
     *           'calendrier' 'essai' (rappels d'essai : hors plafond mensuel) ou 'mensuel' / 'autre'
     *                        (défaut 'mensuel' : un seul par mois et par association, tous types confondus) ;
     *           'org_name'   nom affiché dans le pied (relu en base sinon) ;
     *           'from_name'  défaut 'Assokit' ; 'reply_to' ; 'footer' (défaut true).
     * Ordre : garde → lien signé (sinon refus) → place du mois (hors essai) → envoi Resend avec
     * List-Unsubscribe → journal. Une panne d'envoi rend la place du mois si rien n'est parti.
     * @return array{status: string, reason: ?string, id: ?string}  status : 'sent' | 'blocked' | 'failed'
     */
    function ak_marketing_send(PDO $pdo, int $org_id, string $email, string $subject, string $html, array $opts = []): array {
        $email = ak_mkt_norm_email($email);
        $kind = (string) ($opts['kind'] ?? '');
        if (!preg_match('/^[a-z0-9_-]{2,40}$/', $kind)) return ['status' => 'blocked', 'reason' => 'type d’e-mail manquant', 'id' => null];
        $cal = (string) ($opts['calendrier'] ?? 'mensuel');
        if (!preg_match('/^[a-z]{2,16}$/', $cal)) $cal = 'mensuel';
        // Interrupteur du Fondateur (cli-relances-achat.php --pause) : plus aucun e-mail commercial, essai compris.
        // Les e-mails liés au compte ou au contrat ne passent pas par ici et continuent de partir.
        if (is_file(__DIR__ . '/lecture-seule-date.php')) {
            require_once __DIR__ . '/lecture-seule-date.php';
            if (ak_reglage_get($pdo, 'emails_commerciaux_pause') === '1') return ['status' => 'blocked', 'reason' => 'e-mails commerciaux en pause (cli-relances-achat.php --reprendre)', 'id' => null];
        }

        $why = ak_marketing_block_reason($pdo, $org_id, $email);
        if ($why !== null) return ['status' => 'blocked', 'reason' => $why, 'id' => null];
        $headers = ak_marketing_headers($org_id, $email);
        if (!$headers) return ['status' => 'blocked', 'reason' => 'aucun secret pour signer le lien de désinscription', 'id' => null];
        if (!function_exists('send_transactional_email')) return ['status' => 'failed', 'reason' => 'resend-helper.php absent', 'id' => null];

        $month = date('Y-m');
        if ($cal !== 'essai') {
            // Même e-mail déjà parti à cette adresse ce mois-ci : pas deux fois
            if (ak_db_columns($pdo, 'marketing_envois')) {
                try {
                    $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_envois WHERE org_id = ? AND email = ? AND kind = ? AND mois = ?");
                    $st->execute([$org_id, $email, $kind, $month]);
                    if ((int) $st->fetchColumn() > 0) return ['status' => 'blocked', 'reason' => 'déjà envoyé ce mois-ci', 'id' => null];
                } catch (Throwable $e) { return ['status' => 'blocked', 'reason' => 'journal illisible', 'id' => null]; }
            }
            if (!ak_marketing_month_slot($pdo, $org_id, $kind, $month)) {
                return ['status' => 'blocked', 'reason' => 'un e-mail commercial est déjà parti ce mois-ci', 'id' => null];
            }
        }

        if (($opts['footer'] ?? true) !== false) {
            $org_name = (string) ($opts['org_name'] ?? '');
            if ($org_name === '') {
                try {
                    $st = $pdo->prepare("SELECT name FROM organizations WHERE id = ?");
                    $st->execute([$org_id]);
                    $org_name = (string) ($st->fetchColumn() ?: '');
                } catch (Throwable $e) {}
            }
            $html = ak_marketing_inject_footer($html, ak_marketing_footer_html($org_id, $email, $org_name));
        }

        $send_opts = [
            'from_name' => (string) ($opts['from_name'] ?? 'Assokit'),
            'headers'   => $headers,
            'tag'       => 'mkt-' . $kind,
        ];
        // Même adresse d'expédition que les e-mails d'essai d'avant (ak_asso_send_resend)
        if (defined('RESEND_FROM_EMAIL') && RESEND_FROM_EMAIL) $send_opts['from_email'] = RESEND_FROM_EMAIL;
        if (!empty($opts['reply_to'])) $send_opts['reply_to'] = (string) $opts['reply_to'];

        try {
            $r = send_transactional_email($email, $subject, $html, $send_opts);
        } catch (Throwable $e) {
            $r = ['success' => false, 'id' => null, 'error' => get_class($e)];
        }
        if (!empty($r['success'])) {
            ak_marketing_journal($pdo, $org_id, $email, $kind, $cal, isset($r['id']) ? (string) $r['id'] : null);
            return ['status' => 'sent', 'reason' => null, 'id' => isset($r['id']) ? (string) $r['id'] : null];
        }
        if ($cal !== 'essai') ak_marketing_month_release($pdo, $org_id, $month);
        return ['status' => 'failed', 'reason' => (string) ($r['error'] ?? 'échec d’envoi'), 'id' => null];
    }
}

// ------------------------------------------------------------------
// 5. Chiffres réels du mois
// ------------------------------------------------------------------

if (!function_exists('ak_orgs_month_facts')) {
    /**
     * Chiffres d'un mois pour plusieurs associations (version groupée, pour un cron) :
     * [org_id => facts], une requête par indicateur pour tout le lot. Lecture seule : aucun appel à
     * ak_get_current_plan / ak_get_usage (qui écrivent). Seulement les compteurs > 0 ; une association
     * sans rien a un tableau vide. Brouillons, annulés, avoirs, paiements de test exclus.
     * Clés possibles (entiers) :
     *   relances_factures         factures relancées automatiquement par Assokit (relances 1 à 3)
     *   relances_factures_payees  … dont payées depuis la première relance du mois
     *   relances_cotisations      membres à qui Assokit a rappelé leur cotisation (automatique)
     *   factures_recurrentes      factures récurrentes créées automatiquement (hors brouillons)
     *   factures_emises           factures émises dans le mois
     *   factures_payees, factures_payees_cents             factures réglées dans le mois (TTC)
     *   paiements_en_ligne, paiements_en_ligne_cents       paiements en ligne reçus (réels, remboursements déduits)
     *   devis_signes              devis signés dans le mois
     *   nouveaux_membres          comptes de membres créés dans le mois (actifs, non supprimés ; sans le compte
     *                             qui a créé l'association, sauf $opts['exclude_first_user'] = false)
     * Jamais « adhérents à jour de cotisation » (donnée non fiable), jamais de texte d'IA.
     * @param int[]  $org_ids
     * @param string $month 'AAAA-MM'
     */
    function ak_orgs_month_facts(PDO $pdo, array $org_ids, string $month, array $opts = ['exclude_first_user' => true]): array {
        if (!ak_mkt_month_ok($month)) throw new InvalidArgumentException('ak_orgs_month_facts : mois attendu au format AAAA-MM');
        $from = $month . '-01 00:00:00';
        // Par défaut, le compte qui a créé l'association n'est pas un « nouveau membre » (association créée dans le mois)
        return ak_orgs_period_facts($pdo, $org_ids, $from, date('Y-m-d H:i:s', strtotime($from . ' +1 month')), $opts);
    }
}

if (!function_exists('ak_orgs_period_facts')) {
    /**
     * Mêmes chiffres qu'ak_orgs_month_facts(), sur une période quelconque [$from, $to[ ('AAAA-MM-JJ HH:MM:SS'),
     * par exemple depuis le début d'un essai. Lecture seule, compteurs > 0 seulement.
     * $opts['exclude_first_user'] : ne pas compter dans « nouveaux_membres » le premier compte de l'association
     * (celui qui l'a créée à l'inscription : « 3 membres ont rejoint… » ne doit pas compter la présidente elle-même).
     */
    function ak_orgs_period_facts(PDO $pdo, array $org_ids, string $from, string $to, array $opts = []): array {
        $ok = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $d) && strtotime($d) !== false;
        if (!$ok($from) || !$ok($to) || strtotime($from) >= strtotime($to)) throw new InvalidArgumentException('ak_orgs_period_facts : période invalide');
        $ids = array_values(array_unique(array_filter(array_map('intval', $org_ids), fn($i) => $i > 0)));
        $out = [];
        foreach ($ids as $i) $out[$i] = [];
        if (!$ids) return $out;
        $skip_first = !empty($opts['exclude_first_user']);

        $has = fn(string $t, array $cols) => ($c = ak_db_columns($pdo, $t)) && !array_diff($cols, array_keys($c));
        $put = function (string $sql, array $params, array $keys) use ($pdo, &$out) {
            try {
                $st = $pdo->prepare($sql);
                $st->execute($params);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $oid = (int) $r['org_id'];
                    if (!isset($out[$oid])) continue;
                    foreach ($keys as $col => $key) {
                        $v = (int) ($r[$col] ?? 0);
                        if ($v > 0) $out[$oid][$key] = $v;
                    }
                }
            } catch (Throwable $e) {
                error_log('[ak_month_facts] ' . get_class($e) . ' ' . mb_substr($e->getMessage(), 0, 160));
            }
        };

        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);   // entiers validés ci-dessus
            $inv_ok = "i.status NOT IN ('draft', 'cancelled')"
                    . (isset(ak_db_columns($pdo, 'asso_invoices')['invoice_type']) ? " AND COALESCE(i.invoice_type, 'invoice') <> 'credit_note'" : "");

            // Relances de factures envoyées par Assokit (cron : sent_by_user_id vide), et payées depuis
            if ($has('asso_invoice_emails_log', ['org_id', 'invoice_id', 'email_type', 'status', 'sent_by_user_id', 'sent_at'])
                && $has('asso_invoices', ['id', 'org_id', 'status', 'paid_at'])) {
                $put("SELECT r.org_id, COUNT(*) AS n,
                             SUM(CASE WHEN i.status = 'paid' AND i.paid_at IS NOT NULL AND i.paid_at >= r.first_at THEN 1 ELSE 0 END) AS p
                      FROM (SELECT org_id, invoice_id, MIN(sent_at) AS first_at
                            FROM asso_invoice_emails_log
                            WHERE org_id IN ($in) AND email_type LIKE 'dunning%' AND status = 'sent'
                              AND sent_by_user_id IS NULL AND sent_at >= ? AND sent_at < ?
                            GROUP BY org_id, invoice_id) r
                      JOIN asso_invoices i ON i.id = r.invoice_id AND i.org_id = r.org_id
                      WHERE $inv_ok
                      GROUP BY r.org_id", [$from, $to], ['n' => 'relances_factures', 'p' => 'relances_factures_payees']);
            }

            // Rappels de cotisation envoyés par Assokit (automatiques)
            if ($has('asso_membership_reminders', ['org_id', 'user_id', 'sent_by_user_id', 'sent_at'])) {
                $put("SELECT org_id, COUNT(DISTINCT user_id) AS n FROM asso_membership_reminders
                      WHERE org_id IN ($in) AND sent_by_user_id IS NULL AND sent_at >= ? AND sent_at < ?
                      GROUP BY org_id", [$from, $to], ['n' => 'relances_cotisations']);
            }

            // Factures récurrentes créées automatiquement (les brouillons d'une récurrence sans envoi auto sont exclus)
            if ($has('asso_invoice_recurrence_runs', ['org_id', 'invoice_id', 'status', 'created_at'])) {
                $put("SELECT r.org_id, COUNT(DISTINCT r.invoice_id) AS n
                      FROM asso_invoice_recurrence_runs r
                      JOIN asso_invoices i ON i.id = r.invoice_id AND i.org_id = r.org_id
                      WHERE r.org_id IN ($in) AND r.status = 'success' AND r.created_at >= ? AND r.created_at < ? AND $inv_ok
                      GROUP BY r.org_id", [$from, $to], ['n' => 'factures_recurrentes']);
            }

            if ($has('asso_invoices', ['org_id', 'status', 'issued_at', 'paid_at', 'amount_ttc_cents'])) {
                // Factures émises dans le mois
                $put("SELECT i.org_id, COUNT(*) AS n FROM asso_invoices i
                      WHERE i.org_id IN ($in) AND i.issued_at >= ? AND i.issued_at < ? AND $inv_ok
                      GROUP BY i.org_id", [$from, $to], ['n' => 'factures_emises']);
                // Factures réglées dans le mois
                $put("SELECT i.org_id, COUNT(*) AS n, SUM(i.amount_ttc_cents) AS c FROM asso_invoices i
                      WHERE i.org_id IN ($in) AND i.status = 'paid' AND i.paid_at >= ? AND i.paid_at < ?"
                      . (isset(ak_db_columns($pdo, 'asso_invoices')['invoice_type']) ? " AND COALESCE(i.invoice_type, 'invoice') <> 'credit_note'" : "") . "
                      GROUP BY i.org_id", [$from, $to], ['n' => 'factures_payees', 'c' => 'factures_payees_cents']);
            }

            // Paiements en ligne reçus (mode réel seulement, remboursements déduits ; litiges exclus)
            if ($has('asso_online_payments', ['org_id', 'status', 'paid_at', 'amount_cents'])) {
                $oc = ak_db_columns($pdo, 'asso_online_payments');
                $net = isset($oc['refunded_cents']) ? "a.amount_cents - COALESCE(a.refunded_cents, 0)" : "a.amount_cents";
                $put("SELECT a.org_id, COUNT(*) AS n, SUM($net) AS c FROM asso_online_payments a
                      WHERE a.org_id IN ($in) AND a.status IN ('paid', 'partially_refunded') AND a.paid_at >= ? AND a.paid_at < ?"
                      . (isset($oc['mode']) ? " AND a.mode = 'live'" : "") . "
                      GROUP BY a.org_id", [$from, $to], ['n' => 'paiements_en_ligne', 'c' => 'paiements_en_ligne_cents']);
            }

            // Devis signés dans le mois
            if ($has('asso_quotes', ['org_id', 'status', 'signed_at'])) {
                $put("SELECT q.org_id, COUNT(*) AS n FROM asso_quotes q
                      WHERE q.org_id IN ($in) AND q.signed_at >= ? AND q.signed_at < ? AND q.status NOT IN ('draft', 'cancelled', 'refused')
                      GROUP BY q.org_id", [$from, $to], ['n' => 'devis_signes']);
            }

            // Nouveaux membres (comptes créés dans le mois, toujours actifs)
            if ($has('users', ['org_id', 'created_at'])) {
                $uc = ak_db_columns($pdo, 'users');
                $put("SELECT u.org_id, COUNT(*) AS n FROM users u
                      WHERE u.org_id IN ($in) AND u.created_at >= ? AND u.created_at < ?"
                      . (isset($uc['is_active']) ? " AND u.is_active = 1" : "")
                      . (isset($uc['deleted_at']) ? " AND u.deleted_at IS NULL" : "")
                      . ($skip_first ? " AND u.id <> (SELECT MIN(u2.id) FROM users u2 WHERE u2.org_id = u.org_id)" : "") . "
                      GROUP BY u.org_id", [$from, $to], ['n' => 'nouveaux_membres']);
            }
        }
        // Montants sans leur compteur (ou l'inverse) : on n'affiche pas un chiffre bancal
        foreach ($out as $oid => $f) {
            foreach (['factures_payees', 'paiements_en_ligne'] as $k) {
                if (empty($f[$k]) || empty($f[$k . '_cents'])) unset($out[$oid][$k], $out[$oid][$k . '_cents']);
            }
            if (empty($f['relances_factures'])) unset($out[$oid]['relances_factures_payees']);
        }
        return $out;
    }
}

if (!function_exists('ak_org_month_facts')) {
    /** Chiffres d'un mois ('AAAA-MM') pour une association. Voir ak_orgs_month_facts(). */
    function ak_org_month_facts(PDO $pdo, int $org_id, string $month): array {
        return ak_orgs_month_facts($pdo, [$org_id], $month)[$org_id] ?? [];
    }
}

if (!function_exists('ak_mkt_eur')) {
    /** 148000 → « 1 480 € » ; 2199 → « 21,99 € » (espaces insécables). */
    function ak_mkt_eur(int $cents): string {
        $dec = ($cents % 100) !== 0 ? 2 : 0;
        return number_format($cents / 100, $dec, ',', "\u{00A0}") . "\u{00A0}€";
    }
}

if (!function_exists('ak_month_label_fr')) {
    /** '2026-11' → « novembre 2026 ». */
    function ak_month_label_fr(string $month): string {
        if (!ak_mkt_month_ok($month)) return '';
        $noms = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        return $noms[(int) substr($month, 5, 2)] . ' ' . substr($month, 0, 4);
    }
}

if (!function_exists('ak_month_facts_sentences')) {
    /**
     * Phrases simples (texte brut, à échapper) tirées des chiffres d'ak_org_month_facts(), dans l'ordre
     * « ce qu'Assokit a fait pour vous » puis l'activité de l'association. La première commence par
     * « Ce mois-ci, » (mois en cours), « En novembre, » (mois passé de l'année) ou « En novembre 2025, ».
     * Exemple : « Ce mois-ci, Assokit a relancé pour vous 6 factures ; 4 ont été payées depuis. »
     * Tableau vide si aucun chiffre : ne rien écrire plutôt qu'un « 0 ».
     * @return string[]
     */
    function ak_month_facts_sentences(array $facts, string $month, string $org_name = ''): array {
        if (!ak_mkt_month_ok($month)) $month = date('Y-m');
        if ($month === date('Y-m')) $lead = 'Ce mois-ci, ';
        else $lead = 'En ' . (substr($month, 0, 4) === date('Y') ? explode(' ', ak_month_label_fr($month))[0] : ak_month_label_fr($month)) . ', ';
        return ak_facts_sentences($facts, $lead, $org_name);
    }
}

if (!function_exists('ak_facts_sentences')) {
    /**
     * Phrases d'ak_month_facts_sentences() avec une entrée en matière libre pour la première, par exemple
     * « Depuis le début de votre essai, » (texte brut, à échapper). Tableau vide si aucun chiffre.
     * @return string[]
     */
    function ak_facts_sentences(array $facts, string $lead, string $org_name = ''): array {
        $n = fn(string $k) => (int) ($facts[$k] ?? 0);
        $pl = fn(int $x, string $sing, string $plur) => $x > 1 ? $plur : $sing;
        $s = [];   // [texte tel qu'il s'écrit après « Ce mois-ci, », nom propre (Assokit) ou non]
        if (($x = $n('relances_factures')) > 0) {
            $p = min($x, $n('relances_factures_payees'));
            $s[] = ['Assokit a relancé pour vous ' . $x . ' ' . $pl($x, 'facture', 'factures')
                . ($p > 0 ? "\u{00A0}; " . ($x === 1 ? 'elle a été payée depuis' : $p . ' ' . $pl($p, 'a été payée', 'ont été payées') . ' depuis') : '') . '.', true];
        }
        if (($x = $n('relances_cotisations')) > 0) {
            $s[] = [$x === 1 ? 'Assokit a rappelé sa cotisation à 1 membre.' : 'Assokit a rappelé leur cotisation à ' . $x . ' membres.', true];
        }
        if (($x = $n('factures_recurrentes')) > 0) {
            $s[] = [$x . ' ' . $pl($x, 'facture récurrente a été créée', 'factures récurrentes ont été créées') . ' automatiquement.', false];
        }
        if (($x = $n('factures_emises')) > 0) {
            $s[] = ['vous avez émis ' . $x . ' ' . $pl($x, 'facture', 'factures') . '.', false];
        }
        if (($x = $n('factures_payees')) > 0) {
            $s[] = [$x . ' ' . $pl($x, 'facture a été réglée', 'factures ont été réglées') . ', pour ' . ak_mkt_eur($n('factures_payees_cents')) . ($x > 1 ? ' au total' : '') . '.', false];
        }
        if (($x = $n('paiements_en_ligne')) > 0) {
            $s[] = ['vous avez reçu ' . $x . ' ' . $pl($x, 'paiement', 'paiements') . ' en ligne, pour ' . ak_mkt_eur($n('paiements_en_ligne_cents')) . ($x > 1 ? ' au total' : '') . '.', false];
        }
        if (($x = $n('devis_signes')) > 0) {
            $s[] = [$x . ' devis ' . $pl($x, 'a été signé', 'ont été signés') . '.', false];
        }
        if (($x = $n('nouveaux_membres')) > 0) {
            $dest = trim($org_name) !== '' ? trim($org_name) : 'votre association';
            $s[] = [$x . ' ' . $pl($x, 'nouveau membre a rejoint', 'nouveaux membres ont rejoint') . ' ' . $dest . '.', false];
        }
        if (!$s) return [];

        $up = fn(string $t) => mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
        $lead = trim($lead) === '' ? '' : rtrim($lead) . ' ';
        $out = [];
        foreach ($s as $i => [$t]) $out[] = ($i === 0 && $lead !== '') ? $lead . $t : $up($t);
        return $out;
    }
}
