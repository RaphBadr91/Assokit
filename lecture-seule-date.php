<?php
/**
 * ============================================================
 * ASSOKIT — Date d'effet de l'accès limité de la formule Démarrage (lecture seule)
 * ============================================================
 * L'accès limité (Démarrage : données consultables et exportables, plus rien ne se crée, ne se modifie
 * ni ne s'envoie) n'est en service qu'après le préavis de 30 jours des CGU (§ 12). Jusqu'ici, le Fondateur
 * devait ajouter define('AK_DEMARRAGE_READONLY_LIVE', true); dans config.php le jour venu.
 *
 * Seconde voie, ADDITIVE : cli-preavis-lecture-seule.php envoie le préavis et enregistre la date d'effet
 * en base (table assokit_reglages, clé « demarrage_lecture_seule_effet »). Le jour venu, ce fichier pose
 * lui-même la constante AK_DEMARRAGE_READONLY_LIVE = true pour la requête en cours : toutes les lectures
 * existantes (plan-helpers.php, plan-controls.php, api/_app-plan.php, tarifs.php…) voient alors la même chose.
 *
 *   - Aucune date en base (cas par défaut), table absente, base illisible : RIEN ne change.
 *   - Constante déjà posée dans config.php (true ou false) : elle prime. define('AK_DEMARRAGE_READONLY_LIVE', false);
 *     dans config.php est donc l'interrupteur d'arrêt d'urgence (la date en base est alors ignorée).
 *   - La date en base est lue une fois par requête (une ligne, par sa clé primaire).
 *
 * Chargé par plan-helpers.php, au chargement (plan-controls.php, non modifié, charge plan-helpers.php par akc_load
 * avant de lire la constante), et par cron-coach-ia.php (qui appelle akc_readonly_live sans charger plan-helpers.php).
 * Aucune sortie, aucune écriture en base à la lecture.
 * ============================================================
 */

if (!defined('AK_LS_REGLAGE')) define('AK_LS_REGLAGE', 'demarrage_lecture_seule_effet');

if (!function_exists('ak_reglage_get')) {
    /** Valeur d'un réglage de la plateforme (table assokit_reglages), null si absent ou illisible. Lecture seule. */
    function ak_reglage_get(?PDO $pdo, string $cle): ?string {
        if (!$pdo instanceof PDO) return null;
        // Erreurs en exceptions le temps de la lecture : jamais d'avertissement affiché dans une page ou un JSON
        $mode = null;
        try { $mode = $pdo->getAttribute(PDO::ATTR_ERRMODE); if ($mode !== PDO::ERRMODE_EXCEPTION) $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) {}
        try {
            $st = $pdo->prepare("SELECT valeur FROM assokit_reglages WHERE cle = ? LIMIT 1");
            $st->execute([$cle]);
            $v = $st->fetchColumn();
            return ($v === false || $v === null) ? null : (string) $v;
        } catch (Throwable $e) {
            return null;   // table absente (migration pas passée) : aucun réglage
        } finally {
            if ($mode !== null && $mode !== PDO::ERRMODE_EXCEPTION) { try { $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode); } catch (Throwable $e) {} }
        }
    }
}

if (!function_exists('ak_reglage_set')) {
    /**
     * Enregistre (ou efface, avec null) un réglage de la plateforme. Crée la table si besoin (même définition que
     * migrations/2026-12-18-relances-achat.sql). Réservé aux scripts du Fondateur (ligne de commande).
     */
    function ak_reglage_set(PDO $pdo, string $cle, ?string $valeur): bool {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS assokit_reglages (
                cle        VARCHAR(64)  NOT NULL PRIMARY KEY,
                valeur     VARCHAR(255) NULL,
                updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            if ($valeur === null) {
                $pdo->prepare("DELETE FROM assokit_reglages WHERE cle = ?")->execute([$cle]);
            } else {
                $pdo->prepare("INSERT INTO assokit_reglages (cle, valeur) VALUES (?, ?)
                               ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), updated_at = NOW()")->execute([$cle, $valeur]);
            }
            ak_lecture_seule_effet_ts(null, true);   // cache de la requête vidé
            return true;
        } catch (Throwable $e) {
            error_log('[ak_reglage_set] ' . get_class($e));
            return false;
        }
    }
}

if (!function_exists('ak_lecture_seule_effet_ts')) {
    /**
     * Début de l'accès limité enregistré en base (horodatage, minuit heure de Paris le jour d'effet), ou null.
     * Valeur attendue : 'AAAA-MM-JJ' (ou 'AAAA-MM-JJ HH:MM:SS'). Mise en cache pour la requête.
     */
    function ak_lecture_seule_effet_ts(?PDO $pdo, bool $reset = false): ?int {
        static $memo = false;
        if ($reset) { $memo = false; return null; }
        if ($memo !== false) return $memo;
        if (!$pdo instanceof PDO) return null;   // pas de cache : la base viendra peut-être plus tard
        $v = trim((string) ak_reglage_get($pdo, AK_LS_REGLAGE));
        $ts = null;
        if ($v !== '' && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $v)) {
            // Minuit heure de Paris, quel que soit le fuseau par défaut du PHP du serveur (aucun réglage global touché)
            try {
                $d = new DateTimeImmutable(strlen($v) === 10 ? $v . ' 00:00:00' : $v, new DateTimeZone('Europe/Paris'));
                $ts = $d->getTimestamp();
            } catch (Throwable $e) {
                $t = strtotime(strlen($v) === 10 ? $v . ' 00:00:00' : $v);
                if ($t !== false) $ts = $t;
            }
        }
        return $memo = $ts;
    }
}

if (!function_exists('ak_lecture_seule_date_apply')) {
    /**
     * Accès limité en service par la date enregistrée en base ? Si oui (date atteinte) et que config.php ne dit
     * rien, pose AK_DEMARRAGE_READONLY_LIVE = true pour la suite de la requête. Renvoie la valeur effective de la
     * constante, ou false (pas de date, date à venir, base illisible).
     */
    function ak_lecture_seule_date_apply(?PDO $pdo = null): bool {
        if (defined('AK_DEMARRAGE_READONLY_LIVE')) return (bool) AK_DEMARRAGE_READONLY_LIVE;
        if (!$pdo instanceof PDO && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) $pdo = $GLOBALS['pdo'];
        $ts = ak_lecture_seule_effet_ts($pdo);
        if ($ts === null || time() < $ts) return false;
        define('AK_DEMARRAGE_READONLY_LIVE', true);
        return true;
    }
}
