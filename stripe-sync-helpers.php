<?php
/**
 * stripe-sync-helpers.php
 * --------------------------------------------------------------
 * Synchronisation Stripe → base locale : UNE seule façon d'appliquer l'état d'un abonnement ou
 * d'une facture Stripe, utilisée par :
 *   - stripe-webhook.php (événements envoyés par Stripe) ;
 *   - mon-asso-paiement-success.php (retour du paiement : l'abonnement est activé tout de suite,
 *     sans attendre le webhook) ;
 *   - stripe-create-payment-intent.php (abonnement déjà payé chez Stripe mais pas encore connu ici).
 *
 * Principes :
 *   - l'abonnement est RELU chez Stripe avant d'être appliqué (ak_stripe_sync_subscription) : un
 *     événement en retard, rejoué ou reçu dans le désordre n'écrase jamais un état plus récent
 *     (avant : un « created / incomplete » arrivé après le paiement repassait l'abonnement en attente) ;
 *   - un verrou par association (GET_LOCK) : les événements simultanés de Stripe (created, updated,
 *     invoice.paid…) et la page de retour ne créent jamais deux lignes d'abonnement ;
 *   - écritures limitées aux colonnes présentes (ak_db_update / ak_db_insert, trial-helpers.php).
 *
 * Toutes les fonctions sont protégées par function_exists (fichier inclus par plusieurs pages).
 * --------------------------------------------------------------
 */

@require_once __DIR__ . '/stripe-config-helpers.php';
@require_once __DIR__ . '/stripe-helpers.php';
require_once __DIR__ . '/trial-helpers.php';

if (!defined('AK_STRIPE_ADDON_PRODUCT_ID')) define('AK_STRIPE_ADDON_PRODUCT_ID', 'ak_option_domaine');
// Option « Site internet Assokit » : produit Stripe à identifiant fixe et lookup_keys de ses deux prix (mensuel et
// création), créés par « Configurer Stripe automatiquement ». Abonnement Stripe DISTINCT de celui de la formule, sur
// le même client (metadata ak_kind=site) : aiguillé vers ak_site_apply_stripe_subscription avant toute logique de formule.
if (!defined('AK_STRIPE_SITE_PRODUCT_ID')) define('AK_STRIPE_SITE_PRODUCT_ID', 'ak_option_site_internet');
if (!defined('AK_STRIPE_SITE_LOOKUP_MONTHLY')) define('AK_STRIPE_SITE_LOOKUP_MONTHLY', 'ak_option_site_internet_mensuel');
if (!defined('AK_STRIPE_SITE_LOOKUP_SETUP')) define('AK_STRIPE_SITE_LOOKUP_SETUP', 'ak_option_site_internet_creation');
if (!defined('AK_STRIPE_GRACE_DAYS')) define('AK_STRIPE_GRACE_DAYS', 15);
// Souscription pendant l'essai : la fin d'essai doit être au moins à 48 h pour que Stripe prélève le premier mois
// à cette date (trial_end dans le futur) ; plus près de la fin, le premier mois est prélevé tout de suite
if (!defined('AK_STRIPE_TRIAL_MIN_HOURS')) define('AK_STRIPE_TRIAL_MIN_HOURS', 48);
// Annulation d'une souscription faite pendant l'essai refusée : le premier prélèvement a déjà eu lieu
if (!defined('AK_STRIPE_TRIAL_ALREADY_CHARGED')) define('AK_STRIPE_TRIAL_ALREADY_CHARGED', 'le premier prélèvement a déjà eu lieu : l’abonnement est en cours');
// … ou l'essai est terminé et Stripe a émis la première facture, pas encore prélevée (une heure environ pour une
// carte, quelques jours ouvrés pour un prélèvement SEPA) : ni annulation sans frais, ni résiliation avant son issue
if (!defined('AK_STRIPE_TRIAL_CHARGE_PENDING')) define('AK_STRIPE_TRIAL_CHARGE_PENDING', 'l’essai est terminé et le premier prélèvement est en cours');
// Motifs de suspension (organizations.suspended_reason, en minuscules) que le paiement lève
// (ak_end_trial_after_payment) : fin de l'essai, impayé. Toute autre suspension (« Abus », « Fraude »…)
// reste en place, et aucun paiement n'est accepté tant qu'elle dure (ak_stripe_payment_refusal).
if (!defined('AK_SUSPENSION_TRIAL_REGEX')) define('AK_SUSPENSION_TRIAL_REGEX', "fin (de l|d).{0,2}essai|essai[^.;:]{0,30}(termin|expir|fini|[eé]chu|achev|clos)");
if (!defined('AK_SUSPENSION_UNPAID_REGEX')) define('AK_SUSPENSION_UNPAID_REGEX', "impay|retard de paiement|paiement en retard|d[eé]faut de paiement|non[- ]paiement");

if (!function_exists('ak_stripe_h')) {
    /** Échappement HTML des e-mails (sans dépendre de h() de config.php). */
    function ak_stripe_h($s): string {
        return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('ak_stripe_plan_product_id')) {
    /** Identifiant du produit Stripe d'une formule (choisi par Assokit, le même en test et en réel). */
    function ak_stripe_plan_product_id(string $slug): string {
        return 'ak_formule_' . preg_replace('/[^a-z0-9_-]/', '_', strtolower($slug));
    }
}

if (!function_exists('ak_stripe_payment_method_types')) {
    /**
     * Moyens de paiement proposés : relevés par « Configurer Stripe automatiquement » (carte, plus
     * prélèvement SEPA s'il est activé sur le compte Stripe). Apple Pay et Google Pay font partie de « card ».
     * La page de paiement (paymentMethodTypes) et l'abonnement (payment_settings) utilisent la même liste.
     */
    function ak_stripe_payment_method_types(PDO $pdo): array {
        $raw = (string)ak_stripe_config_get($pdo, 'payment_method_types', 'card');
        $types = array_values(array_intersect(['card', 'sepa_debit'], array_map('trim', explode(',', $raw))));
        return $types ?: ['card'];
    }
}

if (!function_exists('ak_stripe_test_org_ids')) {
    /**
     * Associations autorisées à payer quand Stripe est en mode TEST (asso_stripe_config
     * « stripe_test_org_ids », réglée sur fondateur-stripe-config). Liste vide : les associations du
     * Fondateur. En mode test, les vraies associations ne voient pas le paiement : une vraie carte y est
     * refusée, et la carte de test publique 4242… offrirait un abonnement (puis le passage en réel le retire).
     * @return int[]
     */
    function ak_stripe_test_org_ids(PDO $pdo): array {
        $raw = (string)ak_stripe_config_get($pdo, 'stripe_test_org_ids', '');
        $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[^0-9]+/', $raw)), fn($i) => $i > 0)));
        if ($ids) return $ids;
        try {
            if (!isset(ak_db_columns($pdo, 'users')['is_founder'])) return [];
            return array_map('intval', $pdo->query("SELECT DISTINCT org_id FROM users WHERE is_founder = 1 AND COALESCE(org_id, 0) > 0")->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('ak_stripe_payment_refusal')) {
    /**
     * Raison pour laquelle cette association ne peut PAS souscrire par carte maintenant, null sinon.
     * Même règle pour la page de paiement (message à la place du formulaire) et pour
     * stripe-create-payment-intent.php (réponse JSON) :
     *   - espace fermé ou supprimé ;
     *   - suspension que le paiement ne lève pas (« Abus », « Fraude »… : seules la fin d'essai et
     *     l'impayé sont levées par un paiement, ak_end_trial_after_payment) ;
     *   - abonnement en cours réglé autrement que par carte (facture, virement, offert) : la période
     *     déjà facturée serait prélevée une seconde fois ;
     *   - Stripe en mode test et association hors de la liste de test (ak_stripe_test_org_ids).
     * @return array{code: int, kind: string, message: string}|null
     */
    function ak_stripe_payment_refusal(PDO $pdo, int $org_id): ?array {
        $ocols = ak_db_columns($pdo, 'organizations');
        try {
            $q = $pdo->prepare("SELECT status, trial_ends_at, "
                . (isset($ocols['suspended_reason']) ? "suspended_reason" : "NULL") . " AS suspended_reason, "
                . (isset($ocols['deleted_at']) ? "deleted_at" : "NULL") . " AS deleted_at FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            $o = $q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $o = null;
        }
        if (!$o || !empty($o['deleted_at']) || ($o['status'] ?? '') === 'cancelled') {
            return ['code' => 403, 'kind' => 'closed', 'message' => 'Cet espace est fermé : aucun paiement n’est possible. Contactez-nous si vous souhaitez le rouvrir.'];
        }
        if (($o['status'] ?? '') === 'suspended') {
            $reason = mb_strtolower(trim((string)($o['suspended_reason'] ?? '')), 'UTF-8');
            $by_trial = !empty($o['trial_ends_at'])
                && ($reason === '' || preg_match('/' . AK_SUSPENSION_TRIAL_REGEX . '|' . AK_SUSPENSION_UNPAID_REGEX . '/u', $reason));
            $by_unpaid = $reason !== '' && preg_match('/' . AK_SUSPENSION_UNPAID_REGEX . '/u', $reason);
            if (!$by_trial && !$by_unpaid) {
                return ['code' => 403, 'kind' => 'suspended', 'message' => 'Votre espace est suspendu : contactez le support avant tout paiement. Aucun montant n’a été prélevé.'];
            }
        }
        // Abonnement payé en cours, réglé sur facture, par virement ou offert
        $scols = ak_db_columns($pdo, 'asso_subscriptions');
        if (isset($scols['payment_mode'])) {
            try {
                $end = isset($scols['current_period_end']) ? " AND (s.current_period_end IS NULL OR s.current_period_end > NOW())" : "";
                $m = $pdo->prepare("SELECT COALESCE(s.payment_mode, 'manual') FROM asso_subscriptions s JOIN asso_plans p ON p.id = s.plan_id
                                    WHERE s.org_id = ? AND s.status = 'active' AND COALESCE(s.payment_mode, 'manual') <> 'stripe'
                                      AND NOT (" . ak_plan_trial_sql($pdo) . ") AND (COALESCE(p.price_cents, 0) > 0 OR p.slug = 'sur-mesure')$end
                                    ORDER BY (COALESCE(s.payment_mode, 'manual') = 'free_grant') ASC LIMIT 1");
                $m->execute([$org_id]);
                $m_mode = $m->fetchColumn();
                if ($m_mode !== false) {
                    // Même refus pour un abonnement offert ; seul le message change (rien n'est facturé, rien à payer)
                    return ['code' => 409, 'kind' => 'manual', 'offered' => $m_mode === 'free_grant',
                            'message' => $m_mode === 'free_grant'
                                ? 'Votre abonnement est offert : il n’y a rien à payer. Pour changer de formule, choisissez-la dans « Mon abonnement » ou contactez-nous.'
                                : 'Votre abonnement en cours est réglé sur facture : contactez-nous pour passer au paiement par carte, sans double facturation.'];
                }
            } catch (Throwable $e) {
                error_log('[stripe-sync] abonnement sur facture org #' . $org_id . ' : ' . get_class($e));
            }
        }
        if (ak_stripe_get_mode($pdo) === 'test' && !in_array($org_id, ak_stripe_test_org_ids($pdo), true)) {
            return ['code' => 403, 'kind' => 'test_mode', 'message' => 'Le paiement en ligne ouvre très bientôt. Contactez-nous si vous souhaitez activer votre abonnement dès maintenant.'];
        }
        return null;
    }
}

if (!function_exists('ak_stripe_invoice_footer')) {
    /**
     * Pied des factures Stripe de l'association (mentions obligatoires en France entre professionnels) :
     * identité du vendeur (Paramètres société : raison sociale, forme, capital, RCS, SIREN, adresse, n° de
     * TVA), TVA (franchise en base tant que RBPS n'est pas assujettie), conditions de paiement, pénalités
     * de retard, indemnité de 40 €. Le pied posé sur le client Stripe REMPLACE celui du compte Stripe
     * (il ne s'y ajoute pas) : tout doit donc y figurer.
     */
    function ak_stripe_invoice_footer(PDO $pdo): string {
        $vat = function_exists('ak_vat_applicable_rate') ? ak_vat_applicable_rate($pdo) : 0.0;
        $lines = [];
        if (!function_exists('ak_company') && is_file(__DIR__ . '/company-helpers.php')) require_once __DIR__ . '/company-helpers.php';
        if (function_exists('ak_company')) {
            $c = ak_company() ?: [];
            $name = trim((string)($c['legal_name'] ?? ''));
            if ($name !== '') {
                $l = $name;
                if (trim((string)($c['legal_form'] ?? '')) !== '') $l .= ', ' . trim((string)$c['legal_form']);
                if (!empty($c['capital_cents'])) $l .= ' au capital de ' . number_format((int)$c['capital_cents'] / 100, 0, ',', ' ') . ' €';
                $lines[] = $l;
            }
            $ids = [];
            $rcs_city = trim((string)($c['rcs_city'] ?? ''));
            $rcs_num = trim((string)($c['rcs_number'] ?? ''));
            $country = strtoupper(trim((string)($c['address_country'] ?? '')));
            $foreign = $country !== '' && $country !== 'FR';
            if ($rcs_city !== '' && $rcs_num !== '' && !$foreign) $ids[] = 'RCS ' . $rcs_city . ' ' . $rcs_num;
            if (trim((string)($c['siret'] ?? '')) !== '') $ids[] = 'SIRET ' . trim((string)$c['siret']);
            elseif (trim((string)($c['siren'] ?? '')) !== '') $ids[] = 'SIREN ' . trim((string)$c['siren']);
            // Société non française ou pas (encore) inscrite au RCS : son numéro d'immatriculation tel qu'il est
            // saisi dans Paramètres société (ex. Companies House), jamais un identifiant inventé
            elseif ($rcs_num !== '' && ($rcs_city === '' || $foreign)) $ids[] = 'Immatriculation : ' . $rcs_num;
            if ($vat > 0 && trim((string)($c['vat_number'] ?? '')) !== '') $ids[] = 'TVA intracommunautaire ' . trim((string)$c['vat_number']);
            if ($ids) $lines[] = implode(' · ', $ids);
            $addr = trim(implode(', ', array_filter([trim((string)($c['address_street'] ?? '')), trim((string)($c['address_complement'] ?? '')),
                trim(trim((string)($c['address_zip'] ?? '')) . ' ' . trim((string)($c['address_city'] ?? '')))])));
            if ($addr !== '') $lines[] = $addr;
        }
        if ($vat <= 0) $lines[] = 'TVA non applicable, art. 293 B du CGI.';
        $lines[] = 'Paiement à réception, par prélèvement automatique : pas d’escompte pour paiement anticipé.';
        $lines[] = 'En cas de retard de paiement : pénalités au taux de trois fois le taux d’intérêt légal et indemnité forfaitaire de 40 € pour frais de recouvrement (art. L441-10 du Code de commerce).';
        return mb_substr(implode("\n", $lines), 0, 4900);
    }
}

if (!function_exists('ak_stripe_refresh_customer_footers')) {
    /**
     * Pied de facture de TOUS les clients Stripe des associations remis à jour (TVA activée ou désactivée,
     * Paramètres société modifiés) : le pied est posé sur chaque client, il ne suit pas tout seul.
     * Client inconnu de Stripe (autre mode, supprimé) : ignoré. @return array{ok: int, failed: int}
     */
    function ak_stripe_refresh_customer_footers(PDO $pdo): array {
        $n = ['ok' => 0, 'failed' => 0];
        if (!isset(ak_db_columns($pdo, 'organizations')['stripe_customer_id'])) return $n;
        $footer = ak_stripe_invoice_footer($pdo);
        try {
            $ids = $pdo->query("SELECT id, stripe_customer_id FROM organizations WHERE COALESCE(stripe_customer_id, '') <> ''")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) {
            return $n;
        }
        foreach ($ids as $org_id => $cid) {
            // Sans clé d'idempotence : la mise à jour est sans risque à rejouer, et une clé fixe ferait
            // renvoyer par Stripe sa réponse en cache (24 h) sans rien appliquer quand le pied revient
            // à une valeur déjà posée (TVA activée, désactivée par erreur, puis réactivée)
            $r = ak_stripe_api_call($pdo, 'POST', '/customers/' . rawurlencode((string)$cid), ['invoice_settings[footer]' => $footer]);
            if (!empty($r['ok'])) $n['ok']++;
            elseif ((int)($r['http_code'] ?? 0) !== 404) {
                $n['failed']++;
                error_log('[stripe-sync] pied de facture org #' . (int)$org_id . ' : ' . ($r['error'] ?? '?'));
            }
        }
        return $n;
    }
}

if (!function_exists('ak_stripe_customer_params')) {
    /** Données du client Stripe d'une association : nom, e-mail de facturation, adresse, langue, pied de facture. */
    function ak_stripe_customer_params(PDO $pdo, array $org, array $user): array {
        $email = trim((string)($org['billing_email'] ?? '')) ?: trim((string)($user['email'] ?? ''));
        $name = trim((string)($org['legal_name'] ?? '')) ?: (trim((string)($org['name'] ?? '')) ?: trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
        $p = [
            'name' => mb_substr($name, 0, 250),
            'preferred_locales[0]' => 'fr',
            'invoice_settings[footer]' => ak_stripe_invoice_footer($pdo),
            'metadata[org_id]' => (string)(int)($org['id'] ?? 0),
        ];
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $p['email'] = $email;
        if (!empty($user['id'])) $p['metadata[user_id]'] = (string)(int)$user['id'];
        // Adresse de facturation (obligatoire sur une facture entre professionnels) quand elle est connue
        $line1 = trim((string)($org['billing_address_street'] ?? ''));
        $zip = trim((string)($org['billing_address_zip'] ?? ''));
        $city = trim((string)($org['billing_address_city'] ?? ''));
        if ($line1 !== '' && $city !== '') {
            $p['address[line1]'] = mb_substr($line1, 0, 200);
            $line2 = trim((string)($org['billing_address_complement'] ?? ''));
            if ($line2 !== '') $p['address[line2]'] = mb_substr($line2, 0, 200);
            if ($zip !== '') $p['address[postal_code]'] = $zip;
            $p['address[city]'] = mb_substr($city, 0, 100);
            $country = strtoupper(trim((string)($org['billing_address_country'] ?? '')));
            $map = ['' => 'FR', 'FRANCE' => 'FR', 'BELGIQUE' => 'BE', 'SUISSE' => 'CH', 'LUXEMBOURG' => 'LU', 'MONACO' => 'MC'];
            $country = $map[$country] ?? (preg_match('/^[A-Z]{2}$/', $country) ? $country : 'FR');
            $p['address[country]'] = $country;
        }
        return $p;
    }
}

if (!function_exists('ak_stripe_ensure_customer')) {
    /**
     * Client Stripe de l'association : mis à jour s'il existe, créé sinon (identifiant gardé dans
     * organizations.stripe_customer_id). Client inconnu de Stripe (supprimé, ou créé avec les clés de
     * test avant le passage en mode réel) : remplacé par un nouveau.
     * @return array{0: ?string, 1: ?string} [identifiant cus_…, raison de l'échec]
     */
    function ak_stripe_ensure_customer(PDO $pdo, int $org_id, array $user): array {
        $q = $pdo->prepare("SELECT * FROM organizations WHERE id = ?");
        $q->execute([$org_id]);
        $org = $q->fetch(PDO::FETCH_ASSOC) ?: ['id' => $org_id];
        $params = ak_stripe_customer_params($pdo, $org, $user + ['id' => $user['id'] ?? ($user['user_id'] ?? 0)]);
        $cid = trim((string)($org['stripe_customer_id'] ?? ''));
        if ($cid !== '') {
            $r = ak_stripe_api_call($pdo, 'POST', '/customers/' . rawurlencode($cid), $params);
            if (!empty($r['ok']) && empty($r['data']['deleted'])) return [$cid, null];
            if ((int)($r['http_code'] ?? 0) !== 404 && empty($r['data']['deleted'])) {
                return [null, 'client Stripe : ' . ($r['error'] ?? 'pas de réponse')];
            }
            error_log('[stripe] org #' . $org_id . ' : client ' . $cid . ' inconnu de Stripe (autre mode ou supprimé), remplacé');
            $pdo->prepare("UPDATE organizations SET stripe_customer_id = NULL WHERE id = ? AND stripe_customer_id = ?")->execute([$org_id, $cid]);
        }
        // Mode test : nouveau client rattaché à l'horloge de test choisie par le Fondateur (fondateur-stripe-config),
        // pour avancer le temps chez Stripe (fin d'essai, premier prélèvement, échéances) sans attendre
        if (ak_stripe_get_mode($pdo) === 'test') {
            $clock = trim((string)ak_stripe_config_get($pdo, 'stripe_test_clock_id', ''));
            if (preg_match('/^clock_[A-Za-z0-9]+$/', $clock)) $params['test_clock'] = $clock;
        }
        // Clé d'idempotence propre à CET appel : la nouvelle tentative après une coupure réseau (ak_stripe_api_call)
        // ne crée pas de doublon, mais une clé déjà vue ne rend jamais un client supprimé depuis (Stripe rejoue la
        // réponse d'une clé pendant 24 h). Deux demandes simultanées : verrou de stripe-create-payment-intent.php.
        $r = ak_stripe_api_call($pdo, 'POST', '/customers', $params,
            'ak-cus-' . ak_stripe_get_mode($pdo) . '-' . $org_id . '-' . bin2hex(random_bytes(8)));
        $new = (string)($r['data']['id'] ?? '');
        if (empty($r['ok']) || $new === '') return [null, 'client Stripe : ' . ($r['error'] ?? 'réponse sans identifiant')];
        // Deux demandes simultanées : la première enregistrée gagne (la clé d'idempotence rend d'ailleurs le même client)
        $pdo->prepare("UPDATE organizations SET stripe_customer_id = ? WHERE id = ? AND (stripe_customer_id IS NULL OR stripe_customer_id = '')")->execute([$new, $org_id]);
        $q = $pdo->prepare("SELECT stripe_customer_id FROM organizations WHERE id = ?");
        $q->execute([$org_id]);
        $saved = (string)$q->fetchColumn();
        return [$saved !== '' ? $saved : $new, null];
    }
}

if (!function_exists('ak_stripe_lock')) {
    /**
     * Verrou MariaDB nommé (une association à la fois) : deux livraisons simultanées de Stripe, ou
     * le webhook et la page de retour du paiement, n'écrivent jamais en même temps. true si obtenu
     * (ou si le serveur ne sait pas verrouiller : on continue, comme avant).
     */
    function ak_stripe_lock(PDO $pdo, string $name, int $timeout = 15): bool {
        try {
            $st = $pdo->prepare("SELECT GET_LOCK(?, ?)");
            $st->execute(['ak_stripe_' . $name, $timeout]);
            return (int)$st->fetchColumn() === 1;
        } catch (Throwable $e) {
            return true;
        }
    }
}

if (!function_exists('ak_stripe_unlock')) {
    function ak_stripe_unlock(PDO $pdo, string $name): void {
        try { $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute(['ak_stripe_' . $name]); } catch (Throwable $e) {}
    }
}

if (!function_exists('ak_stripe_org_by_customer')) {
    /** Association d'un client Stripe (cus_…), 0 si inconnu. */
    function ak_stripe_org_by_customer(PDO $pdo, $customer): int {
        if (is_array($customer)) $customer = $customer['id'] ?? '';
        $customer = trim((string)$customer);
        if ($customer === '') return 0;
        try {
            $st = $pdo->prepare("SELECT id FROM organizations WHERE stripe_customer_id = ? ORDER BY id LIMIT 1");
            $st->execute([$customer]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('ak_stripe_obj_id')) {
    /** Identifiant d'un champ Stripe, développé (objet) ou non (chaîne). */
    function ak_stripe_obj_id($v): string {
        if (is_array($v)) return (string)($v['id'] ?? '');
        return is_string($v) ? $v : '';
    }
}

if (!function_exists('ak_stripe_invoice_sub_id')) {
    /**
     * Identifiant de l'abonnement Stripe d'une facture, quelle que soit la version d'API de l'endpoint
     * webhook : invoice.subscription (2024-06-20, celle d'ak_stripe_api_call), ou
     * invoice.parent.subscription_details.subscription (2025-03-31.basil et suivantes), ou la ligne de la
     * facture. Les événements suivent la version réglée sur l'endpoint, pas l'en-tête Stripe-Version
     * des appels (« Configurer Stripe automatiquement » crée l'endpoint en 2024-06-20).
     */
    function ak_stripe_invoice_sub_id(array $invoice): ?string {
        $id = $invoice['subscription'] ?? ($invoice['parent']['subscription_details']['subscription'] ?? null);
        if ($id === null) {
            foreach (($invoice['lines']['data'] ?? []) as $line) {
                $id = $line['subscription'] ?? ($line['parent']['subscription_item_details']['subscription'] ?? null);
                if ($id !== null) break;
            }
        }
        if (is_array($id)) $id = $id['id'] ?? null;   // objet développé (expand)
        $id = is_string($id) ? trim($id) : '';
        return $id !== '' ? $id : null;
    }
}

if (!function_exists('ak_stripe_sub_period_end')) {
    /**
     * Fin de la période en cours d'un abonnement Stripe (timestamp) : subscription.current_period_end
     * (2024-06-20), ou celle des éléments de l'abonnement (déplacée sur items.data[] depuis 2025-03-31.basil).
     */
    function ak_stripe_sub_period_end(array $sub): ?int {
        if (!empty($sub['current_period_end'])) return (int)$sub['current_period_end'];
        $end = null;
        foreach (($sub['items']['data'] ?? []) as $item) {
            if (!empty($item['current_period_end'])) $end = max((int)$end, (int)$item['current_period_end']);
        }
        return $end ?: null;
    }
}

if (!function_exists('ak_stripe_sub_items')) {
    /**
     * Lecture des éléments d'un abonnement Stripe : la formule (prix, plan Assokit) et l'add-on
     * domaine. Une formule est reconnue par son prix (asso_plans.stripe_price_id_monthly), sinon par
     * son produit Stripe (ak_formule_<slug>, prix plus ancien remplacé depuis), sinon par
     * metadata[plan_slug] ; l'add-on par son prix (addon_domain_price_id) ou son produit.
     * Un même prix Stripe peut servir à deux formules (avant la grille du 04/12/2026, l'offre fondateur
     * était prélevée au prix de Pro ; elle a maintenant son propre prix : stripe-setup-helpers.php) : la
     * formule actuelle de l'abonnement ($prefer_plan_id) est alors gardée, puis celle de metadata[plan_slug],
     * puis la formule proposée (is_visible).
     * @return array{plan_id: ?int, plan_price_id: ?string, addon_item: ?array, plan_item_id: ?string}
     */
    function ak_stripe_sub_items(PDO $pdo, array $sub, ?int $prefer_plan_id = null): array {
        $out = ['plan_id' => null, 'plan_price_id' => null, 'addon_item' => null, 'plan_item_id' => null];
        $addon_price = (string)ak_stripe_config_get($pdo, 'addon_domain_price_id', '');
        $pcols = ak_db_columns($pdo, 'asso_plans');
        $has_col = isset($pcols['stripe_price_id_monthly']);
        $meta_slug = trim((string)($sub['metadata']['plan_slug'] ?? ''));
        foreach (($sub['items']['data'] ?? []) as $item) {
            $price = $item['price'] ?? ($item['plan'] ?? []);
            $price_id = is_array($price) ? (string)($price['id'] ?? '') : (string)$price;
            $product = is_array($price) ? ak_stripe_obj_id($price['product'] ?? '') : '';
            if (($addon_price !== '' && $price_id === $addon_price) || $product === AK_STRIPE_ADDON_PRODUCT_ID) {
                $out['addon_item'] = $item;
                continue;
            }
            if ($out['plan_price_id'] !== null) continue;
            $out['plan_price_id'] = $price_id !== '' ? $price_id : null;
            $out['plan_item_id'] = isset($item['id']) ? (string)$item['id'] : null;
            if ($price_id !== '' && $has_col) {
                $sp = $pdo->prepare("SELECT id, slug FROM asso_plans WHERE stripe_price_id_monthly = ? ORDER BY "
                    . (isset($pcols['is_visible']) ? "COALESCE(is_visible, 0) DESC, " : "") . "id ASC");
                $sp->execute([$price_id]);
                $cands = $sp->fetchAll(PDO::FETCH_KEY_PAIR);   // id => slug
                if ($cands) {
                    $found = (int)array_key_first($cands);
                    if ($prefer_plan_id && isset($cands[$prefer_plan_id])) $found = $prefer_plan_id;
                    elseif ($meta_slug !== '' && ($k = array_search($meta_slug, $cands, true)) !== false) $found = (int)$k;
                    $out['plan_id'] = $found;
                    continue;
                }
            }
            if (strpos($product, 'ak_formule_') === 0) {
                $sp = $pdo->prepare("SELECT id FROM asso_plans WHERE slug = ? LIMIT 1");
                $sp->execute([substr($product, strlen('ak_formule_'))]);
                $found = (int)$sp->fetchColumn();
                if ($found) $out['plan_id'] = $found;
            }
        }
        if (!$out['plan_id'] && !empty($sub['metadata']['plan_slug'])) {
            $sp = $pdo->prepare("SELECT id FROM asso_plans WHERE slug = ? LIMIT 1");
            $sp->execute([(string)$sub['metadata']['plan_slug']]);
            $found = (int)$sp->fetchColumn();
            if ($found) $out['plan_id'] = $found;
        }
        return $out;
    }
}

if (!function_exists('ak_stripe_fetch_subscription')) {
    /**
     * Abonnement tel qu'il est MAINTENANT chez Stripe (avec la dernière facture et son paiement, et le moyen de
     * paiement enregistré : carte ou mandat SEPA).
     * @return array|null|false l'abonnement ; null s'il n'existe pas dans ce compte / ce mode (404) ;
     *         false si Stripe n'a pas répondu ($err : raison)
     */
    function ak_stripe_fetch_subscription(PDO $pdo, string $sub_id, ?string &$err = null) {
        $err = null;
        if (!preg_match('/^sub_[A-Za-z0-9_]+$/', $sub_id)) { $err = 'identifiant invalide'; return null; }
        $r = ak_stripe_api_call($pdo, 'GET', '/subscriptions/' . rawurlencode($sub_id), ['expand' => ['latest_invoice.payment_intent', 'default_payment_method']]);
        if (!empty($r['ok']) && is_array($r['data'] ?? null)) return $r['data'];
        if ((int)($r['http_code'] ?? 0) === 404) return null;
        $err = (string)($r['error'] ?? 'réponse invalide');
        return false;
    }
}

if (!function_exists('ak_stripe_sync_subscription')) {
    /**
     * Relit un abonnement chez Stripe et l'applique (ak_handle_subscription_event). $fallback : l'objet
     * reçu dans l'événement, appliqué seulement si Stripe ne connaît pas (plus) l'abonnement.
     * Lève une RuntimeException si Stripe ne répond pas : le webhook répond alors 500 et Stripe
     * renvoie l'événement plus tard (rien n'est appliqué à partir d'un état peut-être périmé).
     * @return string|null statut local appliqué (active, overdue, cancelled, pending_payment) ou null
     */
    function ak_stripe_sync_subscription(PDO $pdo, string $sub_id, ?array $fallback = null, string $event_type = 'customer.subscription.updated'): ?string {
        $err = null;
        $sub = ak_stripe_fetch_subscription($pdo, $sub_id, $err);
        if ($sub === false) throw new RuntimeException('Stripe injoignable pour relire ' . $sub_id . ' : ' . $err);
        if ($sub === null) {
            if (!$fallback) return null;
            $sub = $fallback;
        }
        return ak_handle_subscription_event($pdo, $sub, $event_type);
    }
}

if (!function_exists('ak_stripe_local_status')) {
    /** Statut Stripe d'un abonnement → statut local d'asso_subscriptions. */
    function ak_stripe_local_status(string $stripe_status, bool $deleted = false): string {
        if ($deleted) return 'cancelled';
        switch ($stripe_status) {
            case 'active': case 'trialing': return 'active';
            case 'past_due': case 'unpaid': return 'overdue';
            case 'canceled': case 'incomplete_expired': return 'cancelled';
            default: return 'pending_payment';   // incomplete, paused
        }
    }
}

if (!function_exists('ak_handle_subscription_event')) {
    /**
     * Applique l'état d'un abonnement Stripe (customer.subscription.* ou abonnement relu chez Stripe).
     * @return string|null statut local appliqué, null si rien n'a été écrit
     */
    function ak_handle_subscription_event(PDO $pdo, array $sub, string $event_type): ?string {
        $stripe_sub_id = (string)($sub['id'] ?? '');
        if ($stripe_sub_id === '') return null;

        $org_id = (int)($sub['metadata']['org_id'] ?? 0);
        $customer_id = ak_stripe_obj_id($sub['customer'] ?? '');
        $by_customer = ak_stripe_org_by_customer($pdo, $customer_id);
        // metadata[org_id] vient d'Assokit, mais seul le client Stripe enregistré fait foi quand il existe
        if ($by_customer > 0) $org_id = $by_customer;

        // Abonnement de l'option Site internet (webhook ET toutes les relectures internes, K16) : traité à part,
        // sous son propre verrou ; jamais de ligne asso_subscriptions, de fin d'essai, d'e-mail « abonnement actif »
        // ni de passage au plan Démarrage à cause du site.
        if (function_exists('ak_stripe_is_site_sub') && ak_stripe_is_site_sub($pdo, $sub)) {
            if ($org_id <= 0) $org_id = ak_site_stripe_row_org($pdo, $stripe_sub_id);
            if ($org_id <= 0) return null;
            if (!ak_stripe_lock($pdo, 'site_' . $org_id)) throw new RuntimeException('verrou du site de l\'association #' . $org_id . ' indisponible');
            try {
                return ak_site_apply_stripe_subscription($pdo, $org_id, $sub, $event_type);
            } finally {
                ak_stripe_unlock($pdo, 'site_' . $org_id);
            }
        }
        if ($org_id <= 0) return null;

        if (!ak_stripe_lock($pdo, 'org_' . $org_id)) throw new RuntimeException('verrou association #' . $org_id . ' indisponible');
        try {
            return ak_stripe_apply_subscription($pdo, $org_id, $sub, $event_type);
        } finally {
            ak_stripe_unlock($pdo, 'org_' . $org_id);
        }
    }
}

if (!function_exists('ak_stripe_apply_subscription')) {
    /** Corps d'ak_handle_subscription_event, sous le verrou de l'association. */
    function ak_stripe_apply_subscription(PDO $pdo, int $org_id, array $sub, string $event_type): ?string {
        $stripe_sub_id = (string)$sub['id'];
        $stripe_status = (string)($sub['status'] ?? 'unknown');
        $local_status = ak_stripe_local_status($stripe_status, $event_type === 'customer.subscription.deleted');
        $cancel_at_period_end = !empty($sub['cancel_at_period_end']);
        $cpe_ts = ak_stripe_sub_period_end($sub);
        $current_period_end = $cpe_ts ? date('Y-m-d H:i:s', $cpe_ts) : null;
        $livemode = array_key_exists('livemode', $sub) ? (!empty($sub['livemode']) ? 1 : 0) : null;
        // Paiement du premier mois (dernière facture) : « processing » = prélèvement SEPA en cours de vérification
        $pi = $sub['latest_invoice']['payment_intent'] ?? null;
        $pi_status = is_array($pi) ? (string)($pi['status'] ?? '') : '';

        // Ligne locale de cet abonnement
        $scols = ak_db_columns($pdo, 'asso_subscriptions');
        $check = $pdo->prepare("SELECT id, status, plan_id, "
            . (isset($scols['grace_period_end']) ? "grace_period_end" : "NULL") . " AS grace_period_end, "
            . (isset($scols['pending_plan_id']) ? "pending_plan_id" : "NULL") . " AS pending_plan_id, "
            . (isset($scols['pending_plan_at']) ? "pending_plan_at" : "NULL") . " AS pending_plan_at, "
            . (isset($scols['stripe_price_id']) ? "stripe_price_id" : "NULL") . " AS stripe_price_id, "
            // État avant cet événement : qui a résilié (resiliation-origine-helpers.php, ligne déjà résiliée par une page Assokit)
            . (isset($scols['cancel_at_period_end']) ? "cancel_at_period_end" : "NULL") . " AS cancel_at_period_end, "
            . (isset($scols['cancelled_at']) ? "cancelled_at" : "NULL") . " AS cancelled_at
            FROM asso_subscriptions WHERE stripe_subscription_id = ? ORDER BY id DESC LIMIT 1");
        $check->execute([$stripe_sub_id]);
        $existing_row = $check->fetch(PDO::FETCH_ASSOC) ?: null;
        $existing_id = $existing_row ? (int)$existing_row['id'] : 0;
        $before = (string)($existing_row['status'] ?? '');
        // Formule d'après le prix Stripe ; à prix égal, la formule actuelle de la ligne est gardée (offre fondateur)
        $items = ak_stripe_sub_items($pdo, $sub, $existing_row ? (int)$existing_row['plan_id'] : null);
        $plan_id = $items['plan_id'];
        $stripe_price_id = $items['plan_price_id'];

        // Abonnement souscrit pendant l'essai gratuit (période d'essai Stripe jusqu'à la fin de l'essai d'Assokit) :
        // rien n'est encore payé, l'association reste en essai (ak_stripe_apply_trial_subscription). Un abonnement
        // déjà payé auquel le Fondateur offre des jours dans Stripe (« trialing » avec une ligne) reste actif.
        if ($stripe_status === 'trialing' && !$existing_id && $event_type !== 'customer.subscription.deleted') {
            return ak_stripe_apply_trial_subscription($pdo, $org_id, $sub);
        }
        // Abonnement issu d'un essai (souscrit pendant l'essai : trial_end chez Stripe, ou noté sur l'association)
        $trial_card = function_exists('ak_org_trial_card') ? ak_org_trial_card($pdo, $org_id) : null;
        $from_trial = !$existing_id && (!empty($sub['trial_end']) || ($trial_card && $trial_card['sub_id'] === $stripe_sub_id));
        // Association suspendue (ou refusée) à la main pendant son essai — « Abus », « Fraude »… — dont l'abonnement
        // souscrit pendant l'essai n'a pas pu être arrêté à la suspension (Stripe injoignable) : à la fin de l'essai,
        // aucun abonnement ne démarre (ni ligne, ni fin d'essai, ni e-mail « actif »), il est arrêté chez Stripe et
        // le Fondateur rembourse si le premier mois a été prélevé. Aucun paiement n'est accepté tant qu'elle dure.
        if ($from_trial && in_array($local_status, ['active', 'overdue'], true) && ak_stripe_org_blocked_by_hand($pdo, $org_id)) {
            ak_stripe_stop_blocked_trial_sub($pdo, $org_id, $sub);
            return null;
        }
        // Fin de l'essai : Stripe a émis la première facture mais ne l'a pas encore prélevée (environ une heure
        // après la fin de l'essai pour une carte, quelques jours ouvrés pour un prélèvement SEPA). Rien n'est payé :
        // ni ligne d'abonnement, ni fin d'essai, ni e-mail « paiement confirmé ». L'association reste « carte
        // enregistrée » ; un prélèvement SEPA en cours la protège de la fin d'essai comme au premier paiement.
        if ($from_trial && $stripe_status === 'active' && is_array($sub['latest_invoice'] ?? null)
            && (string)($sub['latest_invoice']['status'] ?? '') !== 'paid' && (int)($sub['latest_invoice']['amount_due'] ?? 0) > 0) {
            if ($pi_status === 'processing') ak_stripe_set_payment_pending($pdo, $org_id, true);
            return null;
        }
        // Souscription annulée pendant l'essai (« Annuler », portail, Fondateur) puis arrêtée par Stripe : la note
        // « carte enregistrée » est retirée, l'essai continue jusqu'à sa fin (aucune ligne, aucun prélèvement)
        if ($local_status === 'cancelled' && !$existing_id && $trial_card && $trial_card['sub_id'] === $stripe_sub_id) {
            if (ak_stripe_trial_clear($pdo, $org_id, $stripe_sub_id)) {
                ak_stripe_notify_trial_cancelled($pdo, $org_id, $stripe_sub_id, false, ak_resil_load() ? ak_resil_origin_for_sub($pdo, $org_id, $sub, false) : null);
            }
        }

        // Premier paiement pas encore abouti : aucune ligne (elle naît au paiement réussi). Prélèvement
        // SEPA en cours de vérification (plusieurs jours) : noté sur l'association, pour que l'essai ne
        // se termine pas pendant ce temps et qu'aucun second abonnement ne soit proposé ni créé.
        if ($stripe_status === 'incomplete') {
            ak_stripe_set_payment_pending($pdo, $org_id, $pi_status === 'processing');
        }

        // Paiement par carte abandonné ou refusé avant tout paiement (incomplete → incomplete_expired, ou
        // abonnement supprimé alors que la ligne attendait encore son premier paiement) : ce n'était qu'une
        // tentative. Aucune ligne n'en reste ; la formule en place (essai, Démarrage, abonnement en cours)
        // ne change pas. L'événement reste dans asso_stripe_events, la facture annulée dans asso_invoices_stripe.
        if ($local_status === 'cancelled'
            && (in_array($stripe_status, ['incomplete', 'incomplete_expired'], true) || $before === 'pending_payment' || !$existing_id)) {
            if ($existing_id && $before === 'pending_payment') ak_stripe_drop_unpaid_attempt($pdo, $existing_id);
            if (!$existing_id || $before === 'pending_payment') {
                ak_stripe_set_payment_pending($pdo, $org_id, false);
                return null;
            }
        }

        if ($existing_id && ak_stripe_row_off_stripe_plan($pdo, $existing_id)) {
            // Le Fondateur a passé ce client sur un plan que Stripe ne facture pas (gratuit, essai, Sur-mesure…,
            // les données Stripe sont gardées) : Stripe ne décide plus de son statut. Une fois l'abonnement
            // annulé dans Stripe, la ligne cesse d'être « payée par carte » ; elle n'est jamais marquée résiliée
            // ni en retard pour autant (un client Sur-mesure resterait sinon « Résiliée »).
            if ($local_status === 'cancelled' && ak_db_accepts($pdo, 'asso_subscriptions', 'payment_mode', 'manual')) {
                $pdo->prepare("UPDATE asso_subscriptions SET payment_mode = 'manual' WHERE id = ?")->execute([$existing_id]);
            }
            return null;
        }

        if ($existing_id) {
            // Abonnement en retard de paiement arrêté par Stripe (fin des relances) : la période en cours n'a
            // jamais été payée. L'accès complet promis par l'e-mail « à régulariser » dure jusqu'à la fin de la
            // tolérance (grace_period_end) ; ensuite, ou tout de suite si elle est passée, plan Démarrage
            // (ak_sub_expire_cancelled, ici plus bas, puis pages et crons à la date)
            if ($local_status === 'cancelled' && $before === 'overdue') {
                $ge = (string)($existing_row['grace_period_end'] ?? '');
                $current_period_end = ($ge !== '' && strtotime($ge) > time()) ? date('Y-m-d H:i:s', strtotime($ge)) : date('Y-m-d H:i:s');
            }
            $data = [
                'status' => $local_status,
                'cancel_at_period_end' => $cancel_at_period_end ? 1 : 0,
                'current_period_end' => $current_period_end,
            ];
            // Date de résiliation : posée à l'arrêt, gardée pendant une résiliation programmée (page
            // « Annuler mon abonnement » ou portail), effacée si le client revient sur sa résiliation
            if ($local_status === 'cancelled') $data['cancelled_at'] = date('Y-m-d H:i:s');
            elseif (!$cancel_at_period_end) $data['cancelled_at'] = null;
            if ($stripe_price_id) $data['stripe_price_id'] = $stripe_price_id;
            if ($livemode !== null) $data['stripe_livemode'] = $livemode;
            // Plus de retard : la tolérance et les notes de relance de l'épisode terminé sont effacées
            if ($local_status === 'active') $data['grace_period_end'] = null;
            // Changement de formule (stripe-change-plan.php, ou prix changé dans le tableau de bord Stripe) :
            // montée appliquée tout de suite ; baisse programmée (pending_plan_id) appliquée seulement à la
            // nouvelle période. L'offre fondateur n'est jamais remplacée par Pro d'après le prix.
            $change = in_array($local_status, ['active', 'overdue'], true)
                ? ak_stripe_plan_change_decision($pdo, $existing_row, $plan_id, $cpe_ts, $stripe_price_id) : ['plan_id' => null, 'clear_pending' => false];
            if ($change['plan_id']) {
                $data['plan_id'] = $change['plan_id'];
                if (isset($scols['previous_plan_id'])) $data['previous_plan_id'] = (int)$existing_row['plan_id'];
            }
            if ($change['clear_pending'] && isset($scols['pending_plan_id'])) {
                $data['pending_plan_id'] = null;
                if (isset($scols['pending_plan_at'])) $data['pending_plan_at'] = null;
            }
            // Formule annuelle (annual-billing-helpers.php) : billing_cycle « yearly » pour un prix annuel ; une ligne
            // mensuelle n'est jamais touchée
            if (is_file(__DIR__ . '/annual-billing-helpers.php')) {
                require_once __DIR__ . '/annual-billing-helpers.php';
                $data = ak_annual_cycle_patch($pdo, $sub, $data, $existing_id);
            }
            ak_db_update($pdo, 'asso_subscriptions', $existing_id, $data, ['updated_at' => 'NOW()']);
            if ($change['plan_id']) {
                ak_org_sync_plan_label($pdo, $org_id);
                ak_stripe_notify_plan_changed($pdo, $org_id, (int)$existing_row['plan_id'], (int)$change['plan_id'], $stripe_sub_id);
            }
            if ($local_status === 'active' && $before === 'overdue') ak_stripe_clear_overdue_notes($pdo, $existing_id);
        } else {
            // Aucune ligne locale pour un abonnement pas encore payé (incomplete) ou déjà arrêté : la ligne
            // naît au premier paiement réussi (statut « active »), jamais d'une simple tentative
            if (!in_array($local_status, ['active', 'overdue'], true)) return null;
            // Association fermée ou supprimée depuis le clic sur « Payer » (prélèvement SEPA confirmé des jours
            // plus tard) : aucun abonnement ne démarre sur un espace fermé. Arrêté chez Stripe, le Fondateur
            // rembourse le premier prélèvement.
            $oc = ak_db_columns($pdo, 'organizations');
            $cq = $pdo->prepare("SELECT status" . (isset($oc['deleted_at']) ? ", deleted_at" : ", NULL AS deleted_at") . " FROM organizations WHERE id = ?");
            $cq->execute([$org_id]);
            $org_row = $cq->fetch(PDO::FETCH_ASSOC) ?: [];
            if (($org_row['status'] ?? '') === 'cancelled' || !empty($org_row['deleted_at'])) {
                $del = ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode($stripe_sub_id));
                $stopped = !empty($del['ok']) || (int)($del['http_code'] ?? 0) === 404;
                ak_stripe_notify_founder($pdo, '⚠️ Paiement reçu pour une association fermée',
                    '<p>« ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » (fermée ou supprimée) vient de régler son premier paiement (abonnement '
                    . ak_stripe_h($stripe_sub_id) . ').</p><p>' . ($stopped ? 'L’abonnement a été arrêté chez Stripe : plus aucun prélèvement. ' : '<strong>L’abonnement n’a pas pu être arrêté : annulez-le dans Stripe.</strong> ')
                    . 'Remboursez le premier prélèvement dans le tableau de bord Stripe (Paiements › le paiement › Rembourser).</p>', $org_id);
                error_log('[stripe-sync] org #' . $org_id . ' fermée : abonnement ' . $stripe_sub_id . ($stopped ? ' arrêté' : ' NON arrêté'));
                return null;
            }
            // Un autre abonnement par carte est déjà en vigueur pour cette association : jamais écrasé
            // (il continuerait d'être prélevé sans que personne ne le voie). Le Fondateur est prévenu.
            $other = ak_org_live_stripe_subscription($pdo, $org_id);
            if ($other && (string)$other['stripe_subscription_id'] !== $stripe_sub_id) {
                ak_stripe_notify_founder($pdo, '⚠️ Deux abonnements Stripe pour une association',
                    '<p>L’association n°' . $org_id . ' a deux abonnements Stripe actifs : <strong>' . ak_stripe_h($other['stripe_subscription_id'])
                    . '</strong> (connu d’Assokit) et <strong>' . ak_stripe_h($stripe_sub_id) . '</strong> (nouveau).</p>'
                    . '<p>Annulez et remboursez le doublon dans le tableau de bord Stripe (Clients › le client › Abonnements).</p>', $org_id);
                error_log('[stripe-sync] org #' . $org_id . ' : second abonnement ' . $stripe_sub_id . ' ignoré (en place : ' . $other['stripe_subscription_id'] . ')');
                return null;
            }
            $data = [
                'org_id' => $org_id, 'plan_id' => $plan_id, 'stripe_subscription_id' => $stripe_sub_id,
                'stripe_price_id' => $stripe_price_id, 'payment_mode' => 'stripe', 'status' => $local_status,
                'current_period_end' => $current_period_end, 'cancel_at_period_end' => $cancel_at_period_end ? 1 : 0,
            ];
            if ($livemode !== null) $data['stripe_livemode'] = $livemode;
            // Premier prélèvement refusé à la fin de l'essai (abonnement souscrit pendant l'essai) : l'association
            // entre dans le parcours d'impayé habituel, avec ses AK_STRIPE_GRACE_DAYS jours de tolérance
            if ($local_status === 'overdue') $data['grace_period_end'] = date('Y-m-d H:i:s', strtotime('+' . AK_STRIPE_GRACE_DAYS . ' days'));
            // Formule annuelle : la ligne naît « yearly » (prix annuel) ; mensuel : rien d'ajouté
            if (is_file(__DIR__ . '/annual-billing-helpers.php')) {
                require_once __DIR__ . '/annual-billing-helpers.php';
                $data = ak_annual_cycle_patch($pdo, $sub, $data, 0);
            }
            try {
                $existing_id = ak_db_insert($pdo, 'asso_subscriptions', $data, ['created_at' => 'NOW()', 'started_at' => 'NOW()', 'updated_at' => 'NOW()']);
            } catch (PDOException $e) {
                // Un seul abonnement par association (index unique) : la ligne existante (essai, Démarrage ou
                // abonnement payé autrement) n'est reprise par Stripe que si l'abonnement est VRAIMENT payé, ou
                // si c'est le premier prélèvement (refusé) d'un abonnement souscrit pendant l'essai.
                if ((string)$e->getCode() !== '23000') throw $e;
                if ($local_status !== 'active' && !$from_trial) return null;
                $cur = $pdo->prepare("SELECT s.id FROM asso_subscriptions s WHERE s.org_id = ? ORDER BY " . ak_sub_order('s') . " LIMIT 1");
                $cur->execute([$org_id]);
                $existing_id = (int)$cur->fetchColumn();
                if ($existing_id <= 0) throw $e;
                unset($data['org_id']);
                if (!$plan_id) unset($data['plan_id']);
                ak_db_update($pdo, 'asso_subscriptions', $existing_id, $data + ['grace_period_end' => null], ['updated_at' => 'NOW()']);
            }
        }

        // Abonnement payé : l'essai gratuit est terminé (sinon le cron d'essai suspendrait un client payant).
        // Abonnement qui devient actif (premier paiement, ou retard réglé) : c'est un paiement.
        $first_payment = in_array($before, ['', 'pending_payment'], true);
        $just_paid = $stripe_status === 'active' && ($first_payment || $before === 'overdue');
        if ($local_status === 'active') {
            ak_end_trial_after_payment($pdo, $org_id, $stripe_sub_id, $just_paid);
            // Premier prélèvement de fin d'essai refusé puis réglé : la conversion date de ce paiement
            if ($just_paid && $before === 'overdue') ak_stripe_stamp_late_conversion($pdo, $org_id, $sub);
            // Premier paiement, ou premier prélèvement de fin d'essai réglé après un refus (une seule fois par
            // abonnement : un abonnement qui sort d'un retard a déjà eu son e-mail de bienvenue)
            if ($first_payment || $just_paid) ak_stripe_on_first_payment($pdo, $org_id, $plan_id, $sub);
        } elseif ($local_status === 'overdue' && $before === '' && $existing_id) {
            // Premier prélèvement refusé à la fin de l'essai : l'essai est terminé (l'association a souscrit), et
            // l'impayé suit le parcours habituel (tolérance, e-mail « à régulariser », relances de Stripe)
            ak_end_trial_after_payment($pdo, $org_id, $stripe_sub_id, false);
            // Banque qui demande une confirmation 3-D Secure (paiement « requires_action ») : e-mail « confirmez le
            // paiement », pas « refusé » (l'e-mail est unique par facture : il doit être le bon dès le premier envoi)
            if (is_array($sub['latest_invoice'] ?? null)) ak_stripe_notify_overdue($pdo, $org_id, $stripe_sub_id, $sub['latest_invoice'], $pi_status === 'requires_action');
        }

        // Abonnement arrêté par Stripe : à la fin de la période payée, l'association passe au plan gratuit
        // Démarrage (jamais la formule payante gardée indéfiniment) ; avant, cron et pages s'en chargent à la date
        if ($local_status === 'cancelled') {
            if ($before !== 'cancelled') {
                $unpaid = $before === 'overdue';
                // Qui ou quoi (resiliation-origine-helpers.php) : métadonnées Assokit, journal, cancellation_details…
                // Pour une résiliation programmée arrivée à échéance : la demande d'origine (canceled_at de Stripe)
                $origin = ak_resil_load() ? ak_resil_origin_for_sub($pdo, $org_id, $sub, $unpaid, $existing_row) : null;
                $programmed_end = $cancel_at_period_end && !$unpaid;
                ak_stripe_notify_founder($pdo, '🛑 Abonnement Stripe arrêté',
                    '<p>L’abonnement Stripe <strong>' . ak_stripe_h($stripe_sub_id) . '</strong> de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » est arrêté'
                    . ($unpaid ? ' après des paiements refusés (fin des relances de Stripe)' : '') . ($programmed_end ? ' (échéance d’une résiliation programmée)' : '') . '.</p>'
                    . ($origin ? ak_resil_founder_html($origin, $programmed_end ? 'Résiliation demandée par' : 'Arrêté par') : '')
                    . '<p>L’association passe au plan Démarrage ' . ($unpaid && $current_period_end ? 'le ' . date('d/m/Y', strtotime($current_period_end)) . ' (fin de la tolérance)' : 'à la fin de la période payée') . '.</p>'
                    . ($unpaid ? '<p>La dernière facture reste impayée chez Stripe : annulez-la par un avoir (Factures › la facture › Créer un avoir) pour qu’elle ne soit plus due.</p>' : ''), $org_id);
                // Arrêt que l'association n'a pas demandé (impayé, ou arrêt depuis Stripe) : confirmé par e-mail.
                // Une résiliation programmée par l'association a déjà été confirmée (ak_stripe_notify_resiliation).
                if ($unpaid || !$cancel_at_period_end) ak_stripe_notify_stop($pdo, $org_id, $stripe_sub_id, $current_period_end, $unpaid, $origin);
                // Échéance d'une résiliation programmée : trace au journal (l'e-mail de confirmation est parti à la demande)
                elseif ($origin) ak_resil_journal($pdo, $org_id, $origin, 'abonnement_fin', $stripe_sub_id, mb_substr('fin:' . $stripe_sub_id, 0, 60), ['fin' => $current_period_end ? substr($current_period_end, 0, 10) : null]);
            }
            if (function_exists('ak_sub_expire_cancelled')) ak_sub_expire_cancelled($pdo, $org_id);
        } elseif ($cancel_at_period_end && $existing_row && $before !== 'cancelled') {
            // Résiliation programmée (page Assokit ou portail Stripe) : confirmée à l'association et signalée
            // au Fondateur, une seule fois par échéance
            // (origine résolue seulement si l'e-mail n'est pas déjà parti : la page qui résilie l'a envoyé avec la sienne)
            ak_stripe_notify_resiliation($pdo, $org_id, $stripe_sub_id, $current_period_end, false,
                ak_resil_load() ? ak_resil_origin_for_sub($pdo, $org_id, $sub, false, $existing_row) : null);
        }

        // Add-on domaine (élément de l'abonnement) : seulement pour un abonnement payé (jamais un domaine
        // « actif » offert par un paiement en attente). Retiré de l'abonnement dans Stripe : désactivé ici.
        if ($existing_id && in_array($local_status, ['active', 'overdue'], true)) {
            ak_stripe_sync_addon($pdo, $org_id, $existing_id, $items['addon_item']);
        }
        return $local_status;
    }
}

if (!function_exists('ak_stripe_sync_addon')) {
    /** Ligne asso_subscription_addons de l'add-on domaine, alignée sur l'abonnement Stripe. */
    function ak_stripe_sync_addon(PDO $pdo, int $org_id, int $sub_local_id, ?array $item): void {
        try {
            $q = $pdo->prepare("SELECT id, status FROM asso_subscription_addons WHERE subscription_id = ? AND addon_type = 'custom_domain' ORDER BY id DESC LIMIT 1");
            $q->execute([$sub_local_id]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($item) {
                $price = $item['price'] ?? [];
                $data = ['status' => 'active', 'stripe_subscription_item_id' => $item['id'] ?? null,
                         'stripe_price_id' => is_array($price) ? ($price['id'] ?? null) : (string)$price];
                if ($row) {
                    ak_db_update($pdo, 'asso_subscription_addons', (int)$row['id'], $data);
                } else {
                    $amount = is_array($price) && isset($price['unit_amount']) ? (int)$price['unit_amount']
                        : (defined('AK_ADDON_DOMAIN_HT_CENTS') ? AK_ADDON_DOMAIN_HT_CENTS : 1000);
                    ak_db_insert($pdo, 'asso_subscription_addons', $data + [
                        'subscription_id' => $sub_local_id, 'org_id' => $org_id, 'addon_type' => 'custom_domain',
                        'addon_name' => 'Domaine personnalisé', 'price_cents_monthly' => $amount,
                    ], ['created_at' => 'NOW()']);
                    ak_stripe_notify_founder($pdo, '🏆 Domaine personnalisé à mettre en place',
                        '<p>« ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » a souscrit l’option Domaine personnalisé.</p>'
                        . '<p>Configurez son domaine dans le cockpit (Domaines).</p>', $org_id);
                }
            } elseif ($row && $row['status'] === 'active') {
                ak_db_update($pdo, 'asso_subscription_addons', (int)$row['id'], ['status' => 'cancelled']);
            }
        } catch (Throwable $e) {
            error_log('[stripe-sync] add-on org #' . $org_id . ' : ' . get_class($e) . ' ' . $e->getMessage());
        }
    }
}

// ============================================================
// Changement de formule en cours d'abonnement (grille 2026 : Essentiel, Pro, Équipe)
// ============================================================
// Montée : immédiate (Stripe : prix remplacé avec prorata sur la prochaine facture ; hors Stripe : sur
// demande au support). Baisse : programmée pour la fin de la période payée, notée sur la ligne
// d'abonnement (asso_subscriptions.pending_plan_id / pending_plan_at, migration 2026-11-09) et appliquée
// par le webhook Stripe (nouvelle période) ou par cron-job-renouvellements.php (paiement sur facture).

if (!function_exists('ak_stripe_plan_row')) {
    /** Ligne asso_plans par identifiant (null si inconnue). */
    function ak_stripe_plan_row(PDO $pdo, int $plan_id): ?array {
        if ($plan_id <= 0) return null;
        try {
            $q = $pdo->prepare("SELECT * FROM asso_plans WHERE id = ?");
            $q->execute([$plan_id]);
            return $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('ak_stripe_plan_change_decision')) {
    /**
     * Formule à appliquer à une ligne d'abonnement Stripe d'après le prix lu chez Stripe ($mapped, plan
     * d'ak_stripe_sub_items) et la baisse programmée de la ligne (pending_plan_id / pending_plan_at).
     *   - baisse programmée arrivée à échéance (date passée, ou Stripe déjà sur la période suivante) : appliquée ;
     *   - baisse programmée pas encore due : la formule payée reste (Stripe facture déjà le nouveau prix à la
     *     prochaine échéance, sans prorata) ;
     *   - autre formule chez Stripe (montée, changement fait dans le tableau de bord) : appliquée tout de suite,
     *     la baisse programmée est oubliée ;
     *   - offre fondateur facturée au prix de Pro (ou à l'ancien prix « assokit ») : jamais remplacée par Pro ;
     *   - prix Stripe inchangé depuis la dernière synchronisation ($price_id = stripe_price_id de la ligne) alors que
     *     la formule locale diffère : c'est le Fondateur qui a changé la formule à la main (cockpit) ; elle est gardée.
     * @return array{plan_id: ?int, clear_pending: bool}
     */
    function ak_stripe_plan_change_decision(PDO $pdo, array $row, ?int $mapped, ?int $cpe_ts, ?string $price_id = null): array {
        $none = ['plan_id' => null, 'clear_pending' => false];
        $cur = (int)($row['plan_id'] ?? 0);
        $pending = (int)($row['pending_plan_id'] ?? 0);
        $pending_at = !empty($row['pending_plan_at']) ? strtotime((string)$row['pending_plan_at']) : 0;
        if ($pending > 0 && $pending !== $cur && ak_stripe_plan_row($pdo, $pending)) {
            $due = $pending_at > 0 && ($pending_at <= time() + 60 || ($cpe_ts && $cpe_ts > $pending_at + 3600));
            if ($due) return ['plan_id' => $pending, 'clear_pending' => true];
            if (!$mapped || $mapped === $pending || $mapped === $cur) return $none;
            return ['plan_id' => $mapped, 'clear_pending' => true];
        }
        if ($pending > 0 && $pending === $cur) return ['plan_id' => null, 'clear_pending' => true];
        if (!$mapped || $mapped === $cur) return $none;
        $known_price = trim((string)($row['stripe_price_id'] ?? ''));
        if ($known_price !== '' && $price_id !== null && $known_price === $price_id) return $none;
        $from = ak_stripe_plan_row($pdo, $cur);
        $to = ak_stripe_plan_row($pdo, $mapped);
        if (!$to) return $none;
        if ($from && ($from['slug'] ?? '') === 'fondateur' && ($to['slug'] ?? '') === 'assokit') return $none;
        return ['plan_id' => $mapped, 'clear_pending' => $pending > 0];
    }
}

if (!function_exists('ak_stripe_notify_plan_changed')) {
    /** Formule changée (montée, ou baisse arrivée à échéance) : confirmation à l'association et au Fondateur, une fois. */
    function ak_stripe_notify_plan_changed(PDO $pdo, int $org_id, int $from_id, int $to_id, string $ref): void {
        $from = ak_stripe_plan_row($pdo, $from_id);
        $to = ak_stripe_plan_row($pdo, $to_id);
        if (!$to) return;
        $to_l = ak_plan_label($to['slug'] ?? '', $to['name'] ?? null);
        $from_l = $from ? ak_plan_label($from['slug'] ?? '', $from['name'] ?? null) : '';
        ak_stripe_once($pdo, $org_id, 'formule:' . $ref . ':' . $from_id . '>' . $to_id . ':' . date('Ymd'), function () use ($pdo, $org_id, $from_l, $to_l) {
            $sent = ak_stripe_notify_org($pdo, $org_id, 'Votre formule Assokit est maintenant ' . $to_l,
                '<p>Bonjour,</p><p>La formule de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » est maintenant <strong>' . ak_stripe_h($to_l) . '</strong>'
                . ($from_l !== '' ? ' (auparavant ' . ak_stripe_h($from_l) . ')' : '') . '.</p>'
                . '<p>Le détail de votre abonnement et vos factures sont dans « Mon abonnement ».</p>',
                'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
            ak_stripe_notify_founder($pdo, '🔁 Changement de formule',
                '<p>« ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » : ' . ak_stripe_h($from_l !== '' ? $from_l : '?') . ' → <strong>' . ak_stripe_h($to_l) . '</strong>.</p>', $org_id);
            return $sent;
        });
    }
}

if (!function_exists('ak_sub_pending')) {
    /**
     * Baisse de formule programmée sur la ligne d'abonnement $sub_id : ['plan_id', 'slug', 'label', 'at',
     * 'at_fr'], ou null (aucune, ou colonnes absentes : migration 2026-11-09 pas encore passée).
     */
    function ak_sub_pending(PDO $pdo, int $sub_id): ?array {
        $cols = ak_db_columns($pdo, 'asso_subscriptions');
        if ($sub_id <= 0 || !isset($cols['pending_plan_id'])) return null;
        try {
            $q = $pdo->prepare("SELECT s.pending_plan_id, " . (isset($cols['pending_plan_at']) ? "s.pending_plan_at" : "NULL") . " AS pending_plan_at, p.slug, p.name
                                FROM asso_subscriptions s JOIN asso_plans p ON p.id = s.pending_plan_id
                                WHERE s.id = ? AND s.pending_plan_id IS NOT NULL AND s.pending_plan_id <> s.plan_id");
            $q->execute([$sub_id]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
        if (!$r) return null;
        $at = (string)($r['pending_plan_at'] ?? '');
        return ['plan_id' => (int)$r['pending_plan_id'], 'slug' => (string)$r['slug'], 'label' => ak_plan_label((string)$r['slug'], $r['name'] ?? null),
                'at' => $at !== '' ? $at : null, 'at_fr' => $at !== '' && strtotime($at) ? date('d/m/Y', strtotime($at)) : ''];
    }
}

if (!function_exists('ak_sub_set_pending')) {
    /** Programme (ou retire, $plan_id null) la baisse de formule de la ligne $sub_id. @return bool fait */
    function ak_sub_set_pending(PDO $pdo, int $sub_id, ?int $plan_id, ?string $at): bool {
        $cols = ak_db_columns($pdo, 'asso_subscriptions');
        if ($sub_id <= 0 || !isset($cols['pending_plan_id'])) return false;
        try {
            $sql = "UPDATE asso_subscriptions SET pending_plan_id = ?" . (isset($cols['pending_plan_at']) ? ", pending_plan_at = ?" : "")
                 . (isset($cols['updated_at']) ? ", updated_at = NOW()" : "") . " WHERE id = ?";
            $args = [$plan_id];
            if (isset($cols['pending_plan_at'])) $args[] = $plan_id ? $at : null;
            $args[] = $sub_id;
            $pdo->prepare($sql)->execute($args);
            return true;
        } catch (Throwable $e) {
            error_log('[stripe-sync] baisse programmée #' . $sub_id . ' : ' . get_class($e) . ' ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('ak_sub_apply_pending')) {
    /**
     * Applique la baisse programmée de la ligne $sub_id (paiement sur facture : cron-job-renouvellements.php,
     * à l'échéance) : plan_id = pending_plan_id, previous_plan_id = l'ancienne formule, baisse effacée ; ancien
     * montant mensuel des comptes historiques (organizations.monthly_price_cents) aligné sur la nouvelle formule.
     * Ni le statut ni l'échéance ne changent. @return bool appliquée
     */
    function ak_sub_apply_pending(PDO $pdo, int $sub_id): bool {
        $cols = ak_db_columns($pdo, 'asso_subscriptions');
        if (!isset($cols['pending_plan_id'])) return false;
        try {
            $q = $pdo->prepare("SELECT s.id, s.org_id, s.plan_id, s.pending_plan_id, p.price_cents
                                FROM asso_subscriptions s JOIN asso_plans p ON p.id = s.pending_plan_id
                                WHERE s.id = ? AND s.pending_plan_id IS NOT NULL");
            $q->execute([$sub_id]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) return false;
            $data = ['plan_id' => (int)$r['pending_plan_id'], 'pending_plan_id' => null];
            if (isset($cols['pending_plan_at'])) $data['pending_plan_at'] = null;
            if (isset($cols['previous_plan_id']) && (int)$r['plan_id'] !== (int)$r['pending_plan_id']) $data['previous_plan_id'] = (int)$r['plan_id'];
            ak_db_update($pdo, 'asso_subscriptions', (int)$r['id'], $data, isset($cols['updated_at']) ? ['updated_at' => 'NOW()'] : []);
            $pdo->prepare("UPDATE organizations SET monthly_price_cents = ? WHERE id = ? AND COALESCE(monthly_price_cents, 0) > 0")
                ->execute([(int)$r['price_cents'], (int)$r['org_id']]);
            ak_org_sync_plan_label($pdo, (int)$r['org_id']);
            if ((int)$r['plan_id'] !== (int)$r['pending_plan_id']) {
                ak_stripe_notify_plan_changed($pdo, (int)$r['org_id'], (int)$r['plan_id'], (int)$r['pending_plan_id'], 'manuel-' . (int)$r['id']);
            }
            return true;
        } catch (Throwable $e) {
            error_log('[stripe-sync] baisse programmée #' . $sub_id . ' non appliquée : ' . get_class($e) . ' ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('ak_sub_apply_due_pendings')) {
    /**
     * Baisses programmées arrivées à échéance sur les abonnements réglés HORS Stripe (sur facture, virement) :
     * appliquées avant la facture de renouvellement (cron-job-renouvellements.php). Les abonnements Stripe
     * suivent le webhook (nouvelle période). @return string[] associations concernées (journal du cron)
     */
    function ak_sub_apply_due_pendings(PDO $pdo): array {
        $cols = ak_db_columns($pdo, 'asso_subscriptions');
        if (!isset($cols['pending_plan_id'], $cols['pending_plan_at'])) return [];
        $done = [];
        try {
            $stripe = (isset($cols['payment_mode']) ? "AND COALESCE(s.payment_mode, '') <> 'stripe' " : "")
                    . (isset($cols['stripe_subscription_id']) ? "AND COALESCE(s.stripe_subscription_id, '') = '' " : "");
            $q = $pdo->query("SELECT s.id, s.org_id FROM asso_subscriptions s
                              WHERE s.pending_plan_id IS NOT NULL AND s.pending_plan_at IS NOT NULL AND DATE(s.pending_plan_at) <= CURDATE()
                                AND s.status IN ('active', 'overdue') $stripe LIMIT 500");
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (ak_sub_apply_pending($pdo, (int)$r['id'])) $done[] = 'Org #' . (int)$r['org_id'] . ' — baisse de formule appliquée à l’échéance';
            }
        } catch (Throwable $e) {
            error_log('[stripe-sync] baisses programmées : ' . get_class($e) . ' ' . $e->getMessage());
        }
        return $done;
    }
}

if (!function_exists('ak_stripe_set_payment_pending')) {
    /**
     * Premier paiement SEPA en cours de vérification (organizations.stripe_payment_pending_until,
     * migration 2026-10-28) : posé pour 16 jours au plus, retiré au paiement réussi ou refusé.
     * Pendant ce temps l'essai ne se termine pas (ak_org_not_payment_pending_sql) et aucun second
     * abonnement n'est créé.
     */
    function ak_stripe_set_payment_pending(PDO $pdo, int $org_id, bool $pending): void {
        if (!isset(ak_db_columns($pdo, 'organizations')['stripe_payment_pending_until'])) return;
        try {
            if ($pending) {
                $pdo->prepare("UPDATE organizations SET stripe_payment_pending_until = DATE_ADD(NOW(), INTERVAL 16 DAY)
                               WHERE id = ? AND (stripe_payment_pending_until IS NULL OR stripe_payment_pending_until < NOW())")->execute([$org_id]);
            } else {
                $pdo->prepare("UPDATE organizations SET stripe_payment_pending_until = NULL WHERE id = ? AND stripe_payment_pending_until IS NOT NULL")->execute([$org_id]);
            }
        } catch (Throwable $e) {
            error_log('[stripe-sync] paiement en attente org #' . $org_id . ' : ' . get_class($e));
        }
    }
}

if (!function_exists('ak_stripe_payment_pending_until')) {
    /** Date limite d'un premier paiement SEPA en cours de vérification, null s'il n'y en a pas. */
    function ak_stripe_payment_pending_until(PDO $pdo, int $org_id): ?string {
        if (!isset(ak_db_columns($pdo, 'organizations')['stripe_payment_pending_until'])) return null;
        try {
            $q = $pdo->prepare("SELECT stripe_payment_pending_until FROM organizations WHERE id = ? AND stripe_payment_pending_until > NOW()");
            $q->execute([$org_id]);
            $v = $q->fetchColumn();
            return $v ? (string)$v : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

// ============================================================
// Souscription pendant l'essai : le premier prélèvement attend la fin de l'essai
// ============================================================
// Une association en essai qui souscrit garde ses jours d'essai : l'abonnement Stripe est créé avec une
// période d'essai jusqu'à la fin de l'essai d'Assokit (trial_end), la carte ou le mandat SEPA est
// enregistré tout de suite (SetupIntent, pending_setup_intent), et Stripe prélève le premier mois ce
// jour-là. D'ici là, rien n'est payé : aucune ligne asso_subscriptions, l'association reste en essai,
// l'état est noté sur organizations.stripe_trial_* (migration 2026-10-29). À la fin de l'essai :
// invoice.paid → abonnement actif (fin de l'essai, comme un premier paiement) ; prélèvement refusé →
// parcours d'impayé habituel ; souscription annulée avant → aucun prélèvement, fin d'essai normale.

if (!function_exists('ak_stripe_trial_end_for_org')) {
    /**
     * Date (timestamp) à laquelle Stripe doit prélever le premier mois d'une association qui souscrit
     * MAINTENANT : la fin de son essai en cours. null = prélèvement immédiat, comme après l'essai.
     * Seulement pour un essai EN COURS (association « trial », ni suspendue, ni terminée, ni déjà cliente,
     * aucun prélèvement SEPA en cours) qui se termine dans AK_STRIPE_TRIAL_MIN_HOURS heures au moins (Stripe
     * exige une fin d'essai future), et une fois la migration 2026-10-29 passée (sans elle, rien ne retiendrait
     * l'association en essai jusqu'au prélèvement). Même règle pour la page de paiement et la création.
     */
    function ak_stripe_trial_end_for_org(PDO $pdo, int $org_id): ?int {
        if ($org_id <= 0 || !isset(ak_db_columns($pdo, 'organizations')['stripe_trial_sub_id'])) return null;
        $st = ak_org_plan_state($pdo, $org_id);
        if ($st['org_status'] !== 'trial' || empty($st['is_trial']) || !empty($st['trial_expired']) || !empty($st['trial_paused'])
            || !empty($st['payment_pending']) || !empty($st['is_paid'])) return null;
        $end = !empty($st['trial_ends_at']) ? strtotime((string)$st['trial_ends_at']) : false;
        if (!$end || $end < time() + AK_STRIPE_TRIAL_MIN_HOURS * 3600) return null;
        return (int)$end;
    }
}

if (!function_exists('ak_stripe_sub_charge_cents')) {
    /**
     * Montant d'une échéance de l'abonnement Stripe $sub (centimes TTC) : prix de chaque élément, plus la TVA
     * « non incluse » de l'abonnement (default_tax_rates), arrondie ligne par ligne comme Stripe.
     * @return array{cents: int, tax_cents: int}
     */
    function ak_stripe_sub_charge_cents(array $sub): array {
        $rates = [];
        foreach (($sub['default_tax_rates'] ?? []) as $t) {
            if (is_array($t) && empty($t['inclusive'])) $rates[] = (float)($t['percentage'] ?? 0);
        }
        $ht = 0; $tax = 0;
        foreach (($sub['items']['data'] ?? []) as $it) {
            $price = $it['price'] ?? ($it['plan'] ?? []);
            $line = (is_array($price) ? (int)($price['unit_amount'] ?? ($price['amount'] ?? 0)) : 0) * max(1, (int)($it['quantity'] ?? 1));
            $ht += $line;
            foreach ($rates as $r) $tax += (int)round($line * $r / 100);
        }
        return ['cents' => $ht + $tax, 'tax_cents' => $tax];
    }
}

if (!function_exists('ak_stripe_pm_type')) {
    /** Type du moyen de paiement enregistré (card, sepa_debit…) : objet développé, sinon relu chez Stripe. '' si inconnu. */
    function ak_stripe_pm_type(PDO $pdo, $pm): string {
        if (is_array($pm)) return (string)($pm['type'] ?? '');
        $id = ak_stripe_obj_id($pm);
        if ($id === '') return '';
        $r = ak_stripe_api_call($pdo, 'GET', '/payment_methods/' . rawurlencode($id));
        return !empty($r['ok']) ? (string)($r['data']['type'] ?? '') : '';
    }
}

if (!function_exists('ak_stripe_trial_clear')) {
    /**
     * Retire la note « abonnement souscrit pendant l'essai » (organizations.stripe_trial_*) : celle de
     * l'abonnement $sub_id seulement, ou n'importe laquelle ($sub_id null). @return bool une note a été retirée
     */
    function ak_stripe_trial_clear(PDO $pdo, int $org_id, ?string $sub_id): bool {
        if ($org_id <= 0 || !isset(ak_db_columns($pdo, 'organizations')['stripe_trial_sub_id'])) return false;
        try {
            $tax = isset(ak_db_columns($pdo, 'organizations')['stripe_trial_charge_tax_cents']) ? " stripe_trial_charge_tax_cents = NULL," : "";
            $st = $pdo->prepare("UPDATE organizations SET stripe_trial_sub_id = NULL, stripe_trial_charge_at = NULL,
                                        stripe_trial_charge_cents = NULL,$tax stripe_trial_pm_type = NULL
                                 WHERE id = ? AND COALESCE(stripe_trial_sub_id, '') <> ''" . ($sub_id !== null ? " AND stripe_trial_sub_id = ?" : ""));
            $st->execute($sub_id !== null ? [$org_id, $sub_id] : [$org_id]);
            return $st->rowCount() > 0;
        } catch (Throwable $e) {
            error_log('[stripe-sync] note d’essai org #' . $org_id . ' : ' . get_class($e));
            return false;
        }
    }
}

if (!function_exists('ak_stripe_apply_trial_subscription')) {
    /**
     * Abonnement Stripe en période d'essai (« trialing ») sans ligne locale : souscrit pendant l'essai gratuit,
     * premier prélèvement à la fin de l'essai (stripe-create-payment-intent.php, trial_end).
     *   - carte ou mandat SEPA enregistré (default_payment_method) et aucune résiliation : « abonnement souscrit,
     *     essai en cours » noté sur l'association (date et montant du premier prélèvement, moyen enregistré),
     *     e-mail de confirmation la première fois. L'essai continue : aucune ligne d'abonnement, aucune fin
     *     d'essai avant le premier prélèvement réussi (invoice.paid à la fin de l'essai) ;
     *   - moyen pas encore enregistré (page de paiement en cours ou abandonnée) : rien n'est souscrit. Stripe
     *     arrête seul un tel abonnement à la fin de l'essai (trial_settings missing_payment_method=cancel) ;
     *   - résiliation pendant l'essai (portail : fin de période = fin de l'essai) : aucun prélèvement, la note
     *     est retirée, l'association en est informée ; l'essai se termine normalement à sa date ;
     *   - espace fermé ou supprimé : l'abonnement est arrêté chez Stripe (jamais de prélèvement).
     * Appelée sous le verrou de l'association (ak_handle_subscription_event). @return string|null 'trialing' si souscrit
     */
    function ak_stripe_apply_trial_subscription(PDO $pdo, int $org_id, array $sub): ?string {
        $ocols = ak_db_columns($pdo, 'organizations');
        if (!isset($ocols['stripe_trial_sub_id'])) return null;
        $sid = (string)$sub['id'];
        $pm = $sub['default_payment_method'] ?? null;
        $q = $pdo->prepare("SELECT status, stripe_trial_sub_id" . (isset($ocols['deleted_at']) ? ", deleted_at" : ", NULL AS deleted_at") . " FROM organizations WHERE id = ?");
        $q->execute([$org_id]);
        $org = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $marked = trim((string)($org['stripe_trial_sub_id'] ?? ''));

        // Espace fermé ou supprimé, ou suspendu à la main (« Abus », refus…) : jamais de prélèvement, l'abonnement est
        // arrêté chez Stripe. Suspendu : l'association est informée (une fois) qu'aucun montant ne sera prélevé.
        $closed = ($org['status'] ?? '') === 'cancelled' || !empty($org['deleted_at']);
        $blocked = !$closed && ak_stripe_org_blocked_by_hand($pdo, $org_id);
        if ($closed || $blocked) {
            $del = ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode($sid));
            $stopped = !empty($del['ok']) || (int)($del['http_code'] ?? 0) === 404;
            if (!$stopped) {
                error_log('[stripe-sync] org #' . $org_id . ($closed ? ' fermée' : ' suspendue') . ' : abonnement en essai ' . $sid . ' NON arrêté : ' . ($del['error'] ?? '?'));
                ak_stripe_notify_founder($pdo, '⚠️ Abonnement à arrêter dans Stripe',
                    '<p>« ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » est ' . ($closed ? 'fermée' : 'suspendue') . ', mais son abonnement Stripe ' . ak_stripe_h($sid)
                    . ' (souscrit pendant l’essai) n’a pas pu être arrêté. Annulez-le dans Stripe avant la fin de l’essai pour qu’aucun prélèvement n’ait lieu.</p>', $org_id);
                if ($blocked) return null;   // note gardée : la prochaine relecture (cron, webhook) réessaie
            }
            if (ak_stripe_trial_clear($pdo, $org_id, $sid) && $blocked && $stopped && ak_stripe_obj_id($pm) !== '') {
                // Origine : contexte de la requête (cockpit), sinon « l'équipe Assokit, espace suspendu » (ak_stripe_notify_trial_cancelled)
                ak_stripe_notify_trial_cancelled($pdo, $org_id, $sid, true);
            }
            return null;
        }
        if (ak_stripe_obj_id($pm) === '' || !empty($sub['cancel_at_period_end'])) {
            // Pas (ou plus) souscrit : enregistrement de la carte pas fait, ou résiliation pendant l'essai
            if (ak_stripe_trial_clear($pdo, $org_id, $sid) && !empty($sub['cancel_at_period_end'])) {
                ak_stripe_notify_trial_cancelled($pdo, $org_id, $sid, false, ak_resil_load() ? ak_resil_origin_for_sub($pdo, $org_id, $sub, false) : null);
            }
            return null;
        }
        // Jamais deux abonnements : un autre est déjà souscrit (essai) ou payé pour cette association
        $other = function_exists('ak_org_live_stripe_subscription') ? ak_org_live_stripe_subscription($pdo, $org_id) : null;
        if (($marked !== '' && $marked !== $sid) || $other) {
            $known = $marked !== '' && $marked !== $sid ? $marked : (string)$other['stripe_subscription_id'];
            ak_stripe_once($pdo, $org_id, 'double:' . $sid, function () use ($pdo, $org_id, $sid, $known) {
                ak_stripe_notify_founder($pdo, '⚠️ Deux abonnements Stripe pour une association',
                    '<p>L’association n°' . $org_id . ' a deux abonnements Stripe : <strong>' . ak_stripe_h($known) . '</strong> (connu d’Assokit) et <strong>'
                    . ak_stripe_h($sid) . '</strong> (nouveau, en période d’essai).</p><p>Annulez le doublon dans le tableau de bord Stripe (Clients › le client › Abonnements) avant la fin de l’essai.</p>', $org_id);
                return true;
            });
            error_log('[stripe-sync] org #' . $org_id . ' : second abonnement ' . $sid . ' ignoré (en place : ' . $known . ')');
            return null;
        }
        $te = (int)($sub['trial_end'] ?? 0) ?: (int)(ak_stripe_sub_period_end($sub) ?? 0);
        $charge = ak_stripe_sub_charge_cents($sub);
        $pm_type = ak_stripe_pm_type($pdo, $pm);
        ak_db_update($pdo, 'organizations', $org_id, [
            'stripe_trial_sub_id' => $sid,
            'stripe_trial_charge_at' => $te > 0 ? date('Y-m-d H:i:s', $te) : null,
            'stripe_trial_charge_cents' => $charge['cents'],
            'stripe_trial_charge_tax_cents' => $charge['tax_cents'],   // « TTC » d'après l'abonnement, pas l'interrupteur du jour
            'stripe_trial_pm_type' => $pm_type !== '' ? mb_substr($pm_type, 0, 20) : null,
        ]);
        ak_stripe_set_payment_pending($pdo, $org_id, false);
        if ($marked === '') ak_stripe_notify_trial_subscribed($pdo, $org_id, $sid, $te, $charge, $pm_type);
        return 'trialing';
    }
}

if (!function_exists('ak_stripe_org_blocked_by_hand')) {
    /**
     * Association suspendue à la main (cockpit, appli : « Abus », « Fraude »…, ou refusée) : statut « suspended »
     * avec un motif que le paiement ne lève pas (ni fin d'essai, ni impayé : AK_SUSPENSION_TRIAL_REGEX,
     * AK_SUSPENSION_UNPAID_REGEX, ak_end_trial_after_payment). Aucun abonnement ne doit démarrer tant qu'elle dure.
     */
    function ak_stripe_org_blocked_by_hand(PDO $pdo, int $org_id): bool {
        if ($org_id <= 0 || !isset(ak_db_columns($pdo, 'organizations')['suspended_reason'])) return false;
        try {
            $q = $pdo->prepare("SELECT status, suspended_reason FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            $o = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return false;
        }
        $reason = mb_strtolower(trim((string)($o['suspended_reason'] ?? '')));
        if (($o['status'] ?? '') !== 'suspended' || $reason === '') return false;
        $lift = '/' . str_replace('/', '\\/', AK_SUSPENSION_TRIAL_REGEX . '|' . AK_SUSPENSION_UNPAID_REGEX) . '/u';
        return !preg_match($lift, $reason);
    }
}

if (!function_exists('ak_stripe_stop_blocked_trial_sub')) {
    /**
     * Premier prélèvement (fin de l'essai) d'un abonnement souscrit pendant l'essai par une association suspendue à
     * la main depuis : aucun abonnement ne démarre. Il est arrêté chez Stripe, la note est retirée, et le Fondateur
     * est prévenu (une fois) : rembourser le premier mois s'il a été prélevé, sinon vérifier que la première facture
     * est bien annulée. Appelée sous le verrou de l'association (ak_stripe_apply_subscription).
     */
    function ak_stripe_stop_blocked_trial_sub(PDO $pdo, int $org_id, array $sub): void {
        $sid = (string)($sub['id'] ?? '');
        if ($sid === '') return;
        $del = ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode($sid));
        $stopped = !empty($del['ok']) || (int)($del['http_code'] ?? 0) === 404;
        if ($stopped) ak_stripe_trial_clear($pdo, $org_id, $sid);
        $inv = is_array($sub['latest_invoice'] ?? null) ? $sub['latest_invoice'] : [];
        $paid = (string)($inv['status'] ?? '') === 'paid' && (int)($inv['amount_paid'] ?? ($inv['amount_due'] ?? 0)) > 0;
        $amount = ak_format_price_cents((int)($inv['amount_paid'] ?? ($inv['amount_due'] ?? 0)));
        error_log('[stripe-sync] org #' . $org_id . ' suspendue à la main : abonnement d’essai ' . $sid . ($stopped ? ' arrêté' : ' NON arrêté') . ($paid ? ' (premier mois prélevé)' : ''));
        ak_stripe_once($pdo, $org_id, 'bloque:' . $sid . ($stopped ? '' : ':echec'), function () use ($pdo, $org_id, $sid, $stopped, $paid, $amount) {
            ak_stripe_notify_founder($pdo, $paid ? '⚠️ Premier prélèvement à rembourser (association suspendue)' : '⚠️ Abonnement d’une association suspendue',
                '<p>« ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » est suspendue, mais l’abonnement souscrit pendant son essai (' . ak_stripe_h($sid) . ') est arrivé à son premier prélèvement'
                . ($paid ? ', qui a été réglé (' . ak_stripe_h($amount) . ')' : '') . '. Aucun abonnement n’a démarré dans Assokit.</p>'
                . '<p>' . ($stopped ? 'L’abonnement a été arrêté chez Stripe : plus aucun prélèvement. ' : '<strong>L’abonnement n’a pas pu être arrêté : annulez-le dans Stripe (Clients › le client › Abonnements).</strong> ')
                . ($paid ? 'Remboursez ce premier prélèvement dans le tableau de bord Stripe (Paiements › le paiement › Rembourser).'
                         : 'Vérifiez dans Stripe (Factures) que la première facture est annulée ; sinon, annulez-la.') . '</p>', $org_id);
            return true;
        });
    }
}

if (!function_exists('ak_handle_setup_intent_succeeded')) {
    /**
     * setup_intent.succeeded (et retour de la page de paiement en mode « essai ») : la carte ou le mandat SEPA
     * de la SetupIntent devient le moyen de paiement de l'abonnement en essai qui l'attendait (Stripe le fait
     * avec save_default_payment_method=on_subscription ; sinon Assokit le pose), puis l'abonnement est relu et
     * appliqué (« abonnement souscrit, essai en cours »). Lève une RuntimeException si Stripe ne répond pas
     * (le webhook répond 500, Stripe renvoie l'événement). @return string|null abonnement concerné
     */
    function ak_handle_setup_intent_succeeded(PDO $pdo, array $seti): ?string {
        if (($seti['status'] ?? 'succeeded') !== 'succeeded') return null;
        $pm = ak_stripe_obj_id($seti['payment_method'] ?? '');
        $cid = ak_stripe_obj_id($seti['customer'] ?? '');
        if ($pm === '' || $cid === '' || ak_stripe_org_by_customer($pdo, $cid) <= 0) return null;
        $l = ak_stripe_api_call($pdo, 'GET', '/subscriptions', ['customer' => $cid, 'status' => 'trialing', 'limit' => 20]);
        if (empty($l['ok'])) throw new RuntimeException('Stripe injoignable pour lire les abonnements de ' . $cid . ' : ' . ($l['error'] ?? '?'));
        $done = null;
        foreach (($l['data']['data'] ?? []) as $s) {
            $sid = (string)($s['id'] ?? '');
            $psi = ak_stripe_obj_id($s['pending_setup_intent'] ?? '');
            // L'abonnement de CETTE SetupIntent ; une fois celle-ci réussie, Stripe retire pending_setup_intent
            if ($sid === '' || ($psi !== '' && $psi !== (string)($seti['id'] ?? ''))) continue;
            if (ak_stripe_obj_id($s['default_payment_method'] ?? '') === '') {
                $u = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), ['default_payment_method' => $pm], 'ak-trialpm-' . $sid . '-' . $pm);
                if (empty($u['ok'])) throw new RuntimeException('Carte de l’abonnement ' . $sid . ' non posée : ' . ($u['error'] ?? '?'));
            }
            ak_stripe_sync_subscription($pdo, $sid);
            if ($done === null) $done = $sid;
        }
        return $done;
    }
}

if (!function_exists('ak_stripe_trial_move_end')) {
    /**
     * Essai prolongé (ou rouvert) par le Fondateur alors que l'association a souscrit pendant l'essai : la date
     * du premier prélèvement suit chez Stripe (trial_end, sans prorata). Sinon Stripe prélèverait à l'ancienne
     * date et terminerait l'essai avant l'heure. @return string|null raison de l'échec (null : fait, ou rien à faire)
     */
    function ak_stripe_trial_move_end(PDO $pdo, int $org_id, string $end_sql): ?string {
        $card = function_exists('ak_org_trial_card') ? ak_org_trial_card($pdo, $org_id) : null;
        if (!$card) return null;
        $ts = strtotime($end_sql);
        if (!$ts || $ts <= time()) return 'date de fin invalide';
        $err = null;
        $sub = ak_stripe_fetch_subscription($pdo, $card['sub_id'], $err);
        if ($sub === false) return 'Stripe ne répond pas : ' . $err;
        if ($sub === null) { ak_stripe_trial_clear($pdo, $org_id, $card['sub_id']); return null; }
        if (($sub['status'] ?? '') !== 'trialing') {
            // Plus en essai chez Stripe (déjà prélevé, ou arrêté) : la note suit Stripe
            try { ak_stripe_sync_subscription($pdo, $card['sub_id'], $sub); } catch (Throwable $e) {}
            return null;
        }
        $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($card['sub_id']),
            ['trial_end' => $ts, 'proration_behavior' => 'none'], 'ak-trialend-' . $card['sub_id'] . '-' . $ts);
        if (empty($r['ok'])) return (string)($r['error'] ?? 'refus de Stripe');
        $pdo->prepare("UPDATE organizations SET stripe_trial_charge_at = ? WHERE id = ? AND stripe_trial_sub_id = ?")
            ->execute([date('Y-m-d H:i:s', $ts), $org_id, $card['sub_id']]);
        return null;
    }
}

if (!function_exists('ak_stripe_trial_sub_cancel')) {
    /**
     * Annule la souscription faite pendant l'essai, AVANT son premier prélèvement (« Annuler mon abonnement »
     * pendant l'essai, ou formule changée par le Fondateur) : abonnement arrêté tout de suite chez Stripe,
     * rien n'est prélevé, la note est retirée ; l'essai continue jusqu'à sa fin. Jamais un abonnement déjà
     * prélevé (il n'est plus en essai chez Stripe : il est relu et appliqué, et l'annulation est refusée :
     * AK_STRIPE_TRIAL_ALREADY_CHARGED), ni un abonnement dont l'essai est fini et la première facture émise mais pas
     * encore réglée (AK_STRIPE_TRIAL_CHARGE_PENDING : la résiliation sera possible une fois le prélèvement abouti).
     * $notify : confirmation par e-mail à l'association (et alerte au Fondateur). $suspended : annulation parce que
     * le Fondateur suspend ou refuse l'association (e-mail adapté : l'essai ne « continue » pas).
     * @return string|null raison de l'échec (null : annulé, ou rien à annuler)
     */
    function ak_stripe_trial_sub_cancel(PDO $pdo, int $org_id, bool $notify, bool $suspended = false): ?string {
        $card = function_exists('ak_org_trial_card') ? ak_org_trial_card($pdo, $org_id) : null;
        if (!$card) return null;
        $sid = $card['sub_id'];
        $err = null;
        $sub = ak_stripe_fetch_subscription($pdo, $sid, $err);
        if ($sub === false) return 'Stripe ne répond pas (' . $err . ')';
        $status = (string)($sub['status'] ?? 'canceled');
        if ($sub !== null && !in_array($status, ['trialing', 'canceled', 'incomplete_expired'], true)) {
            try { ak_stripe_sync_subscription($pdo, $sid, $sub); } catch (Throwable $e) {}
            // Essai fini chez Stripe, première facture émise mais pas réglée (« active » ou « past_due » le temps
            // du prélèvement, SEPA en cours) : rien n'est encore prélevé, mais plus rien n'est annulable sans frais
            $inv = is_array($sub['latest_invoice'] ?? null) ? $sub['latest_invoice'] : [];
            $unpaid_first = $status === 'active' && $inv && (string)($inv['status'] ?? '') !== 'paid' && (int)($inv['amount_due'] ?? 0) > 0;
            return $unpaid_first ? AK_STRIPE_TRIAL_CHARGE_PENDING : AK_STRIPE_TRIAL_ALREADY_CHARGED;
        }
        if ($sub !== null && $status === 'trialing') {
            $r = ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode($sid));
            if (empty($r['ok']) && (int)($r['http_code'] ?? 0) !== 404) return (string)($r['error'] ?? 'refus de Stripe');
        }
        $cleared = ak_stripe_trial_clear($pdo, $org_id, $sid);
        if ($notify && $cleared) ak_stripe_notify_trial_cancelled($pdo, $org_id, $sid, $suspended);
        return null;
    }
}

if (!function_exists('ak_stripe_trial_charge_label')) {
    /** « 49,99 € » (+ « TTC » si la TVA s'applique) : montant du premier prélèvement, pour les textes. */
    function ak_stripe_trial_charge_label(?int $cents, bool $with_tax): string {
        if ($cents === null) return '';
        return ak_format_price_cents($cents) . ($with_tax ? ' TTC' : '');
    }
}

if (!function_exists('ak_stripe_notify_trial_subscribed')) {
    /**
     * Abonnement souscrit pendant l'essai : confirmation à l'association (aucun prélèvement aujourd'hui, date et
     * montant du premier prélèvement, annulation possible avant sans frais) et alerte au Fondateur. Une fois.
     */
    function ak_stripe_notify_trial_subscribed(PDO $pdo, int $org_id, string $sid, int $charge_ts, array $charge, string $pm_type): void {
        ak_stripe_once($pdo, $org_id, 'souscrit:' . $sid, function () use ($pdo, $org_id, $sid, $charge_ts, $charge, $pm_type) {
            $date = $charge_ts > 0 ? date('d/m/Y', $charge_ts) : '';
            $amount = ak_stripe_trial_charge_label((int)$charge['cents'], (int)$charge['tax_cents'] > 0);
            $how = $pm_type === 'sepa_debit' ? 'Votre mandat de prélèvement SEPA est enregistré' : 'Votre carte est enregistrée';
            // Souscription annuelle (annual-billing-helpers.php) : « puis chaque année » ; mensuelle : texte d'avant
            // (Stripe illisible alors qu'un annuel peut exister : « puis à chaque échéance », jamais « chaque mois » à tort)
            $each = 'chaque mois à la même date';
            if (is_file(__DIR__ . '/annual-billing-helpers.php')) {
                require_once __DIR__ . '/annual-billing-helpers.php';
                $each = ak_annual_each_phrase(ak_annual_stripe_sub_cycle_known($pdo, $sid));
            }
            $sent = ak_stripe_notify_org($pdo, $org_id, '✅ Votre abonnement Assokit est souscrit',
                '<p>Bonjour,</p><p>Merci ! ' . $how . ' pour l’abonnement Assokit de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' ».</p>'
                . '<p><strong>Aucun prélèvement aujourd’hui</strong> : votre essai gratuit continue' . ($date !== '' ? ' jusqu’au <strong>' . ak_stripe_h($date) . '</strong>' : '') . '. '
                . 'Le premier prélèvement' . ($amount !== '' ? ' de <strong>' . ak_stripe_h($amount) . '</strong>' : '') . ' aura lieu ' . ($date !== '' ? 'le ' . ak_stripe_h($date) . ', ' : '') . 'à la fin de votre essai, puis ' . $each . '.</p>'
                // Rappel J-3 : même règle que cron-trial-check (§ 2 bis), qui ne rappelle pas une souscription faite
                // moins de 3 jours avant le prélèvement
                . ($charge_ts - time() > 3 * 86400 ? '<p>Nous vous enverrons un rappel par e-mail 3 jours avant ce premier prélèvement.</p>' : '')
                . '<p><strong>Sans engagement</strong> : annulez à tout moment depuis « Mon abonnement », sans frais'
                . ($date !== '' ? ' avant le ' . ak_stripe_h($date) : ' avant le premier prélèvement') . '.</p>',
                'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
            ak_stripe_notify_founder($pdo, '📝 Abonnement souscrit pendant l’essai',
                '<p>« ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » a souscrit l’abonnement Assokit pendant son essai (' . ak_stripe_h($sid) . ', '
                . ($pm_type === 'sepa_debit' ? 'mandat SEPA' : 'carte') . ' enregistré' . ($pm_type === 'sepa_debit' ? '' : 'e') . ').</p>'
                . '<p>Premier prélèvement' . ($amount !== '' ? ' de ' . ak_stripe_h($amount) : '') . ($date !== '' ? ' le ' . ak_stripe_h($date) : '') . ', à la fin de l’essai.</p>', $org_id);
            return $sent;
        });
    }
}

if (!function_exists('ak_stripe_notify_trial_cancelled')) {
    /**
     * Souscription annulée pendant l'essai, avant tout prélèvement : confirmation à l'association (aucun
     * prélèvement, l'essai continue jusqu'à sa fin, puis accès limité) et alerte au Fondateur. Une fois.
     * $origin : qui ou quoi l'a annulée (comme ak_stripe_notify_resiliation) ; null : contexte de la requête (page
     * « Annuler », cockpit), sinon, pour une suspension, « l'équipe Assokit » sans personne (appli Fondateur,
     * relecture de Stripe : la personne n'est pas transmise), sinon « non identifiée ».
     */
    function ak_stripe_notify_trial_cancelled(PDO $pdo, int $org_id, string $sid, bool $suspended = false, ?array $origin = null): void {
        ak_stripe_once($pdo, $org_id, 'annul-essai:' . $sid, function () use ($pdo, $org_id, $sid, $suspended, $origin) {
            if (!$origin && $suspended && ak_resil_load() && !ak_resil_context()) $origin = ak_resil_team_origin('suspension');
            $o = ak_resil_pick($origin);
            // Suspension faite au cockpit (contexte de la requête) : « (espace suspendu) » dans les deux e-mails
            if ($o && $suspended && ($o['kind'] ?? '') === 'fondateur_cockpit') $o['note'] = 'suspension';
            if ($o) ak_resil_journal($pdo, $org_id, $o, 'abonnement_annulation_essai', $sid, mb_substr('annul-essai:' . $sid, 0, 60), ['suspension' => $suspended]);
            if ($suspended) {
                // Espace suspendu (ou refusé) par le Fondateur pendant l'essai : la carte enregistrée ne sera pas prélevée
                $sent = ak_stripe_notify_org($pdo, $org_id, 'Votre abonnement Assokit est annulé : aucun prélèvement',
                    '<p>Bonjour,</p><p>L’espace Assokit de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » est suspendu. L’abonnement souscrit pendant votre essai est donc annulé.</p>'
                    . '<p><strong>Aucun prélèvement n’aura lieu</strong> sur le moyen de paiement enregistré. Vos données sont conservées.</p>'
                    . ($o ? ak_resil_org_html($o, 'annulation') : '')
                    . '<p>Pour toute question, écrivez-nous depuis la page Contact. Si votre espace est rouvert, vous pourrez souscrire de nouveau.</p>',
                    'Nous contacter', 'https://assokit.fr/contact');
                ak_stripe_notify_founder($pdo, '🛑 Souscription annulée (association suspendue)',
                    '<p>« ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » a été suspendue pendant son essai : l’abonnement souscrit pendant l’essai (' . ak_stripe_h($sid) . ') est annulé chez Stripe, aucun prélèvement.</p>'
                    . ($o ? ak_resil_founder_html($o, 'Annulée par') : ''), $org_id);
                return $sent;
            }
            $q = $pdo->prepare("SELECT trial_ends_at FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            $end = (string)$q->fetchColumn();
            $end_fr = $end !== '' && strtotime($end) > time() ? date('d/m/Y', strtotime($end)) : '';
            $sent = ak_stripe_notify_org($pdo, $org_id, 'Annulation de votre abonnement Assokit enregistrée',
                '<p>Bonjour,</p><p>Nous confirmons l’annulation de l’abonnement Assokit souscrit pendant l’essai de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' ».</p>'
                . ($o ? ak_resil_org_html($o, 'annulation') : '')
                . '<p><strong>Aucun prélèvement n’aura lieu.</strong> ' . ($end_fr !== '' ? 'Votre essai gratuit continue jusqu’au <strong>' . ak_stripe_h($end_fr) . '</strong> ; ensuite, votre' : 'Votre')
                . ' association passe en accès limité (plan Démarrage) et vos données sont conservées.</p>'
                . '<p>Vous pouvez souscrire de nouveau à tout moment depuis la page « Mon abonnement ».</p>',
                'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
            ak_stripe_notify_founder($pdo, '🛑 Souscription annulée pendant l’essai',
                '<p>L’abonnement souscrit par « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » pendant son essai (' . ak_stripe_h($sid) . ') est annulé : aucun prélèvement.</p>'
                . ($o ? ak_resil_founder_html($o, 'Annulée par') : ''), $org_id);
            return $sent;
        });
    }
}

if (!function_exists('ak_stripe_clear_overdue_notes')) {
    /** Retard réglé : notes de relance de l'épisode terminé effacées (le prochain retard sera relancé). */
    function ak_stripe_clear_overdue_notes(PDO $pdo, int $row_id): void {
        if (!isset(ak_db_columns($pdo, 'asso_subscriptions')['notes'])) return;
        try {
            $pdo->prepare("UPDATE asso_subscriptions
                           SET notes = NULLIF(TRIM(REGEXP_REPLACE(COALESCE(notes, ''), '\\\\|(grace_expired_notified|overdue_mail_retry|overdue_mail_sent)\\\\|[0-9: -]*', '')), '')
                           WHERE id = ?")->execute([$row_id]);
        } catch (Throwable $e) {
            error_log('[stripe-sync] notes de relance #' . $row_id . ' : ' . get_class($e));
        }
    }
}

if (!function_exists('ak_handle_invoice_paid')) {
    /**
     * invoice.paid : facture enregistrée ; abonnement actif. Abonnement pas encore connu ici (premier
     * paiement, customer.subscription.updated pas encore reçu ou perdu) : relu chez Stripe et appliqué.
     */
    function ak_handle_invoice_paid(PDO $pdo, array $invoice): void {
        ak_handle_invoice_upsert($pdo, $invoice);
        $sub_id = ak_stripe_invoice_sub_id($invoice);
        if (!$sub_id) return;
        // Facture de l'option Site internet : jamais de fin d'essai ni de conversion de la formule
        if (function_exists('ak_stripe_is_site_invoice') && ak_stripe_is_site_invoice($pdo, $invoice)) {
            ak_site_handle_stripe_invoice($pdo, $invoice, 'paid');
            return;
        }

        $o = $pdo->prepare("SELECT id, org_id, status FROM asso_subscriptions WHERE stripe_subscription_id = ? ORDER BY id DESC LIMIT 1");
        $o->execute([$sub_id]);
        $row = $o->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$row || in_array((string)$row['status'], ['pending_payment', 'overdue'], true)) {
            // L'état de l'abonnement chez Stripe fait foi (payé : actif ; une facture plus ancienne payée en
            // retard ne réactive pas un abonnement arrêté depuis)
            ak_stripe_sync_subscription($pdo, $sub_id);
            $o->execute([$sub_id]);
            $row = $o->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$row) return;
        // Ligne passée à la main sur un plan que Stripe ne facture pas : ce paiement ne convertit rien
        if (!ak_stripe_row_off_stripe_plan($pdo, (int)$row['id']) && $row['status'] === 'active') {
            ak_end_trial_after_payment($pdo, (int)$row['org_id'], $sub_id, (int)($invoice['amount_paid'] ?? 0) > 0);
        }
    }
}

if (!function_exists('ak_stripe_stamp_late_conversion')) {
    /**
     * Date de conversion d'un essai dont le premier prélèvement (fin d'essai) a été refusé puis réglé en retard :
     * notée au paiement, une seule fois. Seulement pour un abonnement Stripe issu d'un essai (trial_end), dont
     * l'essai a pris fin après la mise en service du suivi (trial_conversion_since) et il y a moins de 60 jours
     * (relances de Stripe + tolérance) : une ancienne conversion qui sort d'un impayé n'est pas recomptée.
     */
    function ak_stripe_stamp_late_conversion(PDO $pdo, int $org_id, array $sub): void {
        try {
            if ($org_id <= 0 || !isset(ak_db_columns($pdo, 'organizations')['trial_converted_at'])) return;
            $trial_end = (int)($sub['trial_end'] ?? 0);
            if ($trial_end <= 0 || $trial_end < time() - 60 * 86400 || $trial_end > time()) return;
            $since = function_exists('ak_stripe_config_get') ? (string)ak_stripe_config_get($pdo, 'trial_conversion_since', '') : '';
            $since_ts = $since !== '' ? strtotime($since) : false;
            if ($since_ts && $trial_end < $since_ts) return;
            $pdo->prepare("UPDATE organizations SET trial_converted_at = NOW() WHERE id = ? AND trial_converted_at IS NULL")->execute([$org_id]);
        } catch (Throwable $e) { error_log('[stripe-sync] conversion après retard: ' . get_class($e)); }
    }
}

if (!function_exists('ak_end_trial_after_payment')) {
    /**
     * Fin de l'essai gratuit quand l'association paie : association et abonnement « historique »
     * repassent actifs, la ligne d'essai est close ; sur un vrai paiement ($paid : facture réglée, ou
     * abonnement qui devient actif), une suspension à la main pour impayé est levée. Jamais bloquant.
     */
    function ak_end_trial_after_payment(PDO $pdo, int $org_id, string $paid_stripe_sub_id, bool $paid = false): void {
        if ($org_id <= 0) return;
        ak_stripe_set_payment_pending($pdo, $org_id, false);
        // Abonnement souscrit pendant l'essai : son premier prélèvement a eu lieu (ou a été refusé), plus de
        // « carte enregistrée, premier prélèvement le … »
        ak_stripe_trial_clear($pdo, $org_id, null);
        try {
            // Association en essai, ou suspendue à la fin de l'essai (cron d'essai : sans motif, ou motif
            // « Fin de l'essai », « Essai terminé ») : elle repasse active, sans motif. Une suspension
            // décidée par le support pendant l'essai (« Abus », « Fraude »…) reste en place : le paiement
            // ne la lève pas. Une suspension pour impayé se lève sur un vrai paiement seulement ($paid).
            $ocols = ak_db_columns($pdo, 'organizations');
            if (isset($ocols['suspended_reason'])) {
                $lift = AK_SUSPENSION_TRIAL_REGEX . ($paid ? '|' . AK_SUSPENSION_UNPAID_REGEX : '');
                $pdo->prepare("UPDATE organizations SET status = 'active', suspended_reason = NULL
                               WHERE id = ? AND trial_ends_at IS NOT NULL
                                 AND (status = 'trial'
                                      OR (status = 'suspended' AND (TRIM(COALESCE(suspended_reason, '')) = ''
                                                                    OR LOWER(suspended_reason) REGEXP ?)))")
                    ->execute([$org_id, $lift]);
            } else {
                $pdo->prepare("UPDATE organizations SET status = 'active'
                               WHERE id = ? AND trial_ends_at IS NOT NULL AND status IN ('trial', 'suspended')")
                    ->execute([$org_id]);
            }
            // Date de conversion (cockpit fondateur, entonnoir des essais ; migration 2026-12-05) : notée une
            // fois, avant que la fin d'essai ne soit effacée, et SEULEMENT sur un vrai paiement ($paid) : un premier
            // prélèvement refusé (impayé) n'est pas une conversion ; s'il est réglé plus tard, la date est notée
            // à ce moment-là (ak_stripe_stamp_late_conversion). Sans la colonne (migration pas passée) : rien.
            if ($paid && isset(ak_db_columns($pdo, 'organizations')['trial_converted_at'])) {
                try {
                    $pdo->prepare("UPDATE organizations SET trial_converted_at = NOW()
                                   WHERE id = ? AND trial_ends_at IS NOT NULL AND trial_converted_at IS NULL")->execute([$org_id]);
                } catch (Throwable $e) { error_log('[stripe-sync] date de conversion org: ' . get_class($e)); }
            }
            // La fin d'essai est effacée quel que soit le statut : c'est le signe « converti ».
            $pdo->prepare("UPDATE organizations SET trial_ends_at = NULL WHERE id = ? AND trial_ends_at IS NOT NULL")->execute([$org_id]);
        } catch (Throwable $e) { error_log('[stripe-sync] fin essai org: ' . get_class($e)); }
        try {
            // Suspension à la main pour impayé : levée par le paiement, comme l'annonce la page de connexion.
            $ocols = ak_db_columns($pdo, 'organizations');
            if ($paid && isset($ocols['suspended_reason'])) {
                $pdo->prepare("UPDATE organizations SET status = 'active', suspended_reason = NULL
                               WHERE id = ? AND status = 'suspended' AND trial_ends_at IS NULL"
                               . (isset($ocols['deleted_at']) ? " AND deleted_at IS NULL" : "") . "
                                 AND LOWER(COALESCE(suspended_reason, '')) REGEXP ?")
                    ->execute([$org_id, AK_SUSPENSION_UNPAID_REGEX]);
            }
        } catch (Throwable $e) { error_log('[stripe-sync] levée suspension impayé: ' . get_class($e)); }
        try {
            $pdo->prepare("UPDATE subscriptions SET status = 'active' WHERE org_id = ? AND status IN ('trial', 'suspended')")->execute([$org_id]);
        } catch (Throwable $e) { error_log('[stripe-sync] fin essai subscriptions: ' . get_class($e)); }
        try {
            // Lignes d'essai restantes (statut « trial », ou plan d'essai écrit « active » quand l'ENUM n'a pas
            // « trial »), et Démarrage d'un essai terminé : l'abonnement payé devient la seule ligne vivante
            $pdo->prepare("UPDATE asso_subscriptions SET status = 'cancelled'
                           WHERE org_id = ? AND status IN ('trial', 'active')
                             AND (status = 'trial' OR plan_id IN (SELECT p.id FROM asso_plans p WHERE " . ak_plan_trial_sql($pdo) . "))
                             AND (stripe_subscription_id IS NULL OR stripe_subscription_id <> ?)")
                ->execute([$org_id, $paid_stripe_sub_id]);
        } catch (Throwable $e) { error_log('[stripe-sync] fin essai ligne d\'essai: ' . get_class($e)); }
        try {
            // Formule gratuite Démarrage restée active (essai terminé, ou ancien abonnement arrêté) : l'abonnement
            // payé la remplace, une seule ligne active (sans index unique par association, il en restait deux)
            $pdo->prepare("UPDATE asso_subscriptions SET status = 'cancelled'
                           WHERE org_id = ? AND status = 'active'
                             AND plan_id IN (SELECT p.id FROM asso_plans p WHERE p.slug = 'demarrage')
                             AND (stripe_subscription_id IS NULL OR stripe_subscription_id <> ?)
                             AND EXISTS (SELECT 1 FROM (SELECT id FROM asso_subscriptions WHERE org_id = ? AND stripe_subscription_id = ? AND status = 'active') x)")
                ->execute([$org_id, $paid_stripe_sub_id, $org_id, $paid_stripe_sub_id]);
        } catch (Throwable $e) { error_log('[stripe-sync] fin ligne Démarrage: ' . get_class($e)); }
        ak_org_sync_plan_label($pdo, $org_id);
    }
}

if (!function_exists('ak_stripe_row_off_stripe_plan')) {
    /**
     * La ligne d'abonnement est-elle sur un plan que Stripe ne facture pas : essai, gratuit, Sur-mesure /
     * sur devis, plan sans prix Stripe (ak_plan_off_stripe_sql, trial-helpers.php) ? Le Fondateur y a
     * passé ce client à la main : Stripe facture encore l'ancienne formule et ne décide plus du statut.
     */
    function ak_stripe_row_off_stripe_plan(PDO $pdo, int $row_id): bool {
        try {
            $st = $pdo->prepare("SELECT 1 FROM asso_subscriptions s JOIN asso_plans p ON p.id = s.plan_id WHERE s.id = ? AND " . ak_plan_off_stripe_sql($pdo));
            $st->execute([$row_id]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ak_handle_invoice_failed')) {
    /**
     * invoice.payment_failed / invoice.payment_action_required : facture enregistrée ; échéance d'un
     * abonnement déjà payé refusée (ou qui demande une confirmation 3-D Secure) → « en retard » avec
     * AK_STRIPE_GRACE_DAYS jours de tolérance, e-mail à l'association (une fois par facture) et alerte
     * au Fondateur. Un premier paiement refusé à la souscription (subscription_create) n'est pas un impayé
     * (aucune ligne, aucune relance). Le premier prélèvement d'un abonnement souscrit pendant l'essai, refusé à
     * la fin de l'essai, en est un : l'association a souscrit (ligne « en retard », essai terminé, tolérance).
     */
    function ak_handle_invoice_failed(PDO $pdo, array $invoice, bool $action_required = false): void {
        ak_handle_invoice_upsert($pdo, $invoice);
        $sub_id = ak_stripe_invoice_sub_id($invoice);
        if (!$sub_id) return;
        // Facture de l'option Site internet : retard du site (mise hors ligne après la tolérance), jamais de la formule
        if (function_exists('ak_stripe_is_site_invoice') && ak_stripe_is_site_invoice($pdo, $invoice)) {
            ak_site_handle_stripe_invoice($pdo, $invoice, 'failed', $action_required);
            return;
        }
        $org_id = ak_stripe_org_by_customer($pdo, $invoice['customer'] ?? '');

        if (($invoice['billing_reason'] ?? '') === 'subscription_create') {
            // Premier paiement refusé (carte refusée, SEPA rejeté) : plus de prélèvement en cours
            if ($org_id > 0) ak_stripe_set_payment_pending($pdo, $org_id, false);
            return;
        }

        // Facture d'un CHANGEMENT de formule facturé tout de suite (montée d'un abonnement annuel, passage du mois à
        // l'année : always_invoice + pending_if_incomplete). Refusée ou en attente de 3-D Secure, la mise à jour reste
        // EN ATTENTE chez Stripe et l'abonnement reste actif, formule et année déjà payées comprises : ce n'est pas
        // une échéance impayée. Abonnement relu chez Stripe : mise à jour en attente, ou abonnement actif / en essai
        // → facture enregistrée (ci-dessus) et alerte au Fondateur, ni retard, ni tolérance, ni e-mail d'impayé.
        // Abonnement passé « past_due » (ancien réglage allow_incomplete) : parcours d'impayé habituel ci-dessous.
        // Stripe illisible : exception, le webhook répond 500 et Stripe renvoie l'événement plus tard.
        if (($invoice['billing_reason'] ?? '') === 'subscription_update') {
            $err = null;
            $live_sub = ak_stripe_fetch_subscription($pdo, $sub_id, $err);
            if ($live_sub === false) throw new RuntimeException('Stripe injoignable pour relire ' . $sub_id . ' (facture de changement de formule) : ' . $err);
            if (is_array($live_sub) && (!empty($live_sub['pending_update']) || in_array((string)($live_sub['status'] ?? ''), ['active', 'trialing'], true))) {
                if ($org_id > 0) ak_stripe_notify_change_unpaid($pdo, $org_id, $sub_id, $invoice, $action_required, !empty($live_sub['pending_update']));
                return;
            }
        }

        // Premier prélèvement d'un abonnement souscrit pendant l'essai (fin de l'essai), pas encore connu ici :
        // l'abonnement est relu chez Stripe (en retard de paiement : la ligne naît « en retard », l'essai se termine)
        $known = $pdo->prepare("SELECT 1 FROM asso_subscriptions WHERE stripe_subscription_id = ? LIMIT 1");
        $known->execute([$sub_id]);
        if (!$known->fetchColumn() && $org_id > 0) {
            ak_stripe_set_payment_pending($pdo, $org_id, false);   // prélèvement SEPA de fin d'essai rejeté
            ak_stripe_sync_subscription($pdo, $sub_id);
        }

        // Les nouvelles tentatives de Stripe ne repoussent pas la fin de la période de grâce déjà ouverte.
        // Jamais sur une ligne passée sur un plan que Stripe ne facture pas (voir ak_stripe_row_off_stripe_plan).
        $grace_end = date('Y-m-d H:i:s', strtotime('+' . AK_STRIPE_GRACE_DAYS . ' days'));
        $upd = $pdo->prepare("
            UPDATE asso_subscriptions
            SET grace_period_end = IF(status = 'overdue' AND grace_period_end IS NOT NULL, grace_period_end, ?),
                status = 'overdue'" . (isset(ak_db_columns($pdo, 'asso_subscriptions')['updated_at']) ? ", updated_at = NOW()" : "") . "
            WHERE stripe_subscription_id = ?
              AND status IN ('active', 'overdue')
              AND (plan_id IS NULL OR plan_id NOT IN (SELECT p.id FROM asso_plans p WHERE " . ak_plan_off_stripe_sql($pdo) . "))
        ");
        $upd->execute([$grace_end, $sub_id]);
        // Seulement si une ligne d'abonnement payé est bien passée « en retard »
        $q = $pdo->prepare("SELECT COUNT(*) FROM asso_subscriptions WHERE stripe_subscription_id = ? AND status = 'overdue'");
        $q->execute([$sub_id]);
        if ((int)$q->fetchColumn() < 1 || $org_id <= 0) return;

        ak_stripe_notify_overdue($pdo, $org_id, $sub_id, $invoice, $action_required);
    }
}

if (!function_exists('ak_stripe_notify_change_unpaid')) {
    /**
     * Facture d'un changement de formule (montée annuelle, passage à l'année) refusée ou en attente de 3-D Secure :
     * alerte au Fondateur seulement, une fois par facture (l'association a déjà vu « Paiement à confirmer : rien ne
     * change » et la page de paiement de Stripe). Aucun e-mail à l'association, aucun retard de paiement.
     */
    function ak_stripe_notify_change_unpaid(PDO $pdo, int $org_id, string $sub_id, array $invoice, bool $action_required, bool $pending): void {
        $inv_id = (string)($invoice['id'] ?? '');
        if ($org_id <= 0 || $inv_id === '') return;
        ak_stripe_once($pdo, $org_id, 'changement:' . $inv_id, function () use ($pdo, $org_id, $invoice, $sub_id, $action_required, $pending) {
            $amount = ak_format_price_cents((int)($invoice['amount_due'] ?? 0));
            $url = (string)($invoice['hosted_invoice_url'] ?? '');
            $url_ok = $url !== '' && preg_match('~^https://([a-z0-9-]+\.)*stripe\.com/~i', $url);
            ak_stripe_notify_founder($pdo, $action_required ? '💳 Changement de formule : paiement à confirmer (3-D Secure)' : '💳 Changement de formule : paiement refusé',
                '<p>La facture du changement de formule de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » (' . ak_stripe_h($amount) . ', abonnement ' . ak_stripe_h($sub_id) . ') '
                . ($action_required ? 'attend une confirmation 3-D Secure' : 'a été refusée') . '.</p>'
                . '<p>' . ($pending ? 'Le changement reste en attente chez Stripe (23 h au plus) : tant que la facture n’est pas réglée, rien ne change, l’association garde sa formule et sa période déjà payée.'
                                    : 'L’abonnement reste actif chez Stripe : l’association garde sa formule et sa période déjà payée.')
                . ' Elle n’est pas « en retard de paiement » et ne reçoit aucun e-mail d’impayé.</p>'
                . ($url_ok ? '<p>Lien de paiement à lui transmettre si elle le souhaite : <a href="' . ak_stripe_h($url) . '">' . ak_stripe_h($url) . '</a></p>' : ''), $org_id);
            return true;
        });
    }
}

if (!function_exists('ak_stripe_notify_overdue')) {
    /**
     * Échéance refusée (ou en attente d'une confirmation 3-D Secure) d'un abonnement payé par carte : e-mail
     * « à régulariser » à l'association et alerte au Fondateur, une seule fois par facture. La date de fin de
     * tolérance est celle de la ligne d'abonnement (grace_period_end).
     */
    function ak_stripe_notify_overdue(PDO $pdo, int $org_id, string $sub_id, array $invoice, bool $action_required): void {
        $inv_id = (string)($invoice['id'] ?? '');
        if ($org_id <= 0 || $inv_id === '') return;
        ak_stripe_once($pdo, $org_id, 'echec:' . $inv_id, function () use ($pdo, $org_id, $invoice, $sub_id, $action_required) {
            $q = $pdo->prepare("SELECT grace_period_end FROM asso_subscriptions WHERE stripe_subscription_id = ? ORDER BY id DESC LIMIT 1");
            $q->execute([$sub_id]);
            $ge = (string)$q->fetchColumn();
            $until = $ge !== '' && strtotime($ge) ? date('d/m/Y', strtotime($ge)) : '';
            $amount = ak_format_price_cents((int)($invoice['amount_due'] ?? 0));
            $why = $action_required
                ? 'Votre banque demande de confirmer le paiement (3-D Secure) de votre abonnement Assokit (' . $amount . ').'
                : 'Le prélèvement de votre abonnement Assokit (' . $amount . ') a été refusé par votre banque.';
            $sent = ak_stripe_notify_org($pdo, $org_id, '⚠️ Paiement de votre abonnement Assokit à régulariser',
                '<p>Bonjour,</p><p>' . ak_stripe_h($why) . '</p>'
                . '<p>Vous gardez l’accès complet à Assokit' . ($until !== '' ? ' jusqu’au <strong>' . ak_stripe_h($until) . '</strong>' : '')
                . ' : réglez la facture ou changez de carte depuis la page « Mon abonnement », le paiement est relancé tout de suite.</p>'
                . '<p>Sans régularisation' . ($until !== '' ? ' d’ici là' : '') . ', l’Assistant IA et la diffusion d’e-mails seront bloqués, puis, si les nouvelles tentatives de prélèvement échouent aussi, l’abonnement sera arrêté (accès limité, plan Démarrage). Vos données restent conservées.</p>',
                'Régulariser mon abonnement', 'https://assokit.fr/mon-asso-plan');
            ak_stripe_notify_founder($pdo, $action_required ? '💳 Paiement à confirmer (3-D Secure)' : '💳 Paiement refusé',
                '<p>L’échéance de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » (' . ak_stripe_h($amount) . ', abonnement ' . ak_stripe_h($sub_id) . ') a été '
                . ($action_required ? 'bloquée en attente de confirmation 3-D Secure' : 'refusée') . '. '
                . 'L’association est « en retard de paiement »' . ($until !== '' ? ' jusqu’au ' . ak_stripe_h($until) : '') . ' ; Stripe retente le prélèvement.</p>', $org_id);
            return $sent;
        });
    }
}

if (!function_exists('ak_handle_invoice_upsert')) {
    /** INSERT/UPDATE de la facture dans asso_invoices_stripe (une ligne par facture). */
    function ak_handle_invoice_upsert(PDO $pdo, array $invoice): void {
        $invoice_id = (string)($invoice['id'] ?? '');
        if ($invoice_id === '') return;
        $customer_id = ak_stripe_obj_id($invoice['customer'] ?? '');
        $org_id = ak_stripe_org_by_customer($pdo, $customer_id);
        if ($org_id <= 0) return;
        $cols = ak_db_columns($pdo, 'asso_invoices_stripe');
        if (!$cols) throw new RuntimeException('table asso_invoices_stripe absente : lancez la migration 2026-10-28-stripe-mise-en-service.sql');

        // Montant : payé, sinon dû (brouillon, paiement refusé : amount_paid vaut 0, pas null)
        $amount = (int)($invoice['amount_paid'] ?? 0);
        if ($amount <= 0) $amount = (int)($invoice['amount_due'] ?? ($invoice['total'] ?? 0));
        // TVA : « tax » (API 2024-06-20), sinon la somme de total_taxes (versions plus récentes)
        $tax = $invoice['tax'] ?? null;
        if ($tax === null && !empty($invoice['total_taxes']) && is_array($invoice['total_taxes'])) {
            $tax = array_sum(array_map(fn($t) => (int)($t['amount'] ?? 0), $invoice['total_taxes']));
        }
        $data = [
            'org_id' => $org_id,
            'stripe_invoice_id' => $invoice_id,
            'stripe_customer_id' => $customer_id,
            'stripe_subscription_id' => ak_stripe_invoice_sub_id($invoice),
            'invoice_number' => ($invoice['number'] ?? '') !== '' ? (string)$invoice['number'] : null,
            'billing_reason' => ($invoice['billing_reason'] ?? '') !== '' ? (string)$invoice['billing_reason'] : null,
            'amount_cents' => $amount,
            'tax_cents' => (int)($tax ?? 0),
            'currency' => strtolower((string)($invoice['currency'] ?? 'eur')),
            'status' => (string)($invoice['status'] ?? 'open'),
            'hosted_invoice_url' => $invoice['hosted_invoice_url'] ?? null,
            'invoice_pdf_url' => $invoice['invoice_pdf'] ?? null,
            'paid_at' => !empty($invoice['status_transitions']['paid_at']) ? date('Y-m-d H:i:s', (int)$invoice['status_transitions']['paid_at']) : null,
            'due_date' => !empty($invoice['due_date']) ? date('Y-m-d', (int)$invoice['due_date']) : null,
            'period_start' => !empty($invoice['period_start']) ? date('Y-m-d H:i:s', (int)$invoice['period_start']) : null,
            'period_end' => !empty($invoice['period_end']) ? date('Y-m-d H:i:s', (int)$invoice['period_end']) : null,
            'description' => isset($invoice['description']) ? mb_substr((string)$invoice['description'], 0, 255) : null,
            'stripe_livemode' => array_key_exists('livemode', $invoice) ? (!empty($invoice['livemode']) ? 1 : 0) : null,
        ];
        // Seulement les colonnes présentes. Le numéro légal et la période n'existent qu'à la finalisation :
        // invoice.created (brouillon) arrive sans eux, invoice.finalized / invoice.paid les complètent
        // (jamais effacés par un événement plus pauvre). Un événement plus ancien (facture « open » reçue
        // après « paid ») ne fait pas revenir une facture payée en arrière.
        $names = []; $vals = []; $sets = [];
        foreach ($data as $k => $v) {
            if (!isset($cols[$k])) continue;
            $names[] = "`$k`"; $vals[] = ak_db_fit($cols, $k, $v);
            if ($k === 'org_id' || $k === 'stripe_invoice_id') continue;
            if ($k === 'status') $sets[] = "status = IF(status IN ('paid', 'void', 'uncollectible') AND VALUES(status) IN ('draft', 'open'), status, VALUES(status))";
            elseif (in_array($k, ['amount_cents', 'tax_cents', 'currency'], true)) $sets[] = "`$k` = VALUES(`$k`)";
            else $sets[] = "`$k` = COALESCE(VALUES(`$k`), `$k`)";
        }
        if (isset($cols['updated_at'])) $sets[] = 'updated_at = NOW()';
        $sql = "INSERT INTO asso_invoices_stripe (" . implode(', ', $names) . ") VALUES (" . implode(', ', array_fill(0, count($names), '?')) . ")
                ON DUPLICATE KEY UPDATE " . implode(', ', $sets);
        $pdo->prepare($sql)->execute($vals);
    }
}

if (!function_exists('ak_stripe_drop_unpaid_attempt')) {
    /**
     * Tentative de paiement par carte jamais aboutie (premier paiement abandonné ou refusé) : la ligne
     * « pending_payment » éventuelle est retirée, avec ses add-ons (jamais un domaine offert). Si la
     * suppression est refusée (contrainte), la ligne est close « cancelled » sans période payée.
     */
    function ak_stripe_drop_unpaid_attempt(PDO $pdo, int $row_id): void {
        try {
            $pdo->prepare("UPDATE asso_subscription_addons SET status = 'cancelled' WHERE subscription_id = ?")->execute([$row_id]);
        } catch (Throwable $e) { /* table d'add-ons absente */ }
        try {
            $pdo->prepare("DELETE FROM asso_subscriptions WHERE id = ? AND status = 'pending_payment'")->execute([$row_id]);
        } catch (Throwable $e) {
            error_log('[stripe-sync] tentative non payée #' . $row_id . ' : ' . get_class($e));
            ak_db_update($pdo, 'asso_subscriptions', $row_id, ['status' => 'cancelled', 'current_period_end' => null],
                ['cancelled_at' => 'NOW()', 'updated_at' => 'NOW()']);
        }
    }
}

if (!function_exists('ak_handle_customer_updated')) {
    /**
     * customer.updated : nouvelle carte par défaut du client (portail Stripe « Changer ma carte »). Les
     * abonnements créés par Assokit gardent LEUR carte (save_default_payment_method=on_subscription),
     * qui passe avant celle du client : sans cette mise à jour, les relances de Stripe repartaient sur
     * l'ancienne carte. La nouvelle carte devient celle de chaque abonnement en vigueur (et de l'abonnement
     * souscrit pendant l'essai : premier prélèvement à la fin de l'essai) ; une échéance restée impayée est
     * relancée tout de suite.
     */
    function ak_handle_customer_updated(PDO $pdo, array $customer, array $previous): void {
        if (!array_key_exists('invoice_settings', $previous)) return;
        $pm = ak_stripe_obj_id($customer['invoice_settings']['default_payment_method'] ?? '');
        if ($pm === '') return;
        $org_id = ak_stripe_org_by_customer($pdo, $customer['id'] ?? '');
        if ($org_id <= 0) return;
        // Abonnement souscrit pendant l'essai (pas encore de ligne) : la nouvelle carte sera celle du premier
        // prélèvement, à la fin de l'essai (sinon Stripe prélèverait l'ancienne, enregistrée sur l'abonnement)
        $trial_card = function_exists('ak_org_trial_card') ? ak_org_trial_card($pdo, $org_id) : null;
        if ($trial_card) {
            $tsid = $trial_card['sub_id'];
            $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($tsid), ['default_payment_method' => $pm], 'ak-pm-' . $tsid . '-' . $pm);
            if (!empty($r['ok'])) {
                try { ak_stripe_sync_subscription($pdo, $tsid); } catch (Throwable $e) { error_log('[stripe-sync] carte de l\'essai ' . $tsid . ' : ' . $e->getMessage()); }
            } else {
                error_log('[stripe-sync] carte de l\'abonnement souscrit pendant l\'essai ' . $tsid . ' : ' . ($r['error'] ?? '?'));
            }
        }
        $st = $pdo->prepare("SELECT id, status, stripe_subscription_id FROM asso_subscriptions
                             WHERE org_id = ? AND COALESCE(stripe_subscription_id, '') <> '' AND status IN ('active', 'overdue')");
        $st->execute([$org_id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (string)$row['stripe_subscription_id'];
            $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), ['default_payment_method' => $pm], 'ak-pm-' . $sid . '-' . $pm);
            if (empty($r['ok'])) {
                error_log('[stripe-sync] carte de l\'abonnement ' . $sid . ' : ' . ($r['error'] ?? '?'));
                continue;
            }
            if ($row['status'] !== 'overdue') continue;
            // Échéance impayée : nouvelle tentative avec la nouvelle carte (Stripe envoie ensuite invoice.paid)
            $cols = ak_stripe_invoice_cols($pdo);
            $q = $pdo->prepare("SELECT stripe_invoice_id FROM asso_invoices_stripe WHERE org_id = ? AND stripe_subscription_id = ? AND status = 'open'"
                . (isset($cols['billing_reason']) ? " AND COALESCE(billing_reason, '') <> 'subscription_create'" : '') . " ORDER BY id DESC LIMIT 1");
            $q->execute([$org_id, $sid]);
            $inv = (string)$q->fetchColumn();
            if ($inv === '') continue;
            $pay = ak_stripe_api_call($pdo, 'POST', '/invoices/' . rawurlencode($inv) . '/pay', [], 'ak-pay-' . $inv . '-' . $pm);
            if (!empty($pay['ok']) && ($pay['data']['status'] ?? '') === 'paid') {
                ak_handle_invoice_paid($pdo, $pay['data']);
            } else {
                error_log('[stripe-sync] nouvelle tentative ' . $inv . ' : ' . ($pay['error'] ?? 'non payée'));
            }
        }
        // Abonnement de l'option Site internet (distinct, même client) : même carte, échéance impayée relancée
        if (function_exists('ak_site_stripe_customer_pm')) ak_site_stripe_customer_pm($pdo, $org_id, $pm);
    }
}

if (!function_exists('ak_handle_customer_deleted')) {
    /** customer.deleted : client supprimé dans Stripe, le prochain paiement en recrée un (plus de « No such customer »). */
    function ak_handle_customer_deleted(PDO $pdo, array $customer): void {
        $cid = (string)($customer['id'] ?? '');
        if ($cid === '') return;
        $pdo->prepare("UPDATE organizations SET stripe_customer_id = NULL WHERE stripe_customer_id = ?")->execute([$cid]);
    }
}

if (!function_exists('ak_handle_charge_event')) {
    /** charge.refunded / charge.dispute.created : alerte au Fondateur (rien ne change côté association). */
    function ak_handle_charge_event(PDO $pdo, array $obj, string $type): void {
        $customer = $obj['customer'] ?? '';
        if ($type === 'charge.dispute.created') {
            $charge = $obj['charge'] ?? '';
            $amount = ak_format_price_cents((int)($obj['amount'] ?? 0));
            ak_stripe_notify_founder($pdo, '🚨 Contestation de paiement (litige)',
                '<p>Un paiement de ' . ak_stripe_h($amount) . ' est contesté auprès de la banque (paiement ' . ak_stripe_h(ak_stripe_obj_id($charge)) . ', motif : '
                . ak_stripe_h((string)($obj['reason'] ?? '?')) . ').</p><p>Répondez dans le tableau de bord Stripe (Paiements › Litiges) avant la date limite indiquée.</p>', null);
            return;
        }
        $org_id = ak_stripe_org_by_customer($pdo, $customer);
        $amount = ak_format_price_cents((int)($obj['amount_refunded'] ?? 0));
        ak_stripe_notify_founder($pdo, '↩️ Remboursement Stripe',
            '<p>' . ak_stripe_h($amount) . ' remboursés' . ($org_id ? ' à « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' »' : '')
            . ' (paiement ' . ak_stripe_h((string)($obj['id'] ?? '')) . ').</p><p>L’abonnement n’est pas modifié : pour l’arrêter, annulez-le dans Stripe ou depuis le cockpit.</p>', $org_id ?: null);
    }
}

if (!function_exists('ak_stripe_on_first_payment')) {
    /** Premier paiement réussi : e-mail de bienvenue à l'association, alerte au Fondateur. */
    function ak_stripe_on_first_payment(PDO $pdo, int $org_id, ?int $plan_id, array $sub): void {
        ak_stripe_once($pdo, $org_id, 'actif:' . (string)$sub['id'], function () use ($pdo, $org_id, $plan_id, $sub) {
            $plan = 'Assokit';
            try {
                if ($plan_id) {
                    $q = $pdo->prepare("SELECT slug, name FROM asso_plans WHERE id = ?");
                    $q->execute([$plan_id]);
                    $p = $q->fetch(PDO::FETCH_ASSOC);
                    if ($p) $plan = ak_plan_label($p['slug'], $p['name']);
                }
            } catch (Throwable $e) {}
            $end = ak_stripe_sub_period_end($sub);
            $sepa = false;
            $pm_types = $sub['latest_invoice']['payment_intent']['payment_method_types'] ?? [];
            if (is_array($pm_types) && $pm_types === ['sepa_debit']) $sepa = true;
            // Formule annuelle (annual-billing-helpers.php) : « chaque année », « fin de l'année payée » ; mensuelle : texte d'avant
            $cw = ['each' => 'chaque mois', 'period' => 'du mois payé'];
            if (is_file(__DIR__ . '/annual-billing-helpers.php')) {
                require_once __DIR__ . '/annual-billing-helpers.php';
                $cw = ak_annual_words(ak_annual_sub_cycle($pdo, $sub));
            }
            $sent = ak_stripe_notify_org($pdo, $org_id, '✅ Votre abonnement Assokit est actif',
                '<p>Bonjour,</p><p>Merci ! Votre paiement est confirmé : le plan <strong>' . ak_stripe_h($plan) . '</strong> est actif pour « '
                . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' ».</p>'
                . '<p>Le renouvellement est automatique ' . $cw['each'] . ($end ? ' (prochaine échéance le ' . date('d/m/Y', $end) . ')' : '')
                . '. Vos factures sont disponibles à tout moment dans « Mon abonnement › Mes factures ».</p>'
                . ($cw['each'] === 'chaque année'
                    ? '<p>Vous pouvez résilier à tout moment : la résiliation prend effet à la fin de l’année payée. Nous vous rappelons chaque échéance par e-mail au moins un mois avant.</p>'
                    : '<p>Sans engagement : vous pouvez résilier à tout moment, la résiliation prend effet à la fin du mois payé.</p>'),
                'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
            ak_stripe_notify_founder($pdo, '🎉 Nouvel abonnement payé',
                '<p>« ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » vient de payer le plan ' . ak_stripe_h($plan) . ' (abonnement ' . ak_stripe_h((string)$sub['id']) . ').</p>', $org_id);
            return $sent;
        });
    }
}

if (!function_exists('ak_resil_load')) {
    /**
     * Origine des résiliations (resiliation-origine-helpers.php : qui ou quoi, date et heure de Paris), chargée
     * seulement au moment d'écrire un e-mail de résiliation. Fichier absent (déploiement partiel) : false, et les
     * e-mails partent comme avant, sans la phrase d'origine.
     */
    function ak_resil_load(): bool {
        if (function_exists('ak_resil_origin_for_sub')) return true;
        if (!is_file(__DIR__ . '/resiliation-origine-helpers.php')) return false;
        require_once __DIR__ . '/resiliation-origine-helpers.php';
        return function_exists('ak_resil_origin_for_sub');
    }
}

if (!function_exists('ak_resil_pick')) {
    /** Origine à écrire : celle donnée par l'appelant, sinon le contexte de la requête, sinon « non identifiée ». */
    function ak_resil_pick(?array $origin): ?array {
        if (!ak_resil_load()) return null;
        return $origin ?: (ak_resil_context() ?: ak_resil_unknown());
    }
}

if (!function_exists('ak_stripe_notify_resiliation')) {
    /**
     * Résiliation programmée (page « Annuler mon abonnement », portail Stripe, ou résiliation d'un abonnement
     * payé hors Stripe) : confirmation à l'association sur un support durable (e-mail, avec la date de fin)
     * et alerte au Fondateur. Une seule fois par abonnement et par échéance. $ref : identifiant Stripe
     * (sub_…) ou « manuel-<ligne> » ; $end : fin d'accès 'Y-m-d H:i:s'. $offered : abonnement offert (rien n'a
     * jamais été facturé) : ni « période payée » ni « aucun nouveau prélèvement » dans l'e-mail.
     * $origin : qui ou quoi l'a demandée (resiliation-origine-helpers.php) ; null : contexte de la requête,
     * sinon « origine non identifiée ». Écrite dans les deux e-mails et au journal assokit_activity_log.
     */
    function ak_stripe_notify_resiliation(PDO $pdo, int $org_id, string $ref, ?string $end, bool $offered = false, ?array $origin = null): void {
        $end_fr = $end && strtotime($end) ? date('d/m/Y', strtotime($end)) : '';
        $cle = 'resil:' . $ref . ':' . ($end ? date('Ymd', strtotime($end)) : '-');
        ak_stripe_once($pdo, $org_id, $cle, function () use ($pdo, $org_id, $ref, $end, $end_fr, $offered, $origin, $cle) {
            $o = ak_resil_pick($origin);
            if ($o) ak_resil_journal($pdo, $org_id, $o, 'abonnement_resiliation', $ref, mb_substr($cle, 0, 60), ['fin' => $end ? substr($end, 0, 10) : null]);
            $sent = ak_stripe_notify_org($pdo, $org_id, 'Résiliation de votre abonnement Assokit enregistrée',
                '<p>Bonjour,</p><p>Nous confirmons la résiliation de l’abonnement Assokit de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' ».</p>'
                . ($o ? ak_resil_org_html($o, 'resiliation') : '')
                . '<p>Vous gardez votre formule' . ($offered ? ' offerte' : '') . ' et toutes ses fonctionnalités '
                . ($end_fr !== '' ? 'jusqu’au <strong>' . ak_stripe_h($end_fr) . '</strong>' : ($offered ? 'jusqu’à la fin de la période en cours' : 'jusqu’à la fin de la période payée'))
                . ($offered ? '. ' : ' : aucun nouveau prélèvement n’aura lieu. ') . 'Ensuite, votre association passe en accès limité (plan Démarrage) ; vos données sont conservées.</p>'
                . '<p>Vous pouvez reprendre Assokit à tout moment depuis la page « Mon abonnement ».</p>',
                'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
            ak_stripe_notify_founder($pdo, '🛑 Résiliation programmée',
                '<p>L’abonnement de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » est résilié (' . ak_stripe_h($ref) . ')'
                . ($end_fr !== '' ? ' : accès jusqu’au ' . ak_stripe_h($end_fr) : '') . '.</p>'
                . ($o ? ak_resil_founder_html($o, 'Résiliée par') : ''), $org_id);
            return $sent;
        });
    }
}

if (!function_exists('ak_stripe_notify_stop')) {
    /**
     * Abonnement arrêté sans résiliation de l'association : fin des relances après des paiements refusés
     * ($unpaid), arrêt depuis Stripe, ou « Arrêter mon abonnement » sur un retard. E-mail à l'association
     * (date, effets, comment reprendre), une seule fois par abonnement. $end : fin d'accès.
     * $origin : qui ou quoi l'a arrêté (comme ak_stripe_notify_resiliation). $alert_founder : alerte au Fondateur
     * dans le même envoi unique (page « Arrêter mon abonnement » : le webhook, qui trouve la ligne déjà arrêtée,
     * n'en envoie pas ; le webhook garde sa propre alerte « Abonnement Stripe arrêté »).
     */
    function ak_stripe_notify_stop(PDO $pdo, int $org_id, string $ref, ?string $end, bool $unpaid, ?array $origin = null, bool $alert_founder = false): void {
        ak_stripe_once($pdo, $org_id, 'arret:' . $ref, function () use ($pdo, $org_id, $ref, $end, $unpaid, $origin, $alert_founder) {
            $later = $end && strtotime($end) > time() + 3600;
            $end_fr = $later ? date('d/m/Y', strtotime($end)) : '';
            $o = ak_resil_pick($origin);
            if ($o) ak_resil_journal($pdo, $org_id, $o, 'abonnement_arret', $ref, mb_substr('arret:' . $ref, 0, 60), ['impaye' => $unpaid, 'fin' => $end ? substr($end, 0, 10) : null]);
            $sent = ak_stripe_notify_org($pdo, $org_id, 'Votre abonnement Assokit est arrêté',
                '<p>Bonjour,</p><p>L’abonnement Assokit de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » est arrêté'
                . ($unpaid ? ' : les paiements de la dernière échéance n’ont pas pu être prélevés' : '') . '. Aucun nouveau prélèvement n’aura lieu.</p>'
                . ($o ? ak_resil_org_html($o, 'arret') : '')
                . '<p>' . ($end_fr !== '' ? 'Vous gardez l’accès complet jusqu’au <strong>' . ak_stripe_h($end_fr) . '</strong>, puis votre association passe'
                                         : 'Votre association passe dès maintenant')
                . ' en accès limité (plan Démarrage) ; vos données sont conservées.</p>'
                . '<p>Pour continuer à utiliser Assokit, choisissez une formule à tout moment depuis la page « Mon abonnement ».</p>',
                'Reprendre Assokit', 'https://assokit.fr/mon-asso-plan');
            if ($alert_founder) {
                ak_stripe_notify_founder($pdo, '🛑 Abonnement arrêté',
                    '<p>L’abonnement de « ' . ak_stripe_h(ak_stripe_org_name($pdo, $org_id)) . ' » est arrêté (' . ak_stripe_h($ref) . ')'
                    . ($unpaid ? ' après des paiements refusés' : ' alors qu’un paiement était en retard') . ' : plus aucun prélèvement, plan Démarrage '
                    . ($end_fr !== '' ? 'le ' . ak_stripe_h($end_fr) : 'dès maintenant') . '.</p>'
                    . ($o ? ak_resil_founder_html($o, 'Arrêté par') : ''), $org_id);
            }
            return $sent;
        });
    }
}

if (!function_exists('ak_stripe_once')) {
    /**
     * Exécute $fn une seule fois pour ($org_id, $key) : carnet cron_envois (job « stripe »), comme les
     * rappels des crons. Carnet absent : exécuté (mieux vaut un e-mail en double qu'aucun).
     * $fn qui renvoie false (aucun e-mail parti : Resend indisponible) : la réservation est rendue, le
     * prochain envoi de l'événement par Stripe (ou une nouvelle tentative) réessaie, comme les crons d'essai.
     */
    function ak_stripe_once(PDO $pdo, int $org_id, string $key, callable $fn): void {
        $ok = true;
        $booked = false;
        $cle = mb_substr($key, 0, 60);
        try {
            $st = $pdo->prepare("INSERT IGNORE INTO cron_envois (job, org_id, cle) VALUES ('stripe', ?, ?)");
            $st->execute([max(0, $org_id), $cle]);
            $ok = $booked = $st->rowCount() === 1;
        } catch (Throwable $e) {
            $ok = true;
        }
        if (!$ok) return;
        $res = null;
        try { $res = $fn(); } catch (Throwable $e) { error_log('[stripe-sync] envoi ' . $key . ' : ' . get_class($e) . ' ' . $e->getMessage()); $res = false; }
        if ($res === false && $booked) {
            try {
                $pdo->prepare("DELETE FROM cron_envois WHERE job = 'stripe' AND org_id = ? AND cle = ?")->execute([max(0, $org_id), $cle]);
            } catch (Throwable $e) {}
        }
    }
}

if (!function_exists('ak_stripe_org_name')) {
    function ak_stripe_org_name(PDO $pdo, int $org_id): string {
        try {
            $q = $pdo->prepare("SELECT name FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            return (string)($q->fetchColumn() ?: ('Association n°' . $org_id));
        } catch (Throwable $e) {
            return 'Association n°' . $org_id;
        }
    }
}

if (!function_exists('ak_stripe_notify_org')) {
    /**
     * E-mail à l'association : adresse de facturation et administrateurs actifs (chacun une fois).
     * Jamais bloquant : un échec est noté dans le journal PHP. true si au moins un e-mail est parti
     * (ou s'il n'y a personne à prévenir : rien à réessayer).
     */
    function ak_stripe_notify_org(PDO $pdo, int $org_id, string $subject, string $content_html, ?string $cta_label = null, ?string $cta_url = null): bool {
        try {
            @require_once __DIR__ . '/resend-helper.php';
            if (!function_exists('send_transactional_email')) return false;
            $to = [];
            $q = $pdo->prepare("SELECT billing_email FROM organizations WHERE id = ?");
            $q->execute([$org_id]);
            $be = trim((string)$q->fetchColumn());
            if ($be !== '') $to[] = strtolower($be);
            $a = $pdo->prepare("SELECT email FROM users WHERE org_id = ? AND role = 'admin' AND is_active = 1");
            $a->execute([$org_id]);
            foreach ($a->fetchAll(PDO::FETCH_COLUMN) as $e) $to[] = strtolower(trim((string)$e));
            $to = array_values(array_unique(array_filter($to, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
            $html = function_exists('email_wrap') ? email_wrap($subject, $content_html, $cta_label, $cta_url) : $content_html;
            $sent = !$to;
            foreach ($to as $dest) {
                $r = send_transactional_email($dest, $subject, $html, ['tag' => 'stripe_abonnement']);
                if (empty($r['success'])) error_log('[stripe-sync] e-mail org #' . $org_id . ' : ' . ($r['error'] ?? 'échec'));
                else $sent = true;
            }
            return $sent;
        } catch (Throwable $e) {
            error_log('[stripe-sync] e-mail org #' . $org_id . ' : ' . get_class($e));
            return false;
        }
    }
}

if (!function_exists('ak_stripe_notify_founder')) {
    /** Alerte au Fondateur : e-mail (ak_founder_emails) et cloche du cockpit. Jamais bloquant. */
    function ak_stripe_notify_founder(PDO $pdo, string $subject, string $content_html, ?int $org_id): void {
        try {
            @require_once __DIR__ . '/resend-helper.php';
            $link = $org_id ? '/super-admin/associations?id=' . (int)$org_id : '/fondateur-stripe-config';
            if (function_exists('send_transactional_email')) {
                $html = function_exists('email_wrap') ? email_wrap($subject, $content_html, 'Ouvrir le cockpit', 'https://assokit.fr' . $link) : $content_html;
                foreach (ak_founder_emails() as $dest) {
                    send_transactional_email($dest, '[Stripe] ' . $subject, $html, ['tag' => 'stripe_fondateur']);
                }
            }
            @require_once __DIR__ . '/notification-helpers.php';
            if (function_exists('ak_notif_create') && function_exists('ak_founder_user_ids')) {
                $text = trim(html_entity_decode(strip_tags(str_replace('</p>', ' ', $content_html)), ENT_QUOTES, 'UTF-8'));
                foreach (ak_founder_user_ids($pdo) as $uid) {
                    ak_notif_create($pdo, (int)$uid, 'stripe', $subject, mb_substr($text, 0, 240), $link);
                }
            }
        } catch (Throwable $e) {
            error_log('[stripe-sync] alerte fondateur : ' . get_class($e) . ' ' . $e->getMessage());
        }
    }
}

/* =============================================================================================
 * Option « Site internet Assokit » : abonnement Stripe distinct (même client que la formule)
 * Aiguillage au début d'ak_handle_subscription_event (webhook et relectures), puis dans
 * ak_handle_invoice_paid / ak_handle_invoice_failed après l'enregistrement de la facture.
 * Pour un abonnement de site, JAMAIS : ak_end_trial_after_payment, ak_stripe_on_first_payment,
 * ak_sub_expire_cancelled, ak_org_sync_plan_label, ak_stripe_sub_items, ni écriture dans asso_subscriptions.
 * ============================================================================================= */

if (!function_exists('ak_site_sync_load')) {
    /** Fonctions de facturation du site (site-billing-helpers.php), chargées à la demande. */
    function ak_site_sync_load(): bool {
        if (!function_exists('aksb_row') && is_file(__DIR__ . '/site-billing-helpers.php')) require_once __DIR__ . '/site-billing-helpers.php';
        return function_exists('aksb_row') && function_exists('ak_site_billing_ready');
    }
}

if (!function_exists('ak_site_stripe_price_ids')) {
    /**
     * Prix Stripe de l'option (créés par « Configurer Stripe automatiquement », relevés au passage en mode réel) :
     * ['monthly' => price_…, 'setup' => price_…], ou null si l'un des deux manque (K6 : commande par virement).
     */
    function ak_site_stripe_price_ids(PDO $pdo): ?array {
        try {
            $m = trim((string)ak_stripe_config_get($pdo, 'site_monthly_price_id', ''));
            $s = trim((string)ak_stripe_config_get($pdo, 'site_setup_price_id', ''));
        } catch (Throwable $e) {
            return null;
        }
        if (!preg_match('/^price_[A-Za-z0-9_]+$/', $m) || !preg_match('/^price_[A-Za-z0-9_]+$/', $s)) return null;
        return ['monthly' => $m, 'setup' => $s];
    }
}

if (!function_exists('ak_site_stripe_row')) {
    /** Ligne asso_site_subscriptions d'un abonnement Stripe (sub_…), ou null. */
    function ak_site_stripe_row(PDO $pdo, string $stripe_sub_id): ?array {
        if ($stripe_sub_id === '' || !ak_site_sync_load() || !ak_site_billing_ready($pdo)) return null;
        try {
            $q = $pdo->prepare("SELECT * FROM asso_site_subscriptions WHERE stripe_subscription_id = ? ORDER BY id DESC LIMIT 1");
            $q->execute([$stripe_sub_id]);
            return $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('ak_site_stripe_row_org')) {
    function ak_site_stripe_row_org(PDO $pdo, string $stripe_sub_id): int {
        $row = ak_site_stripe_row($pdo, $stripe_sub_id);
        return $row ? (int)$row['org_id'] : 0;
    }
}

if (!function_exists('ak_stripe_is_site_sub')) {
    /**
     * Cet abonnement Stripe est-il celui de l'option Site internet ? metadata ak_kind=site, OU un élément au
     * produit / prix du site, OU identifiant connu dans asso_site_subscriptions.
     */
    function ak_stripe_is_site_sub(PDO $pdo, array $sub): bool {
        if (($sub['metadata']['ak_kind'] ?? '') === 'site') return true;
        $ids = ak_site_stripe_price_ids($pdo);
        foreach (($sub['items']['data'] ?? []) as $item) {
            $price = $item['price'] ?? ($item['plan'] ?? []);
            $pid = is_array($price) ? (string)($price['id'] ?? '') : (string)$price;
            $prod = is_array($price) ? ak_stripe_obj_id($price['product'] ?? '') : '';
            if ($prod === AK_STRIPE_SITE_PRODUCT_ID) return true;
            if ($ids && $pid !== '' && in_array($pid, $ids, true)) return true;
        }
        return ak_site_stripe_row($pdo, (string)($sub['id'] ?? '')) !== null;
    }
}

if (!function_exists('ak_stripe_is_site_invoice')) {
    /** Cette facture Stripe est-elle une facture de l'abonnement du site ? */
    function ak_stripe_is_site_invoice(PDO $pdo, array $invoice): bool {
        $meta = $invoice['subscription_details']['metadata'] ?? ($invoice['parent']['subscription_details']['metadata'] ?? []);
        if (is_array($meta) && ($meta['ak_kind'] ?? '') === 'site') return true;
        $sid = ak_stripe_invoice_sub_id($invoice);
        if ($sid !== null && ak_site_stripe_row($pdo, $sid) !== null) return true;
        $ids = ak_site_stripe_price_ids($pdo);
        foreach (($invoice['lines']['data'] ?? []) as $line) {
            $price = $line['price'] ?? ($line['plan'] ?? ($line['pricing']['price_details']['price'] ?? null));
            $pid = is_array($price) ? (string)($price['id'] ?? '') : (string)$price;
            $prod = is_array($price) ? ak_stripe_obj_id($price['product'] ?? '') : (string)($line['pricing']['price_details']['product'] ?? '');
            if ($prod === AK_STRIPE_SITE_PRODUCT_ID) return true;
            if ($ids && $pid !== '' && in_array($pid, $ids, true)) return true;
        }
        return false;
    }
}

if (!function_exists('ak_site_apply_stripe_subscription')) {
    /**
     * État d'un abonnement Stripe du site appliqué à sa ligne asso_site_subscriptions (sous le verrou site_<org>) :
     *   - incomplete : rien (paiement pas encore abouti) ;
     *   - incomplete_expired, ou arrêt avant tout paiement : commande « abandoned » ;
     *   - active au premier paiement : ligne « active », started_at, commitment_end_at = date(billing_cycle_anchor)
     *     + 12 mois (K5), current_period_end, setup_paid_at ; metadata commitment_end posée chez Stripe si absente ;
     *     e-mails une seule fois ;
     *   - past_due / unpaid : « overdue », tolérance AK_SITE_GRACE_DAYS jours ; retour à active : site remis en ligne
     *     s'il avait été retiré pour impayé ;
     *   - canceled : « ended », site mis hors ligne (« ended ») ;
     *   - association fermée ou supprimée : abonnement arrêté chez Stripe (DELETE).
     * cancel_at / cancel_at_period_end font foi pour cancel_effective_on. Garde-fou du portail : une résiliation en
     * fin de période demandée pendant l'engagement est reportée à la fin de l'engagement (cancel_at).
     * @return string|null état local appliqué
     */
    function ak_site_apply_stripe_subscription(PDO $pdo, int $org_id, array $sub, string $event_type): ?string {
        if (!ak_site_sync_load()) return null;
        $sid = (string)($sub['id'] ?? '');
        $st = (string)($sub['status'] ?? '');
        if ($event_type === 'customer.subscription.deleted' && $st !== 'incomplete_expired') $st = 'canceled';
        $row = ak_site_stripe_row($pdo, $sid);
        // Création enregistrée chez Stripe mais pas encore ici (réponse perdue) : rattachée par metadata[site_sub_id]
        if (!$row && ($hint = (int)($sub['metadata']['site_sub_id'] ?? 0)) > 0) {
            $c = aksb_row($pdo, $hint);
            if ($c && (int)$c['org_id'] === $org_id && $c['payment_mode'] === 'stripe' && (string)($c['stripe_subscription_id'] ?? '') === '') {
                aksb_update($pdo, $hint, ['stripe_subscription_id' => $sid]);
                $row = aksb_row($pdo, $hint);
            }
        }
        if (!$row) {
            if (in_array($st, ['active', 'past_due', 'unpaid'], true)) {
                aksb_once($pdo, $org_id, 'site_inconnu:' . $sid, function () use ($pdo, $org_id, $sid) {
                    aksb_notify_founder($pdo, $org_id, '⚠️ Abonnement Site internet inconnu',
                        '<p>Stripe signale un abonnement de l’option Site internet (' . aksb_h($sid) . ') pour « ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' », sans commande correspondante dans Assokit.</p>'
                        . '<p>Vérifiez-le dans le tableau de bord Stripe (annulez-le et remboursez s’il s’agit d’un doublon).</p>');
                    return true;
                });
            }
            return null;
        }
        if ((int)$row['org_id'] !== $org_id) {
            error_log('[stripe-sync] site : abonnement ' . $sid . ' rattaché à l’association #' . $row['org_id'] . ', client de #' . $org_id . ' : ignoré');
            return null;
        }
        $rid = (int)$row['id'];
        $before = (string)$row['status'];
        $site_id = (int)($row['site_id'] ?? 0);
        $livemode = array_key_exists('livemode', $sub) ? (!empty($sub['livemode']) ? 1 : 0) : null;
        $cpe_ts = ak_stripe_sub_period_end($sub);
        $cpe = $cpe_ts ? date('Y-m-d', $cpe_ts) : null;

        // Association fermée ou supprimée : aucun site facturé sur un espace fermé
        $oc = ak_db_columns($pdo, 'organizations');
        $oq = $pdo->prepare("SELECT status" . (isset($oc['deleted_at']) ? ", deleted_at" : ", NULL AS deleted_at") . " FROM organizations WHERE id = ?");
        $oq->execute([$org_id]);
        $org = $oq->fetch(PDO::FETCH_ASSOC) ?: [];
        if (($org['status'] ?? '') === 'cancelled' || !empty($org['deleted_at'])) {
            if (!in_array($st, ['canceled', 'incomplete_expired'], true)) {
                $del = ak_stripe_api_call($pdo, 'DELETE', '/subscriptions/' . rawurlencode($sid));
                if (empty($del['ok']) && (int)($del['http_code'] ?? 0) !== 404) error_log('[stripe-sync] site ' . $sid . ' (association fermée) NON arrêté : ' . ($del['error'] ?? '?'));
            }
            if (in_array($before, ['pending_payment', 'active', 'overdue'], true)) {
                $new = $before === 'pending_payment' ? 'abandoned' : 'ended';
                aksb_update($pdo, $rid, ['status' => $new, 'end_reason' => $new === 'abandoned' ? 'abandoned' : 'org_closed', 'ended_at' => date('Y-m-d H:i:s')]);
                aksb_log($pdo, $site_id, $org_id, null, $new, ['sub_id' => $rid, 'reason' => 'org_closed']);
                aksb_site_offline($pdo, $org_id, 'org_closed');
                return $new;
            }
            return $before;
        }

        if ($st === 'incomplete' || $st === 'paused') return $before;

        if ($st === 'incomplete_expired' || ($st === 'canceled' && $before === 'pending_payment')) {
            if ($before === 'pending_payment') {
                aksb_update($pdo, $rid, ['status' => 'abandoned', 'end_reason' => 'abandoned', 'ended_at' => date('Y-m-d H:i:s')]);
                aksb_log($pdo, $site_id, $org_id, null, 'abandoned', ['sub_id' => $rid, 'stripe' => $st]);
                return 'abandoned';
            }
            return $before;
        }

        if ($st === 'canceled') {
            if (!in_array($before, ['active', 'overdue'], true)) return $before;
            $requested = !empty($row['cancel_effective_on']);
            $reason = $before === 'overdue' && !$requested ? 'unpaid' : ($requested ? 'cancelled' : 'founder');
            aksb_update($pdo, $rid, ['status' => 'ended', 'end_reason' => $reason, 'ended_at' => date('Y-m-d H:i:s'), 'current_period_end' => $cpe ?? $row['current_period_end']]);
            aksb_log($pdo, $site_id, $org_id, null, 'ended', ['sub_id' => $rid, 'reason' => $reason, 'stripe' => $sid]);
            aksb_site_offline($pdo, $org_id, 'ended');
            if (!$requested) {
                aksb_once($pdo, $org_id, 'site_arret:' . $sid, function () use ($pdo, $org_id, $reason) {
                    $sent = aksb_notify_org($pdo, $org_id, 'Votre option Site internet est arrêtée',
                        '<p>Bonjour,</p><p>L’option Site internet de « ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' » est arrêtée'
                        . ($reason === 'unpaid' ? ' : les paiements de la dernière échéance n’ont pas pu être prélevés' : '') . '. Aucun nouveau prélèvement n’aura lieu.</p>'
                        . '<p>Votre site a été mis hors ligne ; son contenu reste conservé. Votre formule Assokit n’est pas concernée.</p>'
                        . '<p>Pour remettre votre site en ligne, commandez de nouveau l’option depuis « Mon abonnement ».</p>',
                        'Mon abonnement', 'https://assokit.fr/mon-asso-plan');
                    aksb_notify_founder($pdo, $org_id, '🛑 Site internet arrêté par Stripe',
                        '<p>L’abonnement Stripe du site de « ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' » est arrêté' . ($reason === 'unpaid' ? ' après des paiements refusés' : '') . ' : site mis hors ligne.</p>');
                    return $sent;
                });
            }
            return 'ended';
        }

        if (!in_array($st, ['active', 'trialing', 'past_due', 'unpaid'], true)) return $before;
        if (in_array($before, ['ended', 'abandoned'], true)) {
            // Arrêtée ici (fondateur) mais encore vivante chez Stripe : l'arrêt n'a pas abouti
            error_log('[stripe-sync] site : abonnement ' . $sid . ' encore ' . $st . ' chez Stripe alors que la ligne #' . $rid . ' est ' . $before);
            return $before;
        }

        // Premier paiement
        if ($before === 'pending_payment') {
            $anchor = (int)($sub['billing_cycle_anchor'] ?? 0) ?: ((int)($sub['start_date'] ?? 0) ?: time());
            $months = max(1, (int)$row['commitment_months']);
            $commit = date('Y-m-d', aksb_add_months_ts($anchor, $months));
            $paid_ts = (int)($sub['latest_invoice']['status_transitions']['paid_at'] ?? 0) ?: time();
            $data = ['status' => 'active', 'started_at' => date('Y-m-d H:i:s', $paid_ts), 'setup_paid_at' => date('Y-m-d H:i:s', $paid_ts),
                     'commitment_end_at' => $commit, 'current_period_end' => $cpe, 'grace_period_end' => null];
            if ($livemode !== null) $data['stripe_livemode'] = $livemode;
            aksb_update($pdo, $rid, $data);
            // Fin d'engagement notée chez Stripe une seule fois (pas de boucle d'événements)
            if (empty($sub['metadata']['commitment_end'])) {
                $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), ['metadata[commitment_end]' => $commit], 'ak-site-commit-' . $sid . '-' . $commit);
                if (empty($r['ok'])) error_log('[stripe-sync] site ' . $sid . ' metadata commitment_end : ' . ($r['error'] ?? '?'));
            }
            aksb_after_first_payment($pdo, $rid, null);
            $row = aksb_row($pdo, $rid) ?: $row;
            $before = 'active';
        }

        $data = [];
        if ($cpe !== null && $cpe !== (string)$row['current_period_end']) $data['current_period_end'] = $cpe;
        if ($livemode !== null && (string)$row['stripe_livemode'] !== (string)$livemode) $data['stripe_livemode'] = $livemode;

        // Garde-fou du portail Stripe (résiliation « en fin de période » pendant l'engagement) : reportée à la fin
        // de l'engagement, une seule fois (seulement si la valeur diffère)
        $commit = !empty($row['commitment_end_at']) ? substr((string)$row['commitment_end_at'], 0, 10) : '';
        if (!empty($sub['cancel_at_period_end']) && $commit !== '' && $cpe !== null && $cpe < $commit) {
            $ts = aksb_stripe_cancel_at_ts($sub, $row);
            if ((string)($row['cancel_effective_on'] ?? '') === date('Y-m-d', $ts)) {
                // Déjà reportée (événement plus ancien reçu après le report) : la fin d'engagement reste la date d'effet
                $sub['cancel_at'] = $ts;
                $sub['cancel_at_period_end'] = false;
            } elseif ((int)($sub['cancel_at'] ?? 0) !== $ts) {
                $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), ['cancel_at' => (string)$ts, 'proration_behavior' => 'none']);
                if (!empty($r['ok'])) {
                    $sub['cancel_at'] = $ts;
                    $sub['cancel_at_period_end'] = false;
                    aksb_once($pdo, $org_id, 'site_garde:' . $rid . ':' . date('Ymd', $ts), function () use ($pdo, $org_id, $row, $ts) {
                        return aksb_notify_org($pdo, $org_id, 'Votre option Site internet reste active jusqu’à la fin de l’engagement',
                            '<p>Bonjour,</p><p>Vous avez demandé la résiliation de l’option Site internet depuis l’espace de paiement. Elle est enregistrée, '
                            . 'mais l’option comporte un engagement de ' . (int)$row['commitment_months'] . ' mois : la résiliation prendra effet le <strong>'
                            . aksb_h(date('d/m/Y', $ts)) . '</strong>, à la fin de votre engagement.</p>'
                            . '<p>Votre site reste en ligne et facturé jusqu’à cette date, puis il sera mis hors ligne ; son contenu restera conservé. Votre formule Assokit n’est pas concernée.</p>',
                            'Voir mon option', 'https://assokit.fr/mon-asso-plan-site#resiliation');
                    });
                } else {
                    error_log('[stripe-sync] site ' . $sid . ' garde-fou de l’engagement : ' . ($r['error'] ?? '?'));
                    aksb_notify_founder($pdo, $org_id, '⚠️ Site internet résilié avant la fin de l’engagement',
                        '<p>« ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' » a résilié l’option Site internet dans le portail Stripe pendant son engagement, et la date n’a pas pu être reportée au '
                        . aksb_h(aksb_fr($commit)) . ' : corrigez la date de résiliation dans Stripe (abonnement ' . aksb_h($sid) . ').</p>');
                }
            }
        }

        // Résiliation programmée : Stripe fait foi (posée sur la page, dans le portail, ou annulée dans le portail)
        $cancel_ts = !empty($sub['cancel_at']) ? (int)$sub['cancel_at'] : (!empty($sub['cancel_at_period_end']) && $cpe_ts ? $cpe_ts : 0);
        $eff = $cancel_ts ? date('Y-m-d', $cancel_ts) : null;
        $had = !empty($row['cancel_effective_on']) ? substr((string)$row['cancel_effective_on'], 0, 10) : null;
        if ($eff !== $had) {
            $data['cancel_effective_on'] = $eff;
            if ($eff === null) {
                $data['cancel_requested_at'] = null;
                $data['cancel_requested_by'] = null;
            } elseif (empty($row['cancel_requested_at'])) {
                $data['cancel_requested_at'] = date('Y-m-d H:i:s');
            }
        }

        // Retard de paiement / retour à la normale
        if (in_array($st, ['past_due', 'unpaid'], true) && $before === 'active') {
            $data['status'] = 'overdue';
            $data['grace_period_end'] = date('Y-m-d', strtotime('+' . AK_SITE_GRACE_DAYS . ' days'));
        } elseif (in_array($st, ['active', 'trialing'], true) && $before === 'overdue') {
            $data['status'] = 'active';
            $data['grace_period_end'] = null;
        }
        if ($data) aksb_update($pdo, $rid, $data);

        if (array_key_exists('cancel_effective_on', $data)) {
            if ($eff !== null) {
                aksb_log($pdo, $site_id, $org_id, null, 'cancel_requested', ['sub_id' => $rid, 'effective_on' => $eff, 'source' => 'stripe']);
                aksb_notify_cancel($pdo, $rid, $eff);
            } else {
                aksb_log($pdo, $site_id, $org_id, null, 'cancel_undone', ['sub_id' => $rid, 'source' => 'stripe']);
            }
        }
        if (($data['status'] ?? '') === 'overdue' && is_array($sub['latest_invoice'] ?? null)) {
            ak_site_notify_stripe_overdue($pdo, $rid, $sub['latest_invoice'], false);
        }
        if (($data['status'] ?? '') === 'active') {
            aksb_log($pdo, $site_id, $org_id, null, 'online', ['sub_id' => $rid, 'reason' => 'retard réglé']);
            aksb_site_resume($pdo, $org_id, ['unpaid']);
        }
        return $data['status'] ?? $before;
    }
}

if (!function_exists('ak_site_notify_stripe_overdue')) {
    /** Échéance du site refusée : e-mail « à régulariser » (mise hors ligne après la tolérance) et alerte, une fois par facture. */
    function ak_site_notify_stripe_overdue(PDO $pdo, int $rid, array $invoice, bool $action_required): void {
        $row = aksb_row($pdo, $rid);
        $inv_id = (string)($invoice['id'] ?? '');
        if (!$row || $inv_id === '') return;
        $org_id = (int)$row['org_id'];
        aksb_once($pdo, $org_id, 'site_echec:' . $inv_id, function () use ($pdo, $org_id, $row, $invoice, $action_required) {
            $until = aksb_fr($row['grace_period_end'] ?? null);
            $amount = aksb_eur((int)($invoice['amount_due'] ?? 0));
            $sent = aksb_notify_org($pdo, $org_id, '⚠️ Paiement de votre option Site internet à régulariser',
                '<p>Bonjour,</p><p>' . ($action_required
                    ? 'Votre banque demande de confirmer le paiement (3-D Secure) de l’option Site internet (' . aksb_h($amount) . ').'
                    : 'Le prélèvement de l’option Site internet (' . aksb_h($amount) . ') a été refusé par votre banque.') . '</p>'
                . '<p>Votre site reste en ligne' . ($until !== '' ? ' jusqu’au <strong>' . aksb_h($until) . '</strong>' : '') . ' : réglez la facture ou changez de carte depuis la page de votre option.</p>'
                . '<p>Sans régularisation, votre site sera mis hors ligne ; son contenu restera conservé. Votre formule Assokit n’est pas concernée.</p>',
                'Régulariser', 'https://assokit.fr/mon-asso-plan-site');
            aksb_notify_founder($pdo, $org_id, '💳 Site internet : paiement refusé',
                '<p>L’échéance de l’option Site internet de « ' . aksb_h(aksb_org_name($pdo, $org_id)) . ' » (' . aksb_h($amount) . ') a été refusée. Tolérance jusqu’au ' . aksb_h($until) . ' ; Stripe retente le prélèvement.</p>');
            return $sent;
        });
    }
}

if (!function_exists('ak_site_handle_stripe_invoice')) {
    /**
     * Facture Stripe du site (déjà enregistrée dans asso_invoices_stripe) : payée → abonnement relu et appliqué
     * (premier paiement, retard réglé) ; refusée → « overdue » avec tolérance (jamais pour le premier paiement à
     * la commande, qui n'est qu'une tentative). L'erreur « Stripe injoignable » remonte (le webhook réessaie).
     */
    function ak_site_handle_stripe_invoice(PDO $pdo, array $invoice, string $kind, bool $action_required = false): void {
        $sid = ak_stripe_invoice_sub_id($invoice);
        if (!$sid || !ak_site_sync_load()) return;
        $row = ak_site_stripe_row($pdo, $sid);
        if ($kind === 'paid') {
            if (!$row || in_array($row['status'], ['pending_payment', 'overdue'], true)) ak_stripe_sync_subscription($pdo, $sid);
            return;
        }
        if (($invoice['billing_reason'] ?? '') === 'subscription_create') return;
        if (!$row) { ak_stripe_sync_subscription($pdo, $sid); return; }
        $org_id = (int)$row['org_id'];
        if (!ak_stripe_lock($pdo, 'site_' . $org_id)) throw new RuntimeException('verrou du site de l\'association #' . $org_id . ' indisponible');
        try {
            $row = aksb_row($pdo, (int)$row['id']) ?: $row;
            if ($row['status'] === 'active') {
                aksb_update($pdo, (int)$row['id'], ['status' => 'overdue', 'grace_period_end' => date('Y-m-d', strtotime('+' . AK_SITE_GRACE_DAYS . ' days'))]);
                aksb_log($pdo, (int)$row['site_id'], $org_id, null, 'overdue', ['sub_id' => (int)$row['id'], 'invoice' => (string)($invoice['id'] ?? '')]);
            }
            if (in_array($row['status'], ['active', 'overdue'], true)) ak_site_notify_stripe_overdue($pdo, (int)$row['id'], $invoice, $action_required);
        } finally {
            ak_stripe_unlock($pdo, 'site_' . $org_id);
        }
    }
}

if (!function_exists('ak_site_stripe_customer_pm')) {
    /**
     * Nouvelle carte par défaut du client (portail) : reportée sur l'abonnement du site (qui garde sinon sa propre
     * carte, save_default_payment_method=on_subscription) ; échéance du site impayée relancée tout de suite.
     */
    function ak_site_stripe_customer_pm(PDO $pdo, int $org_id, string $pm): void {
        if ($org_id <= 0 || $pm === '' || !ak_site_sync_load() || !ak_site_billing_ready($pdo)) return;
        try {
            $q = $pdo->prepare("SELECT id, status, stripe_subscription_id FROM asso_site_subscriptions
                                WHERE org_id = ? AND payment_mode = 'stripe' AND COALESCE(stripe_subscription_id, '') <> '' AND status IN ('active', 'overdue')");
            $q->execute([$org_id]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return;
        }
        foreach ($rows as $row) {
            $sid = (string)$row['stripe_subscription_id'];
            $r = ak_stripe_api_call($pdo, 'POST', '/subscriptions/' . rawurlencode($sid), ['default_payment_method' => $pm], 'ak-pm-' . $sid . '-' . $pm);
            if (empty($r['ok'])) { error_log('[stripe-sync] carte du site ' . $sid . ' : ' . ($r['error'] ?? '?')); continue; }
            if ($row['status'] !== 'overdue') continue;
            $q = $pdo->prepare("SELECT stripe_invoice_id FROM asso_invoices_stripe WHERE org_id = ? AND stripe_subscription_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
            $q->execute([$org_id, $sid]);
            $inv = (string)$q->fetchColumn();
            if ($inv === '') continue;
            $pay = ak_stripe_api_call($pdo, 'POST', '/invoices/' . rawurlencode($inv) . '/pay', [], 'ak-pay-' . $inv . '-' . $pm);
            if (!empty($pay['ok']) && ($pay['data']['status'] ?? '') === 'paid') ak_handle_invoice_paid($pdo, $pay['data']);
            else error_log('[stripe-sync] nouvelle tentative du site ' . $inv . ' : ' . ($pay['error'] ?? 'non payée'));
        }
    }
}
