<?php
/**
 * ============================================================
 * ASSOKIT — Garde-fous de l'espace de démonstration DEMO F
 * ============================================================
 * Les identifiants de la démo sont partagés avec des prospects. On évite donc :
 *   - tout e-mail réel : vers une adresse de démo (domaine fictif sous
 *     assokit.fr, rebonds = réputation d'envoi abîmée), ou envoyé depuis une
 *     session de la démo (sinon n'importe qui pourrait écrire à n'importe qui
 *     avec l'adresse d'Assokit). L'envoi est simulé et réussit à l'écran.
 *   - toute modification des comptes de connexion partagés (mot de passe,
 *     e-mail, 2FA, suppression), qui bloquerait la démo pour tout le monde.
 *
 * Tout est réinitialisé chaque nuit (seed-demo-formation.php).
 * ============================================================
 */

if (!defined('AK_DEMO_SLUG')) define('AK_DEMO_SLUG', 'demo-formation');
if (!defined('AK_DEMO_DOMAIN')) define('AK_DEMO_DOMAIN', 'demo-f.assokit.fr');

if (!function_exists('ak_demo_org_id')) {
    /** id de l'organisation de démo (0 si absente). */
    function ak_demo_org_id(): int {
        static $id = null;
        if ($id !== null) return $id;
        $id = 0;
        global $pdo;
        if ($pdo instanceof PDO) {
            try {
                $s = $pdo->prepare("SELECT id FROM organizations WHERE slug = ? LIMIT 1");
                $s->execute([AK_DEMO_SLUG]);
                $id = (int)$s->fetchColumn();
            } catch (Throwable $e) {}
        }
        return $id;
    }
}

if (!function_exists('ak_is_demo_org')) {
    function ak_is_demo_org($org_id): bool {
        $demo = ak_demo_org_id();
        if ($demo > 0 && (int)$org_id === $demo) return true;
        // Associations de démo commerciales (identifiants publics) : e-mails et SMS simulés aussi
        static $extra = null;
        if ($extra === null) {
            $extra = [];
            global $pdo;
            if ($pdo instanceof PDO) {
                try {
                    // df-suivie-* : associations fictives suivies par la collectivité de démonstration
                    // « Ville de Démoville » (demo-formation/60-collectivite.php), sans compte de connexion
                    $extra = array_map('intval', $pdo->query("SELECT id FROM organizations WHERE BINARY slug IN ('demo-evry', 'demo-corbeil', 'demo-paris', 'demo-tpe', 'df-suivie-omnisports', 'df-suivie-jardins', 'df-suivie-musique', 'df-suivie-entraide')")->fetchAll(PDO::FETCH_COLUMN));
                } catch (Throwable $e) {}
            }
        }
        return in_array((int)$org_id, $extra, true);
    }
}

if (!function_exists('ak_demo_session')) {
    /** La personne connectée navigue-t-elle dans la démo ? */
    function ak_demo_session(): bool {
        if (session_status() !== PHP_SESSION_ACTIVE && empty($_SESSION)) return false;
        $u = function_exists('current_user') ? current_user() : null;
        if (!is_array($u)) return false;
        if (ak_is_demo_org($u['org_id'] ?? 0)) return true;
        // Agent de la collectivité de démonstration (aucune association : org_id vide)
        return (int)($u['org_id'] ?? 0) <= 0 && ak_demo_parent_org_user($u);
    }
}

if (!function_exists('ak_demo_parent_org_id')) {
    /**
     * id de la collectivité de démonstration « Ville de Démoville » (0 si absente) : celle du
     * compte partagé collectivite@demo-f.assokit.fr (demo-formation/60-collectivite.php).
     */
    function ak_demo_parent_org_id(): int {
        static $id = null;
        if ($id !== null) return $id;
        $id = 0;
        global $pdo;
        if ($pdo instanceof PDO) {
            try {
                $s = $pdo->prepare("SELECT parent_org_id FROM users WHERE email = ? AND (org_id IS NULL OR org_id = 0) LIMIT 1");
                $s->execute(['collectivite@' . AK_DEMO_DOMAIN]);
                $id = (int)$s->fetchColumn();
            } catch (Throwable $e) {}
        }
        return $id;
    }
}

if (!function_exists('ak_demo_parent_org_user')) {
    /**
     * Ce compte est-il un agent de la collectivité de démonstration ? Comme pour DEMO F, ses
     * e-mails sont simulés : le compte est partagé (stores, démonstrations).
     * @param array $user  ligne users (parent_org_id relu en base s'il manque)
     */
    function ak_demo_parent_org_user(array $user): bool {
        $demo = ak_demo_parent_org_id();
        if ($demo <= 0) return false;
        $pid = $user['parent_org_id'] ?? null;
        if ($pid === null && !empty($user['id'])) {
            global $pdo;
            if (!($pdo instanceof PDO)) return false;
            try {
                $s = $pdo->prepare("SELECT parent_org_id FROM users WHERE id = ? LIMIT 1");
                $s->execute([(int)$user['id']]);
                $pid = $s->fetchColumn();
            } catch (Throwable $e) { return false; }
        }
        return (int)$pid === $demo;
    }
}

if (!function_exists('ak_demo_address')) {
    /** Adresse fictive (domaine de démo ou domaines réservés aux exemples). */
    function ak_demo_address(string $email): bool {
        $email = strtolower(trim($email));
        if (preg_match('/<([^>]+)>/', $email, $m)) $email = trim($m[1]);
        $dom = substr(strrchr($email, '@') ?: '', 1);
        if ($dom === '') return false;
        return $dom === AK_DEMO_DOMAIN
            || substr($dom, -strlen('.' . AK_DEMO_DOMAIN)) === '.' . AK_DEMO_DOMAIN
            || in_array($dom, ['example.org', 'example.com', 'example.net'], true)
            || preg_match('/\.(invalid|test|example)$/', $dom);
    }
}

if (!function_exists('ak_demo_public_form_mail')) {
    /**
     * Envois d'un formulaire public (page Contact) : ils ne partent que vers
     * l'équipe Assokit et vers l'adresse que le visiteur vient de saisir,
     * jamais vers un tiers choisi dans la démo. Une session de démo ouverte
     * dans le même navigateur (le prospect qui vient de tester) ne doit donc
     * pas les bloquer. Appeler avec true juste avant l'envoi, false juste
     * après ; les adresses de démo restent simulées.
     */
    function ak_demo_public_form_mail(?bool $on = null): bool {
        static $flag = false;
        if ($on !== null) $flag = $on;
        return $flag;
    }
}

if (!function_exists('ak_demo_mail_blocked')) {
    /**
     * TRUE = ne pas envoyer (et faire comme si l'envoi avait réussi).
     * @param string|array $to
     */
    function ak_demo_mail_blocked($to): bool {
        if (!ak_demo_public_form_mail() && ak_demo_session()) {
            error_log('[demo] e-mail simulé (session DEMO F)');
            return true;
        }
        $list = is_array($to) ? $to : [$to];
        if (!$list) return false;
        foreach ($list as $a) {
            if (!ak_demo_address((string)$a)) return false;
        }
        error_log('[demo] e-mail simulé vers adresse(s) de démo');
        return true;
    }
}

if (!function_exists('ak_demo_protected_account')) {
    /**
     * Compte de connexion partagé de la démo (admin@, salarie@…, collectivite@) : on n'en
     * change ni le mot de passe, ni l'e-mail, ni la 2FA, et on ne le supprime pas.
     * @param array|int $user  ligne users (avec email) ou id
     */
    function ak_demo_protected_account($user): bool {
        if (!is_array($user)) {
            global $pdo;
            if (!($pdo instanceof PDO) || (int)$user <= 0) return false;
            try {
                $s = $pdo->prepare("SELECT email, org_id FROM users WHERE id = ?");
                $s->execute([(int)$user]);
                $user = $s->fetch(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { return false; }
        }
        $email = strtolower((string)($user['email'] ?? ''));
        // Comptes de démo / de validation Apple-Google : mot de passe connu, donc figés
        if (in_array($email, ['demo@assokit.fr', 'apple.review@assokit.fr', 'demo-review@assokit.fr'], true)) return true;
        return in_array($email, array_map(fn($p) => $p . '@' . AK_DEMO_DOMAIN,
            ['admin', 'salarie', 'benevole', 'membre', 'financeur', 'collectivite']), true);
    }
}

if (!function_exists('ak_demo_billing_locked')) {
    /**
     * Facturation Assokit fermée pour cette session ?
     *   - dans l'app et pour le compte d'examen (ak_billing_hidden, Apple 3.1.1) ;
     *   - pour DEMO F (comptes @demo-f.assokit.fr) ;
     *   - pour toute association de démo (ak_is_demo_org : DEMO F et démos
     *     commerciales), dont les identifiants sont publics.
     * Résilier ou supprimer l'association de démo fermerait l'accès de tous ses
     * comptes, ceux remis aux évaluateurs Apple et Google compris, jusqu'à la
     * remise à zéro de la nuit.
     * @param int $org_id  association de la session (0 : relue par current_user())
     */
    function ak_demo_billing_locked(int $org_id = 0): bool {
        if (!function_exists('ak_billing_hidden') && is_file(__DIR__ . '/app-context.php')) require_once __DIR__ . '/app-context.php';
        if (function_exists('ak_billing_hidden') && ak_billing_hidden()) return true;
        if ($org_id <= 0 && function_exists('current_user')) $org_id = (int)((current_user() ?: [])['org_id'] ?? 0);
        return $org_id > 0 && ak_is_demo_org($org_id);
    }
}

if (!function_exists('ak_demo_block_billing_action')) {
    /**
     * À appeler en tête de chaque point d'envoi (POST) de facturation Assokit :
     * résiliation, suppression de l'association, changement de formule,
     * paiement, commande d'option. Masquer la page ne suffit pas, un POST
     * forgé doit aussi être refusé. Page : renvoi vers $to. API JSON : 403.
     */
    function ak_demo_block_billing_action(int $org_id = 0, string $to = '/dashboard', bool $json = false): void {
        if (!ak_demo_billing_locked($org_id)) return;
        if ($json) {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['ok' => false, 'error' => 'Paiement indisponible ici. Rendez-vous sur assokit.fr.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!headers_sent()) header('Location: ' . $to, true, 302);
        exit;
    }
}

if (!function_exists('ak_demo_message')) {
    /** Message standard affiché quand une action est neutralisée dans la démo. */
    function ak_demo_message(): string {
        return 'Action désactivée dans l’espace de démonstration : ce compte est partagé. Tout est remis à zéro chaque nuit.';
    }
}
