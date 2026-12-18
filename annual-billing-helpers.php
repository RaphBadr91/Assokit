<?php
/**
 * annual-billing-helpers.php — formule ANNUELLE : 12 mois payés 10 (« 2 mois offerts »)
 * --------------------------------------------------------------
 * Décision du fondateur (18/12/2026) : Essentiel, Pro et Équipe peuvent se payer à l'année, au prix de
 * 10 mois de la formule (prix mensuel HT lu en base, asso_plans.price_cents, × AK_ANNUAL_PAID_MONTHS).
 * Aucune remise ni code promo : l'annuel est un second prix Stripe de la même formule.
 * Ni offre fondateur, ni Sur-mesure, ni essai : jamais d'annuel (ak_annual_plan_eligible).
 *
 * Prix Stripe : un prix récurrent ANNUEL (recurring[interval]=year) par formule, sur le même produit que le
 * prix mensuel (ak_formule_<slug>), lookup_key ak_formule_<slug>_annuel, HT (tax_behavior=exclusive), créé par
 * « Configurer Stripe automatiquement » (stripe-setup-helpers.php) ou « php cli-formule-annuelle.php
 * --preparer-prix », gardé dans asso_plans.stripe_price_id_yearly (migrations/2026-12-18-formule-annuelle.sql).
 * Prix mensuel changé dans Pilotage : le prix annuel suit au prochain « Configurer Stripe automatiquement »
 * (même règle que le mensuel : l'ancien prix est archivé, les abonnés déjà en place gardent leur montant) ;
 * d'ici là, ak_stripe_price_problem_yearly refuse toute souscription à un autre montant que celui affiché.
 *
 * Ouverture de la vente : FERMÉE par défaut. ak_annual_enabled() est vrai seulement si la migration est passée
 * ET si le fondateur l'a ouverte (asso_stripe_config « annual_billing_live » = 1, posé par
 * « php cli-formule-annuelle.php --activer », ou constante AK_ANNUAL_LIVE dans config.php, qui l'emporte).
 * Fermée, rien ne change nulle part : pages, e-mails et paiement restent exactement mensuels.
 * Un abonnement annuel déjà souscrit reste géré (affichage, changement de formule, rappel d'échéance) même
 * si la vente est refermée ensuite.
 *
 * Application mobile : aucune de ces fonctions n'est appelée par une page de l'app ; toutes les pages qui
 * affichent l'annuel (Tarifs, Mon abonnement, paiement, changement de formule) sont déjà bloquées dans l'app
 * (ak_block_billing_page), et la création d'abonnement refuse toute requête de l'app (ak_billing_hidden).
 * --------------------------------------------------------------
 */

if (!defined('AK_ANNUAL_PAID_MONTHS')) define('AK_ANNUAL_PAID_MONTHS', 10);   // 12 mois payés 10
if (!defined('AK_ANNUAL_FREE_MONTHS')) define('AK_ANNUAL_FREE_MONTHS', 2);    // « 2 mois offerts »
// Rappel d'échéance de l'abonnement annuel (reconduction tacite, art. L215-1 et L215-3 du Code de la
// consommation : au plus tôt 3 mois, au plus tard 1 mois avant le terme) : envoyé dans cette fenêtre.
if (!defined('AK_ANNUAL_NOTICE_FROM_DAYS')) define('AK_ANNUAL_NOTICE_FROM_DAYS', 60);
if (!defined('AK_ANNUAL_NOTICE_UNTIL_DAYS')) define('AK_ANNUAL_NOTICE_UNTIL_DAYS', 32);

if (!function_exists('ak_annual_load_deps')) {
    /** Fichiers Stripe et prix (chargés seulement s'ils ne le sont pas déjà). */
    function ak_annual_load_deps(): void {
        foreach (['stripe-config-helpers.php', 'stripe-helpers.php', 'includes-pricing.php'] as $f) {
            if (is_file(__DIR__ . '/' . $f)) require_once __DIR__ . '/' . $f;
        }
    }
}
ak_annual_load_deps();

if (!function_exists('ak_annual_cols')) {
    /** Colonnes d'une table (ak_db_columns si chargé, sinon SHOW COLUMNS), [] si la table manque. */
    function ak_annual_cols(PDO $pdo, string $table): array {
        if (function_exists('ak_db_columns')) return ak_db_columns($pdo, $table);
        static $c = [];
        if (isset($c[$table])) return $c[$table];
        try {
            $out = [];
            foreach ($pdo->query("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "`")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['Field']] = $r;
            return $c[$table] = $out;
        } catch (Throwable $e) {
            return $c[$table] = [];
        }
    }
}

if (!function_exists('ak_annual_schema_ready')) {
    /** Migration 2026-12-18-formule-annuelle.sql passée (prix annuel des formules). */
    function ak_annual_schema_ready(PDO $pdo): bool {
        return isset(ak_annual_cols($pdo, 'asso_plans')['stripe_price_id_yearly']);
    }
}

if (!function_exists('ak_annual_enabled')) {
    /**
     * La formule annuelle est-elle proposée aux NOUVELLES souscriptions ? Migration passée et vente ouverte par le
     * fondateur (AK_ANNUAL_LIVE dans config.php, sinon asso_stripe_config « annual_billing_live » = 1).
     */
    function ak_annual_enabled(?PDO $pdo): bool {
        if (!$pdo) return false;
        static $memo = [];
        $k = spl_object_id($pdo);
        if (array_key_exists($k, $memo)) return $memo[$k];
        if (!ak_annual_schema_ready($pdo)) return $memo[$k] = false;
        if (defined('AK_ANNUAL_LIVE')) return $memo[$k] = (bool)AK_ANNUAL_LIVE;
        $v = function_exists('ak_stripe_config_get') ? (string)ak_stripe_config_get($pdo, 'annual_billing_live', '0') : '0';
        return $memo[$k] = ($v === '1');
    }
}

if (!function_exists('ak_annual_plan_eligible')) {
    /**
     * Formule payable à l'année : une formule vendue en ligne (Essentiel, Pro, Équipe : ak_pc_plan_is_sellable),
     * jamais l'offre fondateur, l'essai, Démarrage ni le Sur-mesure.
     */
    function ak_annual_plan_eligible(?array $plan): bool {
        if (!$plan) return false;
        $slug = (string)($plan['slug'] ?? '');
        if (in_array($slug, ['fondateur', 'pro-essai', 'demarrage', 'sur-mesure'], true) || strncmp($slug, 'sur-mesure-', 11) === 0) return false;
        if (!empty($plan['is_custom_quote']) || !empty($plan['is_trial']) || (int)($plan['price_cents'] ?? 0) <= 0) return false;
        if (function_exists('ak_pc_plan_is_sellable')) return ak_pc_plan_is_sellable($plan);
        return !empty($plan['is_visible']);
    }
}

if (!function_exists('ak_annual_amount_cents')) {
    /** Prix annuel HT (centimes) d'une formule dont le prix mensuel HT est $monthly_cents : 10 mois. */
    function ak_annual_amount_cents(int $monthly_cents): int {
        return max(0, $monthly_cents) * AK_ANNUAL_PAID_MONTHS;
    }
}

if (!function_exists('ak_annual_eur')) {
    /** 14990 → « 149,90 € » (espaces insécables), sans dépendre d'includes-pricing.php. */
    function ak_annual_eur(int $cents): string {
        return number_format($cents / 100, 2, ',', "\u{00A0}") . "\u{00A0}€";
    }
}

if (!function_exists('ak_annual_price')) {
    /**
     * Prix annuel d'une formule à partir de son prix MENSUEL HT et du taux de TVA (null : inconnu, 0 : non
     * applicable). Clés : ht_cents, vat_cents, ttc_cents, has_vat, ht (« 149,90 € »), ttc, per_year
     * (« 149,90 € HT/an »), label (« 149,90 € HT/an (179,88 € TTC) » si TVA), offer (« 2 mois offerts »),
     * saving_cents / saving (« 29,98 € HT » : les 2 mois offerts, HT).
     */
    function ak_annual_price(int $monthly_cents, ?float $vat_rate): array {
        $ht = ak_annual_amount_cents($monthly_cents);
        $rate = $vat_rate === null ? 0.0 : max(0.0, (float)$vat_rate);
        $vat = (int)round($ht * $rate / 100);
        $per_year = ak_annual_eur($ht) . "\u{00A0}HT/an";
        $saving = max(0, $monthly_cents) * AK_ANNUAL_FREE_MONTHS;
        return [
            'ht_cents' => $ht, 'vat_cents' => $vat, 'ttc_cents' => $ht + $vat, 'has_vat' => $rate > 0,
            'ht' => ak_annual_eur($ht), 'ttc' => ak_annual_eur($ht + $vat),
            'per_year' => $per_year,
            'label' => $per_year . ($rate > 0 ? ' (' . ak_annual_eur($ht + $vat) . "\u{00A0}TTC)" : ''),
            'offer' => AK_ANNUAL_FREE_MONTHS . "\u{00A0}mois offerts",
            'saving_cents' => $saving, 'saving' => ak_annual_eur($saving) . "\u{00A0}HT",
        ];
    }
}

if (!function_exists('ak_annual_price_label')) {
    /** « 149,90 € HT/an », « 149,90 € HT/an (179,88 € TTC) » si une TVA s'applique. */
    function ak_annual_price_label(int $monthly_cents, ?float $vat_rate): string {
        return ak_annual_price($monthly_cents, $vat_rate)['label'];
    }
}

if (!function_exists('ak_annual_words')) {
    /**
     * Mots qui changent avec la périodicité, pour les textes et les e-mails :
     * each (« chaque mois » / « chaque année »), period (« du mois payé » / « de l’année payée »),
     * per (« /mois » / « /an »), first (« le premier mois » / « la première année »),
     * label (« Mensuel » / « Annuel »), adj (« mensuel » / « annuel »).
     */
    function ak_annual_words(string $cycle): array {
        if ($cycle === 'yearly') {
            return ['each' => 'chaque année', 'period' => 'de l’année payée', 'per' => '/an', 'first' => 'la première année',
                    'label' => 'Annuel', 'adj' => 'annuel', 'total' => 'Total annuel'];
        }
        return ['each' => 'chaque mois', 'period' => 'du mois payé', 'per' => '/mois', 'first' => 'le premier mois',
                'label' => 'Mensuel', 'adj' => 'mensuel', 'total' => 'Total mensuel'];
    }
}

if (!function_exists('ak_annual_cycle_param')) {
    /** Périodicité demandée (?cycle= ou corps JSON) : 'yearly' seulement si la valeur est exactement « yearly ». */
    function ak_annual_cycle_param($v): string {
        return (is_string($v) && $v === 'yearly') ? 'yearly' : 'monthly';
    }
}

// ============================================================
// Prix Stripe annuels
// ============================================================

if (!function_exists('ak_annual_price_matches')) {
    /** Prix Stripe actif, en euros, ANNUEL (1 an), HT, au montant voulu, du bon produit. */
    function ak_annual_price_matches(?array $p, string $product, int $amount): bool {
        if (!$p) return false;
        $prod = is_array($p['product'] ?? null) ? (string)($p['product']['id'] ?? '') : (string)($p['product'] ?? '');
        return !empty($p['active']) && (int)($p['unit_amount'] ?? -1) === $amount
            && strtolower((string)($p['currency'] ?? '')) === 'eur'
            && ($p['type'] ?? 'recurring') === 'recurring'
            && ($p['recurring']['interval'] ?? '') === 'year' && (int)($p['recurring']['interval_count'] ?? 1) === 1
            && ($p['tax_behavior'] ?? '') === 'exclusive'
            && $prod === $product;
    }
}

if (!function_exists('ak_stripe_price_problem_yearly')) {
    /**
     * Variante annuelle d'ak_stripe_price_problem : le prix Stripe $price_id est-il actif, en euros, ANNUEL,
     * hors taxes, de $amount_cents HT ? Message du problème, ou null si tout va bien.
     */
    function ak_stripe_price_problem_yearly(PDO $pdo, string $price_id, int $amount_cents): ?string {
        if (!preg_match('/^price_[A-Za-z0-9_]+$/', $price_id)) return 'Identifiant de prix invalide.';
        $r = ak_stripe_api_call($pdo, 'GET', '/prices/' . rawurlencode($price_id));
        if (empty($r['ok'])) return 'Stripe ne trouve pas ce prix avec les clés en place (' . ($r['error'] ?? '?') . ') : vérifiez le mode test / réel.';
        $p = $r['data'];
        if (empty($p['active'])) return 'Ce prix est archivé dans Stripe.';
        if (strtolower((string)($p['currency'] ?? '')) !== 'eur') return 'Ce prix n’est pas en euros.';
        if (($p['recurring']['interval'] ?? '') !== 'year' || (int)($p['recurring']['interval_count'] ?? 1) !== 1) return 'Ce prix n’est pas annuel.';
        if ((int)($p['unit_amount'] ?? -1) !== $amount_cents) {
            return 'Montant différent : ' . ak_annual_eur((int)($p['unit_amount'] ?? 0)) . ' chez Stripe, ' . ak_annual_eur($amount_cents) . ' HT dans Assokit.';
        }
        if (($p['tax_behavior'] ?? '') === 'inclusive') return 'Ce prix est TTC (« taxes incluses ») : il doit être hors taxes.';
        return null;
    }
}

if (!function_exists('ak_annual_setup_price')) {
    /**
     * Prix ANNUEL HT d'un produit (même règle qu'ak_stripe_setup_price pour le mensuel) : retrouvé par sa
     * lookup_key, sinon le prix enregistré dans Assokit s'il convient, sinon créé ; montant changé : un nouveau
     * prix reprend la lookup_key, l'ancien est archivé (les abonnés en place gardent leur montant).
     * @return array{ok: bool, id: ?string, created: bool, archived: string[], error: ?string}
     */
    function ak_annual_setup_price(PDO $pdo, string $product, string $lookup_key, int $amount, string $nickname, ?string $current_id): array {
        $out = ['ok' => false, 'id' => null, 'created' => false, 'archived' => [], 'error' => null];
        $old = [];
        $l = ak_stripe_api_call($pdo, 'GET', '/prices', ['lookup_keys' => [$lookup_key], 'limit' => 10]);
        if (empty($l['ok'])) { $out['error'] = (string)($l['error'] ?? '?'); return $out; }
        foreach (($l['data']['data'] ?? []) as $p) {
            if (ak_annual_price_matches($p, $product, $amount)) {
                return ['ok' => true, 'id' => (string)$p['id'], 'created' => false, 'archived' => [], 'error' => null];
            }
            if (!empty($p['active'])) $old[] = (string)$p['id'];
        }
        if ($current_id && preg_match('/^price_[A-Za-z0-9_]+$/', $current_id)) {
            $g = ak_stripe_api_call($pdo, 'GET', '/prices/' . rawurlencode($current_id));
            if (!empty($g['ok']) && ak_annual_price_matches($g['data'], $product, $amount)) {
                ak_stripe_api_call($pdo, 'POST', '/prices/' . rawurlencode($current_id), ['lookup_key' => $lookup_key, 'transfer_lookup_key' => 'true']);
                return ['ok' => true, 'id' => $current_id, 'created' => false, 'archived' => [], 'error' => null];
            }
        }
        $mode = function_exists('ak_stripe_get_mode') ? ak_stripe_get_mode($pdo) : 'test';
        $c = ak_stripe_api_call($pdo, 'POST', '/prices', [
            'product' => $product, 'unit_amount' => (string)$amount, 'currency' => 'eur',
            'recurring[interval]' => 'year', 'recurring[interval_count]' => '1',
            'tax_behavior' => 'exclusive', 'lookup_key' => $lookup_key, 'transfer_lookup_key' => 'true',
            'nickname' => $nickname, 'metadata[ak]' => 'assokit', 'metadata[ak_cycle]' => 'yearly',
        ], 'ak-setup-price-' . $mode . '-' . $lookup_key . '-' . $amount . '-' . ($old[0] ?? 'aucun'));
        if (empty($c['ok']) || empty($c['data']['id'])) { $out['error'] = (string)($c['error'] ?? 'réponse sans identifiant'); return $out; }
        $new = (string)$c['data']['id'];
        foreach (array_unique($old) as $oid) {
            if ($oid === $new) continue;
            $a = ak_stripe_api_call($pdo, 'POST', '/prices/' . rawurlencode($oid), ['active' => 'false']);
            if (!empty($a['ok'])) $out['archived'][] = $oid;
        }
        return ['ok' => true, 'id' => $new, 'created' => true, 'archived' => $out['archived'], 'error' => null];
    }
}

if (!function_exists('ak_annual_setup_prices')) {
    /**
     * Prix annuels des formules vendues (Essentiel, Pro, Équipe) : 10 × le prix mensuel HT lu en base, sur le
     * produit de la formule (créé par l'étape « Formules » de « Configurer Stripe automatiquement »). Toute autre
     * ligne (offre fondateur, essai, Sur-mesure, formule retirée) perd son prix annuel : jamais d'annuel pour elle.
     * Jamais bloquant pour le mensuel.
     * $explicit = true : demande du Fondateur (cli-formule-annuelle.php --preparer-prix). Sinon (« Configurer Stripe
     * automatiquement ») : rien n'est créé chez Stripe tant que l'annuel n'a jamais été préparé ni ouvert (aucun prix
     * annuel enregistré, vente fermée) ; ensuite, les prix annuels suivent la grille comme les prix mensuels.
     * @return array<int, array{label: string, state: string, detail: string, fix: string}>
     */
    function ak_annual_setup_prices(PDO $pdo, bool $explicit = false): array {
        $steps = [];
        if (!ak_annual_schema_ready($pdo)) {
            return [['label' => 'Formule annuelle', 'state' => 'info',
                     'detail' => 'Base pas encore prête pour l’annuel : aucun prix annuel créé (le mensuel n’est pas concerné).',
                     'fix' => 'Sur le serveur : /usr/local/bin/php migrations/run.php 2026-12-18-formule-annuelle.sql, puis relancez.']];
        }
        if (!$explicit && !ak_annual_enabled($pdo) && !ak_annual_yearly_price_ids($pdo)) {
            return [['label' => 'Formule annuelle (2 mois offerts)', 'state' => 'info',
                     'detail' => 'Vente à l’année pas encore préparée : aucun prix annuel créé chez Stripe (le paiement au mois n’est pas concerné).',
                     'fix' => 'Le moment venu : /usr/local/bin/php cli-formule-annuelle.php --preparer-prix, puis --activer (docs/formule-annuelle.md).']];
        }
        if (!function_exists('ak_stripe_paid_plans') && is_file(__DIR__ . '/stripe-setup-helpers.php')) require_once __DIR__ . '/stripe-setup-helpers.php';
        if (!function_exists('ak_stripe_plan_product_id') && is_file(__DIR__ . '/stripe-sync-helpers.php')) require_once __DIR__ . '/stripe-sync-helpers.php';
        $plans = function_exists('ak_stripe_paid_plans') ? ak_stripe_paid_plans($pdo) : [];
        $done = [];
        $lines = [];
        $ko = false;
        foreach ($plans as $p) {
            if (!ak_annual_plan_eligible($p)) continue;
            $slug = (string)$p['slug'];
            $label = function_exists('ak_plan_label') ? ak_plan_label($slug, $p['name'] ?? null) : (string)($p['name'] ?? $slug);
            $prod = ak_stripe_plan_product_id($slug);
            $amount = ak_annual_amount_cents((int)$p['price_cents']);
            // Le produit existe (créé par l'étape « Formules ») : sinon rien n'est créé pour cette formule
            $g = ak_stripe_api_call($pdo, 'GET', '/products/' . rawurlencode($prod));
            if (empty($g['ok'])) { $ko = true; $lines[] = $label . ' : produit Stripe introuvable'; continue; }
            $r = ak_annual_setup_price($pdo, $prod, $prod . '_annuel', $amount, $label . ' — ' . ak_annual_eur($amount) . ' HT / an (12 mois payés ' . AK_ANNUAL_PAID_MONTHS . ')', $p['stripe_price_id_yearly'] ?? null);
            if (!$r['ok']) { $ko = true; $lines[] = $label . ' : ' . $r['error']; continue; }
            $pdo->prepare("UPDATE asso_plans SET stripe_price_id_yearly = ? WHERE id = ?")->execute([$r['id'], (int)$p['id']]);
            $done[] = (int)$p['id'];
            $lines[] = $label . ' ' . ak_annual_eur($amount) . ' HT/an (' . $r['id'] . ($r['created'] ? ', créé' : ', déjà en place') . ')'
                . ($r['archived'] ? ', ancien prix ' . implode(', ', $r['archived']) . ' archivé' : '');
        }
        // Aucune autre ligne n'a de prix annuel (offre fondateur, Sur-mesure, essai, formule retirée)
        try {
            foreach ($pdo->query("SELECT id FROM asso_plans WHERE COALESCE(stripe_price_id_yearly, '') <> ''")->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                if (!in_array((int)$pid, $done, true) && !$ko) $pdo->prepare("UPDATE asso_plans SET stripe_price_id_yearly = NULL WHERE id = ?")->execute([(int)$pid]);
            }
        } catch (Throwable $e) {}
        $live = ak_annual_enabled($pdo);
        $steps[] = [
            'label' => 'Formule annuelle (2 mois offerts)',
            'state' => $ko ? 'warn' : ($done ? 'ok' : 'info'),
            'detail' => ($lines ? implode(' ; ', $lines) . '. ' : 'Aucune formule à préparer. ')
                . ($live ? 'Vente à l’année OUVERTE.' : 'Vente à l’année encore fermée : rien n’est proposé aux associations.'),
            'fix' => $ko ? 'Relancez la configuration ; le paiement au mois n’est pas concerné.'
                : ($live ? '' : 'Pour l’ouvrir, une fois les conditions générales à jour : /usr/local/bin/php cli-formule-annuelle.php --activer'),
        ];
        return $steps;
    }
}

// ============================================================
// Périodicité d'un abonnement
// ============================================================

if (!function_exists('ak_annual_yearly_price_ids')) {
    /** Prix annuels enregistrés : [price_id => plan_id] (vide sans migration). */
    function ak_annual_yearly_price_ids(PDO $pdo): array {
        static $memo = [];
        $k = spl_object_id($pdo);
        if (isset($memo[$k])) return $memo[$k];
        if (!ak_annual_schema_ready($pdo)) return $memo[$k] = [];
        try {
            $out = [];
            foreach ($pdo->query("SELECT id, stripe_price_id_yearly FROM asso_plans WHERE COALESCE(stripe_price_id_yearly, '') <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string)$r['stripe_price_id_yearly']] = (int)$r['id'];
            }
            return $memo[$k] = $out;
        } catch (Throwable $e) {
            return $memo[$k] = [];
        }
    }
}

if (!function_exists('ak_annual_maybe_yearly')) {
    /**
     * Un abonnement annuel peut-il exister ? (un prix annuel a été préparé, ou une ligne est déjà notée
     * « yearly »). Faux : aucune relecture chez Stripe n'est faite pour l'annuel (rien ne change pour le mensuel).
     */
    function ak_annual_maybe_yearly(PDO $pdo): bool {
        if (ak_annual_yearly_price_ids($pdo)) return true;
        if (!isset(ak_annual_cols($pdo, 'asso_subscriptions')['billing_cycle'])) return false;
        try {
            return (bool)$pdo->query("SELECT 1 FROM asso_subscriptions WHERE billing_cycle = 'yearly' LIMIT 1")->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ak_annual_sub_cycle')) {
    /** Périodicité d'un abonnement Stripe (objet) : 'yearly' si le prix de la formule est annuel, sinon 'monthly'. */
    function ak_annual_sub_cycle(?PDO $pdo, array $sub): string {
        foreach (($sub['items']['data'] ?? []) as $it) {
            $price = $it['price'] ?? ($it['plan'] ?? null);
            if (is_array($price)) {
                $iv = (string)($price['recurring']['interval'] ?? ($price['interval'] ?? ''));
                if ($iv === 'year') return 'yearly';
                if ($pdo && isset(ak_annual_yearly_price_ids($pdo)[(string)($price['id'] ?? '')])) return 'yearly';
            } elseif (is_string($price) && $pdo && isset(ak_annual_yearly_price_ids($pdo)[$price])) {
                return 'yearly';
            }
        }
        return 'monthly';
    }
}

if (!function_exists('ak_annual_stripe_sub_cycle')) {
    /** Périodicité de l'abonnement Stripe $sub_id (relu chez Stripe une fois par requête, seulement si un annuel peut exister). */
    function ak_annual_stripe_sub_cycle(PDO $pdo, string $sub_id): string {
        static $memo = [];
        if ($sub_id === '' || !ak_annual_maybe_yearly($pdo)) return 'monthly';
        if (isset($memo[$sub_id])) return $memo[$sub_id];
        if (!function_exists('ak_stripe_api_call') || !preg_match('/^sub_[A-Za-z0-9_]+$/', $sub_id)) return 'monthly';
        $r = ak_stripe_api_call($pdo, 'GET', '/subscriptions/' . rawurlencode($sub_id));
        if (empty($r['ok']) || !is_array($r['data'] ?? null)) return 'monthly';   // pas mémorisé : relu plus tard
        return $memo[$sub_id] = ak_annual_sub_cycle($pdo, $r['data']);
    }
}

if (!function_exists('ak_annual_stripe_sub_cycle_known')) {
    /**
     * Comme ak_annual_stripe_sub_cycle, mais null quand Stripe n'a pas pu être lu alors qu'un abonnement annuel peut
     * exister : un e-mail écrit alors une phrase neutre (« puis à chaque échéance »), jamais « chaque mois » à tort.
     */
    function ak_annual_stripe_sub_cycle_known(PDO $pdo, string $sub_id): ?string {
        if ($sub_id === '' || !ak_annual_maybe_yearly($pdo)) return 'monthly';
        if (!function_exists('ak_stripe_api_call') || !preg_match('/^sub_[A-Za-z0-9_]+$/', $sub_id)) return null;
        $r = ak_stripe_api_call($pdo, 'GET', '/subscriptions/' . rawurlencode($sub_id));
        if (empty($r['ok']) || !is_array($r['data'] ?? null)) return null;
        return ak_annual_sub_cycle($pdo, $r['data']);
    }
}

if (!function_exists('ak_annual_each_phrase')) {
    /** « chaque mois à la même date », « chaque année à la même date », ou « à chaque échéance » (périodicité inconnue). */
    function ak_annual_each_phrase(?string $cycle): string {
        return $cycle === null ? 'à chaque échéance' : ak_annual_words($cycle)['each'] . ' à la même date';
    }
}

if (!function_exists('ak_annual_row_amount_cents')) {
    /**
     * Montant annuel HT réellement prélevé pour une ligne asso_subscriptions annuelle, quand son prix Stripe n'est plus
     * le prix annuel actuel de sa formule (prix changé dans Pilotage depuis la souscription : l'abonné garde l'ancien
     * prix chez Stripe). null : même prix que la formule (le calcul 10 × le mensuel en base est juste), ou illisible.
     * Lecture seule ; un appel à Stripe au plus par prix et par requête, seulement dans ce cas.
     */
    function ak_annual_row_amount_cents(PDO $pdo, ?array $row, ?array $plan = null): ?int {
        static $memo = [];
        if (!$row || !function_exists('ak_stripe_api_call')) return null;
        $pid = trim((string)($row['stripe_price_id'] ?? ''));
        if ($pid === '' && (int)($row['id'] ?? 0) > 0 && isset(ak_annual_cols($pdo, 'asso_subscriptions')['stripe_price_id'])) {
            try {
                $q = $pdo->prepare("SELECT stripe_price_id FROM asso_subscriptions WHERE id = ?");
                $q->execute([(int)$row['id']]);
                $pid = trim((string)$q->fetchColumn());
            } catch (Throwable $e) { return null; }
        }
        if (!preg_match('/^price_[A-Za-z0-9_]+$/', $pid)) return null;
        if ($plan && trim((string)($plan['stripe_price_id_yearly'] ?? '')) === $pid) return null;
        if (!array_key_exists($pid, $memo)) {
            $r = ak_stripe_api_call($pdo, 'GET', '/prices/' . rawurlencode($pid));
            $p = (!empty($r['ok']) && is_array($r['data'] ?? null)) ? $r['data'] : null;
            $memo[$pid] = ($p && ($p['recurring']['interval'] ?? '') === 'year' && isset($p['unit_amount'])) ? (int)$p['unit_amount'] : null;
        }
        return $memo[$pid];
    }
}

if (!function_exists('ak_annual_row_cycle')) {
    /**
     * Périodicité d'une ligne asso_subscriptions (abonnement par carte) : billing_cycle « yearly » (écrit par la
     * synchronisation), ou prix Stripe de la ligne enregistré comme prix annuel d'une formule. Sinon 'monthly'.
     */
    function ak_annual_row_cycle(PDO $pdo, ?array $row): string {
        if (!$row) return 'monthly';
        // Ligne partielle (ak_org_live_stripe_subscription ne lit ni billing_cycle ni stripe_price_id) : relue par son id
        if (!array_key_exists('billing_cycle', $row) && !array_key_exists('stripe_price_id', $row) && (int)($row['id'] ?? 0) > 0) {
            $cols = ak_annual_cols($pdo, 'asso_subscriptions');
            $sel = [isset($cols['billing_cycle']) ? 'billing_cycle' : 'NULL AS billing_cycle', isset($cols['stripe_price_id']) ? 'stripe_price_id' : 'NULL AS stripe_price_id'];
            try {
                $q = $pdo->prepare("SELECT " . implode(', ', $sel) . " FROM asso_subscriptions WHERE id = ?");
                $q->execute([(int)$row['id']]);
                $row = ($q->fetch(PDO::FETCH_ASSOC) ?: []) + $row;
            } catch (Throwable $e) {}
        }
        if (in_array((string)($row['billing_cycle'] ?? ''), ['yearly', 'annual', 'annuel'], true)) return 'yearly';
        $pid = trim((string)($row['stripe_price_id'] ?? ''));
        if ($pid !== '' && isset(ak_annual_yearly_price_ids($pdo)[$pid])) return 'yearly';
        return 'monthly';
    }
}

if (!function_exists('ak_annual_org_cycle')) {
    /**
     * Périodicité de l'abonnement par carte de l'association : celui en vigueur ($live, ligne
     * d'ak_org_live_stripe_subscription), sinon celui souscrit pendant l'essai ($trial_card, relu chez Stripe).
     * 'monthly' par défaut (aucun abonnement, paiement sur facture, offert…).
     */
    function ak_annual_org_cycle(PDO $pdo, int $org_id, ?array $live = null, ?array $trial_card = null): string {
        if ($live === null && function_exists('ak_org_live_stripe_subscription')) $live = ak_org_live_stripe_subscription($pdo, $org_id);
        if ($live) return ak_annual_row_cycle($pdo, $live);
        if ($trial_card === null && function_exists('ak_org_trial_card')) $trial_card = ak_org_trial_card($pdo, $org_id);
        if ($trial_card && !empty($trial_card['sub_id'])) return ak_annual_stripe_sub_cycle($pdo, (string)$trial_card['sub_id']);
        return 'monthly';
    }
}

if (!function_exists('ak_annual_cycle_patch')) {
    /**
     * Synchronisation Stripe (ak_stripe_apply_subscription) : colonne billing_cycle de la ligne alignée sur le prix
     * de l'abonnement. Écrit seulement 'yearly' pour un abonnement annuel, ou 'monthly' pour une ligne qui était
     * annuelle ; une ligne mensuelle n'est jamais touchée (comportement d'avant inchangé). Sans colonne : rien.
     */
    function ak_annual_cycle_patch(PDO $pdo, array $sub, array $data, int $existing_id): array {
        try {
            if (!isset(ak_annual_cols($pdo, 'asso_subscriptions')['billing_cycle'])) return $data;
            if (ak_annual_sub_cycle($pdo, $sub) === 'yearly') {
                $data['billing_cycle'] = 'yearly';
            } elseif ($existing_id > 0) {
                $q = $pdo->prepare("SELECT billing_cycle FROM asso_subscriptions WHERE id = ?");
                $q->execute([$existing_id]);
                if (in_array((string)$q->fetchColumn(), ['yearly', 'annual', 'annuel'], true)) $data['billing_cycle'] = 'monthly';
            }
        } catch (Throwable $e) {
            error_log('[annuel] périodicité de la ligne #' . $existing_id . ' : ' . get_class($e));
        }
        return $data;
    }
}

if (!function_exists('ak_annual_set_price_override')) {
    /**
     * Changement de formule (ak_pc_stripe_set_price) d'un abonnement ANNUEL : la nouvelle formule garde la
     * périodicité (son prix annuel, jamais le mensuel). Montée (create_prorations) : la différence pour la période
     * restante est facturée tout de suite (always_invoice), pas dans un an. Baisse ou essai ('none') : nouveau
     * prix à la prochaine échéance. Abonnement mensuel, ou aucun prix annuel préparé : null (chemin habituel).
     * @return array{ok: bool, error: ?string, data: ?array}|null
     */
    function ak_annual_set_price_override(PDO $pdo, string $sid, array $to_plan, string $proration): ?array {
        if (!ak_annual_maybe_yearly($pdo) || !function_exists('ak_stripe_fetch_subscription')) return null;
        $err = null;
        $sub = ak_stripe_fetch_subscription($pdo, $sid, $err);
        // Stripe illisible (délai dépassé, erreur 500, 429…) : refus, JAMAIS le chemin mensuel (qui poserait le prix
        // mensuel sur un abonnement peut-être annuel). null seulement pour un abonnement inconnu (le chemin habituel
        // le dit « introuvable ») ou lu et mensuel.
        if ($sub === false) return ['ok' => false, 'error' => 'Stripe ne répond pas (' . (string)$err . ')', 'data' => null];
        if (!is_array($sub) || ak_annual_sub_cycle($pdo, $sub) !== 'yearly') return null;
        $label = function_exists('ak_plan_label') ? ak_plan_label($to_plan['slug'] ?? '', $to_plan['name'] ?? null) : (string)($to_plan['slug'] ?? '');
        $price = trim((string)($to_plan['stripe_price_id_yearly'] ?? ''));
        if ($price === '' || !ak_annual_plan_eligible($to_plan)) {
            return ['ok' => false, 'error' => 'la formule ' . $label . ' ne se paie pas à l’année en ligne (contactez-nous)', 'data' => null];
        }
        if ($why = ak_stripe_price_problem_yearly($pdo, $price, ak_annual_amount_cents((int)$to_plan['price_cents']))) {
            return ['ok' => false, 'error' => 'prix Stripe annuel : ' . $why, 'data' => null];
        }
        $items = ak_stripe_sub_items($pdo, $sub);
        if (empty($items['plan_item_id'])) return ['ok' => false, 'error' => 'élément de la formule introuvable sur l’abonnement', 'data' => null];
        if (($items['plan_price_id'] ?? '') === $price) return ['ok' => true, 'error' => null, 'data' => $sub];
        $behavior = $proration === 'create_prorations' ? 'always_invoice' : $proration;
        $params = [
            'items[0][id]' => $items['plan_item_id'],
            'items[0][price]' => $price,
            'proration_behavior' => $behavior,
        ];
        if ($behavior === 'always_invoice') {
            // Montée facturée tout de suite : si la carte est refusée ou demande une authentification, RIEN ne change
            // (mise à jour en attente, jamais d'abonnement en impayé pour une montée volontaire). Stripe n'accepte alors
            // ni metadata ni autre paramètre : les métadonnées sont posées par un second appel une fois le changement fait.
            $params['payment_behavior'] = 'pending_if_incomplete';
            $params['expand'] = ['latest_invoice'];
        } else {
            $params['metadata[plan_slug]'] = (string)$to_plan['slug'];
            $params['metadata[billing_cycle]'] = 'yearly';
        }
        $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), $params,
            'ak-chg-' . $sid . '-' . $price . '-' . $behavior . '-' . (int)floor(time() / 600));
        if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? 'refus de Stripe'), 'data' => null];
        if ($behavior === 'always_invoice' && is_array($r['data'] ?? null) && empty($r['data']['pending_update'])) {
            $rm = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), [
                'metadata[plan_slug]' => (string)$to_plan['slug'],
                'metadata[billing_cycle]' => 'yearly',
            ], 'ak-chg-meta-' . $sid . '-' . $price . '-' . (int)floor(time() / 600));
            if (!empty($rm['ok']) && is_array($rm['data'] ?? null)) $r['data']['metadata'] = $rm['data']['metadata'] ?? ($r['data']['metadata'] ?? []);
        }
        return ['ok' => true, 'error' => null, 'data' => $r['data']];
    }
}

// ============================================================
// Rappel d'échéance de l'abonnement annuel (reconduction tacite)
// ============================================================

if (!function_exists('ak_annual_notice_excluded')) {
    /** Association de démonstration ou d'examen (identifiants publics) : aucun e-mail de prix. */
    function ak_annual_notice_excluded(PDO $pdo, int $org_id): bool {
        if (!function_exists('ak_is_demo_org') && is_file(__DIR__ . '/demo-guard.php')) require_once __DIR__ . '/demo-guard.php';
        if (function_exists('ak_is_demo_org') && ak_is_demo_org($org_id)) return true;
        try {
            $q = $pdo->prepare("SELECT slug FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            $slug = (string)$q->fetchColumn();
            if ($slug === 'demo' || preg_match('/^(demo-|df-suivie-|focus-point-)/', strtolower($slug))) return true;
            // Association d'un compte d'examen ou de démonstration (Apple, Google, démo publique). Une simple adresse
            // fictive d'un membre (exemple.test…) n'exclut pas l'association : l'envoi vers cette adresse-là est
            // simulé par send_transactional_email (ak_demo_mail_blocked), les autres destinataires reçoivent l'avis.
            $u = $pdo->prepare("SELECT email FROM users WHERE org_id = ?");
            $u->execute([$org_id]);
            foreach ($u->fetchAll(PDO::FETCH_COLUMN) as $e) {
                $e = strtolower(trim((string)$e));
                if (preg_match('/@demo-f\.assokit\.fr$/', $e) || in_array($e, ['apple.review@assokit.fr', 'demo-review@assokit.fr', 'demo@assokit.fr'], true)) return true;
                if (defined('AK_APPLE_REVIEW_EMAIL') && $e === strtolower((string)AK_APPLE_REVIEW_EMAIL)) return true;
                if (function_exists('ak_demo_protected_account') && ak_demo_protected_account(['email' => $e])) return true;
            }
        } catch (Throwable $e) {
            return true;   // doute : rien n'est envoyé
        }
        return false;
    }
}

if (!function_exists('ak_annual_renewal_notices')) {
    /**
     * Rappel d'échéance des abonnements annuels payés par carte ou SEPA : un e-mail par échéance, entre
     * AK_ANNUAL_NOTICE_FROM_DAYS et AK_ANNUAL_NOTICE_UNTIL_DAYS jours avant le renouvellement (au plus tôt 3 mois,
     * au plus tard 1 mois avant : art. L215-1 du Code de la consommation), avec la date, le montant et la façon de
     * ne pas renouveler. E-mail lié au contrat : envoyé à l'adresse de facturation et aux administrateurs, même à
     * une adresse opposée aux offres ; jamais à une association de démonstration ou d'examen.
     * Montant et échéance relus chez Stripe (abonnement toujours annuel, actif, sans résiliation programmée).
     * Carnet cron_envois (job « annuel », clé « echeance:AAAA-MM-JJ ») : un seul envoi par échéance.
     * @return string[] journal
     */
    function ak_annual_renewal_notices(PDO $pdo, bool $dry_run = false, int $max = 50): array {
        $log = [];
        $scols = ak_annual_cols($pdo, 'asso_subscriptions');
        if (!isset($scols['billing_cycle'], $scols['stripe_subscription_id'], $scols['current_period_end'])) return ['Formule annuelle : base pas prête (migration 2026-12-18-formule-annuelle.sql), rien à rappeler.'];
        if (!ak_annual_cols($pdo, 'cron_envois')) return ['Formule annuelle : carnet cron_envois absent, aucun rappel (jamais deux fois le même e-mail).'];
        if (!function_exists('ak_stripe_is_configured') || !ak_stripe_is_configured($pdo)) return ['Formule annuelle : Stripe non configuré, rien à rappeler.'];
        if (!function_exists('ak_stripe_notify_org') && is_file(__DIR__ . '/stripe-sync-helpers.php')) require_once __DIR__ . '/stripe-sync-helpers.php';
        if (!function_exists('ak_envoi_reserver') && is_file(__DIR__ . '/cron-lots.php')) require_once __DIR__ . '/cron-lots.php';
        $pay = isset($scols['payment_mode']) ? "AND s.payment_mode = 'stripe'" : '';
        try {
            $q = $pdo->prepare("SELECT s.id, s.org_id, s.plan_id, s.stripe_subscription_id, s.current_period_end, o.name AS org_name
                                FROM asso_subscriptions s JOIN organizations o ON o.id = s.org_id
                                WHERE s.billing_cycle = 'yearly' AND s.status = 'active' AND COALESCE(s.cancel_at_period_end, 0) = 0
                                  AND COALESCE(s.stripe_subscription_id, '') <> '' $pay
                                  AND o.deleted_at IS NULL AND COALESCE(o.status, '') <> 'cancelled'
                                  AND s.current_period_end > DATE_ADD(NOW(), INTERVAL " . (int)AK_ANNUAL_NOTICE_UNTIL_DAYS . " DAY)
                                  AND s.current_period_end <= DATE_ADD(NOW(), INTERVAL " . (int)AK_ANNUAL_NOTICE_FROM_DAYS . " DAY)
                                  AND NOT EXISTS (SELECT 1 FROM cron_envois e WHERE e.job = 'annuel' AND e.org_id = s.org_id
                                                  AND e.cle = CONCAT('echeance:', DATE_FORMAT(s.current_period_end, '%Y-%m-%d')))
                                ORDER BY s.current_period_end ASC LIMIT " . max(1, $max));
            $q->execute();
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return ['Formule annuelle : lecture impossible (' . get_class($e) . ').'];
        }
        $log[] = 'Formule annuelle : ' . count($rows) . ' échéance(s) à rappeler.';
        foreach ($rows as $row) {
            $org_id = (int)$row['org_id'];
            if (ak_annual_notice_excluded($pdo, $org_id)) { $log[] = '  · Org #' . $org_id . ' : démonstration, aucun e-mail.'; continue; }
            $err = null;
            $sub = function_exists('ak_stripe_fetch_subscription') ? ak_stripe_fetch_subscription($pdo, (string)$row['stripe_subscription_id'], $err) : false;
            if (!is_array($sub)) { $log[] = '  ! Org #' . $org_id . ' : abonnement illisible chez Stripe (' . ($err ?? 'introuvable') . '), réessayé demain.'; continue; }
            if (ak_annual_sub_cycle($pdo, $sub) !== 'yearly' || ($sub['status'] ?? '') !== 'active' || !empty($sub['cancel_at_period_end'])) {
                $log[] = '  · Org #' . $org_id . ' : plus annuel, ou résiliation programmée : aucun rappel.'; continue;
            }
            $end_ts = function_exists('ak_stripe_sub_period_end') ? ak_stripe_sub_period_end($sub) : null;
            if (!$end_ts) { $log[] = '  ! Org #' . $org_id . ' : échéance inconnue chez Stripe.'; continue; }
            $days = ($end_ts - time()) / 86400;
            if ($days <= AK_ANNUAL_NOTICE_UNTIL_DAYS || $days > AK_ANNUAL_NOTICE_FROM_DAYS + 1) { $log[] = '  · Org #' . $org_id . ' : échéance déplacée chez Stripe, rappel recalculé à la prochaine synchronisation.'; continue; }
            $cle = 'echeance:' . date('Y-m-d', strtotime((string)$row['current_period_end']));
            $charge = function_exists('ak_stripe_sub_charge_cents') ? ak_stripe_sub_charge_cents($sub) : ['cents' => 0, 'tax_cents' => 0];
            $mail = ak_annual_notice_mail($pdo, $org_id, (string)$row['org_name'], (int)$row['plan_id'], $end_ts, (int)$charge['cents'], (int)$charge['tax_cents'] > 0, $sub);
            if ($dry_run) { $log[] = '  ~ Org #' . $org_id . ' : « ' . $mail['subject'] . ' » (simulation, rien envoyé)'; continue; }
            if (!ak_envoi_reserver($pdo, 'annuel', $org_id, $cle)) continue;
            $sent = false;
            try {
                $sent = ak_stripe_notify_org($pdo, $org_id, $mail['subject'], $mail['html'], 'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
            } catch (Throwable $e) { error_log('[annuel] rappel d’échéance org #' . $org_id . ' : ' . get_class($e)); }
            if (!$sent) { ak_envoi_rendre($pdo, 'annuel', $org_id, $cle); $log[] = '  ! Org #' . $org_id . ' : aucun e-mail parti, réessayé demain.'; continue; }
            $log[] = '  ✓ Org #' . $org_id . ' : rappel d’échéance du ' . date('d/m/Y', $end_ts) . ' envoyé.';
        }
        return $log;
    }
}

if (!function_exists('ak_annual_notice_mail')) {
    /** Sujet et corps (HTML, avant email_wrap) du rappel d'échéance annuelle. */
    function ak_annual_notice_mail(PDO $pdo, int $org_id, string $org_name, int $plan_id, int $end_ts, int $cents, bool $with_tax, array $sub = []): array {
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $plan = '';
        try {
            $q = $pdo->prepare("SELECT slug, name FROM asso_plans WHERE id = ?");
            $q->execute([$plan_id]);
            $p = $q->fetch(PDO::FETCH_ASSOC);
            if ($p) $plan = function_exists('ak_plan_label') ? ak_plan_label($p['slug'], $p['name']) : (string)$p['name'];
        } catch (Throwable $e) {}
        $date = date('d/m/Y', $end_ts);
        $amount = $cents > 0 ? ak_annual_eur($cents) . ($with_tax ? "\u{00A0}TTC" : '') : '';
        $sepa = false;
        $pm = $sub['default_payment_method'] ?? null;
        if (is_array($pm) && ($pm['type'] ?? '') === 'sepa_debit') $sepa = true;
        $how = $sepa ? 'sur votre compte (mandat de prélèvement SEPA)' : 'sur votre moyen de paiement enregistré';
        $subject = 'Votre abonnement annuel Assokit sera renouvelé le ' . $date;
        $html = '<p>Bonjour,</p>'
            . '<p>L’abonnement annuel Assokit de « ' . $h($org_name) . ' »' . ($plan !== '' ? ' (formule ' . $h($plan) . ')' : '') . ' arrive à échéance le <strong>' . $h($date) . '</strong>.</p>'
            . '<p>Si vous souhaitez continuer, vous n’avez rien à faire : il sera <strong>renouvelé automatiquement pour un an</strong> à cette date'
            . ($amount !== '' ? ', et <strong>' . $h($amount) . '</strong> seront prélevés ' . $h($how) : '') . '.</p>'
            . '<p><strong>Vous ne souhaitez pas le renouveler ?</strong> Vous pouvez le résilier avant le ' . $h($date) . ', depuis la page « Mon abonnement ». '
            . 'Vous gardez alors toutes vos fonctions jusqu’à cette date, aucun nouveau prélèvement n’a lieu, et vos données restent conservées.</p>'
            . '<p>Vous préférez payer au mois ou changer de formule ? Répondez simplement à cet e-mail : nous nous en occupons avec vous.</p>'
            . '<p style="font-size:12px;color:#64748B;">Cet e-mail vous informe de la reconduction de votre contrat et de la possibilité de ne pas le reconduire (article L215-1 du Code de la consommation).</p>'
            . '<p>L’équipe Assokit</p>';
        return ['subject' => $subject, 'html' => $html];
    }
}
