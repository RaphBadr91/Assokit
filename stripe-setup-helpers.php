<?php
/**
 * stripe-setup-helpers.php
 * --------------------------------------------------------------
 * « Configurer Stripe automatiquement » (fondateur-stripe-config.php) : tout ce que le Fondateur
 * devait créer à la main dans le tableau de bord Stripe, fait en un clic, en mode test ou en mode
 * réel selon les clés enregistrées :
 *   1. base de données prête (migrations 2026-10-28-stripe-mise-en-service.sql et
 *      2026-10-29-stripe-souscription-pendant-essai.sql) ;
 *   2. clés API valides et du même mode, compte Stripe ;
 *   3. moyens de paiement disponibles (carte + Apple Pay / Google Pay, prélèvement SEPA) ;
 *   4. produit + prix mensuel HT (tax_behavior exclusive) de chaque formule vendue : Essentiel
 *      (ak-essentiel), Pro (assokit), Équipe (ak-equipe) — asso_plans.price_cents, prix gardé dans
 *      asso_plans.stripe_price_id_monthly. L'offre fondateur (masquée, jamais vendue) a son produit et
 *      son prix à part (ak_formule_fondateur, lookup_key ak_formule_fondateur_mensuel) au prix lu en base
 *      (14,99 € HT depuis la grille du 04/12/2026 : ce n'est plus le prix de Pro), qui ne sert qu'à un
 *      abonnement par carte rattaché à l'offre ; Sur-mesure : aucun prix ;
 *   5. option « Domaine personnel » : produit et prix créés seulement une fois la fonction livrée
 *      (AK_CUSTOM_DOMAIN_LIVE) ; retirée de la vente d'ici là ;
 *   5 bis. option « Site internet » : produit ak_option_site_internet, prix mensuel HT et prix unique HT de
 *      création (montants d'asso_options), gardés dans site_monthly_price_id / site_setup_price_id ; jamais
 *      bloquant (sans eux, les commandes du site passent par virement) ;
 *   6. taux de TVA Stripe si la TVA est activée (ak_stripe_vat_tax_rate) ;
 *   7. point de terminaison webhook https://<site>/stripe-webhook, abonné exactement aux
 *      événements traités (AK_STRIPE_WEBHOOK_EVENTS), secret de signature gardé ;
 *   7 bis. paiements reçus par les associations (Stripe Connect) : Connect activé sur le compte de la
 *      plateforme (vérifié), point de terminaison https://<site>/stripe-connect-webhook créé avec
 *      connect=true (AK_STRIPE_CONNECT_WEBHOOK_EVENTS), son secret gardé à part. Jamais bloquant :
 *      les abonnements fonctionnent sans (étape ⚠ tant que Connect n'est pas activé) ;
 *   8. configuration du portail client (changer de carte, voir ses factures, résilier en fin de période),
 *      et une 2e configuration sans résiliation (site internet sous engagement) ;
 *   9. domaine des moyens de paiement (Apple Pay / Google Pay) ;
 *  10. en mode réel : données laissées par les essais en mode test effacées.
 *
 * Idempotent : relancé, il retrouve ce qu'il a créé (produits à identifiant fixe, prix par
 * lookup_key, webhook et portail par identifiant gardé) et ne crée jamais de doublon. Un prix dont
 * le montant a changé est remplacé par un nouveau prix pour les NOUVEAUX abonnements ; l'ancien est
 * archivé et continue d'être prélevé sur les abonnements déjà en place.
 * --------------------------------------------------------------
 */

@require_once __DIR__ . '/stripe-config-helpers.php';
@require_once __DIR__ . '/stripe-helpers.php';
require_once __DIR__ . '/trial-helpers.php';
require_once __DIR__ . '/stripe-sync-helpers.php';
require_once __DIR__ . '/stripe-connect-helpers.php';
if (!defined('AK_ADDON_DOMAIN_HT_CENTS')) require_once __DIR__ . '/includes-pricing.php';

if (!function_exists('ak_stripe_schema_check')) {
    /**
     * Tables et colonnes dont le code Stripe a besoin (migrations 2026-10-28-stripe-mise-en-service.sql et
     * 2026-10-29-stripe-souscription-pendant-essai.sql : souscription pendant l'essai).
     * @return string[] éléments manquants (vide = base prête)
     */
    function ak_stripe_schema_check(PDO $pdo): array {
        $need = [
            'asso_stripe_config'       => ['config_key', 'config_value', 'updated_at'],
            'asso_stripe_events'       => ['stripe_event_id', 'event_type', 'payload_json', 'processing_status', 'error_message', 'processed', 'processed_at', 'claimed_at'],
            'asso_invoices_stripe'     => ['org_id', 'stripe_invoice_id', 'stripe_subscription_id', 'invoice_number', 'billing_reason', 'amount_cents', 'tax_cents', 'status', 'hosted_invoice_url', 'invoice_pdf_url', 'stripe_livemode'],
            'asso_plans'               => ['stripe_price_id_monthly'],
            'asso_subscriptions'       => ['payment_mode', 'stripe_subscription_id', 'stripe_price_id', 'stripe_livemode', 'current_period_end', 'cancel_at_period_end', 'cancelled_at', 'grace_period_end', 'updated_at'],
            'asso_subscription_addons' => ['stripe_price_id', 'stripe_subscription_item_id'],
            'organizations'            => ['stripe_customer_id', 'billing_email', 'stripe_payment_pending_until',
                                           'stripe_trial_sub_id', 'stripe_trial_charge_at', 'stripe_trial_charge_cents', 'stripe_trial_charge_tax_cents', 'stripe_trial_pm_type'],
        ];
        $missing = [];
        foreach ($need as $table => $cols) {
            $have = ak_db_columns($pdo, $table);
            if (!$have) { $missing[] = 'table ' . $table; continue; }
            foreach ($cols as $c) if (!isset($have[$c])) $missing[] = $table . '.' . $c;
        }
        $cid = ak_db_columns($pdo, 'organizations')['stripe_customer_id']['type'] ?? '';
        if ($cid !== '' && !preg_match('/char|text/', $cid)) $missing[] = 'organizations.stripe_customer_id en texte (actuellement ' . $cid . ')';
        // Une ligne par facture / par réglage / par événement (ON DUPLICATE KEY, INSERT IGNORE)
        foreach (['asso_invoices_stripe' => 'stripe_invoice_id', 'asso_stripe_config' => 'config_key', 'asso_stripe_events' => 'stripe_event_id'] as $t => $c) {
            if (!ak_db_columns($pdo, $t)) continue;
            try {
                $q = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND NON_UNIQUE = 0 AND SEQ_IN_INDEX = 1");
                $q->execute([$t, $c]);
                if ((int)$q->fetchColumn() === 0) $missing[] = 'index unique ' . $t . '.' . $c;
            } catch (Throwable $e) { /* lecture d'information_schema refusée : non vérifié */ }
        }
        return $missing;
    }
}

if (!function_exists('ak_stripe_paid_plans')) {
    /** Formules vendues par carte : payantes, proposées, hors essai, hors Sur-mesure / sur devis. */
    function ak_stripe_paid_plans(PDO $pdo): array {
        $pcols = ak_db_columns($pdo, 'asso_plans');
        $rows = $pdo->query("SELECT * FROM asso_plans ORDER BY price_cents ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows, function ($p) use ($pcols) {
            if ((int)($p['price_cents'] ?? 0) <= 0) return false;
            if (($p['slug'] ?? '') === 'sur-mesure' || ($p['slug'] ?? '') === 'pro-essai') return false;
            if (isset($pcols['is_custom_quote']) && !empty($p['is_custom_quote'])) return false;
            if (isset($pcols['is_trial']) && !empty($p['is_trial'])) return false;
            // Seules les formules proposées se souscrivent (stripe-create-payment-intent : is_visible = 1)
            if (isset($pcols['is_visible']) && empty($p['is_visible'])) return false;
            return true;
        }));
    }
}

if (!function_exists('ak_stripe_mask')) {
    /** « whsec_…a1b2 » : jamais un secret en entier à l'écran. */
    function ak_stripe_mask(?string $s): string {
        $s = (string)$s;
        if ($s === '') return '';
        $prefix = preg_match('/^([a-z]+_(?:test_|live_)?)/', $s, $m) ? $m[1] : '';
        return $prefix . '…' . substr($s, -4);
    }
}

if (!function_exists('ak_stripe_setup_product')) {
    /**
     * Produit Stripe à identifiant fixe (ak_formule_<slug>, ak_option_domaine) : relu, créé s'il manque,
     * réactivé / renommé s'il a changé. @return array{ok: bool, created: bool, error: ?string}
     */
    function ak_stripe_setup_product(PDO $pdo, string $id, string $name, string $description): array {
        $r = ak_stripe_api_call($pdo, 'GET', '/products/' . rawurlencode($id));
        if (!empty($r['ok'])) {
            $p = $r['data'];
            if (empty($p['active']) || ($p['name'] ?? '') !== $name) {
                $u = ak_stripe_api_call($pdo, 'POST', '/products/' . rawurlencode($id), ['active' => 'true', 'name' => $name, 'description' => $description]);
                if (empty($u['ok'])) return ['ok' => false, 'created' => false, 'error' => (string)($u['error'] ?? '?')];
            }
            return ['ok' => true, 'created' => false, 'error' => null];
        }
        if ((int)($r['http_code'] ?? 0) !== 404) return ['ok' => false, 'created' => false, 'error' => (string)($r['error'] ?? '?')];
        $c = ak_stripe_api_call($pdo, 'POST', '/products', [
            'id' => $id, 'name' => $name, 'description' => $description, 'metadata[ak]' => 'assokit',
        ], 'ak-setup-product-' . ak_stripe_get_mode($pdo) . '-' . $id);
        if (empty($c['ok'])) return ['ok' => false, 'created' => false, 'error' => (string)($c['error'] ?? '?')];
        return ['ok' => true, 'created' => true, 'error' => null];
    }
}

if (!function_exists('ak_stripe_price_matches')) {
    /**
     * Le prix Stripe est-il bien : actif, en euros, mensuel, HT (TVA ajoutée), au montant voulu, du bon produit ?
     * $recurring = false : prix UNIQUE (type one_time, sans périodicité), pour les frais de création de l'option
     * Site internet ; avec true (défaut), comportement inchangé.
     */
    function ak_stripe_price_matches(?array $p, string $product, int $amount, bool $recurring = true): bool {
        if (!$p) return false;
        if (!$recurring) {
            return !empty($p['active']) && (int)($p['unit_amount'] ?? -1) === $amount
                && strtolower((string)($p['currency'] ?? '')) === 'eur'
                && ($p['type'] ?? '') === 'one_time' && empty($p['recurring'])
                && ($p['tax_behavior'] ?? '') === 'exclusive'
                && ak_stripe_obj_id($p['product'] ?? '') === $product;
        }
        return !empty($p['active']) && (int)($p['unit_amount'] ?? -1) === $amount
            && strtolower((string)($p['currency'] ?? '')) === 'eur'
            && ($p['type'] ?? 'recurring') === 'recurring'
            && ($p['recurring']['interval'] ?? '') === 'month' && (int)($p['recurring']['interval_count'] ?? 1) === 1
            && ($p['tax_behavior'] ?? '') === 'exclusive'
            && ak_stripe_obj_id($p['product'] ?? '') === $product;
    }
}

if (!function_exists('ak_stripe_setup_price')) {
    /**
     * Prix mensuel HT d'un produit : retrouvé par sa lookup_key, créé s'il manque. Montant changé (ou
     * prix inutilisable : autre devise, autre périodicité, TTC) : un nouveau prix reprend la lookup_key
     * et sert aux NOUVEAUX abonnements ; l'ancien est archivé, et Stripe continue de le prélever sur les
     * abonnements déjà en place (ils gardent leur montant).
     * $recurring = false : prix UNIQUE (frais de création de l'option Site internet, ajouté à la première facture
     * de l'abonnement du site) ; avec true (défaut), comportement inchangé.
     * @return array{ok: bool, id: ?string, created: bool, archived: string[], error: ?string}
     */
    function ak_stripe_setup_price(PDO $pdo, string $product, string $lookup_key, int $amount, string $nickname, ?string $current_id, bool $recurring = true): array {
        $out = ['ok' => false, 'id' => null, 'created' => false, 'archived' => [], 'error' => null];
        $old = [];
        $l = ak_stripe_api_call($pdo, 'GET', '/prices', ['lookup_keys' => [$lookup_key], 'limit' => 10]);
        if (empty($l['ok'])) { $out['error'] = (string)($l['error'] ?? '?'); return $out; }
        foreach (($l['data']['data'] ?? []) as $p) {
            if (ak_stripe_price_matches($p, $product, $amount, $recurring)) {
                return ['ok' => true, 'id' => (string)$p['id'], 'created' => false, 'archived' => [], 'error' => null];
            }
            if (!empty($p['active'])) $old[] = (string)$p['id'];
        }
        // Prix enregistré dans Assokit (saisi à la main) encore valable : gardé, il reçoit la lookup_key
        if ($current_id && preg_match('/^price_[A-Za-z0-9]+$/', $current_id)) {
            $g = ak_stripe_api_call($pdo, 'GET', '/prices/' . rawurlencode($current_id));
            if (!empty($g['ok']) && ak_stripe_price_matches($g['data'], $product, $amount, $recurring)) {
                ak_stripe_api_call($pdo, 'POST', '/prices/' . rawurlencode($current_id), ['lookup_key' => $lookup_key, 'transfer_lookup_key' => 'true']);
                return ['ok' => true, 'id' => $current_id, 'created' => false, 'archived' => [], 'error' => null];
            }
        }
        $create = [
            'product' => $product, 'unit_amount' => (string)$amount, 'currency' => 'eur',
            'recurring[interval]' => 'month', 'recurring[interval_count]' => '1',
            'tax_behavior' => 'exclusive', 'lookup_key' => $lookup_key, 'transfer_lookup_key' => 'true',
            'nickname' => $nickname, 'metadata[ak]' => 'assokit',
        ];
        if (!$recurring) unset($create['recurring[interval]'], $create['recurring[interval_count]']);
        $c = ak_stripe_api_call($pdo, 'POST', '/prices', $create,
            'ak-setup-price-' . ak_stripe_get_mode($pdo) . '-' . $lookup_key . '-' . $amount . '-' . ($old[0] ?? 'aucun'));
        if (empty($c['ok']) || empty($c['data']['id'])) { $out['error'] = (string)($c['error'] ?? 'réponse sans identifiant'); return $out; }
        $new = (string)$c['data']['id'];
        // Ancien prix archivé : plus proposé aux nouveaux abonnements, toujours prélevé sur les anciens
        foreach (array_unique($old) as $oid) {
            if ($oid === $new) continue;
            $a = ak_stripe_api_call($pdo, 'POST', '/prices/' . rawurlencode($oid), ['active' => 'false']);
            if (!empty($a['ok'])) $out['archived'][] = $oid;
        }
        return ['ok' => true, 'id' => $new, 'created' => true, 'archived' => $out['archived'], 'error' => null];
    }
}

if (!function_exists('ak_stripe_purge_test_data')) {
    /**
     * Passage en mode réel : ce qu'ont laissé les essais en mode test est retiré. Les abonnements de
     * test (stripe_livemode = 0) sont arrêtés (l'association passe au plan Démarrage, comme une
     * résiliation), les factures de test effacées (elles apparaissaient comme de vraies factures).
     * Un identifiant client de test est remplacé automatiquement au prochain paiement (« No such customer »).
     * Prélèvement SEPA « en cours » : l'indication n'est retirée que pour un premier paiement de TEST
     * (facture de test ouverte, aucune facture réelle ouverte). Un vrai prélèvement en cours garde sa
     * protection (sinon le cron d'essai suspendait une association qui vient de payer) : la purge est
     * relancée à chaque « Configurer Stripe automatiquement » en mode réel.
     * @return array{subs: int, invoices: int}
     */
    function ak_stripe_purge_test_data(PDO $pdo): array {
        $n = ['subs' => 0, 'invoices' => 0];
        // Abonnements souscrits pendant l'essai en mode test (note organizations.stripe_trial_*, aucune ligne
        // d'abonnement) : inconnus des clés réelles, la note est retirée et l'essai se termine normalement
        if (isset(ak_db_columns($pdo, 'organizations')['stripe_trial_sub_id'])) {
            try {
                $tq = $pdo->query("SELECT id, stripe_trial_sub_id FROM organizations WHERE COALESCE(stripe_trial_sub_id, '') <> ''");
                foreach ($tq->fetchAll(PDO::FETCH_ASSOC) as $o) {
                    $r = ak_stripe_api_call($pdo, 'GET', '/subscriptions/' . rawurlencode((string)$o['stripe_trial_sub_id']));
                    if (empty($r['ok']) && (int)($r['http_code'] ?? 0) === 404
                        && ak_stripe_trial_clear($pdo, (int)$o['id'], (string)$o['stripe_trial_sub_id'])) $n['subs']++;
                }
            } catch (Throwable $e) {
                error_log('[stripe-setup] souscriptions d’essai de test : ' . get_class($e));
            }
        }
        $scols = ak_db_columns($pdo, 'asso_subscriptions');
        if (isset($scols['stripe_livemode'])) {
            // Seulement les abonnements par carte encore en vigueur : une ligne déjà retirée est passée au
            // plan Démarrage, payée « manual », et n'est jamais reprise
            $pay = isset($scols['payment_mode']) ? "AND payment_mode = 'stripe'" : '';
            $st = $pdo->query("SELECT id, org_id FROM asso_subscriptions
                               WHERE stripe_livemode = 0 AND COALESCE(stripe_subscription_id, '') <> '' $pay
                                 AND status IN ('active', 'overdue', 'pending_payment')");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                ak_db_update($pdo, 'asso_subscriptions', (int)$r['id'],
                    ['status' => 'cancelled', 'current_period_end' => date('Y-m-d H:i:s', time() - 60), 'cancel_at_period_end' => 0],
                    ['cancelled_at' => 'NOW()', 'updated_at' => 'NOW()']);
                if (isset($scols['notes'])) $pdo->prepare("UPDATE asso_subscriptions SET notes = CONCAT(COALESCE(notes, ''), '|test_stripe_efface|') WHERE id = ?")->execute([(int)$r['id']]);
                ak_sub_expire_cancelled($pdo, (int)$r['org_id']);
                $n['subs']++;
            }
        }
        // Option Site internet payée par carte en mode test : commandes closes (jamais payées : abandonnées ;
        // payées en test : arrêtées, site mis hors ligne). Prix du site enregistrés en mode test (inconnus des clés
        // réelles) : remis à zéro, l'étape « Option Site internet » crée les prix réels.
        $n['site'] = 0;
        if (ak_db_columns($pdo, 'asso_site_subscriptions')) {
            try {
                if (!function_exists('aksb_update') && is_file(__DIR__ . '/site-billing-helpers.php')) require_once __DIR__ . '/site-billing-helpers.php';
                $sq = $pdo->query("SELECT id, org_id, site_id, status FROM asso_site_subscriptions
                                   WHERE payment_mode = 'stripe' AND COALESCE(stripe_subscription_id, '') <> ''
                                     AND status IN ('pending_payment', 'active', 'overdue')
                                     AND (stripe_livemode = 0 OR (stripe_livemode IS NULL AND status = 'pending_payment'))");
                foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $new = $r['status'] === 'pending_payment' ? 'abandoned' : 'ended';
                    $pdo->prepare("UPDATE asso_site_subscriptions SET status = ?, end_reason = ?, ended_at = NOW(), updated_at = NOW(),
                                   notes = CONCAT(COALESCE(notes, ''), '|test_stripe_efface|') WHERE id = ?")
                        ->execute([$new, $new === 'abandoned' ? 'abandoned' : 'cancelled', (int)$r['id']]);
                    if ($new === 'ended' && function_exists('aksb_site_offline')) aksb_site_offline($pdo, (int)$r['org_id'], 'ended');
                    if (function_exists('aksb_log')) aksb_log($pdo, (int)$r['site_id'], (int)$r['org_id'], null, $new, ['sub_id' => (int)$r['id'], 'reason' => 'données de test Stripe effacées']);
                    $n['site']++;
                }
            } catch (Throwable $e) {
                error_log('[stripe-setup] option Site internet de test : ' . get_class($e) . ' ' . $e->getMessage());
            }
        }
        foreach (['site_monthly_price_id', 'site_setup_price_id'] as $k) {
            $pid = (string)ak_stripe_config_get($pdo, $k, '');
            if ($pid === '') continue;
            $g = ak_stripe_api_call($pdo, 'GET', '/prices/' . rawurlencode($pid));
            if (empty($g['ok']) && (int)($g['http_code'] ?? 0) === 404) ak_stripe_config_set($pdo, $k, '');
        }
        $icols = ak_db_columns($pdo, 'asso_invoices_stripe');
        // Avant d'effacer les factures de test : elles disent quel « SEPA en cours » était un essai
        try {
            if (isset(ak_db_columns($pdo, 'organizations')['stripe_payment_pending_until'], $icols['stripe_livemode'], $icols['billing_reason'])) {
                $pdo->exec("UPDATE organizations o SET o.stripe_payment_pending_until = NULL
                            WHERE o.stripe_payment_pending_until IS NOT NULL
                              AND EXISTS (SELECT 1 FROM asso_invoices_stripe i WHERE i.org_id = o.id AND i.billing_reason = 'subscription_create'
                                            AND i.status = 'open' AND i.stripe_livemode = 0)
                              AND NOT EXISTS (SELECT 1 FROM asso_invoices_stripe i WHERE i.org_id = o.id AND i.billing_reason = 'subscription_create'
                                            AND i.status = 'open' AND i.stripe_livemode = 1)");
            }
        } catch (Throwable $e) {}
        if (isset($icols['stripe_livemode'])) {
            $n['invoices'] = (int)$pdo->exec("DELETE FROM asso_invoices_stripe WHERE stripe_livemode = 0");
        }
        return $n;
    }
}

if (!function_exists('ak_stripe_auto_setup')) {
    /**
     * « Configurer Stripe automatiquement ». $base : adresse du site (ak_stripe_site_base()).
     * @return array{ok: bool, mode: string, at: string, steps: array<int, array{label: string, state: string, detail: string, fix: string}>}
     *         state : ok (✓), ko (✕, à corriger), warn (⚠, possible sans), info
     */
    function ak_stripe_auto_setup(PDO $pdo, string $base): array {
        $steps = [];
        $add = function (string $label, string $state, string $detail, string $fix = '') use (&$steps) {
            $steps[] = ['label' => $label, 'state' => $state, 'detail' => $detail, 'fix' => $fix];
        };
        $mode = ak_stripe_get_mode($pdo);
        // Fonction classique (use par référence) : une fonction fléchée figerait la liste vide
        $res = function (bool $ok) use (&$steps, $mode) {
            return ['ok' => $ok, 'mode' => $mode, 'at' => date('Y-m-d H:i:s'), 'steps' => $steps];
        };
        $mode_fr = $mode === 'live' ? 'réel' : 'test';

        // 1. Base de données
        $missing = ak_stripe_schema_check($pdo);
        if ($missing) {
            $add('Base de données prête', 'ko', 'Il manque : ' . implode(', ', array_slice($missing, 0, 8)) . (count($missing) > 8 ? '…' : '') . '.',
                 'Sur le serveur, lancez : /usr/local/bin/php migrations/run.php 2026-10-28-stripe-mise-en-service.sql puis /usr/local/bin/php migrations/run.php 2026-10-29-stripe-souscription-pendant-essai.sql (voir docs/stripe-mise-en-service.md), puis recommencez.');
            return $res(false);
        }
        $add('Base de données prête', 'ok', 'Tables et colonnes des paiements en place.');

        // Une seule configuration à la fois (double clic, deux onglets) : jamais de doublon
        if (!ak_stripe_lock($pdo, 'setup', 2)) {
            $add('Configuration', 'ko', 'Une configuration est déjà en cours.', 'Attendez quelques secondes puis rechargez la page.');
            return $res(false);
        }
        try {
            $all_ok = true;
            // 2. Clés et compte
            $sk = (string)ak_stripe_get_secret_key($pdo);
            $pk = (string)ak_stripe_get_publishable_key($pdo);
            if ($sk === '' || $pk === '') {
                $add('Clés API', 'ko', 'Clé ' . ($sk === '' ? 'secrète' : 'publique') . ' manquante.',
                     'Copiez vos clés depuis le tableau de bord Stripe (Développeurs › Clés API) dans le bloc « Clés API » ci-dessous.');
                return $res(false);
            }
            if (ak_stripe_key_mode($pk) !== ak_stripe_key_mode($sk)) {
                $add('Clés API', 'ko', 'La clé publique et la clé secrète ne sont pas du même mode (test / réel).',
                     'Recopiez les deux clés depuis la même page du tableau de bord Stripe (interrupteur « Mode test » identique).');
                return $res(false);
            }
            $acc = ak_stripe_api_call($pdo, 'GET', '/account');
            if (empty($acc['ok'])) {
                $add('Clés API', 'ko', 'Stripe refuse la clé secrète : ' . ($acc['error'] ?? 'pas de réponse') . '.',
                     (int)($acc['http_code'] ?? 0) === 0 ? 'Le serveur n’arrive pas à joindre Stripe : réessayez dans quelques minutes.'
                     : 'Recopiez la clé secrète (sk_' . ($mode === 'live' ? 'live' : 'test') . '_…) depuis Développeurs › Clés API. Une clé restreinte (rk_…) doit avoir les droits d’écriture sur Produits, Prix, Abonnements, Clients, Webhooks et Portail client.');
                return $res(false);
            }
            $account = $acc['data'];
            $add('Clés API', 'ok', 'Clés du mode ' . $mode_fr . ' acceptées par Stripe.');
            $name = (string)($account['settings']['dashboard']['display_name'] ?? ($account['business_profile']['name'] ?? ''));
            $desc = (string)($account['settings']['payments']['statement_descriptor'] ?? '');
            if ($mode === 'live' && empty($account['charges_enabled'])) {
                $all_ok = false;
                $add('Compte Stripe activé', 'ko', 'Le compte' . ($name !== '' ? ' « ' . $name . ' »' : '') . ' ne peut pas encore encaisser de paiements réels.',
                     'Terminez l’activation dans le tableau de bord Stripe (bandeau « Activer les paiements » : entreprise RBPS, SIREN, représentant, IBAN).');
            } else {
                $add('Compte Stripe', (strtoupper($desc) === 'ASSOKIT' || ($desc === '' && $mode === 'test')) ? 'ok' : 'warn',
                     ($name !== '' ? '« ' . $name . ' »' : 'Compte') . ($desc !== '' ? ', libellé sur les relevés bancaires : ' . $desc : '') . '.',
                     strtoupper($desc) === 'ASSOKIT' ? '' : 'Conseillé : libellé de relevé bancaire « ASSOKIT » (Paramètres › Détails publics, voir le guide).');
            }

            // 3. Moyens de paiement
            $caps = $account['capabilities'] ?? [];
            $types = ['card'];
            if (($caps['card_payments'] ?? 'active') !== 'active') {
                $all_ok = false;
                $add('Paiement par carte', 'ko', 'La carte bancaire n’est pas encore activée sur le compte (' . ($caps['card_payments'] ?? '?') . ').',
                     'Terminez l’activation du compte Stripe, puis recommencez.');
            } else {
                $add('Carte bancaire, Apple Pay, Google Pay', 'ok', 'Proposés sur la page de paiement.');
            }
            if (($caps['sepa_debit_payments'] ?? '') === 'active') {
                $types[] = 'sepa_debit';
                $add('Prélèvement SEPA', 'ok', 'Proposé sur la page de paiement (confirmation par la banque en quelques jours).');
            } else {
                $add('Prélèvement SEPA', 'warn', 'Non activé sur le compte Stripe : seuls la carte, Apple Pay et Google Pay sont proposés.',
                     'Pour le proposer : Paramètres › Moyens de paiement › Prélèvement SEPA › Activer, puis recommencez.');
            }
            ak_stripe_config_set($pdo, 'payment_method_types', implode(',', $types));

            // 4. Formules payantes : produit + prix mensuel HT
            $plans = ak_stripe_paid_plans($pdo);
            if (!$plans) $all_ok = false;
            if (!$plans) {
                $add('Formules', 'ko', 'Aucune formule payante (prix mensuel HT > 0) dans Assokit.', 'Renseignez le prix des formules Essentiel, Pro et Équipe dans Pilotage › Plans tarifaires (et lancez la migration 2026-11-09-grille-tarifaire.sql).');
            }
            foreach ($plans as $p) {
                $slug = (string)$p['slug'];
                $label = ak_plan_label($slug, $p['name'] ?? null);
                $prod = ak_stripe_plan_product_id($slug);
                $pr = ak_stripe_setup_product($pdo, $prod, 'Assokit ' . $label, 'Abonnement mensuel Assokit — formule ' . $label);
                if (!$pr['ok']) {
                    $all_ok = false;
                    $add('Formule ' . $label, 'ko', 'Produit Stripe non créé : ' . $pr['error'] . '.', 'Réessayez ; si l’erreur revient, vérifiez les droits de la clé.');
                    continue;
                }
                $amount = (int)$p['price_cents'];
                $price = ak_stripe_setup_price($pdo, $prod, $prod . '_mensuel', $amount, $label . ' — ' . ak_format_price_cents($amount) . ' HT / mois', $p['stripe_price_id_monthly'] ?? null);
                if (!$price['ok']) {
                    $all_ok = false;
                    $add('Formule ' . $label, 'ko', 'Prix Stripe non créé : ' . $price['error'] . '.', 'Réessayez dans quelques minutes.');
                    continue;
                }
                $pdo->prepare("UPDATE asso_plans SET stripe_price_id_monthly = ? WHERE id = ?")->execute([$price['id'], (int)$p['id']]);
                $add('Formule ' . $label, 'ok', ak_format_price_cents($amount) . ' HT par mois, en euros (prix ' . $price['id'] . ($price['created'] ? ', créé' : ', déjà en place') . ').'
                    . ($price['archived'] ? ' Ancien prix ' . implode(', ', $price['archived']) . ' archivé : les associations déjà abonnées gardent leur montant, les nouvelles paient le nouveau.' : ''));
            }
            // Offre fondateur (masquée, clients de la première heure) : produit et prix Stripe À PART (ak_formule_fondateur,
            // lookup_key ak_formule_fondateur_mensuel), au prix lu en base. Depuis la grille du 04/12/2026, son prix
            // (14,99 € HT) n'est plus celui de Pro (21,99 € HT) : l'ancien partage du prix de Pro « à montant égal »
            // l'aurait rattachée au prix d'Essentiel (même montant), et un abonnement fondateur par carte aurait été lu
            // comme Essentiel, facture Stripe comprise. Elle n'est jamais vendue (is_visible = 0 : refusée par
            // stripe-create-payment-intent.php et ak_pc_plan_is_sellable) ; ce prix ne sert qu'à un abonnement par carte
            // rattaché à l'offre (cli-rattacher-fondateur.php --stripe-prix). Aujourd'hui toutes les associations
            // fondatrices paient sur facture (cron-job-renouvellements.php) : jamais bloquant.
            $linked = [];
            try {
                $fq = $pdo->query("SELECT * FROM asso_plans WHERE slug = 'fondateur' LIMIT 1");
                $fond = $fq ? $fq->fetch(PDO::FETCH_ASSOC) : null;
                if ($fond && (int)$fond['price_cents'] > 0) {
                    $f_label = ak_plan_label('fondateur', $fond['name'] ?? null);
                    $f_prod = ak_stripe_plan_product_id('fondateur');
                    $f_amount = (int)$fond['price_cents'];
                    $fpr = ak_stripe_setup_product($pdo, $f_prod, 'Assokit ' . $f_label, 'Abonnement mensuel Assokit — ' . $f_label . ' (clients de la première heure)');
                    $fprice = $fpr['ok'] ? ak_stripe_setup_price($pdo, $f_prod, $f_prod . '_mensuel', $f_amount,
                        $f_label . ' — ' . ak_format_price_cents($f_amount) . ' HT / mois', $fond['stripe_price_id_monthly'] ?? null) : null;
                    if ($fprice && $fprice['ok']) {
                        $pdo->prepare("UPDATE asso_plans SET stripe_price_id_monthly = ? WHERE id = ?")->execute([$fprice['id'], (int)$fond['id']]);
                        $linked[] = (int)$fond['id'];
                        $add('Offre fondateur', 'info', 'Formule masquée, jamais vendue : prix Stripe à part, ' . ak_format_price_cents($f_amount)
                            . ' HT par mois (prix ' . $fprice['id'] . ($fprice['created'] ? ', créé' : ', déjà en place') . '), utilisé seulement pour un abonnement par carte rattaché à l’offre.'
                            . ($fprice['archived'] ? ' Ancien prix ' . implode(', ', $fprice['archived']) . ' archivé.' : ''));
                    } else {
                        $add('Offre fondateur', 'warn', 'Prix Stripe de l’offre fondateur non créé : ' . ($fpr['ok'] ? ($fprice['error'] ?? '?') : $fpr['error']) . '.',
                             'Sans gravité : les associations fondatrices paient sur facture. Relancez la configuration plus tard.');
                    }
                }
            } catch (Throwable $e) {
                error_log('[stripe-setup] offre fondateur : ' . get_class($e) . ' ' . $e->getMessage());
            }
            // Les autres formules (Démarrage, Essai, Sur-mesure) ne sont jamais vendues par carte : aucun prix Stripe
            $paid_ids = array_merge(array_map(fn($p) => (int)$p['id'], $plans), $linked);
            $q = $pdo->query("SELECT id FROM asso_plans WHERE COALESCE(stripe_price_id_monthly, '') <> ''");
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                if (!in_array((int)$pid, $paid_ids, true)) $pdo->prepare("UPDATE asso_plans SET stripe_price_id_monthly = NULL WHERE id = ?")->execute([(int)$pid]);
            }

            // 4 bis. Formule annuelle (12 mois payés 10) : prix annuel HT de chaque formule vendue, sur le même produit
            // (annual-billing-helpers.php). Jamais bloquant : sans elle, tout reste au mois. Base sans la migration
            // 2026-12-18-formule-annuelle.sql : simple information.
            if (is_file(__DIR__ . '/annual-billing-helpers.php')) {
                try {
                    require_once __DIR__ . '/annual-billing-helpers.php';
                    foreach (ak_annual_setup_prices($pdo) as $as) $add($as['label'], $as['state'], $as['detail'], $as['fix']);
                } catch (Throwable $e) {
                    error_log('[stripe-setup] formule annuelle : ' . get_class($e) . ' ' . $e->getMessage());
                    $add('Formule annuelle (2 mois offerts)', 'warn', 'Prix annuels non préparés (erreur interne) : le paiement au mois n’est pas concerné.', 'Relancez la configuration plus tard.');
                }
            }

            // 5. Option Domaine personnel : seulement une fois la fonction livrée (le domaine personnel n'est
            // aujourd'hui qu'une ébauche). Un prix déjà enregistré reste en place pour les éventuels abonnements
            // qui le portent (rien n'est retiré chez Stripe).
            if (defined('AK_CUSTOM_DOMAIN_LIVE') && AK_CUSTOM_DOMAIN_LIVE) {
                $pr = ak_stripe_setup_product($pdo, AK_STRIPE_ADDON_PRODUCT_ID, 'Domaine personnel', 'Option Assokit : votre propre nom de domaine');
                $price = $pr['ok'] ? ak_stripe_setup_price($pdo, AK_STRIPE_ADDON_PRODUCT_ID, AK_STRIPE_ADDON_PRODUCT_ID . '_mensuel', AK_ADDON_DOMAIN_HT_CENTS,
                    'Domaine personnel — ' . ak_format_price_cents(AK_ADDON_DOMAIN_HT_CENTS) . ' HT / mois', ak_stripe_config_get($pdo, 'addon_domain_price_id', null))
                    : ['ok' => false, 'error' => $pr['error']];
                if ($price['ok']) {
                    ak_stripe_config_set($pdo, 'addon_domain_price_id', $price['id']);
                    $add('Option Domaine personnel', 'ok', ak_format_price_cents(AK_ADDON_DOMAIN_HT_CENTS) . ' HT par mois (prix ' . $price['id'] . '), proposée sur Pro, comprise dans les formules qui l’incluent, jamais sur Essentiel.');
                } else {
                    $add('Option Domaine personnel', 'warn', 'Non créée : ' . $price['error'] . '.', 'Les abonnements fonctionnent sans ; réessayez plus tard pour proposer l’option.');
                }
            } else {
                $add('Option Domaine personnel', 'info', 'Retirée de la vente tant que la fonction n’est pas livrée : aucun prix créé, rien n’est proposé aux associations.');
            }

            // 5 bis. Option Site internet : produit + prix mensuel HT + prix unique de création HT (montants lus en
            // base, asso_options). Jamais bloquant : sans elle, les commandes du site passent par virement.
            $si = ak_stripe_setup_site_option($pdo);
            $add('Option Site internet', $si['state'], $si['detail'], $si['fix']);

            // 6. TVA
            $vat = ak_vat_applicable_rate($pdo);
            if ($vat > 0) {
                $err = null;
                $txr = ak_stripe_vat_tax_rate($pdo, $vat, $err);
                if ($txr) $add('TVA', 'ok', 'TVA ' . rtrim(rtrim(number_format($vat, 2, ',', ''), '0'), ',') . ' % ajoutée au prix HT des nouveaux abonnements (taux Stripe ' . $txr . ').');
                else { $all_ok = false; $add('TVA', 'ko', 'Taux de TVA Stripe non créé : ' . $err . '.', 'Réessayez ; sans ce taux, aucun abonnement ne peut être créé tant que la TVA est activée.'); }
            } else {
                $add('TVA', 'info', 'TVA non applicable (franchise en base, art. 293 B du CGI) : les prix HT sont prélevés tels quels. La mention « TVA non applicable, art. 293 B du CGI » est écrite par Assokit sur chaque client Stripe : rien à faire.');
            }

            // 6 bis. Pied de facture des clients Stripe existants (identité de RBPS, mention de TVA)
            if (function_exists('ak_stripe_refresh_customer_footers')) {
                $ft = ak_stripe_refresh_customer_footers($pdo);
                $co = function_exists('ak_company') ? (ak_company() ?: []) : [];
                // Raison sociale + un identifiant : SIREN, SIRET ou numéro d'immatriculation (société pas encore
                // inscrite en France, ou étrangère). Jamais bloquant : les paiements fonctionnent sans.
                $who = trim((string)($co['legal_name'] ?? '')) !== '' && (trim((string)($co['siren'] ?? '')) !== '' || trim((string)($co['siret'] ?? '')) !== ''
                    || trim((string)($co['rcs_number'] ?? '')) !== '');
                if ($ft['failed']) {
                    $add('Mentions des factures', 'warn', $ft['failed'] . ' client(s) Stripe n’ont pas pu être mis à jour.', 'Relancez la configuration dans quelques minutes.');
                } elseif (!$who) {
                    $add('Mentions des factures', 'warn', 'Raison sociale ou numéro d’immatriculation absents : les paiements fonctionnent quand même ; les factures portent ce qui est renseigné.',
                         'Complétez Paramètres société dès que la société est immatriculée, puis relancez.');
                } else {
                    $add('Mentions des factures', 'ok', 'Identité de ' . $co['legal_name'] . ', mention de TVA, conditions de paiement et pénalités de retard écrites sur les factures'
                        . ($ft['ok'] ? ' (' . $ft['ok'] . ' client(s) Stripe mis à jour)' : '') . '.');
                }
            }

            // 7. Webhook
            $wh = ak_stripe_setup_webhook($pdo, rtrim($base, '/') . '/stripe-webhook', $mode);
            $add('Webhook (notifications de Stripe)', $wh['state'], $wh['detail'], $wh['fix']);
            if ($wh['state'] === 'ko') $all_ok = false;

            // 7 bis. Paiements des associations (Stripe Connect) : ⚠ au pire, jamais ✕ (abonnements non bloqués)
            foreach (ak_stripe_setup_connect($pdo, rtrim($base, '/'), $mode) as $cs) $add($cs['label'], $cs['state'], $cs['detail'], $cs['fix']);

            // 8. Portail client
            $po = ak_stripe_setup_portal($pdo, rtrim($base, '/'), $mode);
            $add('Portail client (changer de carte)', $po['state'], $po['detail'], $po['fix']);
            if ($po['state'] === 'ko') $all_ok = false;
            // 8 bis. Portail sans résiliation : ouvert quand un site internet est sous engagement (jamais bloquant)
            $pn = ak_stripe_setup_portal($pdo, rtrim($base, '/'), $mode, true);
            $add('Portail client sans résiliation (site sous engagement)', $pn['state'] === 'ko' ? 'warn' : $pn['state'], $pn['detail'], $pn['fix']);

            // 9. Apple Pay / Google Pay
            $dm = ak_stripe_setup_domain($pdo, rtrim($base, '/'));
            $add('Domaine Apple Pay / Google Pay', $dm['state'], $dm['detail'], $dm['fix']);

            // 10. Mode réel : données des essais en mode test
            if ($mode === 'live') {
                $purge = ak_stripe_purge_test_data($pdo);
                $add('Données des essais en mode test', 'ok', ($purge['subs'] || $purge['invoices'] || !empty($purge['site']))
                    ? $purge['subs'] . ' abonnement(s) et ' . $purge['invoices'] . ' facture(s) de test retirés (associations de test repassées au plan Démarrage).'
                      . (!empty($purge['site']) ? ' ' . $purge['site'] . ' commande(s) de l’option Site internet de test closes.' : '')
                    : 'Aucune donnée de test à retirer.');
                // Prix du site remis à zéro par la purge (prix de test) : recréés tout de suite en mode réel
                if (!ak_stripe_config_get($pdo, 'site_monthly_price_id', '') || !ak_stripe_config_get($pdo, 'site_setup_price_id', '')) {
                    $si2 = ak_stripe_setup_site_option($pdo);
                    if ($si2['state'] !== $si['state'] || $si2['detail'] !== $si['detail']) $add('Option Site internet (mode réel)', $si2['state'], $si2['detail'], $si2['fix']);
                }
            }

            if ($all_ok) {
                ak_stripe_config_set($pdo, 'stripe_setup_mode', $mode);
                ak_stripe_config_set($pdo, 'stripe_setup_at', date('Y-m-d H:i:s'));
            }
            return $res($all_ok);
        } finally {
            ak_stripe_unlock($pdo, 'setup');
        }
    }
}

if (!function_exists('ak_stripe_setup_site_option')) {
    /**
     * Étape « Option Site internet » de « Configurer Stripe automatiquement » : produit AK_STRIPE_SITE_PRODUCT_ID
     * (« Assokit — Site internet »), prix mensuel HT (lookup AK_STRIPE_SITE_LOOKUP_MONTHLY) et prix unique HT de
     * création (lookup AK_STRIPE_SITE_LOOKUP_SETUP), montants lus en base (ak_site_option_price, asso_options),
     * tax_behavior=exclusive ; identifiants gardés dans site_monthly_price_id et site_setup_price_id. Idempotent
     * (lookup_key) ; montant changé : nouveau prix pour les nouvelles commandes, l'ancien est archivé (les
     * abonnements en place gardent leur montant figé). Jamais bloquant : ok / warn / info.
     * @return array{state: string, detail: string, fix: string}
     */
    function ak_stripe_setup_site_option(PDO $pdo): array {
        if (!function_exists('ak_site_option_price') && is_file(__DIR__ . '/includes-pricing.php')) require_once __DIR__ . '/includes-pricing.php';
        if (!ak_db_columns($pdo, 'asso_options') || !function_exists('ak_site_option_price')) {
            return ['state' => 'warn', 'detail' => 'Option non configurée : la base de l’option Site internet n’est pas encore en place.',
                    'fix' => 'Sur le serveur : /usr/local/bin/php migrations/run.php 2026-11-12-site-internet.sql, puis recommencez. D’ici là, les commandes du site passent par virement.'];
        }
        try { $op = ak_site_option_price($pdo); } catch (Throwable $e) { $op = []; }
        $setup = (int)($op['setup_cents'] ?? 0);
        $monthly = (int)($op['monthly_cents'] ?? 0);
        if (($op['source'] ?? '') !== 'db' || $setup <= 0 || $monthly <= 0) {
            return ['state' => 'warn', 'detail' => 'Prix de l’option Site internet introuvables en base (asso_options, ligne « site-internet »).',
                    'fix' => 'Renseignez-les dans Pilotage › Tarifs & TVA (carte « Option Site internet »), puis recommencez.'];
        }
        $prod = AK_STRIPE_SITE_PRODUCT_ID;
        $pr = ak_stripe_setup_product($pdo, $prod, 'Assokit — Site internet', 'Option Site internet Assokit : création du site, puis hébergement et gestion mensuels');
        if (!$pr['ok']) return ['state' => 'warn', 'detail' => 'Produit Stripe non créé : ' . $pr['error'] . '.', 'fix' => 'Réessayez ; d’ici là, les commandes du site passent par virement.'];
        $m = ak_stripe_setup_price($pdo, $prod, AK_STRIPE_SITE_LOOKUP_MONTHLY, $monthly, 'Site internet — ' . ak_format_price_cents($monthly) . ' HT / mois',
            (string)ak_stripe_config_get($pdo, 'site_monthly_price_id', '') ?: null, true);
        $s = ak_stripe_setup_price($pdo, $prod, AK_STRIPE_SITE_LOOKUP_SETUP, $setup, 'Création du site internet — ' . ak_format_price_cents($setup) . ' HT',
            (string)ak_stripe_config_get($pdo, 'site_setup_price_id', '') ?: null, false);
        if (!$m['ok'] || !$s['ok']) {
            return ['state' => 'warn', 'detail' => 'Prix de l’option non créés : ' . (!$m['ok'] ? 'mensuel (' . $m['error'] . ')' : '') . (!$s['ok'] ? ' création (' . $s['error'] . ')' : '') . '.',
                    'fix' => 'Réessayez dans quelques minutes ; d’ici là, les commandes du site passent par virement.'];
        }
        ak_stripe_config_set($pdo, 'site_monthly_price_id', (string)$m['id']);
        ak_stripe_config_set($pdo, 'site_setup_price_id', (string)$s['id']);
        $arch = array_merge($m['archived'], $s['archived']);
        return ['state' => 'ok',
                'detail' => ak_format_price_cents($setup) . ' HT de création (prix ' . $s['id'] . ($s['created'] ? ', créé' : ', déjà en place') . '), puis '
                    . ak_format_price_cents($monthly) . ' HT par mois (prix ' . $m['id'] . ($m['created'] ? ', créé' : ', déjà en place') . ') : les commandes de l’option se paient par carte.'
                    . (empty($op['sellable']) ? ' L’option n’est pas encore ouverte à la vente (Pilotage › Tarifs & TVA).' : '')
                    . ($arch ? ' Ancien(s) prix ' . implode(', ', $arch) . ' archivé(s) : les commandes en cours gardent leur montant.' : ''),
                'fix' => ''];
    }
}

if (!function_exists('ak_stripe_setup_webhook')) {
    /**
     * Point de terminaison webhook $url abonné à AK_STRIPE_WEBHOOK_EVENTS, version d'API 2024-06-20.
     * Gardé s'il est connu (identifiant + secret enregistrés pour ce mode), mis à jour si sa liste
     * d'événements a changé ; recréé sinon (le secret de signature n'est donné qu'à la création).
     * $connect : point de terminaison Stripe Connect (événements des comptes des associations, connect=true),
     * réglages rangés sous « connect_webhook_* » ; il ne touche jamais au secret des abonnements.
     * @return array{state: string, detail: string, fix: string}
     */
    function ak_stripe_setup_webhook(PDO $pdo, string $url, string $mode, bool $connect = false): array {
        if ($mode === 'live' && strpos($url, 'https://') !== 0) {
            return ['state' => 'ko', 'detail' => 'Adresse ' . $url . ' : Stripe exige une adresse https en mode réel.', 'fix' => 'Ouvrez cette page en https://assokit.fr, puis recommencez.'];
        }
        $events = $connect ? AK_STRIPE_CONNECT_WEBHOOK_EVENTS : AK_STRIPE_WEBHOOK_EVENTS;
        $prefix = $connect ? 'connect_webhook' : 'stripe_webhook';
        $l = ak_stripe_api_call($pdo, 'GET', '/webhook_endpoints', ['limit' => 100]);
        if (empty($l['ok'])) return ['state' => 'ko', 'detail' => 'Liste des webhooks illisible : ' . ($l['error'] ?? '?') . '.', 'fix' => 'Réessayez dans quelques minutes.'];
        $stored_id = (string)ak_stripe_config_get($pdo, $prefix . '_endpoint_id_' . $mode, '');
        $stored_secret = (string)ak_stripe_config_get($pdo, $prefix . '_secret_' . $mode, '');
        $mine = null; $others = []; $same_url = [];
        $host = (string)parse_url($url, PHP_URL_HOST);
        foreach (($l['data']['data'] ?? []) as $e) {
            $eurl = (string)($e['url'] ?? '');
            if ($eurl === $url) {
                if ($stored_id !== '' && $e['id'] === $stored_id && $stored_secret !== '') $mine = $e;
                else $same_url[] = $e;
            } elseif (!$connect && preg_match('#^https?://(www\.)?' . preg_quote(preg_replace('/^www\./', '', $host), '#') . '(:\d+)?/stripe-webhook#i', $eurl)) {
                $others[] = $eurl;
            }
        }
        $warn = $others ? ' Autre(s) adresse(s) vers ce site : ' . implode(', ', array_unique($others)) . '.' : '';
        $fix_others = $others ? 'Supprimez ce(s) webhook(s) en double dans Développeurs › Webhooks (une redirection compte comme un échec).' : '';
        if ($mine) {
            $have = $mine['enabled_events'] ?? [];
            sort($have); $want = $events; sort($want);
            if ($have !== $want || ($mine['status'] ?? 'enabled') !== 'enabled') {
                $params = ['disabled' => 'false'];
                foreach ($events as $i => $ev) $params['enabled_events[' . $i . ']'] = $ev;
                $u = ak_stripe_api_call($pdo, 'POST', '/webhook_endpoints/' . rawurlencode($mine['id']), $params);
                if (empty($u['ok'])) return ['state' => 'ko', 'detail' => 'Webhook non mis à jour : ' . ($u['error'] ?? '?') . '.', 'fix' => 'Réessayez.'];
            }
            if (!$connect) ak_stripe_config_set($pdo, 'stripe_webhook_secret', $stored_secret);
            foreach ($same_url as $dup) ak_stripe_api_call($pdo, 'DELETE', '/webhook_endpoints/' . rawurlencode($dup['id']));
            return ['state' => $others ? 'warn' : 'ok', 'detail' => $url . ' (' . $mine['id'] . ', ' . count($events) . ' événements, secret ' . ak_stripe_mask($stored_secret) . ').' . $warn, 'fix' => $fix_others];
        }
        // Webhook vers la même adresse dont Assokit n'a pas le secret (créé à la main, ou base remise à zéro) :
        // inutilisable, remplacé (sinon chaque événement serait envoyé deux fois, l'un des deux refusé)
        $replaced = 0;
        foreach ($same_url as $dup) {
            $d = ak_stripe_api_call($pdo, 'DELETE', '/webhook_endpoints/' . rawurlencode($dup['id']));
            if (!empty($d['ok'])) $replaced++;
        }
        $params = ['url' => $url, 'api_version' => '2024-06-20', 'metadata[ak]' => 'assokit',
                   'description' => $connect ? 'Assokit — paiements reçus par les associations (Stripe Connect)' : 'Assokit — abonnements des associations'];
        if ($connect) $params['connect'] = 'true';
        foreach ($events as $i => $ev) $params['enabled_events[' . $i . ']'] = $ev;
        $c = ak_stripe_api_call($pdo, 'POST', '/webhook_endpoints', $params);
        $secret = (string)($c['data']['secret'] ?? '');
        if (empty($c['ok']) || $secret === '') {
            return ['state' => 'ko', 'detail' => 'Webhook non créé : ' . ($c['error'] ?? 'réponse sans secret') . '.', 'fix' => 'Vérifiez que ' . $url . ' est joignable depuis Internet, puis recommencez.'];
        }
        $ok = ($connect || ak_stripe_config_set($pdo, 'stripe_webhook_secret', $secret))
            && ak_stripe_config_set($pdo, $prefix . '_secret_' . $mode, $secret)
            && ak_stripe_config_set($pdo, $prefix . '_endpoint_id_' . $mode, (string)$c['data']['id']);
        if (!$ok) return ['state' => 'ko', 'detail' => 'Webhook créé (' . $c['data']['id'] . ') mais son secret n’a pas pu être enregistré.', 'fix' => 'Vérifiez la base de données (migration), puis recommencez : il sera recréé.'];
        return ['state' => $others ? 'warn' : 'ok',
                'detail' => $url . ' créé (' . $c['data']['id'] . ', ' . count($events) . ' événements, secret ' . ak_stripe_mask($secret) . ' enregistré).'
                    . ($replaced ? ' Ancien webhook vers la même adresse remplacé (son secret n’était pas connu d’Assokit).' : '') . $warn,
                'fix' => $fix_others];
    }
}

if (!function_exists('ak_stripe_setup_connect')) {
    /**
     * Étape « Paiements des associations (Stripe Connect) » : migration, Connect activé sur le compte de la
     * plateforme (sonde GET /v1/accounts), webhook Connect. ok / warn / info seulement, jamais ko.
     * @return array<int, array{label: string, state: string, detail: string, fix: string}>
     */
    function ak_stripe_setup_connect(PDO $pdo, string $base, string $mode): array {
        $label = 'Paiements des associations (Stripe Connect)';
        $miss = ak_connect_schema_missing($pdo);
        if ($miss) {
            return [['label' => $label, 'state' => 'warn', 'detail' => 'Base de données à compléter : il manque ' . implode(', ', array_slice($miss, 0, 5)) . (count($miss) > 5 ? '…' : '') . '.',
                     'fix' => 'Sur le serveur : /usr/local/bin/php migrations/run.php 2026-10-30-paiements-en-ligne-associations.sql, puis recommencez. Les abonnements fonctionnent sans.']];
        }
        $p = ak_stripe_api_call($pdo, 'GET', '/accounts', ['limit' => 1]);
        if (empty($p['ok'])) {
            $err = (string)($p['error'] ?? '?');
            $why = stripos($err, 'connect') !== false || (int)($p['http_code'] ?? 0) === 400
                ? 'Stripe Connect n’est pas encore activé sur le compte Stripe d’Assokit.'
                : ((int)($p['http_code'] ?? 0) === 403 ? 'La clé API n’a pas le droit de gérer les comptes connectés.' : 'Stripe ne répond pas (' . $err . ').');
            return [['label' => $label, 'state' => 'warn', 'detail' => $why . ' Les associations ne peuvent pas encore relier leur compte.',
                     'fix' => 'Une seule fois, dans le tableau de bord Stripe (mode ' . ($mode === 'live' ? 'réel' : 'test') . ') : Connect › Commencer › « Plateforme », comptes « Standard », profil de la plateforme (logiciel de gestion pour associations), puis recommencez. Clé restreinte (rk_…) : ajoutez les droits « Comptes connectés » et « Sessions Checkout ». Voir docs/stripe-mise-en-service.md, section Connect.']];
        }
        $wh = ak_stripe_setup_webhook($pdo, $base . '/stripe-connect-webhook', $mode, true);
        $state = $wh['state'] === 'ko' ? 'warn' : $wh['state'];
        $on = (int)ak_stripe_config_get($pdo, 'connect_enabled', 0) === 1;
        return [
            ['label' => $label, 'state' => $state, 'detail' => 'Connect activé sur le compte Stripe. Webhook des comptes connectés : ' . $wh['detail'], 'fix' => $wh['fix']],
            ['label' => 'Ouverture aux associations', 'state' => $on ? 'ok' : 'info',
             'detail' => $on ? 'Ouverts : chaque association peut relier son compte Stripe depuis « Paiements en ligne ».'
                             : 'Fermés pour l’instant : bloc 4 ci-dessous, « Ouvrir les paiements en ligne aux associations ».', 'fix' => ''],
        ];
    }
}

if (!function_exists('ak_stripe_setup_portal')) {
    /**
     * Configuration du portail client Stripe : changer de carte, voir ses factures, résilier en fin de
     * période ; rien d'autre (ni changement de formule, ni modification des coordonnées). Son
     * identifiant (bpc_…) est gardé par mode et passé à chaque ouverture du portail.
     * @return array{state: string, detail: string, fix: string}
     */
    function ak_stripe_setup_portal(PDO $pdo, string $base, string $mode, bool $nocancel = false): array {
        $params = [
            'business_profile[headline]' => 'Assokit — gérer mon abonnement',
            'business_profile[privacy_policy_url]' => $base . '/confidentialite',
            'business_profile[terms_of_service_url]' => $base . '/cgu',
            'default_return_url' => $base . '/mon-asso-plan',
            'features[payment_method_update][enabled]' => 'true',
            'features[invoice_history][enabled]' => 'true',
            'features[subscription_cancel][enabled]' => 'true',
            'features[subscription_cancel][mode]' => 'at_period_end',
            // Motif de résiliation non demandé : on n'envoie pas cancellation_reason (désactivé par défaut).
            // L'API refuse désormais cancellation_reason sans liste d'options, même avec enabled=false.
            'features[customer_update][enabled]' => 'false',
            'features[subscription_update][enabled]' => 'false',
            'metadata[ak]' => 'assokit',
        ];
        // 2e configuration (option Site internet sous engagement de 12 mois) : changer de carte et voir ses
        // factures seulement ; la formule se résilie depuis Assokit (mon-asso-annuler-abonnement), le site depuis
        // la page de l'option (date d'effet = fin de l'engagement)
        if ($nocancel) {
            $params['features[subscription_cancel][enabled]'] = 'false';
            unset($params['features[subscription_cancel][mode]']);
            $params['metadata[ak_variant]'] = 'nocancel';
            $key = 'billing_portal_configuration_nocancel_id_' . $mode;
            $id = (string)ak_stripe_config_get($pdo, $key, '');
            if ($id !== '') {
                $g = ak_stripe_api_call($pdo, 'GET', '/billing_portal/configurations/' . rawurlencode($id));
                if (!empty($g['ok']) && !empty($g['data']['active'])) {
                    $u = ak_stripe_api_call($pdo, 'POST', '/billing_portal/configurations/' . rawurlencode($id), $params);
                    if (!empty($u['ok'])) return ['state' => 'ok', 'detail' => 'Changer de carte et voir ses factures, sans résiliation (' . $id . ').', 'fix' => ''];
                    return ['state' => 'ko', 'detail' => 'Portail sans résiliation non mis à jour : ' . ($u['error'] ?? '?') . '.', 'fix' => 'Réessayez.'];
                }
            }
            $c = ak_stripe_api_call($pdo, 'POST', '/billing_portal/configurations', $params);
            if (empty($c['ok']) || empty($c['data']['id'])) {
                return ['state' => 'ko', 'detail' => 'Portail sans résiliation non configuré : ' . ($c['error'] ?? '?') . '. Le portail habituel est ouvert à la place ; une résiliation du site pendant l’engagement y est reportée automatiquement à la fin de l’engagement.', 'fix' => 'Réessayez plus tard.'];
            }
            ak_stripe_config_set($pdo, $key, (string)$c['data']['id']);
            return ['state' => 'ok', 'detail' => 'Changer de carte et voir ses factures, sans résiliation (' . $c['data']['id'] . ', créé).', 'fix' => ''];
        }
        $key = 'billing_portal_configuration_id_' . $mode;
        $id = (string)ak_stripe_config_get($pdo, $key, '');
        if ($id !== '') {
            $g = ak_stripe_api_call($pdo, 'GET', '/billing_portal/configurations/' . rawurlencode($id));
            if (!empty($g['ok']) && !empty($g['data']['active'])) {
                $u = ak_stripe_api_call($pdo, 'POST', '/billing_portal/configurations/' . rawurlencode($id), $params);
                if (!empty($u['ok'])) return ['state' => 'ok', 'detail' => 'Changer de carte, voir ses factures, résilier en fin de période (' . $id . ').', 'fix' => ''];
                return ['state' => 'ko', 'detail' => 'Portail non mis à jour : ' . ($u['error'] ?? '?') . '.', 'fix' => 'Réessayez.'];
            }
        }
        $c = ak_stripe_api_call($pdo, 'POST', '/billing_portal/configurations', $params);
        if (empty($c['ok']) || empty($c['data']['id'])) {
            return ['state' => 'ko', 'detail' => 'Portail non configuré : ' . ($c['error'] ?? '?') . '.', 'fix' => 'Réessayez ; sinon, enregistrez une fois la page Paramètres › Facturation › Portail client du tableau de bord Stripe.'];
        }
        ak_stripe_config_set($pdo, $key, (string)$c['data']['id']);
        return ['state' => 'ok', 'detail' => 'Changer de carte, voir ses factures, résilier en fin de période (' . $c['data']['id'] . ', créé).', 'fix' => ''];
    }
}

if (!function_exists('ak_stripe_setup_domain')) {
    /**
     * Domaine du site enregistré pour Apple Pay et Google Pay (/v1/payment_method_domains) : sans lui,
     * ces deux moyens n'apparaissent pas sur la page de paiement.
     * @return array{state: string, detail: string, fix: string}
     */
    function ak_stripe_setup_domain(PDO $pdo, string $base): array {
        $host = strtolower((string)parse_url($base, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
            return ['state' => 'warn', 'detail' => 'Adresse locale (' . ($host ?: '?') . ') : rien à enregistrer.', 'fix' => 'Sur le serveur assokit.fr, ce domaine est enregistré automatiquement.'];
        }
        $l = ak_stripe_api_call($pdo, 'GET', '/payment_method_domains', ['domain_name' => $host, 'limit' => 10]);
        if (empty($l['ok'])) return ['state' => 'warn', 'detail' => 'Domaines illisibles : ' . ($l['error'] ?? '?') . '.', 'fix' => 'La carte reste proposée ; réessayez plus tard pour Apple Pay / Google Pay.'];
        $d = null;
        foreach (($l['data']['data'] ?? []) as $x) if (strtolower((string)($x['domain_name'] ?? '')) === $host) { $d = $x; break; }
        if (!$d) {
            $c = ak_stripe_api_call($pdo, 'POST', '/payment_method_domains', ['domain_name' => $host, 'enabled' => 'true']);
            if (empty($c['ok'])) return ['state' => 'warn', 'detail' => 'Domaine ' . $host . ' non enregistré : ' . ($c['error'] ?? '?') . '.', 'fix' => 'Paramètres › Moyens de paiement › Domaines des moyens de paiement › Ajouter ' . $host . '.'];
            $d = $c['data'];
        } else {
            if (empty($d['enabled'])) ak_stripe_api_call($pdo, 'POST', '/payment_method_domains/' . rawurlencode($d['id']), ['enabled' => 'true']);
            if (($d['apple_pay']['status'] ?? '') !== 'active' || ($d['google_pay']['status'] ?? '') !== 'active') {
                $v = ak_stripe_api_call($pdo, 'POST', '/payment_method_domains/' . rawurlencode($d['id']) . '/validate');
                if (!empty($v['ok'])) $d = $v['data'];
            }
        }
        $ap = (string)($d['apple_pay']['status'] ?? '?');
        $gp = (string)($d['google_pay']['status'] ?? '?');
        if ($ap === 'active' && $gp === 'active') return ['state' => 'ok', 'detail' => $host . ' : Apple Pay et Google Pay actifs.', 'fix' => ''];
        $why = (string)($d['apple_pay']['status_details']['error_message'] ?? ($d['google_pay']['status_details']['error_message'] ?? ''));
        return ['state' => 'warn', 'detail' => $host . ' : Apple Pay ' . ($ap === 'active' ? 'actif' : 'inactif') . ', Google Pay ' . ($gp === 'active' ? 'actif' : 'inactif') . ($why !== '' ? ' (' . $why . ')' : '') . '.',
                'fix' => 'La carte reste proposée. Voir Paramètres › Moyens de paiement › Domaines des moyens de paiement ; si Stripe demande un fichier de vérification Apple, déposez-le dans ~/public_html/.well-known/ (voir le guide).'];
    }
}
