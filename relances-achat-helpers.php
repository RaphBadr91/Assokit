<?php
/**
 * ============================================================
 * ASSOKIT — Relances d'achat : textes et règles des e-mails d'Assokit aux associations
 * ============================================================
 * Utilisé par :
 *   - cron-trial-check.php       séquence d'essai (J+2 aide, J-7 selon l'usage réel, J-3, J-1, fin, J+3) ;
 *   - cron-mois-assokit.php      « Votre mois de … avec Assokit » (1er jour ouvré du mois) ;
 *   - cli-preavis-lecture-seule.php  préavis contractuel de l'accès limité (et son rappel à J-7, cron-trial-check).
 *
 * Règles (docs/RELANCES-ACHAT.md) :
 *   - envoi commercial : TOUJOURS par ak_marketing_send() (marketing-helpers.php : garde démos / comptes
 *     d'examen / adresses désinscrites, lien de désinscription, List-Unsubscribe, plafond d'un e-mail commercial
 *     par mois et par association hors calendrier d'essai) ;
 *   - e-mail contractuel (préavis de lecture seule) : ak_ra_contract_send(), mêmes exclusions SAUF l'opposition
 *     aux offres, sans lien de désinscription ;
 *   - chiffres : ak_orgs_month_facts / ak_orgs_period_facts (lecture seule, compteurs > 0, brouillons exclus) ;
 *   - prix : lus en base (includes-pricing.php, annual-billing-helpers.php), HT + note de TVA, jamais en dur ;
 *     la formule annuelle n'est citée que si sa vente est ouverte (ak_annual_enabled) ;
 *   - bouton unique ; vers /mon-asso-plan?src=<clé> pour les e-mails qui présentent les formules (page bloquée
 *     dans l'app) ; vers la page utile du site pour les e-mails d'aide ;
 *   - signature « L'équipe Assokit », vouvoiement, réponse possible (Reply-To : contact@).
 * Toutes les fonctions de ce fichier sont en LECTURE SEULE, sauf ak_ra_contract_send (envoi) et
 * ak_ra_preavis_run (envoi + carnet cron_envois).
 * ============================================================
 */

require_once __DIR__ . '/marketing-helpers.php';     // garde, envoi, chiffres (charge demo-guard, trial-helpers, resend-helper)
require_once __DIR__ . '/includes-pricing.php';      // prix lus en base, note de TVA
require_once __DIR__ . '/cron-lots.php';             // carnet cron_envois (ak_envoi_reserver / ak_envoi_rendre)
if (is_file(__DIR__ . '/lecture-seule-date.php')) require_once __DIR__ . '/lecture-seule-date.php';

if (!defined('AK_RA_SITE')) define('AK_RA_SITE', 'https://assokit.fr');

// ------------------------------------------------------------------
// Outils
// ------------------------------------------------------------------

if (!function_exists('ak_ra_e')) {
    function ak_ra_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('ak_ra_nb')) {
    /** 3000 → « 3 000 » (espace insécable). */
    function ak_ra_nb(int $n): string { return number_format($n, 0, ',', "\u{00A0}"); }
}

if (!function_exists('ak_ra_url')) {
    /** https://assokit.fr/<chemin>?src=<clé> (suivi de l'origine du clic). */
    function ak_ra_url(string $path, string $src): string {
        $path = '/' . ltrim($path, '/');
        return AK_RA_SITE . $path . (strpos($path, '?') === false ? '?' : '&') . 'src=' . rawurlencode($src);
    }
}

if (!function_exists('ak_ra_plan_url')) {
    /** Bouton des e-mails qui présentent les formules : https://assokit.fr/mon-asso-plan?src=<clé>. */
    function ak_ra_plan_url(string $src): string { return ak_ra_url('/mon-asso-plan', $src); }
}

if (!function_exists('ak_ra_reply_to')) {
    function ak_ra_reply_to(): string {
        return defined('AK_SUPPORT_EMAIL') && AK_SUPPORT_EMAIL ? (string) AK_SUPPORT_EMAIL : 'contact@assokit.fr';
    }
}

if (!function_exists('ak_ra_date_fr')) {
    /**
     * Horodatage → « 17 janvier 2027 » (« 1er » le premier du mois), jour lu à l'heure de Paris (comme la date d'effet
     * de l'accès limité, lecture-seule-date.php), quel que soit le fuseau par défaut du PHP du serveur.
     */
    function ak_ra_date_fr(int $ts): string {
        $m = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        try { $dt = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Paris')); }
        catch (Throwable $e) { $dt = (new DateTimeImmutable())->setTimestamp($ts); }
        $d = (int) $dt->format('j');
        return ($d === 1 ? '1er' : $d) . ' ' . $m[(int) $dt->format('n')] . ' ' . $dt->format('Y');
    }
}

if (!function_exists('ak_ra_month_name')) {
    /** '2026-11' → « novembre ». */
    function ak_ra_month_name(string $month): string {
        $l = ak_month_label_fr($month);
        return $l === '' ? '' : explode(' ', $l)[0];
    }
}

if (!function_exists('ak_ra_de')) {
    /** « de » ou « d’ » devant un mot (élision devant voyelle ou h muet) : « d’avril », « d’août », « de mai ». */
    function ak_ra_de(string $word): string {
        return preg_match('/^[aeiouyàâäéèêëîïôöûùüh]/iu', $word) ? 'd’' : 'de ';
    }
}

if (!function_exists('ak_ra_days_until')) {
    /** Nombre de jours (calendaires, heure de Paris) d'aujourd'hui ($now) au jour de $ts : 0 le jour même. */
    function ak_ra_days_until(int $ts, ?int $now = null): int {
        try {
            $tz = new DateTimeZone('Europe/Paris');
            $a = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone($tz)->setTime(0, 0);
            $b = (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->setTime(0, 0);
            return (int) $a->diff($b)->format('%r%a');
        } catch (Throwable $e) {
            return (int) floor(($ts - ($now ?? time())) / 86400);
        }
    }
}

if (!function_exists('ak_ra_list')) {
    /** Liste à puces d'e-mail (éléments déjà en HTML). */
    function ak_ra_list(array $items_html): string {
        if (!$items_html) return '';
        $li = '';
        foreach ($items_html as $i) $li .= '<li style="margin:0 0 6px;">' . $i . '</li>';
        return '<ul style="margin:10px 0 14px;padding-left:20px;">' . $li . '</ul>';
    }
}

if (!function_exists('ak_ra_wrap')) {
    /**
     * Gabarit des e-mails d'Assokit aux associations (vouvoiement, signature « L'équipe Assokit »).
     * Le repère <!-- Footer --> permet à ak_marketing_send() d'ajouter le pied de désinscription dessous.
     * $cta_url / $cta_label : bouton unique (null : pas de bouton). $note_html : petite mention sous la signature.
     */
    function ak_ra_wrap(string $first_name, string $body_html, ?string $cta_url, ?string $cta_label, string $org_name,
                        string $preheader = '', string $note_html = ''): string {
        $e = 'ak_ra_e';
        $hello = trim($first_name) !== '' ? 'Bonjour ' . $e(trim($first_name)) . ',' : 'Bonjour,';
        $btn = '';
        if ($cta_url && $cta_label) {
            $btn = '<div style="text-align:center;margin:26px 0 8px;">'
                 . '<a href="' . $e($cta_url) . '" style="background:#059669;color:#ffffff;text-decoration:none;padding:13px 28px;border-radius:10px;display:inline-block;font-weight:600;font-size:15px;">' . $e($cta_label) . '</a></div>'
                 . '<div style="text-align:center;font-size:11.5px;color:#64748B;margin-top:10px;">Si le bouton ne fonctionne pas, copiez ce lien dans votre navigateur :<br>'
                 . '<span style="word-break:break-all;">' . $e($cta_url) . '</span></div>';
        }
        $pre = $preheader !== '' ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $e($preheader) . '</div>' : '';
        return '<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Assokit</title>
</head>
<body style="margin:0;padding:0;background:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1e293b;line-height:1.6;">
' . $pre . '
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f8fafc;padding:32px 12px;">
<tr><td align="center">
    <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="background:#ffffff;border-radius:14px;overflow:hidden;max-width:600px;width:100%;box-shadow:0 1px 3px rgba(0,0,0,0.06);">
        <!-- Header -->
        <tr><td style="padding:22px 30px;border-bottom:1px solid #e2e8f0;">
            <div style="font-size:18px;font-weight:700;color:#0F172A;">Assokit</div>
            ' . (trim($org_name) !== '' ? '<div style="font-size:12.5px;color:#64748B;margin-top:2px;">' . $e(trim($org_name)) . '</div>' : '') . '
        </td></tr>
        <!-- Body -->
        <tr><td style="padding:28px 30px 24px;font-size:15px;color:#334155;">
            <p style="margin:0 0 14px;font-weight:600;color:#0F172A;">' . $hello . '</p>
            ' . $body_html . '
            ' . $btn . '
            <p style="margin:26px 0 0;">À très bientôt,<br><strong>L’équipe Assokit</strong></p>
            ' . ($note_html !== '' ? '<p style="margin:18px 0 0;font-size:12px;line-height:1.55;color:#64748B;">' . $note_html . '</p>' : '') . '
        </td></tr>
        <!-- Footer -->
        <tr><td style="padding:18px 30px;background:#f8fafc;border-top:1px solid #e2e8f0;text-align:center;font-size:12px;color:#64748B;">
            Assokit · le logiciel de gestion des associations · <a href="https://assokit.fr" style="color:#64748B;text-decoration:underline;">assokit.fr</a>
        </td></tr>
    </table>
</td></tr>
</table>
</body>
</html>';
    }
}

if (!function_exists('ak_ra_p')) {
    function ak_ra_p(string $html, string $style = ''): string {
        return '<p style="margin:0 0 14px;' . $style . '">' . $html . '</p>';
    }
}

// ------------------------------------------------------------------
// Prix (lus en base)
// ------------------------------------------------------------------

if (!function_exists('ak_ra_price')) {
    /** « 21,99 € HT/mois » (« … (26,39 € TTC) » si la TVA s'applique), lu en base. */
    function ak_ra_price(PDO $pdo, string $slug): string {
        return (string) ak_plan_price($slug, $pdo)['label'];
    }
}

if (!function_exists('ak_ra_vat_note_html')) {
    function ak_ra_vat_note_html(PDO $pdo): string {
        return '<p style="margin:0 0 8px;font-size:12px;color:#64748B;">' . ak_ra_e(ak_vat_note($pdo)) . '</p>';
    }
}

if (!function_exists('ak_ra_annual_on')) {
    /** Vente à l'année ouverte par le Fondateur (cli-formule-annuelle.php --activer) ? Sinon : jamais citée. */
    function ak_ra_annual_on(PDO $pdo): bool {
        if (!is_file(__DIR__ . '/annual-billing-helpers.php')) return false;
        try {
            require_once __DIR__ . '/annual-billing-helpers.php';
            if (!function_exists('ak_stripe_config_get') && is_file(__DIR__ . '/stripe-config-helpers.php')) @require_once __DIR__ . '/stripe-config-helpers.php';
            return ak_annual_enabled($pdo);
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ak_ra_annual')) {
    /**
     * Prix annuel d'une formule (10 × le prix mensuel HT lu en base, annual-billing-helpers.php), ou null si la vente
     * à l'année est fermée ou la formule non concernée. Clés d'ak_annual_price + 'monthly_12' (« 263,88 € HT »).
     */
    function ak_ra_annual(PDO $pdo, string $slug): ?array {
        if (!in_array($slug, ['ak-essentiel', 'assokit', 'ak-equipe'], true) || !ak_ra_annual_on($pdo)) return null;
        $st = ak_pricing_state($pdo);
        $m = (int) ($st['plans'][$slug]['price'] ?? 0);
        if ($m <= 0) return null;
        $a = ak_annual_price($m, $st['vat_rate']);
        $a['monthly_12'] = ak_price_eur($m * 12) . "\u{00A0}HT";
        return $a;
    }
}

if (!function_exists('ak_ra_billed_at_grid')) {
    /**
     * L'abonné paie-t-il le prix ACTUEL de la grille pour cette formule ? Prix Stripe de sa ligne ($price_id,
     * asso_subscriptions.stripe_price_id) relu une fois chez Stripe : mensuel, actif, en euros, HT, du montant de la
     * grille. Non (ancien prix gardé après un changement de grille, ancienne formule historique, Stripe illisible,
     * ligne sans prix) : aucune comparaison « au lieu de … » ni économie n'est citée.
     */
    function ak_ra_billed_at_grid(PDO $pdo, string $slug, string $price_id): bool {
        static $memo = [];
        if (!preg_match('/^price_[A-Za-z0-9_]+$/', $price_id)) return false;
        $m = (int) (ak_pricing_state($pdo)['plans'][$slug]['price'] ?? 0);
        if ($m <= 0) return false;
        $k = spl_object_id($pdo) . '|' . $price_id . '|' . $m;
        if (array_key_exists($k, $memo)) return $memo[$k];
        if (!function_exists('ak_stripe_price_problem')) {
            foreach (['stripe-config-helpers.php', 'stripe-helpers.php'] as $f) if (is_file(__DIR__ . '/' . $f)) @require_once __DIR__ . '/' . $f;
        }
        if (!function_exists('ak_stripe_price_problem') || !function_exists('ak_stripe_api_call')) return $memo[$k] = false;
        try {
            return $memo[$k] = ak_stripe_price_problem($pdo, $price_id, $m) === null;
        } catch (Throwable $e) {
            return $memo[$k] = false;
        }
    }
}

if (!function_exists('ak_ra_annual_sentence')) {
    /** « Vous préférez régler à l'année ? 219,90 € HT/an : 12 mois pour le prix de 10 (2 mois offerts). » (HTML) ou ''. */
    function ak_ra_annual_sentence(PDO $pdo, string $slug = 'assokit'): string {
        $a = ak_ra_annual($pdo, $slug);
        if (!$a) return '';
        // Même précision que le préavis et docs/formule-annuelle.md : « sans engagement » ne vaut que pour le mois
        return 'Vous préférez régler à l’année ? <strong>' . ak_ra_e($a['label']) . '</strong> : 12 mois pour le prix de 10, soit ' . ak_ra_e($a['offer'])
             . ' (année payée d’avance, résiliation effective à la fin de l’année payée).';
    }
}

if (!function_exists('ak_ra_limits')) {
    /** Volumes d'une formule lus en base (ak_pricing_state) : adherents, emails, ai (null = sans plafond). */
    function ak_ra_limits(PDO $pdo, string $slug): array {
        $p = ak_pricing_state($pdo)['plans'][$slug] ?? [];
        return ['adherents' => $p['adherents'] ?? null, 'emails' => $p['emails'] ?? null, 'ai' => $p['ai'] ?? null];
    }
}

if (!function_exists('ak_ra_pro_volumes')) {
    /** « 500 membres, 3 000 e-mails et 300 crédits IA par mois » d'après la base ('' si rien de lisible). */
    function ak_ra_pro_volumes(PDO $pdo, string $slug = 'assokit'): string {
        $l = ak_ra_limits($pdo, $slug);
        $b = [];
        if ($l['adherents'] !== null) $b[] = ak_ra_nb((int) $l['adherents']) . ' membres';
        if ($l['emails'] !== null) $b[] = ak_ra_nb((int) $l['emails']) . ' e-mails';
        if ($l['ai'] !== null) $b[] = ak_ra_nb((int) $l['ai']) . ' crédits IA';
        if (!$b) return '';
        $last = array_pop($b);
        return ($b ? implode(', ', $b) . ' et ' : '') . $last . ' par mois';
    }
}

// ------------------------------------------------------------------
// Accès limité (lecture seule) : phrase d'information pour les e-mails d'essai
// ------------------------------------------------------------------

if (!function_exists('ak_ra_readonly_effect_ts')) {
    /** Date d'effet de l'accès limité : en base (préavis envoyé) ; 0 s'il est déjà en service par config.php ; null sinon. */
    function ak_ra_readonly_effect_ts(PDO $pdo): ?int {
        if (defined('AK_DEMARRAGE_READONLY_LIVE')) return AK_DEMARRAGE_READONLY_LIVE ? 0 : null;
        return function_exists('ak_lecture_seule_effet_ts') ? ak_lecture_seule_effet_ts($pdo) : null;
    }
}

if (!function_exists('ak_ra_readonly_sentence')) {
    /**
     * Ce qui se passe sans formule, une fois l'accès limité annoncé (préavis envoyé) ou en service : '' sinon.
     * Texte brut. Jamais de date inventée : celle du préavis, ou rien.
     */
    function ak_ra_readonly_sentence(PDO $pdo): string {
        $ts = ak_ra_readonly_effect_ts($pdo);
        if ($ts === null) return '';
        $what = 'vos données restent consultables et exportables, mais il n’est plus possible d’y créer ni d’y modifier quoi que ce soit, ni d’envoyer des e-mails depuis l’espace.';
        if ($ts > time()) return 'À partir du ' . ak_ra_date_fr($ts) . ', un espace sans formule passe en accès limité : ' . $what;
        return 'Sans formule, votre espace passe en accès limité : ' . $what;
    }
}

// ------------------------------------------------------------------
// Chiffres réels de l'essai, et ce que l'association garde
// ------------------------------------------------------------------

if (!function_exists('ak_ra_trial_from')) {
    /**
     * Début de l'essai : création de l'association, ou (essai ouvert plus tard par le Fondateur) fin d'essai moins
     * la durée de l'essai. 'AAAA-MM-JJ HH:MM:SS' ou null.
     */
    function ak_ra_trial_from(PDO $pdo, int $org_id): ?string {
        try {
            $st = $pdo->prepare("SELECT created_at, trial_ends_at FROM organizations WHERE id = ?");
            $st->execute([$org_id]);
            $o = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return null; }
        $c = !empty($o['created_at']) ? strtotime((string) $o['created_at']) : false;
        $t = !empty($o['trial_ends_at']) ? strtotime((string) $o['trial_ends_at']) : false;
        $days = defined('AK_TRIAL_DAYS') ? (int) AK_TRIAL_DAYS : 14;
        $from = $c ?: null;
        if ($t && (!$from || $from < $t - ($days + 16) * 86400)) $from = $t - $days * 86400;
        return $from ? date('Y-m-d H:i:s', $from) : null;
    }
}

if (!function_exists('ak_ra_trial_facts')) {
    /** Chiffres réels depuis le début de l'essai (ak_orgs_period_facts, sans compter le compte créateur). */
    function ak_ra_trial_facts(PDO $pdo, int $org_id): array {
        $from = ak_ra_trial_from($pdo, $org_id);
        if ($from === null || strtotime($from) >= time()) return [];
        try {
            return ak_orgs_period_facts($pdo, [$org_id], $from, date('Y-m-d H:i:s', time() + 1), ['exclude_first_user' => true])[$org_id] ?? [];
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('ak_ra_is_active')) {
    /**
     * Essai « actif » : au moins un vrai geste de gestion (facture émise ou réglée, devis signé, paiement en ligne,
     * relance ou facture récurrente partie), ou au moins 5 membres enregistrés. Sinon : e-mail d'aide.
     */
    function ak_ra_is_active(array $facts): bool {
        foreach (['factures_emises', 'factures_payees', 'devis_signes', 'paiements_en_ligne', 'relances_factures',
                  'relances_cotisations', 'factures_recurrentes'] as $k) {
            if ((int) ($facts[$k] ?? 0) > 0) return true;
        }
        return (int) ($facts['nouveaux_membres'] ?? 0) >= 5;
    }
}

if (!function_exists('ak_ra_kept_sentence')) {
    /**
     * « Tout est conservé : 42 membres, 7 factures et 3 devis. » (3 éléments au plus, comptés en base, brouillons et
     * annulés exclus) ; '' si rien. $bare : la liste seule (« 42 membres, 7 factures et 3 devis »). Lecture seule.
     * $tpe : « utilisateurs » au lieu de « membres » (TPE / entreprise : ak_ra_org_is_tpe).
     */
    function ak_ra_kept_sentence(PDO $pdo, int $org_id, bool $bare = false, bool $tpe = false): string {
        $count = function (string $sql) use ($pdo, $org_id): int {
            try { $q = $pdo->prepare($sql); $q->execute([$org_id]); return (int) $q->fetchColumn(); }
            catch (Throwable $e) { return 0; }
        };
        $uc = ak_db_columns($pdo, 'users');
        $ic = ak_db_columns($pdo, 'asso_invoices');
        $n = [
            [$tpe ? 'utilisateur' : 'membre', $tpe ? 'utilisateurs' : 'membres', $count("SELECT COUNT(*) FROM users WHERE org_id = ?"
                . (isset($uc['is_active']) ? " AND is_active = 1" : "") . (isset($uc['deleted_at']) ? " AND deleted_at IS NULL" : ""))],
            ['facture', 'factures', $count("SELECT COUNT(*) FROM asso_invoices WHERE org_id = ? AND status NOT IN ('draft', 'cancelled')"
                . (isset($ic['invoice_type']) ? " AND COALESCE(invoice_type, 'invoice') <> 'credit_note'" : ""))],
            ['devis', 'devis', $count("SELECT COUNT(*) FROM asso_quotes WHERE org_id = ? AND status NOT IN ('draft', 'cancelled')")],
            ['projet', 'projets', $count("SELECT COUNT(*) FROM projects p JOIN folders f ON f.id = p.folder_id
                                         WHERE f.org_id = ? AND p.archived_at IS NULL AND f.archived_at IS NULL")],
        ];
        $b = [];
        foreach ($n as [$s, $p, $v]) if ($v > 0 && count($b) < 3) $b[] = ak_ra_nb($v) . ' ' . ($v > 1 ? $p : $s);
        if (!$b) return '';
        $last = array_pop($b);
        $list = ($b ? implode(', ', $b) . ' et ' : '') . $last;
        return $bare ? $list : 'Tout est conservé : ' . $list . '.';
    }
}

// ------------------------------------------------------------------
// J+2 : trois réglages concrets (pages qui existent sur le site)
// ------------------------------------------------------------------

if (!function_exists('ak_ra_j2_steps')) {
    /**
     * Trois réglages utiles tout de suite, choisis parmi ceux que l'association n'a pas encore faits (lecture seule).
     * @return array<int, array{key: string, title: string, text: string, path: string, link: string, done: bool}>
     */
    function ak_ra_j2_steps(PDO $pdo, int $org_id): array {
        $count = function (string $sql) use ($pdo, $org_id): ?int {
            try { $q = $pdo->prepare($sql); $q->execute([$org_id]); return (int) $q->fetchColumn(); }
            catch (Throwable $e) { return null; }   // table absente : réglage considéré comme non fait
        };
        $uc = ak_db_columns($pdo, 'users');
        $members = (int) $count("SELECT COUNT(*) FROM users WHERE org_id = ?"
            . (isset($uc['is_active']) ? " AND is_active = 1" : "") . (isset($uc['deleted_at']) ? " AND deleted_at IS NULL" : ""));
        $all = [
            ['key' => 'import', 'path' => '/adherents-import', 'link' => 'Importer mes membres',
             'title' => 'Importez vos membres en une fois',
             'text' => 'Un tableur Excel ou CSV suffit : Assokit vous montre les lignes et les doublons avant d’importer, et vous choisissez si chacun reçoit un e-mail de bienvenue.',
             'done' => $members > 5],
            ['key' => 'relances', 'path' => '/relances', 'link' => 'Ouvrir les relances',
             'title' => 'Laissez Assokit relancer à votre place',
             'text' => 'Dans Relances, rubrique « Automatiser les relances », cochez les factures et les cotisations : les rappels partent au bon moment, avec un ton courtois, sans que vous ayez à y penser.',
             'done' => (int) $count("SELECT COUNT(*) FROM org_relance_prefs WHERE org_id = ? AND (auto_invoices = 1 OR auto_memberships = 1)") > 0],
            ['key' => 'encaissement', 'path' => '/encaissement-en-ligne', 'link' => 'Activer les paiements en ligne',
             'title' => 'Encaissez cotisations et dons en ligne',
             'text' => 'Reliez le compte Stripe de l’association dans Paiements en ligne : vos membres règlent par carte, et l’argent arrive directement sur le compte de l’association. Assokit ne prend aucune commission.',
             'done' => (int) $count("SELECT COUNT(*) FROM org_stripe_accounts WHERE org_id = ? AND disconnected_at IS NULL") > 0],
            ['key' => 'recurrences', 'path' => '/mon-asso-recurrences', 'link' => 'Programmer une facture récurrente',
             'title' => 'Programmez vos factures récurrentes',
             'text' => 'Une facture qui revient chaque mois ou chaque année (adhésion d’une structure, location de salle, prestation régulière) se crée toute seule à la date prévue, et peut partir automatiquement.',
             'done' => (int) $count("SELECT COUNT(*) FROM asso_invoice_recurrences WHERE org_id = ?") > 0],
            ['key' => 'devis', 'path' => '/mon-asso-devis-new', 'link' => 'Créer un devis',
             'title' => 'Faites signer vos devis en ligne',
             'text' => 'Votre client signe depuis son téléphone ou son ordinateur, et le devis signé devient une facture en un clic.',
             'done' => (int) $count("SELECT COUNT(*) FROM asso_quotes WHERE org_id = ?") > 0],
            ['key' => 'copilote', 'path' => '/mon-asso-copilote', 'link' => 'Ouvrir le copilote',
             'title' => 'Posez vos questions au copilote',
             'text' => 'Demandez-lui, en français courant, ce qui reste à régler ou ce qu’il faut préparer cette semaine : il vous répond à partir des données de votre association.',
             'done' => false],
        ];
        $todo = array_values(array_filter($all, fn($s) => !$s['done']));
        return array_slice($todo, 0, 3);
    }
}

if (!function_exists('ak_ra_steps_html')) {
    /** Liste numérotée des étapes (titre, texte, lien vers la page du site, avec ?src=). */
    function ak_ra_steps_html(array $steps, string $src): string {
        $h = '';
        foreach (array_values($steps) as $i => $s) {
            $h .= '<tr><td style="vertical-align:top;padding:0 12px 16px 0;width:28px;">'
                . '<div style="width:26px;height:26px;border-radius:13px;background:#ECFDF5;color:#047857;font-weight:700;font-size:14px;text-align:center;line-height:26px;">' . ($i + 1) . '</div></td>'
                . '<td style="vertical-align:top;padding:0 0 16px;"><strong style="color:#0F172A;">' . ak_ra_e($s['title']) . '</strong><br>'
                . ak_ra_e($s['text']) . '<br><a href="' . ak_ra_e(ak_ra_url($s['path'], $src)) . '" style="color:#047857;font-weight:600;">' . ak_ra_e($s['link']) . ' →</a></td></tr>';
        }
        return $h === '' ? '' : '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 10px;">' . $h . '</table>';
    }
}

// ------------------------------------------------------------------
// Formule en cours (lecture seule : jamais ak_get_current_plan, qui écrit)
// ------------------------------------------------------------------

if (!function_exists('ak_ra_org_plan')) {
    /**
     * Formule en cours d'une association, en lecture seule (ak_org_plan_state) : état, ligne asso_plans (volumes),
     * périodicité de l'abonnement ('monthly' | 'yearly') et paiement par Stripe (carte ou SEPA).
     */
    function ak_ra_org_plan(PDO $pdo, int $org_id): array {
        $state = function_exists('ak_org_plan_state') ? ak_org_plan_state($pdo, $org_id) : [];
        $plan = [];
        if (!empty($state['plan_id'])) {
            try {
                $st = $pdo->prepare("SELECT * FROM asso_plans WHERE id = ?");
                $st->execute([(int) $state['plan_id']]);
                $plan = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) {}
        }
        $cycle = 'monthly';
        $stripe = false;
        $price_id = '';
        $sc = ak_db_columns($pdo, 'asso_subscriptions');
        try {
            $sel = ['s.id'];
            foreach (['billing_cycle', 'stripe_price_id', 'stripe_subscription_id'] as $c) $sel[] = isset($sc[$c]) ? "s.$c" : "NULL AS $c";
            $st = $pdo->prepare("SELECT " . implode(', ', $sel) . " FROM asso_subscriptions s WHERE s.org_id = ? ORDER BY " . ak_sub_order('s') . " LIMIT 1");
            $st->execute([$org_id]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($row) {
                $stripe = trim((string) $row['stripe_subscription_id']) !== '';
                $price_id = trim((string) ($row['stripe_price_id'] ?? ''));
                if (is_file(__DIR__ . '/annual-billing-helpers.php')) {
                    require_once __DIR__ . '/annual-billing-helpers.php';
                    $cycle = ak_annual_row_cycle($pdo, $row);
                } elseif (($row['billing_cycle'] ?? '') === 'yearly') {
                    $cycle = 'yearly';
                }
            }
        } catch (Throwable $e) {}
        return ['slug' => (string) ($state['plan_slug'] ?? ''), 'state' => $state, 'plan' => $plan, 'cycle' => $cycle, 'stripe' => $stripe, 'price_id' => $price_id];
    }
}

if (!function_exists('ak_ra_month_segment')) {
    /**
     * Public de l'e-mail du mois : 'demarrage' (Démarrage après l'essai, la résiliation ou un impayé), 'essentiel',
     * 'payant' (Pro, Équipe, offre fondateur, anciennes formules payantes) ; null = pas d'e-mail du mois (essai en
     * cours, souscription pendant l'essai, premier paiement en vérification, Sur-mesure sur devis, inconnu).
     */
    function ak_ra_month_segment(array $p): ?string {
        $st = $p['state'] ?? [];
        $slug = (string) ($p['slug'] ?? '');
        if ($slug === '' || !empty($st['payment_pending']) || !empty($st['trial_subscribed'])) return null;
        if ($slug === 'sur-mesure' || strncmp($slug, 'sur-mesure-', 11) === 0) return null;
        if (!empty($st['is_trial']) && empty($st['trial_expired'])) return null;
        if ($slug === 'demarrage' || !empty($st['trial_expired'])) return 'demarrage';
        if ($slug === 'ak-essentiel') return 'essentiel';
        if (!empty($st['is_paid'])) return 'payant';
        return null;
    }
}

// ------------------------------------------------------------------
// Signal réel pour proposer Pro à une cliente Essentiel (jauge ≥ 80 %)
// ------------------------------------------------------------------

if (!function_exists('ak_ra_usage_signal')) {
    /**
     * La jauge la plus remplie parmi membres (aujourd'hui), e-mails et crédits IA (sur le mois $month), si elle atteint
     * au moins $seuil % de la limite de la formule (ligne asso_plans $plan) ; null sinon. Lecture seule, mêmes
     * sources que les compteurs de la formule (plan-helpers.php), mais datées sur le mois demandé.
     * @return array{key: string, used: int, limit: int, pct: int}|null
     */
    function ak_ra_usage_signal(PDO $pdo, int $org_id, array $plan, string $month, int $seuil = 80): ?array {
        if (!ak_mkt_month_ok($month)) return null;
        $from = $month . '-01 00:00:00';
        $to = date('Y-m-d H:i:s', strtotime($from . ' +1 month'));
        $one = function (string $sql, array $params) use ($pdo): int {
            try { $q = $pdo->prepare($sql); $q->execute($params); return (int) $q->fetchColumn(); }
            catch (Throwable $e) { return 0; }
        };
        $uc = ak_db_columns($pdo, 'users');
        $used = [
            'membres' => $one("SELECT COUNT(*) FROM users WHERE org_id = ?"
                . (isset($uc['is_active']) ? " AND is_active = 1" : "") . (isset($uc['deleted_at']) ? " AND deleted_at IS NULL" : ""), [$org_id]),
            'emails' => $one("SELECT COALESCE(SUM(nb_total), 0) FROM communication_broadcasts WHERE org_id = ? AND created_at >= ? AND created_at < ? AND (status IS NULL OR status <> 'draft')", [$org_id, $from, $to])
                      + $one("SELECT COALESCE(SUM(recipients_count), 0) FROM asso_ai_diffusions WHERE org_id = ? AND created_at >= ? AND created_at < ?", [$org_id, $from, $to])
                      + $one("SELECT COUNT(*) FROM assembly_attendees a JOIN assemblies g ON g.id = a.assembly_id WHERE g.org_id = ? AND a.invitation_sent_at >= ? AND a.invitation_sent_at < ?", [$org_id, $from, $to])
                      + $one("SELECT COUNT(*) FROM asso_membership_reminders WHERE org_id = ? AND sent_at >= ? AND sent_at < ?", [$org_id, $from, $to]),
            'credits' => $one("SELECT COALESCE(SUM(credits), 0) FROM ai_usage_ledger WHERE org_id = ? AND created_at >= ? AND created_at < ?", [$org_id, $from, $to]),
        ];
        $limits = ['membres' => $plan['limit_adherents'] ?? null, 'emails' => $plan['limit_emails_per_month'] ?? null,
                   'credits' => $plan['limit_ai_text_per_month'] ?? null];
        $best = null;
        foreach ($limits as $k => $l) {
            if ($l === null || $l === '' || (int) $l <= 0) continue;   // sans plafond
            $pct = (int) floor($used[$k] * 100 / (int) $l);
            if ($pct >= $seuil && (!$best || $pct > $best['pct'])) $best = ['key' => $k, 'used' => $used[$k], 'limit' => (int) $l, 'pct' => $pct];
        }
        return $best;
    }
}

if (!function_exists('ak_ra_signal_sentence')) {
    /** « Vous comptez 18 membres sur les 20 de la formule Essentiel. » (texte brut). */
    function ak_ra_signal_sentence(array $sig, string $month, string $plan_name = 'Essentiel'): string {
        $m = ak_ra_month_name($month);
        switch ($sig['key']) {
            case 'membres':
                return 'Vous comptez ' . ak_ra_nb($sig['used']) . ' membre' . ($sig['used'] > 1 ? 's' : '') . ' (bureau compris) sur les '
                     . ak_ra_nb($sig['limit']) . ' que permet la formule ' . $plan_name . '.';
            case 'emails':
                return 'En ' . $m . ', vous avez envoyé ' . ak_ra_nb($sig['used']) . ' e-mail' . ($sig['used'] > 1 ? 's' : '') . ' groupé' . ($sig['used'] > 1 ? 's' : '')
                     . ', sur les ' . ak_ra_nb($sig['limit']) . ' par mois de la formule ' . $plan_name . '.';
            default:
                return 'En ' . $m . ', vous avez utilisé ' . ak_ra_nb($sig['used']) . ' crédit' . ($sig['used'] > 1 ? 's' : '') . ' IA sur les '
                     . ak_ra_nb($sig['limit']) . ' par mois de la formule ' . $plan_name . '.';
        }
    }
}

// ------------------------------------------------------------------
// Activité réelle (pour arrêter l'e-mail mensuel d'une association qui ne revient plus)
// ------------------------------------------------------------------

if (!function_exists('ak_ra_last_real_activity')) {
    /**
     * Dernière activité RÉELLE d'un membre de l'association ('AAAA-MM-JJ HH:MM:SS' ou null) : dernière connexion
     * (users.last_login_at, posée par la page de connexion seulement), ou dernière page vue / action du journal
     * d'activité, HORS pages vues pendant une incarnation du Fondateur (impersonation_sessions). Lecture seule.
     */
    function ak_ra_last_real_activity(PDO $pdo, int $org_id): ?string {
        $best = null;
        $take = function ($v) use (&$best) { if ($v && (!$best || strcmp((string) $v, $best) > 0)) $best = (string) $v; };
        if (isset(ak_db_columns($pdo, 'users')['last_login_at'])) {
            try {
                $st = $pdo->prepare("SELECT MAX(last_login_at) FROM users WHERE org_id = ?");
                $st->execute([$org_id]);
                $take($st->fetchColumn());
            } catch (Throwable $e) {}
        }
        if (ak_db_columns($pdo, 'assokit_activity_log')) {
            $imp = ak_db_columns($pdo, 'impersonation_sessions');
            $not_imp = isset($imp['target_user_id'], $imp['started_at'])
                ? " AND NOT EXISTS (SELECT 1 FROM impersonation_sessions s WHERE s.target_user_id = a.user_id
                                    AND a.created_at >= s.started_at
                                    AND a.created_at <= COALESCE(s.ended_at, s.started_at + INTERVAL 1 HOUR))" : "";
            try {
                $st = $pdo->prepare("SELECT MAX(a.created_at) FROM assokit_activity_log a
                                     WHERE a.organization_id = ? AND a.user_id IS NOT NULL
                                       AND a.created_at >= NOW() - INTERVAL 13 MONTH" . $not_imp);
                $st->execute([$org_id]);
                $take($st->fetchColumn());
            } catch (Throwable $e) {}
        }
        return $best;
    }
}

if (!function_exists('ak_ra_month_sends_since')) {
    /** Nombre de mois où l'e-mail mensuel $kind est parti vers l'association depuis $since (null : depuis toujours). */
    function ak_ra_month_sends_since(PDO $pdo, int $org_id, string $kind, ?string $since): int {
        if (!ak_db_columns($pdo, 'marketing_envois')) return 0;
        try {
            $st = $pdo->prepare("SELECT COUNT(DISTINCT mois) FROM marketing_envois WHERE org_id = ? AND kind = ?" . ($since ? " AND sent_at > ?" : ""));
            $st->execute($since ? [$org_id, $kind, $since] : [$org_id, $kind]);
            return (int) $st->fetchColumn();
        } catch (Throwable $e) { return 0; }
    }
}

// ------------------------------------------------------------------
// E-mail du mois (« Votre mois de … avec Assokit — <Nom> »)
// ------------------------------------------------------------------

if (!function_exists('ak_ra_month_mail')) {
    /**
     * Objet et HTML de l'e-mail du mois. $segment : 'demarrage' | 'essentiel' | 'payant'. $ctx :
     *   org_id, org_name, first_name, month ('AAAA-MM', mois écoulé), sentences (phrases d'ak_month_facts_sentences),
     *   signal (ak_ra_usage_signal ou null, Essentiel), plan_slug, plan_name, cycle ('monthly'|'yearly'), stripe (bool).
     * @return array{subject: string, html: string, kind: string, src: string, cta_url: string, cta_label: string}
     */
    function ak_ra_month_mail(PDO $pdo, string $segment, array $ctx): array {
        $e = 'ak_ra_e';
        $org = trim((string) ($ctx['org_name'] ?? ''));
        $month = (string) ($ctx['month'] ?? '');
        $mname = ak_ra_month_name($month);
        $subject = 'Votre mois ' . ak_ra_de($mname) . $mname . ' avec Assokit — ' . $org;
        $items = array_map(fn($s) => $e($s), (array) ($ctx['sentences'] ?? []));
        $body = ak_ra_p('Voici ce qui s’est passé pour <strong>' . $e($org) . '</strong> en ' . $e($mname) . ' :', 'margin-bottom:4px;') . ak_ra_list($items);
        $tail = '';

        if ($segment === 'demarrage') {
            $kind = 'mois-demarrage';
            $src = 'mois-demarrage';
            $kept = ak_ra_kept_sentence($pdo, (int) $ctx['org_id']);
            $body .= ak_ra_p('<strong>Vos données sont là.</strong> ' . ($kept !== '' ? $e($kept) . ' ' : '')
                . 'Vous pouvez les consulter et les exporter à tout moment.');
            $offer = 'Pour profiter chaque mois de tout Assokit (relances automatiques, factures récurrentes, devis signés en ligne, copilote), '
                   . 'la formule <strong>Pro</strong> est à <strong>' . $e(ak_ra_price($pdo, 'assokit')) . '</strong>, sans engagement et annulable à tout moment.';
            $an = ak_ra_annual_sentence($pdo, 'assokit');
            $body .= ak_ra_p($offer . ($an !== '' ? ' ' . $an : ''));
            $ro = ak_ra_readonly_sentence($pdo);
            if ($ro !== '') $body .= ak_ra_p($e($ro));
            $tail = ak_ra_vat_note_html($pdo);
            $cta = ['Voir les formules', ak_ra_plan_url($src)];
        } elseif ($segment === 'essentiel' && !empty($ctx['signal'])) {
            $kind = 'mois-essentiel';
            $src = 'mois-essentiel-limite';
            $vol = ak_ra_pro_volumes($pdo, 'assokit');
            $sig = ak_ra_signal_sentence($ctx['signal'], $month, (string) ($ctx['plan_name'] ?? 'Essentiel'));
            $body .= ak_ra_p('<strong>Bon à savoir :</strong> ' . $e(mb_strtolower(mb_substr($sig, 0, 1)) . mb_substr($sig, 1)));
            $body .= ak_ra_p('Avec <strong>Pro</strong> (' . $e(ak_ra_price($pdo, 'assokit')) . ')' . ($vol !== '' ? ', vous passez à ' . $e($vol) : '')
                . ', et les relances de factures et de cotisations partent toutes seules. Le changement prend effet tout de suite, sans engagement.'
                . (($an = ak_ra_annual_sentence($pdo, 'assokit')) !== '' ? ' ' . $an : ''));
            $tail = ak_ra_vat_note_html($pdo);
            $cta = ['Comparer les formules', ak_ra_plan_url($src)];
        } else {
            $kind = $segment === 'essentiel' ? 'mois-essentiel' : 'mois-payant';
            $src = $kind;
            $body .= ak_ra_p('Merci de faire confiance à Assokit pour ' . $e($org) . '. Une idée, une question sur un réglage ? Répondez simplement à cet e-mail : une personne de l’équipe vous répond.');
            // Abonnée au mois par carte ou SEPA : le paiement à l'année est une vraie économie (vente ouverte seulement)
            $slug = (string) ($ctx['plan_slug'] ?? '');
            // Seulement si l'abonné paie le prix actuel de la grille (sinon « au lieu de » et l'économie seraient faux)
            if ($segment === 'payant' && ($ctx['cycle'] ?? 'monthly') === 'monthly' && !empty($ctx['stripe']) && ($a = ak_ra_annual($pdo, $slug))
                && ak_ra_billed_at_grid($pdo, $slug, (string) ($ctx['price_id'] ?? ''))) {
                $body .= ak_ra_p('<strong>Bon à savoir :</strong> votre formule ' . $e((string) ($ctx['plan_name'] ?? '')) . ' peut aussi se régler à l’année, '
                    . '<strong>' . $e($a['label']) . '</strong> au lieu de ' . $e($a['monthly_12']) . ' sur 12 mois, soit ' . $e($a['saving']) . ' d’économie (' . $e($a['offer']) . '). '
                    . 'Si cela vous intéresse, répondez à cet e-mail : nous faisons le changement avec vous.');
                $tail = ak_ra_vat_note_html($pdo);
            }
            $cta = ['Ouvrir mon espace', ak_ra_url('/dashboard', $src)];
        }
        $html = ak_ra_wrap((string) ($ctx['first_name'] ?? ''), $body . $tail, $cta[1], $cta[0], $org,
                           'Votre mois ' . ak_ra_de($mname) . $mname . ' en quelques chiffres.');
        return ['subject' => $subject, 'html' => $html, 'kind' => $kind, 'src' => $src, 'cta_url' => $cta[1], 'cta_label' => $cta[0]];
    }
}

// ------------------------------------------------------------------
// Premier jour ouvré du mois (jours fériés en France métropolitaine)
// ------------------------------------------------------------------

if (!function_exists('ak_ra_easter_ts')) {
    /** Dimanche de Pâques (calendrier grégorien, sans l'extension calendar). */
    function ak_ra_easter_ts(int $y): int {
        $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4;
        $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31); $day = (($h + $l - 7 * $m + 114) % 31) + 1;
        return mktime(12, 0, 0, $month, $day, $y);
    }
}

if (!function_exists('ak_ra_first_business_day')) {
    /** Premier jour ouvré (lundi à vendredi, hors jours fériés) du mois 'AAAA-MM' : 'AAAA-MM-JJ'. */
    function ak_ra_first_business_day(string $month): string {
        $y = (int) substr($month, 0, 4);
        $easter = ak_ra_easter_ts($y);
        $fer = ["$y-01-01", "$y-05-01", "$y-05-08", "$y-07-14", "$y-08-15", "$y-11-01", "$y-11-11", "$y-12-25",
                date('Y-m-d', $easter + 86400), date('Y-m-d', $easter + 39 * 86400), date('Y-m-d', $easter + 50 * 86400)];
        $ts = strtotime($month . '-01 12:00:00');
        while ((int) date('N', $ts) >= 6 || in_array(date('Y-m-d', $ts), $fer, true)) $ts += 86400;
        return date('Y-m-d', $ts);
    }
}

// ------------------------------------------------------------------
// E-mails liés au contrat (préavis de lecture seule) : jamais vers une démo, même pour une adresse désinscrite
// ------------------------------------------------------------------

if (!function_exists('ak_ra_contract_recipients')) {
    /** Administrateurs actifs à qui un e-mail lié au contrat peut partir (garde sans l'opposition aux offres). */
    function ak_ra_contract_recipients(PDO $pdo, int $org_id): array {
        $uc = ak_db_columns($pdo, 'users');
        try {
            $st = $pdo->prepare("SELECT email, first_name FROM users WHERE org_id = ? AND role = 'admin'"
                . (isset($uc['is_active']) ? " AND is_active = 1" : "") . (isset($uc['deleted_at']) ? " AND deleted_at IS NULL" : "") . " ORDER BY id");
            $st->execute([$org_id]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return []; }
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $m = ak_mkt_norm_email((string) $r['email']);
            if (isset($seen[$m])) continue;
            $seen[$m] = true;
            if (ak_marketing_block_reason($pdo, $org_id, $m, ['optout' => false]) === null) $out[] = ['email' => $m, 'first_name' => (string) $r['first_name']];
        }
        return $out;
    }
}

if (!function_exists('ak_ra_is_opposed')) {
    /**
     * Adresse désinscrite des offres et récapitulatifs (marketing_optouts) ou opposée à la prospection (asso_prospects
     * « unsubscribed ») ? Les e-mails liés au contrat lui parviennent, mais dans une version sans prix ni bouton.
     * Erreur de lecture : oui (version sans offre).
     */
    function ak_ra_is_opposed(PDO $pdo, string $email): bool {
        $email = ak_mkt_norm_email($email);
        if (ak_marketing_opted_out($pdo, $email)) return true;
        if (!ak_db_columns($pdo, 'asso_prospects')) return false;
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM asso_prospects WHERE email = ? AND status = 'unsubscribed'");
            $st->execute([$email]);
            return (int) $st->fetchColumn() > 0 && !ak_marketing_resubscribed($pdo, $email);
        } catch (Throwable $e) {
            return true;
        }
    }
}

if (!function_exists('ak_ra_contract_send')) {
    /**
     * Envoie un e-mail lié au contrat à un administrateur, après la garde (démos, comptes d'examen, demandes en
     * attente…, mais pas l'opposition aux offres). $headers : en-têtes List-Unsubscribe de la version avec offre.
     * @return array{status: string, reason: ?string}
     */
    function ak_ra_contract_send(PDO $pdo, int $org_id, string $email, string $subject, string $html, string $tag, array $headers = []): array {
        $why = ak_marketing_block_reason($pdo, $org_id, $email, ['optout' => false]);
        if ($why !== null) return ['status' => 'blocked', 'reason' => $why];
        if (!function_exists('send_transactional_email')) return ['status' => 'failed', 'reason' => 'resend-helper.php absent'];
        $o = ['from_name' => 'Assokit', 'tag' => $tag, 'reply_to' => ak_ra_reply_to()];
        // Version avec offre (préavis) : List-Unsubscribe, comme les e-mails commerciaux
        if ($headers) $o['headers'] = $headers;
        if (defined('RESEND_FROM_EMAIL') && RESEND_FROM_EMAIL) $o['from_email'] = RESEND_FROM_EMAIL;
        try {
            $r = send_transactional_email(ak_mkt_norm_email($email), $subject, $html, $o);
        } catch (Throwable $e) {
            $r = ['success' => false, 'error' => get_class($e)];
        }
        return !empty($r['success']) ? ['status' => 'sent', 'reason' => null] : ['status' => 'failed', 'reason' => (string) ($r['error'] ?? 'échec d’envoi')];
    }
}

// ------------------------------------------------------------------
// Préavis de l'accès limité (CGU § 12) et rappel à J-7
// ------------------------------------------------------------------

if (!function_exists('ak_ra_preavis_kind')) {
    /**
     * Association concernée par l'accès limité ? 'demarrage' (sans formule : essai terminé, résiliée, impayé),
     * 'essai' (essai en cours sans souscription), ou null (cliente payante, souscription pendant l'essai, premier
     * paiement en vérification, Sur-mesure, inconnue). Lecture seule.
     */
    function ak_ra_preavis_kind(PDO $pdo, int $org_id): ?string {
        $p = ak_ra_org_plan($pdo, $org_id);
        $st = $p['state'];
        $slug = $p['slug'];
        if ($slug === '' || !empty($st['payment_pending']) || !empty($st['trial_subscribed']) || !empty($st['is_paid'])) return null;
        if ($slug === 'sur-mesure' || strncmp($slug, 'sur-mesure-', 11) === 0) return null;
        if ($slug === 'demarrage' || !empty($st['trial_expired'])) return 'demarrage';
        if (!empty($st['is_trial'])) return 'essai';
        return null;
    }
}

if (!function_exists('ak_ra_preavis_mail')) {
    /**
     * Préavis (ou rappel) de l'accès limité : objet, HTML et en-têtes. $kind : 'demarrage' | 'essai'. E-mail lié au
     * contrat ; la partie contractuelle part à tous.
     * $rappel = true : RAPPEL à une association qui a bien reçu le préavis (« Comme annoncé… »). Une association
     * concernée qui ne l'a pas reçu (inscrite ou passée en Démarrage depuis) reçoit $rappel = false : première annonce.
     * Le délai est toujours le délai réel, calculé à l'envoi ($now, heure de Paris) : « dans N jours, le … »,
     * « demain, le … » ; « au moins 30 jours à l'avance » seulement s'il reste bien 30 jours ou plus.
     * Version avec offre (prix des formules, l'année, bouton « Choisir ma formule ») : seulement avec le pied
     * d'opposition (lien « Me désinscrire », mention d'opposition) et les en-têtes List-Unsubscribe, donc avec
     * $email et $org['org_id']. $informatif = true (adresse désinscrite des offres ou opposée à la prospection :
     * ak_ra_is_opposed), ou lien de désinscription impossible à signer : version strictement informative, sans prix
     * ni bouton (date d'effet, ce qui change, « choisissez une formule depuis Mon abonnement »).
     * @return array{subject: string, html: string, headers: array, informatif: bool}
     */
    function ak_ra_preavis_mail(PDO $pdo, string $kind, array $org, string $first_name, int $effet_ts, bool $rappel, bool $informatif = false,
                                string $email = '', ?int $now = null): array {
        $e = 'ak_ra_e';
        $name = trim((string) ($org['org_name'] ?? ''));
        $org_id = (int) ($org['org_id'] ?? 0);
        $date = ak_ra_date_fr($effet_ts);
        // Pied d'opposition de la version avec offre : sans lui (pas d'adresse, pas de secret), version informative
        $footer = '';
        $headers = [];
        if (!$informatif) {
            $footer = ($email !== '' && $org_id > 0 && function_exists('ak_marketing_footer_html')) ? ak_marketing_footer_html($org_id, $email, $name) : '';
            $headers = $footer !== '' ? ak_marketing_headers($org_id, $email) : [];
            if ($footer === '' || !$headers) { $informatif = true; $footer = ''; $headers = []; }
        }
        $jours = ak_ra_days_until($effet_ts, $now);
        $quand = $jours >= 2 ? 'dans ' . $jours . ' jours, le ' . $e($date) : ($jours === 1 ? 'demain, le ' . $e($date) : 'le ' . $e($date));
        $subject = ($rappel ? 'Rappel : ' : '') . 'à partir du ' . $date . ', accès limité pour les espaces sans formule — ' . $name;
        $subject = mb_strtoupper(mb_substr($subject, 0, 1)) . mb_substr($subject, 1);
        $body = '';
        if ($rappel) {
            $body .= ak_ra_p('Comme annoncé il y a quelques semaines, l’accès gratuit des espaces sans formule évolue <strong>' . $quand . '</strong>.');
        } elseif ($jours >= 30) {
            $body .= ak_ra_p('Nous vous écrivons pour vous prévenir d’un changement qui concerne l’espace <strong>« ' . $e($name) . ' »</strong> sur Assokit. '
                . 'Conformément à l’article 12 de nos conditions générales, nous vous l’annonçons au moins 30 jours à l’avance.');
        } else {
            $body .= ak_ra_p('Nous vous écrivons pour vous prévenir d’un changement qui concerne l’espace <strong>« ' . $e($name) . ' »</strong> sur Assokit : '
                . 'l’accès gratuit des espaces sans formule évolue <strong>' . $quand . '</strong>.');
        }
        if ($kind === 'essai') {
            $end = !empty($org['trial_ends_at']) ? strtotime((string) $org['trial_ends_at']) : false;
            $body .= ak_ra_p('Votre essai gratuit est en cours' . ($end ? ' jusqu’au <strong>' . $e(ak_ra_date_fr($end)) . '</strong>' : '') . '. '
                . 'Jusqu’ici, à la fin d’un essai sans formule, l’espace restait utilisable avec l’accès gratuit Démarrage. '
                . '<strong>À partir du ' . $e($date) . '</strong>, un espace sans formule passe en <strong>accès limité</strong> :');
        } else {
            $body .= ak_ra_p('Votre espace n’a pas de formule en cours : il utilise l’accès gratuit Démarrage. '
                . '<strong>À partir du ' . $e($date) . '</strong>, cet accès devient un <strong>accès limité</strong> :');
        }
        $body .= ak_ra_list([
            'vos données restent conservées, <strong>consultables et exportables</strong> ;',
            'il ne sera plus possible d’y <strong>créer ni d’y modifier</strong> quoi que ce soit (membres, factures, devis…), ni d’envoyer des e-mails depuis l’espace ;',
            'les pages de cotisation déjà diffusées restent ouvertes 60 jours après le passage en accès limité.',
        ]);
        $how = 'Pour continuer à utiliser Assokit normalement, il suffit de <strong>choisir une formule</strong>'
             . ($kind === 'essai' ? ' avant la fin de votre essai' : ' avant le ' . $e($date))
             . ', depuis la page « Mon abonnement » de votre espace, sur le site assokit.fr.';
        if (!$informatif) {
            // L'année est payée d'avance (sans remboursement au prorata) : « sans engagement » ne vaut que pour le mois
            $how .= ' Le paiement se fait au mois, sans engagement'
                  . (ak_ra_annual_on($pdo) ? ', ou à l’année (12 mois pour le prix de 10, résiliation effective à la fin de l’année payée)' : '') . '. '
                  . 'La formule Essentiel est à ' . $e(ak_ra_price($pdo, 'ak-essentiel')) . ', la formule Pro à ' . $e(ak_ra_price($pdo, 'assokit')) . '.';
        }
        $body .= ak_ra_p($how);
        $body .= ak_ra_p('Si vous ne faites rien, rien ne vous sera prélevé et vos données resteront conservées. '
            . 'Une question, ou vous préférez que nous fermions l’espace ? Répondez simplement à cet e-mail.');
        if (!$informatif) $body .= ak_ra_vat_note_html($pdo);
        $note = 'Cet e-mail vous informe d’une évolution des conditions du service (article 12 des conditions générales d’utilisation). '
              . 'Il vous est envoyé parce que vous administrez ' . $e($name) . ' sur Assokit'
              . ($informatif ? ', même si vous avez demandé à ne plus recevoir nos offres : il ne contient aucune offre.'
                             : '. Vous pouvez vous opposer à recevoir nos offres avec le lien « Me désinscrire » ci-dessous : '
                               . 'une information sur le service comme celle-ci vous parviendrait alors sans aucune offre.');
        $html = ak_ra_wrap($first_name, $body, $informatif ? null : ak_ra_plan_url($rappel ? 'preavis-ls-rappel' : 'preavis-ls'),
                           $informatif ? null : 'Choisir ma formule', $name,
                           'Changement le ' . $date . ' pour les espaces sans formule.', $note);
        if ($footer !== '' && function_exists('ak_marketing_inject_footer')) $html = ak_marketing_inject_footer($html, $footer);
        return ['subject' => $subject, 'html' => $html, 'headers' => $headers, 'informatif' => $informatif];
    }
}

if (!function_exists('ak_ra_preavis_run')) {
    /**
     * Envoie le préavis ($rappel = false) ou le rappel à J-7 ($rappel = true) aux associations concernées
     * (ak_ra_preavis_kind), une fois par association et par date d'effet (carnet cron_envois, job « lecture-seule »,
     * clés « preavis:AAAA-MM-JJ » / « rappel7:AAAA-MM-JJ » ; « preavis-recu:AAAA-MM-JJ » quand un préavis est
     * réellement parti). Mode rappel : texte « Comme annoncé… » seulement pour une association qui a reçu le préavis ;
     * les autres (inscrites ou passées en Démarrage depuis) reçoivent une première annonce, avec le délai réel.
     * $dry : simulation (rien n'est écrit ni envoyé).
     * $max : nombre d'associations examinées au plus (0 : toutes). $out : fonction d'affichage d'une ligne.
     * @return array{examinees: int, envoyees: int, bloquees: int, echecs: int, non_concernees: int}
     */
    function ak_ra_preavis_run(PDO $pdo, int $effet_ts, bool $rappel, bool $dry, int $max = 0, ?callable $out = null, ?callable $encore = null): array {
        $out = $out ?? function (string $l): void { echo $l . "\n"; };
        $stats = ['examinees' => 0, 'envoyees' => 0, 'bloquees' => 0, 'echecs' => 0, 'non_concernees' => 0];
        $cle = ($rappel ? 'rappel7:' : 'preavis:') . date('Y-m-d', $effet_ts);
        $cle_recu = 'preavis-recu:' . date('Y-m-d', $effet_ts);
        $oc = ak_db_columns($pdo, 'organizations');
        $carnet = (bool) ak_db_columns($pdo, 'cron_envois');
        if (!$carnet && !$dry) { $out('  ! Table cron_envois absente : rien n’est envoyé (jamais deux fois le même préavis).'); return $stats; }
        // Préavis réellement reçu par cette association (clé posée après un envoi réussi) ?
        $recu = function (int $oid) use ($pdo, $carnet, $cle_recu): bool {
            if (!$carnet) return false;
            try {
                $st = $pdo->prepare("SELECT 1 FROM cron_envois WHERE job = 'lecture-seule' AND org_id = ? AND cle = ? LIMIT 1");
                $st->execute([$oid, $cle_recu]);
                return (bool) $st->fetchColumn();
            } catch (Throwable $e) { return false; }
        };
        $sql = "SELECT o.id AS org_id, o.name AS org_name, o.trial_ends_at FROM organizations o
                WHERE " . (isset($oc['deleted_at']) ? "o.deleted_at IS NULL" : "1") . "
                  AND COALESCE(o.status, '') <> 'cancelled'
                  AND " . (isset($oc['suspended_reason']) ? "TRIM(COALESCE(o.suspended_reason, '')) = ''" : "1")
             . ($carnet ? " AND NOT EXISTS (SELECT 1 FROM cron_envois e WHERE e.job = 'lecture-seule' AND e.org_id = o.id AND e.cle = " . $pdo->quote($cle) . ")" : "")
             . " ORDER BY o.id" . ($max > 0 ? " LIMIT " . (int) $max : "");
        try { $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
        catch (Throwable $e) { $out('  ! Lecture des associations impossible (' . get_class($e) . ').'); return $stats; }
        foreach ($rows as $row) {
            if ($encore && !$encore()) break;
            $oid = (int) $row['org_id'];
            $stats['examinees']++;
            $kind = ak_ra_preavis_kind($pdo, $oid);
            if ($kind === null) {
                $stats['non_concernees']++;
                if (!$dry) ak_envoi_reserver($pdo, 'lecture-seule', $oid, $cle);   // examinée : pas revue à chaque passage
                continue;
            }
            $dest = ak_ra_contract_recipients($pdo, $oid);
            if (!$dest) {
                $stats['bloquees']++;
                $out('  · Org #' . $oid . ' ' . $row['org_name'] . ' (' . $kind . ') : aucun destinataire autorisé (démonstration, examen, demande en attente ou aucun administrateur)');
                if (!$dry) ak_envoi_reserver($pdo, 'lecture-seule', $oid, $cle);
                continue;
            }
            // Mode rappel : « Comme annoncé… » seulement si le préavis a bien été reçu ; sinon première annonce
            $comme_annonce = $rappel && $recu($oid);
            $tag = $comme_annonce ? 'preavis_ls_rappel' : 'preavis_ls';
            $quoi = $rappel && !$comme_annonce ? ' [première annonce : préavis jamais reçu]' : '';
            if ($dry) {
                $op0 = ak_ra_is_opposed($pdo, $dest[0]['email']);
                $m = ak_ra_preavis_mail($pdo, $kind, $row, (string) $dest[0]['first_name'], $effet_ts, $comme_annonce, $op0, (string) $dest[0]['email']);
                $lst = array_map(fn($a) => $a['email'] . (ak_ra_is_opposed($pdo, $a['email']) ? ' (désinscrit : version sans prix)' : ''), $dest);
                $out('  ~ Org #' . $oid . ' ' . $row['org_name'] . ' (' . $kind . ') → ' . implode(', ', $lst) . ' : « ' . $m['subject'] . ' »' . $quoi);
                $stats['envoyees']++;
                continue;
            }
            if (!ak_envoi_reserver($pdo, 'lecture-seule', $oid, $cle)) continue;
            $parti = false;
            foreach ($dest as $a) {
                $m = ak_ra_preavis_mail($pdo, $kind, $row, (string) $a['first_name'], $effet_ts, $comme_annonce, ak_ra_is_opposed($pdo, $a['email']), (string) $a['email']);
                $r = ak_ra_contract_send($pdo, $oid, $a['email'], $m['subject'], $m['html'], $tag, $m['headers']);
                if ($r['status'] === 'sent') $parti = true;
                elseif ($r['status'] === 'failed') $out('  ! Org #' . $oid . ' : échec d’envoi (' . $r['reason'] . ')');
            }
            if ($parti) {
                $stats['envoyees']++;
                if (!$comme_annonce) ak_envoi_reserver($pdo, 'lecture-seule', $oid, $cle_recu);   // annonce reçue (préavis ou première annonce)
                $out('  ✓ Org #' . $oid . ' ' . $row['org_name'] . ' (' . $kind . ') : ' . count($dest) . ' administrateur(s)' . $quoi);
            }
            else { $stats['echecs']++; ak_envoi_rendre($pdo, 'lecture-seule', $oid, $cle); }
        }
        return $stats;
    }
}

// ------------------------------------------------------------------
// Inactivité : « nous ne vous avons pas vu depuis 7 jours » (essai, puis Démarrage)
// ------------------------------------------------------------------
// Règles (docs/RELANCES-ACHAT.md, § 2) :
//   - « connexion » = celle de N'IMPORTE QUEL administrateur actif de l'association : connexion au site ou à l'app
//     (users.last_login_at, posée par /connexion et /connexion-2fa, que l'app iOS/Android utilise aussi), page vue ou
//     action du journal d'activité (site et WebView de l'app, agent « AssokitApp »), retour de l'app au premier plan
//     (asso_push_tokens.updated_at, api/app-register-push.php) ; jamais les pages vues par le Fondateur en
//     incarnation. L'inscription (ou la validation d'un espace demandé depuis l'iPhone) compte comme connexion du
//     jour 0. Inactive = aucune connexion depuis au moins AK_RA_INACTIF_JOURS jours calendaires (heure de Paris).
//   - Essai : au plus UN e-mail d'inactivité par essai, jamais le même jour qu'un autre e-mail d'essai ni dans les
//     2 jours avant ou après un autre e-mail d'essai (parti ou programmé : J+2, J-7, J-3, J-1, fin ; et le rappel du
//     préavis d'accès limité), jamais dans les 2 derniers jours de l'essai. Si au J-7 l'association est inactive,
//     le J-7 lui-même prend la forme « reconnexion » et compte comme l'e-mail d'inactivité de l'essai.
//   - Démarrage (formule gratuite après l'essai) : l'e-mail du mois (cron-mois-assokit.php) prend la forme
//     « reconnexion » ; au plus un par mois (plafond commercial du socle), jamais dans les 7 jours d'un autre e-mail
//     d'Assokit (essai, mois, préavis), arrêt après 6 e-mails Démarrage restés sans reconnexion.
//   - Jamais aux clients qui paient ; toujours par ak_marketing_send (garde, désinscription, List-Unsubscribe).
//   - Interrupteur : cli-relances-achat.php --inactivite-off / --inactivite-on (réglage « inactivite_off »).
// Toutes ces fonctions sont en LECTURE SEULE.

if (!defined('AK_RA_INACTIF_JOURS')) define('AK_RA_INACTIF_JOURS', 7);

if (!function_exists('ak_ra_inactivite_on')) {
    /** E-mails d'inactivité en service ? (oui, sauf cli-relances-achat.php --inactivite-off) */
    function ak_ra_inactivite_on(PDO $pdo): bool {
        return !function_exists('ak_reglage_get') || ak_reglage_get($pdo, 'inactivite_off') !== '1';
    }
}

if (!function_exists('ak_ra_days_since')) {
    /** Jours calendaires (heure de Paris) écoulés depuis $datetime ('AAAA-MM-JJ HH:MM:SS') : 0 le jour même. */
    function ak_ra_days_since(string $datetime, ?int $now = null): int {
        $ts = strtotime($datetime);
        if ($ts === false) return 0;
        return -ak_ra_days_until($ts, $now);
    }
}

if (!function_exists('ak_ra_admin_ids')) {
    /** Identifiants des administrateurs actifs (non supprimés) de l'association ; null si la lecture échoue. */
    function ak_ra_admin_ids(PDO $pdo, int $org_id): ?array {
        $uc = ak_db_columns($pdo, 'users');
        try {
            $st = $pdo->prepare("SELECT id FROM users WHERE org_id = ? AND role = 'admin'"
                . (isset($uc['is_active']) ? " AND is_active = 1" : "") . (isset($uc['deleted_at']) ? " AND deleted_at IS NULL" : ""));
            $st->execute([$org_id]);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('ak_ra_last_connection')) {
    /**
     * Dernière connexion d'un administrateur actif de l'association ('AAAA-MM-JJ HH:MM:SS'), au sens des règles
     * ci-dessus (site, app, journal hors incarnation, inscription ou validation = jour 0). $src reçoit la source de
     * la date retenue ('connexion', 'journal', 'app', 'inscription') ; null si l'association est introuvable.
     * Lecture impossible : l'heure actuelle (« connecté à l'instant ») : jamais d'e-mail d'inactivité à l'aveugle.
     */
    function ak_ra_last_connection(PDO $pdo, int $org_id, ?string &$src = null): ?string {
        $src = null;
        $now = date('Y-m-d H:i:s');
        $best = null;
        $take = function ($v, string $from) use (&$best, &$src) {
            if ($v && strtotime((string) $v) !== false && (!$best || strcmp((string) $v, $best) > 0)) { $best = (string) $v; $src = $from; }
        };
        // Jour 0 : inscription, ou validation d'un espace demandé depuis l'iPhone (l'essai démarre alors)
        $oc = ak_db_columns($pdo, 'organizations');
        try {
            $st = $pdo->prepare("SELECT created_at, " . (isset($oc['validated_at']) ? "validated_at" : "NULL AS validated_at") . " FROM organizations WHERE id = ?");
            $st->execute([$org_id]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $src = 'illisible'; return $now; }
        if (!$o) return null;
        $take($o['created_at'] ?? null, 'inscription');
        $take($o['validated_at'] ?? null, 'inscription');

        $ids = ak_ra_admin_ids($pdo, $org_id);
        if ($ids === null) { $src = 'illisible'; return $now; }
        if (!$ids) return $best;
        $in = implode(',', $ids);   // entiers lus en base
        $one = function (string $sql) use ($pdo, &$failed) {
            try { return $pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { $failed = true; return null; }
        };
        $failed = false;
        // Connexion au site ou à l'app (même page /connexion, et /connexion-2fa)
        if (isset(ak_db_columns($pdo, 'users')['last_login_at'])) $take($one("SELECT MAX(last_login_at) FROM users WHERE id IN ($in)"), 'connexion');
        // Journal d'activité : connexion, page vue, action (site et WebView de l'app), hors incarnation par le Fondateur
        if (ak_db_columns($pdo, 'assokit_activity_log')) {
            $imp = ak_db_columns($pdo, 'impersonation_sessions');
            $not_imp = isset($imp['target_user_id'], $imp['started_at'])
                ? " AND NOT EXISTS (SELECT 1 FROM impersonation_sessions s WHERE s.target_user_id = a.user_id
                                    AND a.created_at >= s.started_at
                                    AND a.created_at <= COALESCE(s.ended_at, s.started_at + INTERVAL 1 HOUR))" : "";
            $take($one("SELECT MAX(a.created_at) FROM assokit_activity_log a
                        WHERE a.user_id IN ($in) AND a.event_type IN ('login', 'pageview', 'action')
                          AND a.created_at >= NOW() - INTERVAL 13 MONTH" . $not_imp), 'journal');
        }
        // App au premier plan (le jeton de notifications est renvoyé à chaque ouverture ; jamais en incarnation)
        if (isset(ak_db_columns($pdo, 'asso_push_tokens')['updated_at'])) $take($one("SELECT MAX(updated_at) FROM asso_push_tokens WHERE user_id IN ($in)"), 'app');
        if ($failed) { $src = 'illisible'; return $now; }
        return $best;
    }
}

if (!function_exists('ak_ra_inactive_days')) {
    /** Jours calendaires sans connexion d'un administrateur actif (0 : connecté aujourd'hui ou illisible). */
    function ak_ra_inactive_days(PDO $pdo, int $org_id, ?int $now = null, ?string &$last = null, ?string &$src = null): int {
        $last = ak_ra_last_connection($pdo, $org_id, $src);
        return $last === null ? 0 : max(0, ak_ra_days_since($last, $now));
    }
}

if (!function_exists('ak_ra_last_assokit_mail_at')) {
    /**
     * Dernier e-mail d'Assokit à l'association ('AAAA-MM-JJ HH:MM:SS' ou null) : e-mails commerciaux (journal
     * marketing_envois : essai, mois, inactivité) et préavis ou rappel de l'accès limité (carnet cron_envois, job
     * « lecture-seule »). Lecture impossible : maintenant (dans le doute, un e-mail vient de partir).
     */
    function ak_ra_last_assokit_mail_at(PDO $pdo, int $org_id): ?string {
        $best = null;
        try {
            if (ak_db_columns($pdo, 'marketing_envois')) {
                $st = $pdo->prepare("SELECT MAX(sent_at) FROM marketing_envois WHERE org_id = ?");
                $st->execute([$org_id]);
                $best = $st->fetchColumn() ?: null;
            }
            if (ak_db_columns($pdo, 'cron_envois')) {
                $st = $pdo->prepare("SELECT MAX(sent_at) FROM cron_envois WHERE job = 'lecture-seule' AND org_id = ?");
                $st->execute([$org_id]);
                $v = $st->fetchColumn() ?: null;
                if ($v && (!$best || strcmp((string) $v, (string) $best) > 0)) $best = $v;
            }
        } catch (Throwable $e) {
            return date('Y-m-d H:i:s');
        }
        return $best ? (string) $best : null;
    }
}

if (!function_exists('ak_ra_preavis_rappel_ts')) {
    /** Jour du rappel automatique du préavis d'accès limité (date d'effet − 7 jours), s'il est encore à venir ; sinon null. */
    function ak_ra_preavis_rappel_ts(PDO $pdo): ?int {
        $effet = function_exists('ak_lecture_seule_effet_ts') ? ak_lecture_seule_effet_ts($pdo) : null;
        return ($effet && $effet > time()) ? $effet - 7 * 86400 : null;
    }
}

if (!function_exists('ak_ra_inactif_essai_cle')) {
    /**
     * Clé du carnet (cron_envois, job « trial-check ») de l'e-mail d'inactivité de l'essai : « inactif:<jour d'inscription> »
     * (ou de validation d'un espace demandé depuis l'iPhone). Fixe : une prolongation de l'essai ne redonne pas d'e-mail.
     */
    function ak_ra_inactif_essai_cle(PDO $pdo, int $org_id): string {
        $day = null;
        try {
            $oc = ak_db_columns($pdo, 'organizations');
            $st = $pdo->prepare("SELECT GREATEST(COALESCE(created_at, '1970-01-01'), COALESCE(" . (isset($oc['validated_at']) ? "validated_at" : "NULL") . ", '1970-01-01')) FROM organizations WHERE id = ?");
            $st->execute([$org_id]);
            $v = (string) $st->fetchColumn();
            if ($v !== '' && strncmp($v, '1970', 4) !== 0) $day = date('Y-m-d', strtotime($v));
        } catch (Throwable $e) {}
        return 'inactif:' . ($day ?? 'essai');
    }
}

if (!function_exists('ak_ra_inactif_essai_deja')) {
    /**
     * L'e-mail d'inactivité (ou le J-7 « reconnexion ») est-il déjà parti, ou traité, pendant cet essai ? Clé du carnet,
     * ou e-mail d'inactivité d'essai noté au journal ces 60 derniers jours. Illisible : oui.
     */
    function ak_ra_inactif_essai_deja(PDO $pdo, int $org_id): bool {
        try {
            if (ak_db_columns($pdo, 'cron_envois')) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM cron_envois WHERE job = 'trial-check' AND org_id = ? AND cle = ?");
                $st->execute([$org_id, ak_ra_inactif_essai_cle($pdo, $org_id)]);
                if ((int) $st->fetchColumn() > 0) return true;
            }
            if (ak_db_columns($pdo, 'marketing_envois')) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_envois WHERE org_id = ? AND kind IN ('essai-inactif', 'essai-j7-inactif') AND sent_at >= NOW() - INTERVAL 60 DAY");
                $st->execute([$org_id]);
                if ((int) $st->fetchColumn() > 0) return true;
            }
        } catch (Throwable $e) {
            return true;
        }
        return false;
    }
}

if (!function_exists('ak_ra_j7_reconnexion')) {
    /**
     * Le rappel J-7 de cet essai doit-il prendre la forme « reconnexion » ? Oui si les e-mails d'inactivité sont en
     * service, qu'aucun administrateur ne s'est connecté depuis au moins 7 jours (l'inscription compte comme jour 0)
     * et que l'e-mail d'inactivité n'est pas déjà parti pendant cet essai.
     */
    function ak_ra_j7_reconnexion(PDO $pdo, int $org_id, ?int $now = null): bool {
        if (!ak_ra_inactivite_on($pdo)) return false;
        if (ak_ra_inactive_days($pdo, $org_id, $now) < AK_RA_INACTIF_JOURS) return false;
        return !ak_ra_inactif_essai_deja($pdo, $org_id);
    }
}

if (!function_exists('ak_ra_inactif_essai_motif')) {
    /**
     * Pourquoi l'e-mail d'inactivité d'un essai en cours ne part PAS aujourd'hui (null : il peut partir). $row :
     * org_id, trial_ends_at, created_at. N'examine pas la garde (démo, désinscrit…) ni les exclusions SQL de la
     * sélection (client payant, souscription pendant l'essai, paiement en vérification) : cron-trial-check les fait.
     * Calendrier : jours calendaires, heure de Paris ; « J-3 » = 3 jours avant le jour de fin.
     */
    function ak_ra_inactif_essai_motif(PDO $pdo, array $row, ?int $now = null): ?string {
        $org_id = (int) ($row['org_id'] ?? 0);
        if (!ak_ra_inactivite_on($pdo)) return 'e-mails d’inactivité désactivés (cli-relances-achat.php --inactivite-on)';
        $end = !empty($row['trial_ends_at']) ? strtotime((string) $row['trial_ends_at']) : false;
        if (!$end) return 'fin d’essai inconnue';
        if (ak_ra_inactif_essai_deja($pdo, $org_id)) return 'déjà envoyé pendant cet essai';
        if (($why = ak_ra_site_option_motif($pdo, $org_id)) !== null) return $why;   // jamais à une cliente
        $left = ak_ra_days_until($end, $now);
        if ($left < 2) return 'deux derniers jours de l’essai (J-1 et fin s’en chargent)';
        $days = ak_ra_inactive_days($pdo, $org_id, $now, $last, $src);
        if ($days < AK_RA_INACTIF_JOURS) return 'connexion il y a ' . $days . ' jour' . ($days > 1 ? 's' : '') . ($src ? ' (' . $src . ')' : '');
        // Autres e-mails de l'essai, programmés : jamais le même jour ni à 2 jours ou moins
        foreach (['J-7' => 7, 'J-3' => 3, 'J-1' => 1, 'fin d’essai' => 0] as $lbl => $n) {
            if (abs($left - $n) <= 2) return 'trop près de l’e-mail ' . $lbl . ' (' . ($left - $n === 0 ? 'le même jour' : 'à ' . abs($left - $n) . ' jour' . (abs($left - $n) > 1 ? 's' : '')) . ')';
        }
        if (!empty($row['created_at']) && ($c = strtotime((string) $row['created_at']))) {
            $d = ak_ra_days_until($c, $now) + 2;   // J+2 (aide) : 2 jours après l'inscription
            if (abs($d) <= 2) return 'trop près de l’e-mail d’aide J+2';
        }
        $rap = ak_ra_preavis_rappel_ts($pdo);
        if ($rap && abs(ak_ra_days_until($rap, $now)) <= 2) return 'trop près du rappel du préavis d’accès limité';
        // Autre e-mail d'Assokit parti il y a 2 jours ou moins (essai, préavis…)
        $sent = ak_ra_last_assokit_mail_at($pdo, $org_id);
        if ($sent && ak_ra_days_since($sent, $now) <= 2) return 'autre e-mail d’Assokit parti le ' . date('d/m', strtotime($sent));
        return null;
    }
}

if (!function_exists('ak_ra_site_option_motif')) {
    /**
     * Option « Site internet » en cours (asso_site_subscriptions : abonnement distinct, souvent Stripe, engagement 12 mois,
     * qui continue quand la formule repasse en Démarrage) : en attente de paiement, active (résiliation programmée
     * comprise) ou en retard. Même règle que aksb_live_row (site-billing-helpers.php). Motif, ou null ; lecture
     * impossible : motif (dans le doute, cliente).
     */
    function ak_ra_site_option_motif(PDO $pdo, int $org_id): ?string {
        if (!ak_db_columns($pdo, 'asso_site_subscriptions')) return null;
        try {
            $q = $pdo->prepare("SELECT COUNT(*) FROM asso_site_subscriptions WHERE org_id = ? AND status IN ('pending_payment', 'active', 'overdue')");
            $q->execute([$org_id]);
            return (int) $q->fetchColumn() > 0 ? 'cliente (option Site internet en cours)' : null;
        } catch (Throwable $e) {
            return 'option Site internet illisible';
        }
    }
}

if (!function_exists('ak_ra_org_is_tpe')) {
    /**
     * Structure de type TPE / entreprise (organizations.org_type = 'tpe', choisi à l'inscription) : même règle que
     * ak_connect_org_is_tpe (stripe-connect-helpers.php), lue ici sans charger la pile Stripe. Pas de dons, ni
     * cotisations ni membres dans les textes : « votre structure », clients, devis, factures.
     */
    function ak_ra_org_is_tpe(PDO $pdo, int $org_id): bool {
        if (function_exists('ak_connect_org_is_tpe')) return ak_connect_org_is_tpe($pdo, $org_id);
        if ($org_id <= 0 || !isset(ak_db_columns($pdo, 'organizations')['org_type'])) return false;
        try {
            $q = $pdo->prepare("SELECT org_type FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            return (string) $q->fetchColumn() === 'tpe';
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ak_ra_paying_motif')) {
    /**
     * L'association est-elle cliente (ou en passe de l'être) ? Motif, ou null. Formule payante en cours (Essentiel,
     * Pro, Équipe, offre fondateur, Sur-mesure), abonnement souscrit pendant l'essai, premier paiement en
     * vérification, abonnement Stripe actif, en retard de paiement ou en attente, option « Site internet » en cours
     * (ak_ra_site_option_motif : par carte, SEPA ou virement, en retard ou en attente). Lecture impossible : motif.
     */
    function ak_ra_paying_motif(PDO $pdo, array $p, int $org_id): ?string {
        $st = $p['state'] ?? [];
        $slug = (string) ($p['slug'] ?? '');
        if (!empty($st['is_paid'])) return 'cliente (' . ($slug !== '' ? $slug : 'formule payante') . ')';
        if (!empty($st['trial_subscribed'])) return 'abonnement souscrit pendant l’essai';
        if (!empty($st['payment_pending'])) return 'premier paiement en vérification';
        if ($slug === 'sur-mesure' || strncmp($slug, 'sur-mesure-', 11) === 0) return 'Sur-mesure';
        if (($why = ak_ra_site_option_motif($pdo, $org_id)) !== null) return $why;
        $sc = ak_db_columns($pdo, 'asso_subscriptions');
        if (!$sc) return null;
        try {
            $q = $pdo->prepare("SELECT COUNT(*) FROM asso_subscriptions a LEFT JOIN asso_plans p ON p.id = a.plan_id
                                WHERE a.org_id = ? AND (" . ak_paid_sub_sql($pdo, 'a', 'p')
                . (isset($sc['stripe_subscription_id']) ? " OR (a.status IN ('active', 'overdue', 'pending_payment') AND COALESCE(a.stripe_subscription_id, '') <> '')" : "")
                . " OR a.status IN ('overdue', 'pending_payment'))");
            $q->execute([$org_id]);
            if ((int) $q->fetchColumn() > 0) return 'abonnement en cours, en retard de paiement ou en attente';
        } catch (Throwable $e) {
            return 'abonnements illisibles';
        }
        return null;
    }
}

if (!function_exists('ak_ra_demarrage_sends_since')) {
    /** E-mails Démarrage (récapitulatif du mois et « reconnexion ») partis depuis $since (mois distincts). */
    function ak_ra_demarrage_sends_since(PDO $pdo, int $org_id, ?string $since): int {
        if (!ak_db_columns($pdo, 'marketing_envois')) return 0;
        try {
            $st = $pdo->prepare("SELECT COUNT(DISTINCT mois) FROM marketing_envois WHERE org_id = ? AND kind IN ('mois-demarrage', 'demarrage-inactif')"
                . ($since ? " AND sent_at > ?" : ""));
            $st->execute($since ? [$org_id, $since] : [$org_id]);
            return (int) $st->fetchColumn();
        } catch (Throwable $e) { return 99; }
    }
}

if (!function_exists('ak_ra_inactif_demarrage_motif')) {
    /**
     * Pourquoi l'e-mail « reconnexion » Démarrage ne part PAS (null : il peut partir). $p : ak_ra_org_plan().
     * Conditions : e-mails d'inactivité en service ; association en Démarrage (essai terminé, résiliée…), jamais
     * cliente (ak_ra_paying_motif) ; essai terminé depuis au moins 10 jours (la relance J+3 a eu sa place) ; aucune
     * connexion d'un administrateur actif depuis au moins 7 jours ; aucun e-mail d'Assokit dans les 7 derniers jours
     * ni rappel du préavis prévu dans les 7 prochains ; pas déjà parti ce mois-ci ; aucun autre e-mail commercial ce
     * mois-ci (plafond du socle) ; moins de 6 e-mails Démarrage restés sans reconnexion.
     */
    function ak_ra_inactif_demarrage_motif(PDO $pdo, int $org_id, array $p, ?int $now = null): ?string {
        $t = $now ?? time();
        if (!ak_ra_inactivite_on($pdo)) return 'e-mails d’inactivité désactivés (cli-relances-achat.php --inactivite-on)';
        if (ak_ra_month_segment($p) !== 'demarrage') return 'hors Démarrage';
        if (($why = ak_ra_paying_motif($pdo, $p, $org_id)) !== null) return $why;
        $end = !empty($p['state']['trial_ends_at']) ? strtotime((string) $p['state']['trial_ends_at']) : false;
        if ($end && $end > $t - 10 * 86400) return 'essai terminé depuis moins de 10 jours';
        $days = ak_ra_inactive_days($pdo, $org_id, $now, $last, $src);
        if ($days < AK_RA_INACTIF_JOURS) return 'connexion il y a ' . $days . ' jour' . ($days > 1 ? 's' : '') . ($src ? ' (' . $src . ')' : '');
        $sent = ak_ra_last_assokit_mail_at($pdo, $org_id);
        if ($sent && strtotime($sent) > $t - 7 * 86400) return 'e-mail d’Assokit reçu le ' . date('d/m', strtotime($sent)) . ' (moins de 7 jours)';
        $rap = ak_ra_preavis_rappel_ts($pdo);
        if ($rap && $rap - $t <= 7 * 86400) return 'rappel du préavis d’accès limité prévu dans les 7 jours';
        $month = date('Y-m', $t);
        try {
            if (ak_db_columns($pdo, 'cron_envois')) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM cron_envois WHERE job = 'inactivite' AND org_id = ? AND cle = ?");
                $st->execute([$org_id, 'demarrage:' . $month]);
                if ((int) $st->fetchColumn() > 0) return 'déjà envoyé ce mois-ci';
            }
        } catch (Throwable $e) { return 'carnet illisible'; }
        if (ak_marketing_sent_count($pdo, $org_id, $month, 'mensuel') > 0) return 'un e-mail commercial est déjà parti ce mois-ci';
        if (ak_ra_demarrage_sends_since($pdo, $org_id, $last) >= 6) return 'arrêt après 6 e-mails Démarrage sans reconnexion';
        return null;
    }
}

if (!function_exists('ak_ra_inactif_essai_mail')) {
    /**
     * E-mail d'inactivité pendant l'essai (aussi la forme « reconnexion » du J-7). $row : org_id, org_name,
     * trial_ends_at. Aucun prix ; jours restants exacts (calendaires, heure de Paris) ; chiffres réels de l'essai
     * s'il y en a ; bouton « Me reconnecter » vers la page de connexion (jamais de lien de connexion automatique).
     * @return array{subject: string, html: string, cta_label: string, cta_url: string, src: string}
     */
    function ak_ra_inactif_essai_mail(PDO $pdo, array $row, string $first_name, ?int $now = null): array {
        $e = 'ak_ra_e';
        $org_id = (int) ($row['org_id'] ?? 0);
        $name = trim((string) ($row['org_name'] ?? ''));
        $end = !empty($row['trial_ends_at']) ? strtotime((string) $row['trial_ends_at']) : false;
        $left = $end ? max(0, ak_ra_days_until($end, $now)) : 0;
        $jours = $left . "\u{00A0}jour" . ($left > 1 ? 's' : '');
        $subject = $left >= 1 ? 'Encore ' . $jours . ' pour profiter de votre essai Assokit' : 'Votre essai Assokit vous attend';
        $src = 'inactivite-essai';
        $url = ak_ra_url('/connexion', $src);
        $body = ak_ra_p('Cela fait quelques jours que nous ne vous avons pas vu sur Assokit. Votre espace <strong>' . $e($name) . '</strong> est prêt'
              . ($end && $left >= 1 ? ', et votre essai gratuit de la formule Pro continue encore <strong>' . $e($jours) . '</strong>, jusqu’au <strong>' . $e(ak_ra_date_fr($end)) . '</strong>' : '')
              . '. C’est le bon moment pour en profiter&nbsp;!');
        $facts = ak_facts_sentences(ak_ra_trial_facts($pdo, $org_id), 'Depuis le début de votre essai,', $name);
        if ($facts) $body .= ak_ra_p($e(implode(' ', $facts)));
        // Vocabulaire de la structure : une TPE / entreprise n'a ni dons (interdits : ak_connect_org_is_tpe), ni cotisations, ni membres
        $tpe = ak_ra_org_is_tpe($pdo, $org_id);
        $body .= ak_ra_p('<strong>Ce qu’Assokit fait concrètement pour ' . ($tpe ? 'votre structure' : 'une association') . ' :</strong>', 'margin-bottom:4px;')
               . ak_ra_list($tpe ? [
                     'relance à votre place les factures impayées, au bon moment et avec un ton courtois ;',
                     'permet à vos clients de payer vos factures en ligne : l’argent arrive directement sur le compte de votre structure, sans commission d’Assokit ;',
                     'fait signer vos devis en ligne, puis les transforme en facture en un clic ;',
                     'réunit vos clients, vos devis et vos factures au même endroit, consultables et exportables à tout moment.',
                 ] : [
                     'relance à votre place les factures impayées et les cotisations, au bon moment et avec un ton courtois ;',
                     'permet d’encaisser en ligne cotisations et dons : l’argent arrive directement sur le compte de l’association, sans commission d’Assokit ;',
                     'fait signer vos devis en ligne, puis les transforme en facture en un clic ;',
                     'réunit vos membres, vos cotisations et vos factures au même endroit, consultables et exportables à tout moment.',
                 ])
               . ak_ra_p('Vous préférez qu’on vous accompagne&nbsp;? Répondez simplement à cet e-mail : nous pouvons importer ' . ($tpe ? 'vos clients' : 'vos membres') . ' avec vous ou faire vos premiers réglages.')
               . ak_ra_p('Mot de passe oublié&nbsp;? Sur la page de connexion, le lien « Mot de passe oublié&nbsp;? » vous permet d’en choisir un nouveau.')
               . ak_ra_p('Votre essai est gratuit et sans engagement : à sa fin, rien n’est prélevé sans votre accord.');
        $html = ak_ra_wrap($first_name, $body, $url, 'Me reconnecter', $name,
                           'Votre espace « ' . $name . ' » vous attend : voici ce qu’Assokit peut faire pour vous.');
        return ['subject' => $subject, 'html' => $html, 'cta_label' => 'Me reconnecter', 'cta_url' => $url, 'src' => $src];
    }
}

if (!function_exists('ak_ra_inactif_demarrage_mail')) {
    /**
     * E-mail « reconnexion » d'une association en Démarrage (forme de l'e-mail du mois quand aucun administrateur ne
     * s'est connecté depuis 7 jours). $ctx : org_id, org_name, first_name, month ('AAAA-MM' résumé, pour les chiffres),
     * facts (ak_orgs_month_facts de ce mois, peut être vide). Prix de Pro lu en base, HT, l'année seulement si la vente
     * est ouverte, accès limité seulement s'il est annoncé, note de TVA ; bouton « Me reconnecter ».
     * @return array{subject: string, html: string, kind: string, src: string, cta_url: string, cta_label: string}
     */
    function ak_ra_inactif_demarrage_mail(PDO $pdo, array $ctx): array {
        $e = 'ak_ra_e';
        $org_id = (int) ($ctx['org_id'] ?? 0);
        $name = trim((string) ($ctx['org_name'] ?? ''));
        $src = 'inactivite-demarrage';
        $url = ak_ra_url('/connexion', $src);
        $tpe = ak_ra_org_is_tpe($pdo, $org_id);   // vocabulaire neutre pour une TPE / entreprise (ni cotisations, ni dons, ni membres)
        $kept = ak_ra_kept_sentence($pdo, $org_id, false, $tpe);
        $body = ak_ra_p('Cela fait un moment que nous ne vous avons pas vu sur Assokit. Votre espace <strong>' . $e($name) . '</strong> est toujours là. '
              . ($kept !== '' ? $e($kept) . ' ' : '') . 'Vous pouvez vous reconnecter à tout moment pour consulter et exporter vos données.');
        $month = (string) ($ctx['month'] ?? '');
        if (!empty($ctx['facts']) && ak_mkt_month_ok($month)) {
            $lines = ak_facts_sentences((array) $ctx['facts'], 'En ' . ak_ra_month_name($month) . ',', $name);
            if ($lines) $body .= ak_ra_p($e(implode(' ', $lines)));
        }
        $body .= ak_ra_p('<strong>Avec la formule Pro, Assokit travaille pour vous chaque mois :</strong>', 'margin-bottom:4px;')
               . ak_ra_list([
                     $tpe ? 'il relance à votre place les factures impayées ;' : 'il relance à votre place les factures impayées et les cotisations ;',
                     'il crée automatiquement vos factures récurrentes ;',
                     'il fait signer vos devis en ligne, puis les transforme en facture en un clic ;',
                     'le copilote vous dit ce qui reste à faire, à partir des données de ' . ($tpe ? 'votre structure' : 'votre association') . '.',
                 ]);
        $an = ak_ra_annual_sentence($pdo, 'assokit');
        $body .= ak_ra_p('Pro : <strong>' . $e(ak_ra_price($pdo, 'assokit')) . '</strong>, sans engagement, annulable à tout moment. '
               . 'Vous n’avez rien à ressaisir : vous reprenez exactement où vous en étiez.' . ($an !== '' ? ' ' . $an : '')
               . ' Une fois connecté, la page « Mon abonnement » vous présente toutes les formules.');
        $ro = ak_ra_readonly_sentence($pdo);
        if ($ro !== '') $body .= ak_ra_p($e($ro));
        $body .= ak_ra_p('Une question&nbsp;? Répondez simplement à cet e-mail : une personne de l’équipe vous répond en moins de 24&nbsp;h ouvrées.')
               . ak_ra_vat_note_html($pdo);
        $html = ak_ra_wrap((string) ($ctx['first_name'] ?? ''), $body, $url, 'Me reconnecter', $name,
                           'Vos données sont conservées : reconnectez-vous quand vous le souhaitez.');
        return ['subject' => 'Votre espace Assokit vous attend — ' . $name, 'html' => $html, 'kind' => 'demarrage-inactif',
                'src' => $src, 'cta_url' => $url, 'cta_label' => 'Me reconnecter'];
    }
}
