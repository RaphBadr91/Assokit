<?php
/**
 * trial-activation-helpers.php
 * --------------------------------------------------------------
 * « Activer mon abonnement » : UNE seule offre d'activation pour toutes les pages (page de paiement,
 * bandeau et carte d'essai, Mon abonnement, fenêtres d'upsell, cockpit), calculée avec les règles
 * existantes, jamais réécrites :
 *   - affichage : ak_billing_hidden (app, compte d'examen Apple), ak_stripe_is_configured,
 *     ak_stripe_payment_refusal, formule vendable (ak_pc_plan_by_slug, ak_pc_plan_is_sellable,
 *     ak_pc_plan_grid_pending) ;
 *   - état : ak_org_plan_state / ak_plan_trial_info, carte enregistrée pendant l'essai (ak_org_trial_card) ;
 *   - mode : « setup » (carte enregistrée, 0 € aujourd'hui, premier prélèvement à la fin de l'essai) quand
 *     ak_stripe_trial_end_for_org rend une date (essai en cours, fin à 48 h au moins), sinon « payment »
 *     (premier mois prélevé tout de suite) — exactement la règle de stripe-create-payment-intent.php ;
 *   - prix : asso_plans (ak_plan_price), jamais un montant écrit en dur.
 *
 * Lecture seule : aucun appel à Stripe, aucune écriture, aucune exception (erreur → 'show' => false).
 * Le rôle n'entre pas dans le calcul : l'appelant vérifie user_can_view_finances (administrateurs).
 * Les URL rendues sont RELATIVES, pour les pages du site seulement ; les e-mails n'utilisent que
 * https://assokit.fr/mon-asso-plan (règle des e-mails d'essai, cron-trial-check.php).
 * --------------------------------------------------------------
 */

if (!function_exists('ak_trial_activation_load')) {
    /** Charge à la demande les aides dont l'offre dépend (aucune n'a d'effet de bord au chargement). */
    function ak_trial_activation_load(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        foreach (['trial-helpers.php', 'stripe-config-helpers.php', 'stripe-helpers.php', 'stripe-sync-helpers.php',
                  'stripe-plan-change-helpers.php', 'includes-pricing.php', 'plan-helpers.php'] as $f) {
            if (is_file(__DIR__ . '/' . $f)) require_once __DIR__ . '/' . $f;
        }
        if (!function_exists('ak_billing_hidden') && is_file(__DIR__ . '/app-context.php')) require_once __DIR__ . '/app-context.php';
    }
}

if (!function_exists('ak_trial_activation_empty')) {
    /** Offre « rien à proposer » : toutes les clés présentes. */
    function ak_trial_activation_empty(string $plan_slug = 'assokit'): array {
        return ['show' => false, 'state' => 'none', 'mode' => '', 'first_charge_ts' => null, 'first_charge_fr' => '',
                'today_label' => '', 'reminder_3d' => false, 'plan_slug' => $plan_slug, 'plan_label' => '', 'price_cents' => 0,
                'price_label' => '', 'days_left' => null, 'trial_end_fr' => '', 'url' => '/mon-asso-paiement?plan=' . rawurlencode($plan_slug),
                'cta_label' => 'Activer mon abonnement', 'card' => null];
    }
}

if (!function_exists('ak_trial_activation_offer')) {
    /**
     * Offre d'activation de l'abonnement pour l'association $org_id, formule $plan_slug (assokit = Pro).
     * Clés (toujours présentes) : show, state (trial | trial_card | expired | none), mode (setup | payment | ''),
     * first_charge_ts, first_charge_fr, today_label (« 0 € aujourd’hui » en setup), reminder_3d (rappel e-mail
     * J-3 prévu : setup et premier prélèvement à plus de 3 jours), plan_slug, plan_label, price_cents (HT),
     * price_label (« 21,99 € HT/mois »), days_left, trial_end_fr, url (relative), cta_label, card.
     */
    function ak_trial_activation_offer(PDO $pdo, int $org_id, string $plan_slug = 'assokit'): array {
        static $cache = [];
        $plan_slug = trim($plan_slug) !== '' ? trim($plan_slug) : 'assokit';
        $key = spl_object_id($pdo) . ':' . $org_id . ':' . $plan_slug;
        if (isset($cache[$key])) return $cache[$key];
        $o = ak_trial_activation_empty($plan_slug);
        if ($org_id <= 0) return $cache[$key] = $o;
        try {
            ak_trial_activation_load();
            // Formule : libellé et prix lus en base (asso_plans), même si rien n'est proposé
            $plan = function_exists('ak_pc_plan_by_slug') ? ak_pc_plan_by_slug($pdo, $plan_slug) : null;
            $o['plan_label'] = function_exists('ak_plan_label') ? ak_plan_label($plan_slug, $plan['name'] ?? null) : $plan_slug;
            $o['price_cents'] = (int)($plan['price_cents'] ?? 0);
            $o['price_label'] = $plan && function_exists('ak_plan_price') ? (string)(ak_plan_price($plan_slug, $pdo)['per_month'] ?? '') : '';

            // État de l'essai (une seule vérité : ak_org_plan_state, ak_plan_trial_info)
            $st = function_exists('ak_org_plan_state') ? ak_org_plan_state($pdo, $org_id) : [];
            $ti = function_exists('ak_plan_trial_info') ? ak_plan_trial_info($pdo, $org_id) : [];
            $card = function_exists('ak_org_trial_card') ? ak_org_trial_card($pdo, $org_id) : null;
            $o['card'] = $card;
            $is_paid = !empty($st['is_paid']);
            $sepa_pending = !empty($st['payment_pending']);
            if ($card) {
                $o['state'] = 'trial_card';
            } elseif (!$is_paid && !empty($ti['in_trial'])) {
                $o['state'] = 'trial';
            } elseif (!$is_paid && (!empty($ti['trial_expired'])
                      // Démarrage (accès limité) après un essai : la fin d'essai est restée, rien n'a été payé
                      || (($ti['plan_slug'] ?? '') === 'demarrage' && !empty($st['trial_ends_at']) && strtotime((string)$st['trial_ends_at']) < time()))) {
                $o['state'] = 'expired';
            }
            if (in_array($o['state'], ['trial', 'expired'], true) || $o['state'] === 'trial_card') {
                $o['days_left'] = isset($ti['days_left']) && $ti['days_left'] !== null ? (int)$ti['days_left'] : null;
                $o['trial_end_fr'] = (string)($ti['end_fr'] ?? '');
            }
            if ($o['state'] === 'expired') $o['cta_label'] = 'Réactiver mon abonnement';

            $hidden = function_exists('ak_billing_hidden') && ak_billing_hidden();
            // App (règle Apple 3.1.1) et compte d'examen : aucun prix, même dans les clés, par précaution
            if ($hidden) { $o['price_cents'] = 0; $o['price_label'] = ''; }
            $show = !$hidden
                && function_exists('ak_stripe_is_configured') && ak_stripe_is_configured($pdo)
                && function_exists('ak_stripe_payment_refusal') && ak_stripe_payment_refusal($pdo, $org_id) === null
                && $plan && function_exists('ak_pc_plan_is_sellable') && ak_pc_plan_is_sellable($plan)
                && !(function_exists('ak_pc_plan_grid_pending') && ak_pc_plan_grid_pending($pdo, $plan))
                && in_array($o['state'], ['trial', 'expired'], true)
                && !$sepa_pending && !$is_paid;
            $o['show'] = $show;
            if (!$show) return $cache[$key] = $o;

            // Mode : même règle que la page de paiement et stripe-create-payment-intent.php
            $end = function_exists('ak_stripe_trial_end_for_org') ? ak_stripe_trial_end_for_org($pdo, $org_id) : null;
            if ($end !== null) {
                $o['mode'] = 'setup';
                $o['first_charge_ts'] = (int)$end;
                $o['first_charge_fr'] = date('d/m/Y', (int)$end);
                $o['today_label'] = '0 € aujourd’hui';
                // Rappel J-3 : cron-trial-check (§ 2 bis) ne l'envoie que si le prélèvement est à plus de 3 jours
                $o['reminder_3d'] = ((int)$end - time()) > 3 * 86400;
            } else {
                $o['mode'] = 'payment';
            }
            return $cache[$key] = $o;
        } catch (Throwable $e) {
            error_log('[trial-activation] org #' . $org_id . ' : ' . get_class($e));
            $o = ak_trial_activation_empty($plan_slug);
            return $cache[$key] = $o;
        }
    }
}

if (!function_exists('ak_trial_kept_counts')) {
    /**
     * Ce que l'association garde en activant son abonnement : volumes RÉELS lus en base, seulement ceux
     * supérieurs à 0, dans l'ordre adherents, invoices, quotes, reminders, recurrences, projects.
     * @return array<int, array{key: string, n: int, label: string}>
     */
    function ak_trial_kept_counts(PDO $pdo, int $org_id): array {
        if ($org_id <= 0) return [];
        try {
            ak_trial_activation_load();
            $usage = function_exists('ak_get_usage') ? ak_get_usage($pdo, $org_id) : [];
        } catch (Throwable $e) {
            $usage = [];
        }
        $count = function (string $sql) use ($pdo, $org_id): int {
            try { $q = $pdo->prepare($sql); $q->execute([$org_id]); return (int)$q->fetchColumn(); }
            catch (Throwable $e) { return 0; }   // table absente : sautée
        };
        $n = [
            'adherents'   => (int)($usage['adherents'] ?? 0),
            'invoices'    => (int)($usage['invoices_total'] ?? 0),
            'quotes'      => (int)($usage['quotes_total'] ?? 0),
            'reminders'   => $count("SELECT COUNT(*) FROM asso_membership_reminders WHERE org_id = ?"),
            'recurrences' => $count("SELECT COUNT(*) FROM asso_invoice_recurrences WHERE org_id = ?"),
            // Projets : rattachés à l'association par leur dossier ; hors archives
            'projects'    => $count("SELECT COUNT(*) FROM projects p JOIN folders f ON f.id = p.folder_id
                                     WHERE f.org_id = ? AND p.archived_at IS NULL AND f.archived_at IS NULL"),
        ];
        $words = ['adherents' => ['membre', 'membres'], 'invoices' => ['facture', 'factures'], 'quotes' => ['devis', 'devis'],
                  'reminders' => ['relance', 'relances'], 'recurrences' => ['facture récurrente', 'factures récurrentes'],
                  'projects' => ['projet', 'projets']];
        $out = [];
        foreach ($n as $k => $v) {
            if ($v <= 0) continue;
            $out[] = ['key' => $k, 'n' => $v, 'label' => number_format($v, 0, ',', "\u{00A0}") . ' ' . $words[$k][$v > 1 ? 1 : 0]];
        }
        return $out;
    }
}

if (!function_exists('ak_trial_kept_sentence')) {
    /** « Vous gardez vos 42 membres, 7 factures et 3 devis. » (3 éléments au plus), '' si rien. */
    function ak_trial_kept_sentence(PDO $pdo, int $org_id): string {
        $items = array_slice(ak_trial_kept_counts($pdo, $org_id), 0, 3);
        if (!$items) return '';
        $labels = array_column($items, 'label');
        $last = array_pop($labels);
        // « vos 1 membre » ne se dit pas : « Vous gardez tout : 1 membre et 2 factures. »
        $lead = (int)$items[0]['n'] === 1 ? 'Vous gardez tout : ' : 'Vous gardez vos ';
        return $lead . ($labels ? implode(', ', $labels) . ' et ' : '') . $last . '.';
    }
}
