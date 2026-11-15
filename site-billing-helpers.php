<?php
/**
 * site-billing-helpers.php
 * --------------------------------------------------------------
 * Facturation de l'option « Site internet Assokit » (lot D) : état de la commande, éligibilité,
 * commande, factures par virement, paiement, résiliation, arrêt, fermeture de l'association, MRR.
 *
 * Principes (plan upsell + site, corrections K4 à K10, K16, K17) :
 *   - table asso_site_subscriptions (migration 2026-11-12-site-internet.sql) : une ligne par commande,
 *     prix FIGÉS (setup_fee_cents, monthly_cents, commitment_months) ; une seule ligne « vivante »
 *     (pending_payment | active | overdue) par association, garantie par GET_LOCK('ak_site_order_<org>') ;
 *   - engagement de 12 mois à compter de la PREMIÈRE MENSUALITÉ (K5) : date du 1er paiement par carte
 *     (billing_cycle_anchor Stripe), ou period_start de la 1re facture « site-mensuel » par virement ;
 *     commitment_end_at = ancre + 12 mois = date d'effet au plus tôt d'une résiliation ;
 *   - current_period_end = fin EXCLUE de la période en cours (= début de la suivante), comme Stripe ;
 *   - par carte : abonnement Stripe DISTINCT de celui de la formule, sur le MÊME client
 *     (stripe-create-site-payment.php, aiguillage dans stripe-sync-helpers.php) ; par virement : deux
 *     factures (invoices, plan_code site-creation et site-mensuel), puis cron-job-sites.php ;
 *   - la visibilité publique du site ne change QUE par ak_site_set_offline / ak_site_set_online (lot C).
 *
 * Fichier sans effet de bord : fonctions protégées par function_exists, aucune session, aucun config.php.
 * Les fonctions des autres lots (site-helpers.php : C ; includes-pricing.php : E) sont chargées et
 * appelées avec protection : sans elles, aucune commande n'est possible (repli neutre).
 * --------------------------------------------------------------
 */

if (!function_exists('ak_db_columns') && is_file(__DIR__ . '/trial-helpers.php')) require_once __DIR__ . '/trial-helpers.php';

if (!defined('AK_SITE_GRACE_DAYS')) define('AK_SITE_GRACE_DAYS', 15);

/* =============================================================================================
 * Chargements protégés et petits outils internes (préfixe aksb_)
 * ============================================================================================= */

if (!function_exists('aksb_load')) {
    /** Charge les fichiers des autres lots et de Stripe, seulement s'ils existent. */
    function aksb_load(string $what): void {
        static $done = [];
        if (isset($done[$what])) return;
        $done[$what] = true;
        switch ($what) {
            case 'site':
                if (!function_exists('ak_site_get') && is_file(__DIR__ . '/site-helpers.php')) require_once __DIR__ . '/site-helpers.php';
                break;
            case 'pricing':
                if (!function_exists('ak_site_option_price') && is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';
                break;
            case 'stripe':
                if (!function_exists('ak_stripe_api_call') && is_file(__DIR__ . '/stripe-config-helpers.php')) @require_once __DIR__ . '/stripe-config-helpers.php';
                if (!function_exists('ak_stripe_api_call') && is_file(__DIR__ . '/stripe-helpers.php')) @require_once __DIR__ . '/stripe-helpers.php';
                if (!function_exists('ak_stripe_once') && is_file(__DIR__ . '/stripe-sync-helpers.php')) require_once __DIR__ . '/stripe-sync-helpers.php';
                break;
            case 'invoice':
                if (!function_exists('ak_company') && is_file(__DIR__ . '/company-helpers.php')) require_once __DIR__ . '/company-helpers.php';
                if (!function_exists('get_org_billing_info') && is_file(__DIR__ . '/org-billing-helpers.php')) require_once __DIR__ . '/org-billing-helpers.php';
                if (!function_exists('ak_create_invoice') && is_file(__DIR__ . '/invoice-helpers.php')) require_once __DIR__ . '/invoice-helpers.php';
                if (!function_exists('ak_manual_invoice_vat_rate') && is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';
                break;
        }
    }
}

if (!function_exists('aksb_h')) {
    function aksb_h($s): string {
        return htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('aksb_eur')) {
    /** « 60,00 € » (espace insécable avant €, comme ak_price_eur). */
    function aksb_eur(int $cents): string {
        aksb_load('pricing');
        if (function_exists('ak_price_eur')) return ak_price_eur($cents);
        return number_format($cents / 100, 2, ',', "\u{202F}") . "\u{00A0}€";
    }
}

if (!function_exists('aksb_fr')) {
    /** Date AAAA-MM-JJ (ou date-heure) → JJ/MM/AAAA ; '' si vide. */
    function aksb_fr(?string $d): string {
        $ts = $d ? strtotime($d) : false;
        return $ts ? date('d/m/Y', $ts) : '';
    }
}

if (!function_exists('aksb_add_months_ts')) {
    /**
     * Ajoute $n mois à un instant, à la même heure, sans débordement (31/01 + 1 mois = 28 ou 29/02, comme
     * l'échéance de Stripe). Calcul en UTC (cancel_at Stripe = billing_cycle_anchor + 12 mois, même heure UTC).
     */
    function aksb_add_months_ts(int $ts, int $n): int {
        $d = new DateTime('@' . $ts);
        $d->setTimezone(new DateTimeZone('UTC'));
        $day = (int)$d->format('j');
        $first = (clone $d)->setDate((int)$d->format('Y'), (int)$d->format('n'), 1)->modify(($n >= 0 ? '+' : '') . $n . ' months');
        $last = (int)$first->format('t');
        $first->setDate((int)$first->format('Y'), (int)$first->format('n'), min($day, $last));
        return $first->getTimestamp();
    }
}

if (!function_exists('aksb_add_months')) {
    /** AAAA-MM-JJ + $n mois (sans débordement de fin de mois). */
    function aksb_add_months(string $ymd, int $n): string {
        $ts = strtotime(substr($ymd, 0, 10) . ' 12:00:00 UTC');
        if (!$ts) return $ymd;
        return gmdate('Y-m-d', aksb_add_months_ts($ts, $n));
    }
}

if (!function_exists('aksb_row')) {
    /** Ligne de facturation par son identifiant. */
    function aksb_row(PDO $pdo, int $sub_id): ?array {
        if ($sub_id <= 0) return null;
        try {
            $q = $pdo->prepare("SELECT * FROM asso_site_subscriptions WHERE id = ?");
            $q->execute([$sub_id]);
            return $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('aksb_live_row')) {
    /** Ligne vivante (pending_payment | active | overdue) de l'association, la plus récente. */
    function aksb_live_row(PDO $pdo, int $org_id): ?array {
        try {
            $q = $pdo->prepare("SELECT * FROM asso_site_subscriptions WHERE org_id = ? AND status IN ('pending_payment', 'active', 'overdue') ORDER BY id DESC LIMIT 1");
            $q->execute([$org_id]);
            return $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('aksb_update')) {
    /** UPDATE de la ligne (colonnes connues du contrat), updated_at = NOW(). */
    function aksb_update(PDO $pdo, int $sub_id, array $data): bool {
        if ($sub_id <= 0 || !$data) return false;
        $sets = []; $vals = [];
        foreach ($data as $k => $v) {
            if (!preg_match('/^[a-z_]+$/', $k)) continue;
            $sets[] = "`$k` = ?";
            $vals[] = $v;
        }
        $sets[] = 'updated_at = NOW()';
        $vals[] = $sub_id;
        try {
            $pdo->prepare("UPDATE asso_site_subscriptions SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
            return true;
        } catch (Throwable $e) {
            error_log('[site-billing] mise à jour #' . $sub_id . ' : ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('aksb_log')) {
    /** Journal du site (ak_site_log, lot C), protégé. */
    function aksb_log(PDO $pdo, ?int $site_id, int $org_id, ?int $actor, string $action, array $details = []): void {
        aksb_load('site');
        if (!function_exists('ak_site_log')) return;
        try { ak_site_log($pdo, $site_id ?: null, $org_id, $actor ?: null, $action, $details); } catch (Throwable $e) {}
    }
}

if (!function_exists('aksb_site_offline')) {
    /** Mise hors ligne (lot C), protégée. */
    function aksb_site_offline(PDO $pdo, int $org_id, string $reason, ?int $actor = null): void {
        aksb_load('site');
        if (!function_exists('ak_site_set_offline')) return;
        try { ak_site_set_offline($pdo, $org_id, $reason, $actor); } catch (Throwable $e) { error_log('[site-billing] hors ligne org #' . $org_id . ' : ' . $e->getMessage()); }
    }
}

if (!function_exists('aksb_site_resume')) {
    /**
     * Facturation de nouveau en règle (paiement, retard réglé, reprise après une fin, K8) : un site déjà mis
     * en ligne une fois et retiré pour impayé, fin d'option ou fermeture revient en ligne automatiquement.
     * Un site jamais mis en ligne reste un brouillon (« à préparer » pour le fondateur) ; un site suspendu par
     * l'équipe (founder) n'est jamais rétabli ici.
     */
    function aksb_site_resume(PDO $pdo, int $org_id, array $reasons = ['unpaid', 'ended', 'org_closed']): void {
        aksb_load('site');
        if (!function_exists('ak_site_get') || !function_exists('ak_site_set_online')) return;
        $site = ak_site_get($pdo, $org_id);
        if (!$site || ($site['status'] ?? '') !== 'offline' || empty($site['first_online_at'])) return;
        if (!in_array((string)($site['offline_reason'] ?? ''), $reasons, true)) return;
        try {
            $r = ak_site_set_online($pdo, $org_id, null);
            if (empty($r['ok'])) error_log('[site-billing] remise en ligne org #' . $org_id . ' refusée : ' . ($r['error'] ?? '?'));
        } catch (Throwable $e) {
            error_log('[site-billing] remise en ligne org #' . $org_id . ' : ' . $e->getMessage());
        }
    }
}

if (!function_exists('aksb_org_name')) {
    function aksb_org_name(PDO $pdo, int $org_id): string {
        try {
            $q = $pdo->prepare("SELECT name FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            return (string)($q->fetchColumn() ?: ('Association n°' . $org_id));
        } catch (Throwable $e) {
            return 'Association n°' . $org_id;
        }
    }
}

if (!function_exists('aksb_notify_org')) {
    /**
     * E-mail à l'association (adresse de facturation et administrateurs), via ak_stripe_notify_org.
     * Jamais de notification dans l'appli vers /mon-asso-plan-site (K10) : les liens des e-mails s'ouvrent
     * dans le navigateur. true si un e-mail est parti (ou personne à prévenir).
     */
    function aksb_notify_org(PDO $pdo, int $org_id, string $subject, string $html, ?string $cta_label = null, ?string $cta_url = null): bool {
        aksb_load('stripe');
        if (!function_exists('ak_stripe_notify_org')) return false;
        return ak_stripe_notify_org($pdo, $org_id, $subject, $html, $cta_label, $cta_url);
    }
}

if (!function_exists('aksb_notify_founder')) {
    /**
     * Alerte au fondateur : e-mail (ak_founder_emails) et notification du cockpit (sa_notify_all_founders,
     * target_org_id = N, target_url = /super-admin/associations?id=N : dans l'appli fondateur, elle ouvre la
     * fiche native ; K10). Repli : ak_stripe_notify_founder. Jamais bloquant.
     */
    function aksb_notify_founder(PDO $pdo, int $org_id, string $subject, string $html): void {
        try {
            if (!function_exists('sa_notify_all_founders') && is_file(__DIR__ . '/sa-permissions.php')) require_once __DIR__ . '/sa-permissions.php';
            if (!function_exists('sa_notify_all_founders')) {
                aksb_load('stripe');
                if (function_exists('ak_stripe_notify_founder')) ak_stripe_notify_founder($pdo, $subject, $html, $org_id ?: null);
                return;
            }
            @require_once __DIR__ . '/resend-helper.php';
            $url = $org_id > 0 ? '/super-admin/associations?id=' . $org_id : '/fondateur-sites';
            if (function_exists('send_transactional_email') && function_exists('ak_founder_emails')) {
                $mail = function_exists('email_wrap') ? email_wrap($subject, $html, 'Ouvrir le cockpit', 'https://assokit.fr' . $url) : $html;
                foreach (ak_founder_emails() as $dest) send_transactional_email($dest, '[Site internet] ' . $subject, $mail, ['tag' => 'site_fondateur']);
            }
            $text = trim(html_entity_decode(strip_tags(str_replace('</p>', ' ', $html)), ENT_QUOTES, 'UTF-8'));
            $prev = $GLOBALS['pdo'] ?? null;
            $GLOBALS['pdo'] = $pdo;   // sa_notify_all_founders lit le PDO global
            sa_notify_all_founders('site_internet', $subject, mb_substr($text, 0, 240), $url, $org_id > 0 ? $org_id : null);
            if ($prev instanceof PDO) $GLOBALS['pdo'] = $prev;
        } catch (Throwable $e) {
            error_log('[site-billing] alerte fondateur : ' . get_class($e) . ' ' . $e->getMessage());
        }
    }
}

if (!function_exists('aksb_once')) {
    /** Une seule fois par (association, clé) : ak_stripe_once (carnet cron_envois) ; sans lui, exécuté. */
    function aksb_once(PDO $pdo, int $org_id, string $key, callable $fn): void {
        aksb_load('stripe');
        if (function_exists('ak_stripe_once')) { ak_stripe_once($pdo, $org_id, $key, $fn); return; }
        try { $fn(); } catch (Throwable $e) {}
    }
}

if (!function_exists('aksb_terms_version')) {
    function aksb_terms_version(): string {
        aksb_load('pricing');
        return defined('AK_SITE_TERMS_VERSION') ? (string)AK_SITE_TERMS_VERSION : '2026-11-12';
    }
}

if (!function_exists('aksb_stripe_ready')) {
    /** Stripe configuré (clés en place) ? */
    function aksb_stripe_ready(PDO $pdo): bool {
        aksb_load('stripe');
        try {
            return function_exists('ak_stripe_is_configured') && ak_stripe_is_configured($pdo) && function_exists('ak_stripe_api_call');
        } catch (Throwable $e) {
            return false;
        }
    }
}

/* =============================================================================================
 * Lecture de l'état
 * ============================================================================================= */

if (!function_exists('ak_site_billing_ready')) {
    /** La table de facturation de l'option existe-t-elle ? (base d'avant migration : non, l'option est absente) */
    function ak_site_billing_ready(PDO $pdo): bool {
        try {
            if (function_exists('ak_db_columns')) return (bool)ak_db_columns($pdo, 'asso_site_subscriptions');
            $pdo->query("SELECT 1 FROM asso_site_subscriptions LIMIT 0");
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ak_site_billing_get')) {
    /** Dernière ligne de facturation de l'association, hors commandes abandonnées ; null sinon. */
    function ak_site_billing_get(PDO $pdo, int $org_id): ?array {
        if ($org_id <= 0 || !ak_site_billing_ready($pdo)) return null;
        try {
            $q = $pdo->prepare("SELECT * FROM asso_site_subscriptions WHERE org_id = ? AND status <> 'abandoned'
                                ORDER BY (status IN ('pending_payment', 'active', 'overdue')) DESC, id DESC LIMIT 1");
            $q->execute([$org_id]);
            return $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('ak_site_billing_status')) {
    /** none | pending_payment | active | cancel_scheduled | overdue | ended */
    function ak_site_billing_status(?array $row): string {
        if (!$row) return 'none';
        switch ((string)($row['status'] ?? '')) {
            case 'pending_payment': return 'pending_payment';
            case 'active': return !empty($row['cancel_effective_on']) ? 'cancel_scheduled' : 'active';
            case 'overdue': return 'overdue';
            case 'ended': return 'ended';
            default: return 'none';
        }
    }
}

if (!function_exists('ak_site_billing_status_label')) {
    /** Libellé français de l'état, sans prix. */
    function ak_site_billing_status_label(?array $row): string {
        switch (ak_site_billing_status($row)) {
            case 'pending_payment':
                return ($row['payment_mode'] ?? '') === 'stripe' ? 'Commande en attente de paiement' : 'Commande enregistrée, en attente du virement';
            case 'active':
                return 'Option active' . (!empty($row['commitment_end_at']) && $row['commitment_end_at'] > date('Y-m-d') ? ' (engagement jusqu’au ' . aksb_fr($row['commitment_end_at']) . ')' : '');
            case 'cancel_scheduled':
                return 'Résiliation programmée au ' . aksb_fr($row['cancel_effective_on']);
            case 'overdue':
                return 'Paiement en retard' . (!empty($row['grace_period_end']) ? ' (à régulariser avant le ' . aksb_fr($row['grace_period_end']) . ')' : '');
            case 'ended':
                return 'Option arrêtée' . (!empty($row['ended_at']) ? ' le ' . aksb_fr($row['ended_at']) : '');
            default:
                return 'Aucune option Site internet';
        }
    }
}

if (!function_exists('ak_site_commitment_anchor')) {
    /**
     * Début de l'engagement (K5, AAAA-MM-JJ) : début de la première mensualité. Déduit de la fin
     * d'engagement enregistrée (commitment_end_at − commitment_months mois), sinon de la date du premier
     * paiement ; null tant que rien n'est payé.
     */
    function ak_site_commitment_anchor(array $row): ?string {
        $months = max(1, (int)($row['commitment_months'] ?? 12));
        if (!empty($row['commitment_end_at'])) return aksb_add_months(substr((string)$row['commitment_end_at'], 0, 10), -$months);
        if (!empty($row['started_at'])) return substr((string)$row['started_at'], 0, 10);
        return null;
    }
}

if (!function_exists('ak_site_cancel_effective_date')) {
    /**
     * Date d'effet d'une résiliation demandée aujourd'hui (AAAA-MM-JJ) : fin de l'engagement tant qu'il court,
     * sinon fin de la période en cours (le plus tard des deux). null si rien n'est payé.
     */
    function ak_site_cancel_effective_date(array $row): ?string {
        if (!in_array((string)($row['status'] ?? ''), ['active', 'overdue'], true)) return null;
        $c = !empty($row['commitment_end_at']) ? substr((string)$row['commitment_end_at'], 0, 10) : '';
        $p = !empty($row['current_period_end']) ? substr((string)$row['current_period_end'], 0, 10) : '';
        $d = max($c, $p);
        if ($d === '') return null;
        // Période déjà échue (échéance pas encore facturée par la tâche) : effet à la prochaine échéance
        $today = date('Y-m-d');
        if ($d <= $today && $p !== '') {
            for ($i = 0; $p <= $today && $i < 240; $i++) $p = aksb_add_months($p, 1);
            $d = max($c, $p);
        }
        return $d;
    }
}

/* =============================================================================================
 * Éligibilité, mode de paiement
 * ============================================================================================= */

if (!function_exists('ak_site_order_eligibility')) {
    /**
     * L'association peut-elle commander l'option ? codes : ok | no_tables | not_sellable | billing_hidden |
     * trial | no_paid_plan | readonly | closed | already.
     * @return array{ok: bool, code: string, message: string}
     */
    function ak_site_order_eligibility(PDO $pdo, int $org_id): array {
        $r = function (string $code, string $msg) { return ['ok' => $code === 'ok', 'code' => $code, 'message' => $msg]; };
        aksb_load('site');
        aksb_load('pricing');
        if ($org_id <= 0 || !ak_site_billing_ready($pdo) || !function_exists('ak_site_tables_ready') || !ak_site_tables_ready($pdo)
            || !function_exists('ak_site_ensure') || !function_exists('ak_site_option_price')) {
            return $r('no_tables', 'L’option Site internet n’est pas encore disponible.');
        }
        if (function_exists('ak_billing_hidden') && ak_billing_hidden()) {
            return $r('billing_hidden', 'Cette option n’est pas disponible ici.');
        }
        try { $price = ak_site_option_price($pdo); } catch (Throwable $e) { $price = ['sellable' => false]; }
        if (empty($price['sellable'])) {
            return $r('not_sellable', 'L’option Site internet sera disponible très prochainement.');
        }
        // Espace fermé, supprimé ou suspendu par le support
        $o = null;
        try {
            $oc = function_exists('ak_db_columns') ? ak_db_columns($pdo, 'organizations') : [];
            $q = $pdo->prepare("SELECT status" . (isset($oc['deleted_at']) ? ", deleted_at" : ", NULL AS deleted_at") . " FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            $o = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {}
        if (!$o || !empty($o['deleted_at']) || ($o['status'] ?? '') === 'cancelled') {
            return $r('closed', 'Cet espace est fermé : aucune commande n’est possible.');
        }
        aksb_load('stripe');
        if (function_exists('ak_stripe_payment_refusal')) {
            try { $ref = ak_stripe_payment_refusal($pdo, $org_id); } catch (Throwable $e) { $ref = null; }
            if ($ref && in_array($ref['kind'] ?? '', ['closed', 'suspended'], true)) {
                return $r('closed', ($ref['kind'] ?? '') === 'suspended'
                    ? 'Votre espace est suspendu : contactez le support avant toute commande.'
                    : 'Cet espace est fermé : aucune commande n’est possible.');
            }
        }
        if (aksb_live_row($pdo, $org_id)) {
            return $r('already', 'Votre association a déjà l’option Site internet (ou une commande en cours).');
        }
        if (function_exists('akc_readonly')) {
            try { $ro = akc_readonly($pdo, $org_id, false); } catch (Throwable $e) { $ro = false; }
            if ($ro) return $r('readonly', 'Votre espace est en accès limité : choisissez d’abord une formule payante pour commander l’option Site internet.');
        }
        // Formule courante
        if (!function_exists('ak_get_current_plan') && is_file(__DIR__ . '/plan-helpers.php')) @require_once __DIR__ . '/plan-helpers.php';
        $plan = null;
        try { $plan = function_exists('ak_get_current_plan') ? ak_get_current_plan($pdo, $org_id) : null; } catch (Throwable $e) {}
        $ti = ['in_trial' => false, 'trial_subscribed' => false];
        try { if (function_exists('ak_plan_trial_info')) $ti = ak_plan_trial_info($pdo, $org_id) + $ti; } catch (Throwable $e) {}
        $slug = (string)($plan['slug'] ?? '');
        $is_trial = $slug === 'pro-essai' || !empty($plan['is_trial']) || !empty($ti['in_trial']) || !empty($ti['trial_paused']);
        if ($is_trial || !empty($ti['trial_subscribed'])) {
            if (!empty($ti['trial_subscribed'])) return $r('ok', '');
            return $r('trial', 'Disponible dès que vous choisissez une formule payante.');
        }
        $paid = $plan && $slug !== 'demarrage' && empty($plan['is_trial'])
            && ((int)($plan['price_cents'] ?? 0) > 0 || in_array($slug, ['fondateur', 'sur-mesure'], true) || !empty($plan['is_custom_quote']));
        if (!$paid) return $r('no_paid_plan', 'L’option Site internet accompagne une formule payante (Essentiel, Pro ou Équipe) : choisissez d’abord votre formule.');
        return $r('ok', '');
    }
}

if (!function_exists('ak_site_payment_method')) {
    /**
     * Mode de paiement de la commande (K6) : 'stripe' seulement si Stripe est configuré, que l'association
     * peut payer par carte (aucun refus, ou seulement « formule réglée sur facture », qui protège la formule
     * et pas l'option) et que les prix Stripe de l'option existent (« Configurer Stripe automatiquement »).
     * Sinon 'virement' ; prix absents alors que Stripe est configuré : alerte unique au fondateur.
     */
    function ak_site_payment_method(PDO $pdo, int $org_id): string {
        if (!aksb_stripe_ready($pdo)) return 'virement';
        try { $ref = function_exists('ak_stripe_payment_refusal') ? ak_stripe_payment_refusal($pdo, $org_id) : null; } catch (Throwable $e) { $ref = ['kind' => 'error']; }
        if ($ref && ($ref['kind'] ?? '') !== 'manual') return 'virement';
        $ids = function_exists('ak_site_stripe_price_ids') ? ak_site_stripe_price_ids($pdo) : null;
        if (!$ids) {
            aksb_once($pdo, 0, 'site_prix_absents:' . date('Ymd'), function () use ($pdo) {
                aksb_notify_founder($pdo, 0, '⚠️ Option Site internet : prix Stripe à créer',
                    '<p>Stripe est configuré, mais les prix de l’option Site internet n’existent pas encore : les commandes passent par virement.</p>'
                    . '<p>Relancez « Configurer Stripe automatiquement » (Configuration Stripe) pour créer le produit et ses deux prix.</p>');
                return true;
            });
            return 'virement';
        }
        return 'stripe';
    }
}

/* =============================================================================================
 * Commande
 * ============================================================================================= */

if (!function_exists('ak_site_order_create')) {
    /**
     * Enregistre la commande : ligne pending_payment aux prix FIGÉS, preuve d'acceptation des conditions,
     * site créé en brouillon (ak_site_ensure). Virement : deux factures émises (hors mode spécimen), e-mail à
     * l'administrateur, alerte au fondateur. Carte : la suite se fait par stripe-create-site-payment.php.
     * @return array{ok: bool, sub_id: int, site_id: int, error: string}
     */
    function ak_site_order_create(PDO $pdo, int $org_id, int $user_id, string $slug, string $method, string $ip): array {
        $fail = function (string $e) { return ['ok' => false, 'sub_id' => 0, 'site_id' => 0, 'error' => $e]; };
        if ($org_id <= 0) return $fail('Association inconnue.');
        $lock = 'ak_site_order_' . $org_id;
        try {
            $l = $pdo->prepare("SELECT GET_LOCK(?, 10)");
            $l->execute([$lock]);
            if ((int)$l->fetchColumn() !== 1) return $fail('Une commande est déjà en cours d’enregistrement pour votre association. Patientez quelques secondes puis réessayez.');
        } catch (Throwable $e) { /* serveur sans verrou : on continue */ }
        try {
            $el = ak_site_order_eligibility($pdo, $org_id);
            if (!$el['ok']) return $fail($el['message']);
            $pm = ak_site_payment_method($pdo, $org_id);
            if ($method === 'stripe' && $pm !== 'stripe') return $fail('Le paiement par carte n’est pas disponible pour le moment : rechargez la page pour commander par virement.');
            $mode = ($method === 'stripe' && $pm === 'stripe') ? 'stripe' : 'manual';

            $site = ak_site_ensure($pdo, $org_id, trim($slug), $user_id);
            if (empty($site['ok'])) return $fail((string)($site['error'] ?? 'L’adresse du site n’a pas pu être enregistrée.'));
            $site_id = (int)$site['site_id'];

            $price = ak_site_option_price($pdo);
            $setup = (int)($price['setup_cents'] ?? 0);
            $monthly = (int)($price['monthly_cents'] ?? 0);
            $months = max(1, (int)($price['min_months'] ?? 12));
            if ($setup <= 0 || $monthly <= 0) return $fail('Le prix de l’option n’est pas disponible : contactez-nous.');
            if ($mode === 'stripe') {
                $vr = function_exists('ak_vat_applicable_rate') ? (float)ak_vat_applicable_rate($pdo) : 0.0;
                $vat = $vr > 0 ? $vr : null;
            } else {
                aksb_load('invoice');
                $vat = function_exists('ak_manual_invoice_vat_rate') ? ak_manual_invoice_vat_rate($pdo) : null;
            }
            $now = date('Y-m-d H:i:s');
            $terms = aksb_terms_version();
            $ins = $pdo->prepare("INSERT INTO asso_site_subscriptions
                (org_id, site_id, status, payment_mode, setup_fee_cents, monthly_cents, commitment_months, vat_rate,
                 ordered_at, ordered_by_user_id, terms_accepted_at, terms_version, terms_ip, created_at, updated_at)
                VALUES (?, ?, 'pending_payment', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
            $ins->execute([$org_id, $site_id, $mode, $setup, $monthly, $months, $vat, $now, $user_id > 0 ? $user_id : null,
                           $now, mb_substr($terms, 0, 20), $ip !== '' ? mb_substr($ip, 0, 45) : null]);
            $sub_id = (int)$pdo->lastInsertId();

            aksb_log($pdo, $site_id, $org_id, $user_id, 'ordered', ['sub_id' => $sub_id, 'payment_mode' => $mode, 'setup_cents' => $setup, 'monthly_cents' => $monthly, 'commitment_months' => $months]);
            aksb_log($pdo, $site_id, $org_id, $user_id, 'terms_accepted', ['sub_id' => $sub_id, 'terms_version' => $terms, 'ip' => $ip]);

            if ($mode === 'manual') {
                aksb_load('invoice');
                $specimen = function_exists('ak_invoice_is_test_mode') ? ak_invoice_is_test_mode() : true;
                $inv = ['ok' => false, 'invoice_ids' => [], 'error' => 'facture non émise (mode spécimen)'];
                if (!$specimen) $inv = ak_site_issue_manual_invoices($pdo, $sub_id, $user_id);
                $org_name = aksb_org_name($pdo, $org_id);
                $row = aksb_row($pdo, $sub_id) ?: [];
                aksb_once($pdo, $org_id, 'site_commande:' . $sub_id, function () use ($pdo, $org_id, $row, $inv, $specimen, $months) {
                    return aksb_notify_org($pdo, $org_id, 'Votre commande de l’option Site internet est enregistrée',
                        '<p>Bonjour,</p><p>Nous avons bien reçu votre commande de l’option <strong>Site internet Assokit</strong> : '
                        . aksb_h(aksb_eur((int)($row['setup_fee_cents'] ?? 0))) . ' HT de création, puis ' . aksb_h(aksb_eur((int)($row['monthly_cents'] ?? 0))) . ' HT par mois, '
                        . 'avec un engagement de ' . (int)$months . ' mois à compter de la première mensualité.</p>'
                        . ($inv['ok'] && $inv['invoice_ids']
                            ? '<p>Deux factures vous ont été émises (création du site et première mensualité). Réglez-les par virement : dès réception, notre équipe prépare votre site.</p>'
                            : '<p>Vos factures vous seront adressées très prochainement. Dès réception du règlement, notre équipe prépare votre site.</p>')
                        . '<p>Vous retrouvez votre commande et vos factures dans « Mon abonnement ».</p>',
                        'Voir ma commande', 'https://assokit.fr/mon-asso-plan-site');
                });
                aksb_notify_founder($pdo, $org_id, '🌐 Nouvelle commande Site internet (virement)',
                    '<p>« ' . aksb_h($org_name) . ' » a commandé l’option Site internet (paiement par virement).</p><p>'
                    . ($specimen ? 'Mode spécimen (SIREN vide) : aucune facture émise. Marquez la commande payée dans Sites internet une fois le règlement reçu.'
                                 : ($inv['ok'] ? 'Deux factures émises (' . count($inv['invoice_ids']) . ').' : 'Factures NON émises : ' . aksb_h((string)$inv['error']) . '.')
                                   . ' Marquez-les payées à réception du virement : le site passe alors « à préparer ».')
                    . '</p>');
            }
            return ['ok' => true, 'sub_id' => $sub_id, 'site_id' => $site_id, 'error' => ''];
        } catch (Throwable $e) {
            error_log('[site-billing] commande org #' . $org_id . ' : ' . get_class($e) . ' ' . $e->getMessage());
            return $fail('La commande n’a pas pu être enregistrée. Réessayez dans un instant ou contactez-nous.');
        } finally {
            try { $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$lock]); } catch (Throwable $e) {}
        }
    }
}

/* =============================================================================================
 * Factures par virement
 * ============================================================================================= */

if (!function_exists('aksb_invoice_cols_ok')) {
    /** La table invoices a-t-elle la colonne site_subscription_id (migration du site) ? */
    function aksb_invoice_cols_ok(PDO $pdo): bool {
        return function_exists('ak_db_columns') && isset(ak_db_columns($pdo, 'invoices')['site_subscription_id']);
    }
}

if (!function_exists('ak_site_issue_period_invoice')) {
    /**
     * Facture (virement) de l'option : 'site-creation' (sans période) ou 'site-mensuel' (période
     * $period_start → +1 mois −1 jour). Idempotente sous GET_LOCK('ak_site_inv_<ligne>') : une facture non
     * annulée de même plan_code, même ligne (et même début de période) n'est jamais réémise. Jamais en mode
     * spécimen. @return array{ok: bool, id: int, number: string, created: bool, error: string}
     */
    function ak_site_issue_period_invoice(PDO $pdo, array $row, string $plan_code, ?string $period_start, int $actor): array {
        $out = ['ok' => false, 'id' => 0, 'number' => '', 'created' => false, 'error' => ''];
        aksb_load('invoice');
        if (!function_exists('ak_create_invoice')) { $out['error'] = 'module de facturation indisponible'; return $out; }
        if (function_exists('ak_invoice_is_test_mode') && ak_invoice_is_test_mode()) { $out['error'] = 'facture non émise (mode spécimen)'; return $out; }
        if (!aksb_invoice_cols_ok($pdo)) { $out['error'] = 'colonne invoices.site_subscription_id absente (migration 2026-11-12-site-internet.sql)'; return $out; }
        $sub_id = (int)$row['id'];
        $org_id = (int)$row['org_id'];
        $lock = 'ak_site_inv_' . $sub_id;
        try {
            $l = $pdo->prepare("SELECT GET_LOCK(?, 10)");
            $l->execute([$lock]);
            if ((int)$l->fetchColumn() !== 1) { $out['error'] = 'verrou indisponible'; return $out; }
        } catch (Throwable $e) {}
        try {
            $sql = "SELECT id, invoice_number FROM invoices WHERE site_subscription_id = ? AND plan_code = ? AND status <> 'cancelled'";
            $args = [$sub_id, $plan_code];
            if ($plan_code === 'site-mensuel') { $sql .= " AND period_start = ?"; $args[] = $period_start; }
            $d = $pdo->prepare($sql . " ORDER BY id DESC LIMIT 1");
            $d->execute($args);
            if ($dup = $d->fetch(PDO::FETCH_ASSOC)) {
                return ['ok' => true, 'id' => (int)$dup['id'], 'number' => (string)$dup['invoice_number'], 'created' => false, 'error' => ''];
            }
            $vat = $row['vat_rate'] !== null && $row['vat_rate'] !== '' ? (float)$row['vat_rate'] : null;
            if ($plan_code === 'site-creation') {
                $opts = ['amount_ht_cents' => (int)$row['setup_fee_cents'], 'vat_rate' => $vat,
                         'description' => 'Création du site internet Assokit', 'plan_code' => 'site-creation', 'due_days' => 15];
            } else {
                $ps = substr((string)$period_start, 0, 10);
                $pe = date('Y-m-d', strtotime(aksb_add_months($ps, 1) . ' -1 day'));
                $opts = ['amount_ht_cents' => (int)$row['monthly_cents'], 'vat_rate' => $vat,
                         'description' => 'Option Site internet Assokit — hébergement et gestion', 'plan_code' => 'site-mensuel',
                         'period_start' => $ps, 'period_end' => $pe, 'due_days' => 15];
            }
            if ($actor > 0) $opts['created_by_user_id'] = $actor;
            $inv = ak_create_invoice($pdo, $org_id, $opts);
            $id = (int)($inv['id'] ?? 0);
            if ($id > 0) $pdo->prepare("UPDATE invoices SET site_subscription_id = ? WHERE id = ?")->execute([$sub_id, $id]);
            return ['ok' => $id > 0, 'id' => $id, 'number' => (string)($inv['invoice_number'] ?? ''), 'created' => true, 'error' => $id > 0 ? '' : 'facture non créée'];
        } catch (Throwable $e) {
            error_log('[site-billing] facture ' . $plan_code . ' ligne #' . $sub_id . ' : ' . $e->getMessage());
            $out['error'] = 'émission impossible (' . get_class($e) . ')';
            return $out;
        } finally {
            try { $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$lock]); } catch (Throwable $e) {}
        }
    }
}

if (!function_exists('ak_site_issue_manual_invoices')) {
    /**
     * Les deux factures de la commande par virement : création (60 € HT) et première mensualité (15 € HT,
     * période du jour de la commande → +1 mois −1 jour). Idempotent ; jamais en mode spécimen (K7).
     * @return array{ok: bool, invoice_ids: int[], error: string}
     */
    function ak_site_issue_manual_invoices(PDO $pdo, int $sub_id, int $actor): array {
        $row = aksb_row($pdo, $sub_id);
        if (!$row) return ['ok' => false, 'invoice_ids' => [], 'error' => 'Commande introuvable.'];
        if (($row['payment_mode'] ?? '') !== 'manual') return ['ok' => false, 'invoice_ids' => [], 'error' => 'Commande payée par carte : factures émises par Stripe.'];
        // Première mensualité : période qui commence le jour de la commande (même début si la fonction est relancée)
        $start = substr((string)$row['ordered_at'], 0, 10) ?: date('Y-m-d');
        try {
            $f = $pdo->prepare("SELECT MIN(period_start) FROM invoices WHERE site_subscription_id = ? AND plan_code = 'site-mensuel' AND status <> 'cancelled'");
            $f->execute([$sub_id]);
            $first = (string)$f->fetchColumn();
            if ($first !== '') $start = $first;
        } catch (Throwable $e) {}
        $ids = []; $errs = [];
        foreach ([['site-creation', null], ['site-mensuel', $start]] as [$code, $ps]) {
            $r = ak_site_issue_period_invoice($pdo, $row, $code, $ps, $actor);
            if ($r['ok']) $ids[] = $r['id']; else $errs[] = $code . ' : ' . $r['error'];
        }
        if ($ids && !$errs) aksb_log($pdo, (int)$row['site_id'], (int)$row['org_id'], $actor, 'invoices_issued', ['sub_id' => $sub_id, 'invoice_ids' => $ids]);
        return ['ok' => !$errs, 'invoice_ids' => $ids, 'error' => implode(' ; ', $errs)];
    }
}

if (!function_exists('aksb_manual_refresh')) {
    /**
     * Virement : état de la ligne d'après ses factures (K7). Activation quand la facture de création ET la
     * première mensualité sont payées (sans facture, en mode spécimen : sur « Marquer payé » seulement) ;
     * retard réglé quand plus aucune facture du site n'est échue impayée. $paid_on : date du paiement.
     * @return string|null nouvel état appliqué
     */
    function aksb_manual_refresh(PDO $pdo, int $sub_id, int $actor, ?string $paid_on, bool $forced = false): ?string {
        $row = aksb_row($pdo, $sub_id);
        if (!$row || ($row['payment_mode'] ?? '') !== 'manual') return null;
        $org_id = (int)$row['org_id'];
        $status = (string)$row['status'];
        $paid_day = $paid_on && strtotime($paid_on) ? date('Y-m-d', strtotime($paid_on)) : date('Y-m-d');
        $invs = [];
        if (aksb_invoice_cols_ok($pdo)) {
            try {
                $q = $pdo->prepare("SELECT id, plan_code, status, period_start, period_end, paid_at, due_at, due_date FROM invoices
                                    WHERE site_subscription_id = ? AND status <> 'cancelled' ORDER BY id ASC");
                $q->execute([$sub_id]);
                $invs = $q->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {}
        }
        if ($status === 'pending_payment') {
            $creation = null; $first = null;
            foreach ($invs as $i) {
                if ($i['plan_code'] === 'site-creation' && !$creation) $creation = $i;
                if ($i['plan_code'] === 'site-mensuel' && (!$first || $i['period_start'] < $first['period_start'])) $first = $i;
            }
            if ($invs) {
                if (!$creation || !$first || $creation['status'] !== 'paid' || $first['status'] !== 'paid') return null;
                $anchor = substr((string)$first['period_start'], 0, 10);
                $cpe = date('Y-m-d', strtotime(substr((string)$first['period_end'], 0, 10) . ' +1 day'));
                $setup_paid = $creation['paid_at'] ?: ($paid_day . ' ' . date('H:i:s'));
            } else {
                // Mode spécimen : aucune facture, « Marquer payé » seul active la ligne (journalisé)
                if (!$forced) return null;
                $anchor = $paid_day;
                $cpe = aksb_add_months($paid_day, 1);
                $setup_paid = $paid_day . ' ' . date('H:i:s');
            }
            $months = max(1, (int)$row['commitment_months']);
            aksb_update($pdo, $sub_id, [
                'status' => 'active', 'started_at' => $paid_day . ' ' . date('H:i:s'), 'setup_paid_at' => $setup_paid,
                'commitment_end_at' => aksb_add_months($anchor, $months), 'current_period_end' => $cpe, 'grace_period_end' => null,
            ]);
            aksb_after_first_payment($pdo, $sub_id, $actor);
            return 'active';
        }
        if ($status === 'overdue') {
            $today = date('Y-m-d');
            foreach ($invs as $i) {
                if (!in_array($i['status'], ['pending', 'overdue'], true)) continue;
                $due = $i['due_date'] ?: ($i['due_at'] ? substr((string)$i['due_at'], 0, 10) : null);
                if ($due && $due < $today) return null;   // encore une facture échue impayée
            }
            aksb_update($pdo, $sub_id, ['status' => 'active', 'grace_period_end' => null]);
            aksb_log($pdo, (int)$row['site_id'], $org_id, $actor, 'online', ['sub_id' => $sub_id, 'reason' => 'retard réglé']);
            aksb_site_resume($pdo, $org_id, ['unpaid']);
            return 'active';
        }
        return null;
    }
}

if (!function_exists('aksb_after_first_payment')) {
    /**
     * Première activation de la ligne (carte ou virement) : reprise du site s'il avait déjà été en ligne (K8),
     * e-mail « commande confirmée » à l'association et « Site internet à préparer » au fondateur, une seule fois.
     */
    function aksb_after_first_payment(PDO $pdo, int $sub_id, ?int $actor): void {
        $row = aksb_row($pdo, $sub_id);
        if (!$row) return;
        $org_id = (int)$row['org_id'];
        aksb_log($pdo, (int)$row['site_id'], $org_id, $actor, $row['payment_mode'] === 'stripe' ? 'stripe_paid' : 'paid_marked',
            ['sub_id' => $sub_id, 'commitment_end_at' => $row['commitment_end_at'], 'current_period_end' => $row['current_period_end']]);
        aksb_site_resume($pdo, $org_id);
        aksb_load('site');
        $site = function_exists('ak_site_get') ? ak_site_get($pdo, $org_id) : null;
        $online = $site && ($site['status'] ?? '') === 'online';
        aksb_once($pdo, $org_id, 'site_paid:' . $sub_id, function () use ($pdo, $org_id, $row, $online) {
            $sent = aksb_notify_org($pdo, $org_id, '✅ Votre option Site internet est confirmée',
                '<p>Bonjour,</p><p>Merci ! Le paiement de l’option <strong>Site internet Assokit</strong> de « ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' » est confirmé.</p>'
                . ($online ? '<p>Votre site est de nouveau en ligne.</p>'
                           : '<p>Notre équipe prépare maintenant votre site avec vous : nous vous écrivons dès qu’il est prêt à être mis en ligne. Vous pouvez déjà compléter son contenu depuis « Mon site internet ».</p>')
                . (!empty($row['commitment_end_at']) ? '<p>Votre engagement de ' . (int)$row['commitment_months'] . ' mois court jusqu’au <strong>' . aksb_h(aksb_fr($row['commitment_end_at'])) . '</strong> ; l’option est ensuite mensuelle et résiliable.</p>' : '')
                . '<p>Vos factures sont disponibles dans « Mon abonnement ».</p>',
                'Voir mon option', 'https://assokit.fr/mon-asso-plan-site');
            aksb_notify_founder($pdo, $org_id, $online ? '🌐 Site internet réglé (remis en ligne)' : '🌐 Site internet à préparer',
                '<p>« ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' » a réglé l’option Site internet (' . ($row['payment_mode'] === 'stripe' ? 'carte' : 'virement') . ').</p>'
                . ($online ? '<p>Le site, déjà publié, est de nouveau en ligne.</p>' : '<p>Le site est à préparer : incarnez l’administrateur pour remplir le brouillon, puis « Mettre en ligne » dans Sites internet.</p>'));
            return $sent;
        });
    }
}

if (!function_exists('ak_site_mark_paid')) {
    /**
     * « Marquer payé » (fondateur, commande par virement) : factures ouvertes du site passées « paid », puis
     * activation (1er paiement) ou retour à « active » (retard réglé). Mode spécimen : possible sans facture.
     * @return array{ok: bool, error: string}
     */
    function ak_site_mark_paid(PDO $pdo, int $sub_id, int $actor, ?string $paid_on = null): array {
        $row = aksb_row($pdo, $sub_id);
        if (!$row) return ['ok' => false, 'error' => 'Commande introuvable.'];
        if (($row['payment_mode'] ?? '') !== 'manual') return ['ok' => false, 'error' => 'Commande payée par carte : son état suit Stripe.'];
        if (!in_array($row['status'], ['pending_payment', 'overdue', 'active'], true)) return ['ok' => false, 'error' => 'Cette commande est close.'];
        $paid_at = $paid_on && strtotime($paid_on) ? date('Y-m-d', strtotime($paid_on)) . ' ' . date('H:i:s') : date('Y-m-d H:i:s');
        $n = 0;
        if (aksb_invoice_cols_ok($pdo)) {
            try {
                $u = $pdo->prepare("UPDATE invoices SET status = 'paid', paid_at = COALESCE(paid_at, ?) WHERE site_subscription_id = ? AND status IN ('pending', 'overdue', 'draft')");
                $u->execute([$paid_at, $sub_id]);
                $n = $u->rowCount();
            } catch (Throwable $e) {
                return ['ok' => false, 'error' => 'Factures non mises à jour : ' . get_class($e)];
            }
        }
        $was = $row['status'];
        $new = aksb_manual_refresh($pdo, $sub_id, $actor, $paid_on, true);
        if ($was !== 'pending_payment' || $new === null) {
            aksb_log($pdo, (int)$row['site_id'], (int)$row['org_id'], $actor, 'paid_marked', ['sub_id' => $sub_id, 'invoices' => $n, 'status' => $new ?? $was]);
        }
        if ($was === 'pending_payment' && $new === null) {
            return ['ok' => false, 'error' => 'Les deux factures (création et première mensualité) doivent être payées pour activer l’option.'];
        }
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('ak_site_on_manual_invoice_paid')) {
    /**
     * Une facture du site vient d'être passée « payée » dans le cockpit Factures (super-admin-facture-edit-save,
     * appel protégé du lot F) : la ligne devient active quand les deux factures de la commande le sont (K7),
     * ou repasse active quand plus aucune facture du site n'est échue impayée.
     */
    function ak_site_on_manual_invoice_paid(PDO $pdo, int $invoice_id, int $actor): void {
        if ($invoice_id <= 0 || !ak_site_billing_ready($pdo) || !aksb_invoice_cols_ok($pdo)) return;
        try {
            $q = $pdo->prepare("SELECT site_subscription_id, plan_code, status, paid_at FROM invoices WHERE id = ?");
            $q->execute([$invoice_id]);
            $inv = $q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return;
        }
        if (!$inv || empty($inv['site_subscription_id']) || strpos((string)$inv['plan_code'], 'site-') !== 0 || $inv['status'] !== 'paid') return;
        aksb_manual_refresh($pdo, (int)$inv['site_subscription_id'], $actor, $inv['paid_at'] ?: null, false);
    }
}

/* =============================================================================================
 * Résiliation
 * ============================================================================================= */

if (!function_exists('aksb_stripe_cancel_at_ts')) {
    /** Instant Stripe de fin d'engagement : billing_cycle_anchor + N mois (même heure UTC), sinon minuit de la date. */
    function aksb_stripe_cancel_at_ts(?array $sub, array $row): int {
        $months = max(1, (int)($row['commitment_months'] ?? 12));
        $anchor = (int)($sub['billing_cycle_anchor'] ?? 0) ?: (int)($sub['start_date'] ?? 0);
        if ($anchor > 0) return aksb_add_months_ts($anchor, $months);
        return (int)strtotime(substr((string)$row['commitment_end_at'], 0, 10) . ' 00:00:00');
    }
}

if (!function_exists('ak_site_cancel_request')) {
    /**
     * Résiliation demandée par l'association. Pendant l'engagement : effet à sa fin (Stripe : cancel_at =
     * billing_cycle_anchor + 12 mois, proration_behavior=none) ; après : fin de la période en cours (Stripe :
     * cancel_at_period_end=true). Virement : cancel_effective_on en base (cron-job-sites.php l'applique).
     * E-mail de confirmation avec la date. @return array{ok: bool, effective_on: ?string, error: string}
     */
    function ak_site_cancel_request(PDO $pdo, int $org_id, int $user_id): array {
        $row = aksb_live_row($pdo, $org_id);
        if (!$row || !in_array($row['status'], ['active', 'overdue'], true)) return ['ok' => false, 'effective_on' => null, 'error' => 'Aucune option Site internet active à résilier.'];
        if (!empty($row['cancel_effective_on'])) return ['ok' => true, 'effective_on' => $row['cancel_effective_on'], 'error' => ''];
        $eff = ak_site_cancel_effective_date($row);
        if (!$eff) return ['ok' => false, 'effective_on' => null, 'error' => 'La date de fin de votre option est inconnue : contactez-nous.'];
        $in_commitment = !empty($row['commitment_end_at']) && date('Y-m-d') < substr((string)$row['commitment_end_at'], 0, 10);
        if ($row['payment_mode'] === 'stripe' && !empty($row['stripe_subscription_id'])) {
            if (!aksb_stripe_ready($pdo)) return ['ok' => false, 'effective_on' => null, 'error' => 'La résiliation est momentanément indisponible. Réessayez plus tard ou contactez-nous.'];
            $sid = (string)$row['stripe_subscription_id'];
            if ($in_commitment) {
                $g = ak_stripe_api_call($pdo, 'GET', '/subscriptions/' . rawurlencode($sid));
                $ts = aksb_stripe_cancel_at_ts(!empty($g['ok']) ? $g['data'] : null, $row);
                $params = ['cancel_at' => (string)$ts, 'proration_behavior' => 'none', 'metadata[cancel_requested_by]' => (string)$user_id];
                $eff = date('Y-m-d', $ts);
            } else {
                $params = ['cancel_at_period_end' => 'true', 'metadata[cancel_requested_by]' => (string)$user_id];
            }
            $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), $params);
            if (empty($r['ok'])) {
                error_log('[site-billing] résiliation Stripe ' . $sid . ' : ' . ($r['error'] ?? '?'));
                return ['ok' => false, 'effective_on' => null, 'error' => 'La résiliation n’a pas pu être enregistrée chez notre prestataire de paiement. Réessayez dans quelques minutes.'];
            }
            if (!$in_commitment && is_array($r['data'] ?? null) && function_exists('ak_stripe_sub_period_end') && ($pe = ak_stripe_sub_period_end($r['data']))) $eff = date('Y-m-d', $pe);
        }
        aksb_update($pdo, (int)$row['id'], ['cancel_requested_at' => date('Y-m-d H:i:s'), 'cancel_requested_by' => $user_id > 0 ? $user_id : null, 'cancel_effective_on' => $eff]);
        aksb_log($pdo, (int)$row['site_id'], $org_id, $user_id, 'cancel_requested', ['sub_id' => (int)$row['id'], 'effective_on' => $eff, 'in_commitment' => $in_commitment]);
        aksb_notify_cancel($pdo, (int)$row['id'], $eff);
        return ['ok' => true, 'effective_on' => $eff, 'error' => ''];
    }
}

if (!function_exists('aksb_notify_cancel')) {
    /** Confirmation de résiliation (support durable), une fois par ligne et par date d'effet. */
    function aksb_notify_cancel(PDO $pdo, int $sub_id, string $eff): void {
        $row = aksb_row($pdo, $sub_id);
        if (!$row) return;
        $org_id = (int)$row['org_id'];
        aksb_once($pdo, $org_id, 'site_resil:' . $sub_id . ':' . str_replace('-', '', $eff), function () use ($pdo, $org_id, $row, $eff) {
            $in = !empty($row['commitment_end_at']) && $eff === substr((string)$row['commitment_end_at'], 0, 10);
            $sent = aksb_notify_org($pdo, $org_id, 'Résiliation de votre option Site internet enregistrée',
                '<p>Bonjour,</p><p>Nous confirmons la résiliation de l’option Site internet de « ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' ».</p>'
                . '<p>Votre site restera en ligne et facturé jusqu’au <strong>' . aksb_h(aksb_fr($eff)) . '</strong>' . ($in ? ' (fin de votre engagement de ' . (int)$row['commitment_months'] . ' mois)' : '') . '. '
                . 'Il sera ensuite mis hors ligne ; son contenu restera conservé.</p>'
                . '<p>Vous pouvez annuler cette résiliation d’ici là depuis la page de votre option. Votre formule Assokit n’est pas concernée.</p>',
                'Voir mon option', 'https://assokit.fr/mon-asso-plan-site#resiliation');
            aksb_notify_founder($pdo, $org_id, '🛑 Site internet : résiliation programmée',
                '<p>« ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' » a résilié l’option Site internet : effet le ' . aksb_h(aksb_fr($eff)) . '.</p>');
            return $sent;
        });
    }
}

if (!function_exists('ak_site_cancel_undo')) {
    /** Annulation de la résiliation programmée (avant sa date d'effet). @return array{ok: bool, error: string} */
    function ak_site_cancel_undo(PDO $pdo, int $org_id, int $user_id): array {
        $row = aksb_live_row($pdo, $org_id);
        if (!$row || empty($row['cancel_effective_on'])) return ['ok' => false, 'error' => 'Aucune résiliation programmée à annuler.'];
        if (substr((string)$row['cancel_effective_on'], 0, 10) <= date('Y-m-d')) return ['ok' => false, 'error' => 'La résiliation a déjà pris effet.'];
        if ($row['payment_mode'] === 'stripe' && !empty($row['stripe_subscription_id'])) {
            if (!aksb_stripe_ready($pdo)) return ['ok' => false, 'error' => 'L’annulation est momentanément indisponible. Réessayez plus tard.'];
            $sid = (string)$row['stripe_subscription_id'];
            $g = ak_stripe_api_call($pdo, 'GET', '/subscriptions/' . rawurlencode($sid));
            $params = (!empty($g['ok']) && !empty($g['data']['cancel_at_period_end'])) ? ['cancel_at_period_end' => 'false'] : ['cancel_at' => ''];
            $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), $params);
            if (empty($r['ok'])) {
                error_log('[site-billing] annulation de résiliation ' . $sid . ' : ' . ($r['error'] ?? '?'));
                return ['ok' => false, 'error' => 'L’annulation n’a pas pu être enregistrée chez notre prestataire de paiement. Réessayez dans quelques minutes.'];
            }
        }
        aksb_update($pdo, (int)$row['id'], ['cancel_requested_at' => null, 'cancel_requested_by' => null, 'cancel_effective_on' => null]);
        aksb_log($pdo, (int)$row['site_id'], $org_id, $user_id, 'cancel_undone', ['sub_id' => (int)$row['id']]);
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('ak_site_order_abandon')) {
    /**
     * Commande en attente de paiement abandonnée par l'association (K9) : seulement sans aucun paiement.
     * Carte : l'abonnement Stripe « incomplete » est supprimé. Virement : seulement si aucune facture du site
     * n'est payée ; les factures ouvertes sont annulées. Le brouillon du site est conservé.
     * @return array{ok: bool, error: string}
     */
    function ak_site_order_abandon(PDO $pdo, int $org_id, int $user_id): array {
        $row = aksb_live_row($pdo, $org_id);
        if (!$row || $row['status'] !== 'pending_payment') return ['ok' => false, 'error' => 'Aucune commande en attente à abandonner.'];
        $sid = (string)($row['stripe_subscription_id'] ?? '');
        if ($row['payment_mode'] === 'stripe' && $sid !== '' && aksb_stripe_ready($pdo)) {
            $g = ak_stripe_api_call($pdo, 'GET', '/subscriptions/' . rawurlencode($sid));
            $st = !empty($g['ok']) ? (string)($g['data']['status'] ?? '') : ((int)($g['http_code'] ?? 0) === 404 ? 'missing' : '');
            if ($st === '') return ['ok' => false, 'error' => 'Notre prestataire de paiement ne répond pas : réessayez dans quelques minutes.'];
            if (!in_array($st, ['incomplete', 'incomplete_expired', 'canceled', 'missing'], true)) {
                return ['ok' => false, 'error' => 'Un paiement a déjà été enregistré pour cette commande : elle ne peut plus être abandonnée.'];
            }
            if ($st === 'incomplete') {
                $d = ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode($sid));
                if (empty($d['ok']) && (int)($d['http_code'] ?? 0) !== 404) return ['ok' => false, 'error' => 'L’abandon n’a pas pu être enregistré. Réessayez dans quelques minutes.'];
            }
        }
        // Virement : des factures émises ne sont jamais annulées par l'association elle-même (le fondateur
        // tranche : « Arrêter l'option », factures annulées avec une note interne)
        if ($row['payment_mode'] === 'manual' && aksb_invoice_cols_ok($pdo)) {
            try {
                $p = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE site_subscription_id = ? AND status <> 'cancelled'");
                $p->execute([(int)$row['id']]);
                if ((int)$p->fetchColumn() > 0) return ['ok' => false, 'error' => 'Les factures de cette commande sont déjà émises : contactez-nous pour l’annuler.'];
            } catch (Throwable $e) {}
        }
        aksb_update($pdo, (int)$row['id'], ['status' => 'abandoned', 'end_reason' => 'abandoned', 'ended_at' => date('Y-m-d H:i:s')]);
        aksb_log($pdo, (int)$row['site_id'], $org_id, $user_id, 'abandoned', ['sub_id' => (int)$row['id'], 'by' => 'association']);
        return ['ok' => true, 'error' => ''];
    }
}

/* =============================================================================================
 * Arrêt (fondateur), fermeture de l'association, visibilité
 * ============================================================================================= */

if (!function_exists('ak_site_billing_end')) {
    /**
     * « Arrêter l'option » (fondateur) : abonnement Stripe arrêté tout de suite (DELETE, 404 accepté), factures
     * ouvertes du site annulées (avec note interne), ligne « ended », site mis hors ligne (« ended »).
     * $reason : cancelled | unpaid | founder | org_closed. @return array{ok: bool, error: string}
     */
    function ak_site_billing_end(PDO $pdo, int $sub_id, int $actor, string $reason): array {
        $row = aksb_row($pdo, $sub_id);
        if (!$row) return ['ok' => false, 'error' => 'Commande introuvable.'];
        if (in_array($row['status'], ['ended', 'abandoned'], true)) return ['ok' => true, 'error' => ''];
        if (!in_array($reason, ['cancelled', 'unpaid', 'founder', 'org_closed'], true)) $reason = 'founder';
        $org_id = (int)$row['org_id'];
        $sid = (string)($row['stripe_subscription_id'] ?? '');
        if ($sid !== '') {
            if (!aksb_stripe_ready($pdo)) return ['ok' => false, 'error' => 'Stripe n’est pas joignable : arrêtez l’abonnement ' . $sid . ' dans Stripe, puis recommencez.'];
            $d = ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode($sid));
            if (empty($d['ok']) && (int)($d['http_code'] ?? 0) !== 404) {
                return ['ok' => false, 'error' => 'Stripe a refusé l’arrêt de l’abonnement ' . $sid . ' : ' . ($d['error'] ?? '?')];
            }
        }
        if (aksb_invoice_cols_ok($pdo)) {
            try {
                $pdo->prepare("UPDATE invoices SET status = 'cancelled', internal_notes = CONCAT(COALESCE(internal_notes, ''), ?) WHERE site_subscription_id = ? AND status IN ('pending', 'overdue', 'draft')")
                    ->execute(["\n[" . date('d/m/Y') . "] Option Site internet arrêtée par Assokit : facture annulée (plus due).", $sub_id]);
            } catch (Throwable $e) { error_log('[site-billing] factures du site #' . $sub_id . ' : ' . $e->getMessage()); }
        }
        $new = $row['status'] === 'pending_payment' && $reason !== 'org_closed' ? 'abandoned' : 'ended';
        aksb_update($pdo, $sub_id, ['status' => $new, 'end_reason' => $new === 'abandoned' ? 'abandoned' : $reason, 'ended_at' => date('Y-m-d H:i:s')]);
        aksb_log($pdo, (int)$row['site_id'], $org_id, $actor, $new === 'abandoned' ? 'abandoned' : 'ended', ['sub_id' => $sub_id, 'reason' => $reason, 'by' => 'fondateur']);
        aksb_site_offline($pdo, $org_id, $reason === 'org_closed' ? 'org_closed' : 'ended', $actor);
        return ['ok' => true, 'error' => ''];
    }
}

if (!function_exists('ak_site_on_org_closed')) {
    /**
     * Association fermée ou supprimée (sa_stripe_cancel_for_org, lot F, K17) : abonnement Stripe du site
     * supprimé (404 = déjà arrêté), ligne « ended » (org_closed), site hors ligne. Idempotent.
     */
    function ak_site_on_org_closed(PDO $pdo, int $org_id): void {
        if ($org_id <= 0 || !ak_site_billing_ready($pdo)) return;
        try {
            $q = $pdo->prepare("SELECT * FROM asso_site_subscriptions WHERE org_id = ? AND status IN ('pending_payment', 'active', 'overdue')");
            $q->execute([$org_id]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $rows = [];
        }
        foreach ($rows as $row) {
            $sid = (string)($row['stripe_subscription_id'] ?? '');
            if ($sid !== '' && aksb_stripe_ready($pdo)) {
                $d = ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode($sid));
                if (empty($d['ok']) && (int)($d['http_code'] ?? 0) !== 404) {
                    error_log('[site-billing] fermeture org #' . $org_id . ' : abonnement du site ' . $sid . ' NON arrêté : ' . ($d['error'] ?? '?'));
                    aksb_notify_founder($pdo, $org_id, '⚠️ Abonnement Site internet à arrêter dans Stripe',
                        '<p>L’association n°' . $org_id . ' est fermée, mais l’abonnement Stripe de son site (' . aksb_h($sid) . ') n’a pas pu être arrêté. Annulez-le dans le tableau de bord Stripe.</p>');
                }
            }
            aksb_update($pdo, (int)$row['id'], ['status' => 'ended', 'end_reason' => 'org_closed', 'ended_at' => date('Y-m-d H:i:s')]);
            aksb_log($pdo, (int)$row['site_id'], $org_id, null, 'ended', ['sub_id' => (int)$row['id'], 'reason' => 'org_closed']);
        }
        aksb_site_offline($pdo, $org_id, 'org_closed', null);
    }
}

if (!function_exists('ak_site_billing_allows_online')) {
    /** La facturation permet-elle que le site soit en ligne ? Ligne active, ou en retard dans la tolérance. */
    function ak_site_billing_allows_online(PDO $pdo, int $org_id): bool {
        $row = aksb_live_row($pdo, $org_id);
        if (!$row) return false;
        if ($row['status'] === 'active') return true;
        if ($row['status'] === 'overdue') return empty($row['grace_period_end']) || substr((string)$row['grace_period_end'], 0, 10) >= date('Y-m-d');
        return false;
    }
}

/* =============================================================================================
 * Pilotage
 * ============================================================================================= */

if (!function_exists('ak_site_mrr_summary')) {
    /**
     * Revenu mensuel de l'option (K4) : count et mrr_cents = lignes « active » seulement (résiliation
     * programmée comprise, montant FIGÉ) ; overdue, pending (pending_payment), to_prepare (active dont le
     * site est encore un brouillon), to_remind (commande par virement, factures émises, sans paiement depuis
     * plus de 30 jours). Hors associations de démo (slug « demo-% »), supprimées ou fermées.
     */
    function ak_site_mrr_summary(PDO $pdo): array {
        $out = ['count' => 0, 'mrr_cents' => 0, 'overdue' => 0, 'pending' => 0, 'to_prepare' => 0, 'to_remind' => 0];
        if (!ak_site_billing_ready($pdo)) return $out;
        $oc = function_exists('ak_db_columns') ? ak_db_columns($pdo, 'organizations') : [];
        $where = "1 = 1"
            . (isset($oc['deleted_at']) ? " AND o.deleted_at IS NULL" : "")
            . (isset($oc['status']) ? " AND COALESCE(o.status, '') <> 'cancelled'" : "")
            . (isset($oc['slug']) ? " AND COALESCE(o.slug, '') NOT LIKE 'demo-%'" : "");
        $sites = function_exists('ak_db_columns') && ak_db_columns($pdo, 'org_sites');
        try {
            $r = $pdo->query("SELECT
                    SUM(s.status = 'active') AS n_active,
                    COALESCE(SUM(IF(s.status = 'active', s.monthly_cents, 0)), 0) AS mrr,
                    SUM(s.status = 'overdue') AS n_overdue,
                    SUM(s.status = 'pending_payment') AS n_pending,
                    " . ($sites ? "SUM(s.status = 'active' AND COALESCE(st.status, 'draft') = 'draft')" : "SUM(s.status = 'active')") . " AS n_prepare,
                    SUM(s.status = 'pending_payment' AND s.payment_mode = 'manual' AND s.ordered_at < NOW() - INTERVAL 30 DAY) AS n_remind
                FROM asso_site_subscriptions s
                JOIN organizations o ON o.id = s.org_id
                " . ($sites ? "LEFT JOIN org_sites st ON st.org_id = s.org_id" : "") . "
                WHERE $where")->fetch(PDO::FETCH_ASSOC) ?: [];
            $out['count'] = (int)($r['n_active'] ?? 0);
            $out['mrr_cents'] = (int)($r['mrr'] ?? 0);
            $out['overdue'] = (int)($r['n_overdue'] ?? 0);
            $out['pending'] = (int)($r['n_pending'] ?? 0);
            $out['to_prepare'] = (int)($r['n_prepare'] ?? 0);
            $out['to_remind'] = (int)($r['n_remind'] ?? 0);
        } catch (Throwable $e) {
            error_log('[site-billing] MRR : ' . $e->getMessage());
        }
        return $out;
    }
}
