<?php
/**
 * mon-asso-plan-site.php
 * --------------------------------------------------------------
 * Option « Site internet Assokit » : commande, paiement, suivi et résiliation (site uniquement,
 * jamais dans l'appli : ak_block_billing_page, et préfixe /mon-asso-plan-site bloqué par la garde
 * WebView de toutes les versions de l'appli). Administrateurs de l'association seulement.
 *
 *   - Sans commande : récapitulatif (prix lus en base, ak_site_option_price : création non remboursable
 *     une fois le site préparé, puis mensualité HT ; engagement de 12 mois à compter de la première
 *     mensualité ; contenu de l'offre ; nom de domaine non inclus), choix de l'adresse du site, case
 *     d'acceptation OBLIGATOIRE vérifiée côté serveur, bouton selon ak_site_payment_method (carte ou virement).
 *   - Carte : Payment Element (comme mon-asso-paiement.php), /stripe-create-site-payment, confirmPayment
 *     avec retour sur /mon-asso-plan-site?retour=paiement (abonnement relu chez Stripe, état affiché).
 *   - Suivi : état, factures de l'option, « Régulariser », bloc #resiliation qui affiche la date d'effet
 *     AVANT la confirmation, annulation de la résiliation, abandon d'une commande non payée (K9).
 * POST action=order|cancel|undo_cancel|abandon (check_csrf, redirection 303).
 * L'association vient TOUJOURS de la session (current_user), jamais d'un champ de formulaire.
 * --------------------------------------------------------------
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes-layout.php';
@require_once __DIR__ . '/plan-helpers.php';
@require_once __DIR__ . '/stripe-config-helpers.php';
@require_once __DIR__ . '/stripe-helpers.php';
require_once __DIR__ . '/stripe-sync-helpers.php';
require_once __DIR__ . '/includes-pricing.php';
require_once __DIR__ . '/site-billing-helpers.php';
if (!function_exists('ak_site_get') && is_file(__DIR__ . '/site-helpers.php')) require_once __DIR__ . '/site-helpers.php';

require_login();
// Apple 3.1.1 : aucun tunnel d'achat dans l'appli (ni pour le compte d'examen, ni pour la démo)
ak_block_billing_page();

$user = current_user();
$org_id = (int)($user['org_id'] ?? 0);
if ($org_id <= 0) { header('Location: /'); exit; }
// Associations de démo (identifiants publics) : la page reste visible, aucune commande ni résiliation
require_once __DIR__ . '/demo-guard.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') ak_demo_block_billing_action($org_id);

require_once __DIR__ . '/finance-permissions.php';
require_finance_access('mon-asso-plan', 'la commande de l’option Site internet');

$h = fn($s) => htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$self = '/mon-asso-plan-site';
$ready = ak_site_billing_ready($pdo) && function_exists('ak_site_tables_ready') && ak_site_tables_ready($pdo) && function_exists('ak_site_option_price');

// ============================================================
// Actions (POST, CSRF, redirection 303)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $anchor = '';
    if (!check_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = 'Session expirée, veuillez réessayer.';
    } elseif (!$ready) {
        $_SESSION['flash_error'] = 'L’option Site internet n’est pas encore disponible.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $uid = (int)($user['id'] ?? 0);
        if ($action === 'order') {
            $existing_site = function_exists('ak_site_get') ? ak_site_get($pdo, $org_id) : null;
            $slug = $existing_site ? (string)$existing_site['slug'] : strtolower(trim((string)($_POST['slug'] ?? '')));
            $slug_err = (!$existing_site && function_exists('ak_site_validate_slug')) ? ak_site_validate_slug($slug) : null;
            if (empty($_POST['accept_terms'])) {
                $_SESSION['flash_error'] = 'Cochez la case d’acceptation de l’engagement et des conditions générales pour commander.';
                $_SESSION['ak_site_slug_draft'] = $slug;
            } elseif ($slug_err !== null) {
                $_SESSION['flash_error'] = $slug_err;
                $_SESSION['ak_site_slug_draft'] = $slug;
            } else {
                $method = ak_site_payment_method($pdo, $org_id);
                $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
                $r = ak_site_order_create($pdo, $org_id, $uid, $slug, $method, $ip);
                if ($r['ok']) {
                    unset($_SESSION['ak_site_slug_draft']);
                    // Virement : les factures ne sont émises que hors mode spécimen (SIREN renseigné) ; le message
                    // suit ce qui a réellement été émis, comme le bloc d'état de la commande.
                    $issued = 0;
                    if ($method !== 'stripe') {
                        try {
                            if (isset(ak_db_columns($pdo, 'invoices')['site_subscription_id'])) {
                                $qi = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE site_subscription_id = ? AND org_id = ? AND status <> 'draft'");
                                $qi->execute([(int)$r['sub_id'], $org_id]);
                                $issued = (int)$qi->fetchColumn();
                            }
                        } catch (Throwable $e) { $issued = 0; }
                    }
                    $_SESSION['flash_success'] = $method === 'stripe'
                        ? 'Commande enregistrée : réglez-la ci-dessous par carte pour la confirmer.'
                        : ($issued > 0
                            ? 'Commande enregistrée. Vos factures sont disponibles ci-dessous : dès réception du virement, notre équipe prépare votre site.'
                            : 'Commande enregistrée. Vos factures vous seront adressées très prochainement : dès réception du règlement, notre équipe prépare votre site.');
                } else {
                    $_SESSION['flash_error'] = $r['error'];
                    $_SESSION['ak_site_slug_draft'] = $slug;
                }
            }
        } elseif ($action === 'cancel') {
            $r = ak_site_cancel_request($pdo, $org_id, $uid);
            $_SESSION[$r['ok'] ? 'flash_success' : 'flash_error'] = $r['ok']
                ? 'Résiliation enregistrée : votre site reste en ligne et facturé jusqu’au ' . date('d/m/Y', strtotime((string)$r['effective_on'])) . '. Un e-mail de confirmation vous a été envoyé.'
                : $r['error'];
            $anchor = '#resiliation';
        } elseif ($action === 'undo_cancel') {
            $r = ak_site_cancel_undo($pdo, $org_id, $uid);
            $_SESSION[$r['ok'] ? 'flash_success' : 'flash_error'] = $r['ok'] ? 'Résiliation annulée : votre option Site internet continue.' : $r['error'];
            $anchor = '#resiliation';
        } elseif ($action === 'abandon') {
            $r = ak_site_order_abandon($pdo, $org_id, $uid);
            $_SESSION[$r['ok'] ? 'flash_success' : 'flash_error'] = $r['ok'] ? 'Commande abandonnée : aucun montant n’a été prélevé. Le brouillon de votre site est conservé.' : $r['error'];
        }
    }
    header('Location: ' . $self . $anchor, true, 303);
    exit;
}

// ============================================================
// Lecture de l'état
// ============================================================
$row = $ready ? ak_site_billing_get($pdo, $org_id) : null;
$notice = '';
// Retour du paiement par carte : l'abonnement est relu chez Stripe (aiguillé vers le site), sans attendre le webhook
if ($ready && ($_GET['retour'] ?? '') === 'paiement' && $row && $row['payment_mode'] === 'stripe' && !empty($row['stripe_subscription_id'])) {
    try {
        ak_stripe_sync_subscription($pdo, (string)$row['stripe_subscription_id']);
    } catch (Throwable $e) {
        error_log('[mon-asso-plan-site] relecture ' . $row['stripe_subscription_id'] . ' : ' . $e->getMessage());
    }
    $row = ak_site_billing_get($pdo, $org_id);
    $rs = (string)($_GET['redirect_status'] ?? '');
    if ($row && $row['status'] === 'active') $notice = 'Paiement confirmé : merci ! Notre équipe prépare votre site avec vous.';
    elseif ($rs === 'processing') $notice = 'Paiement en cours de vérification par votre banque : votre option s’activera automatiquement dès sa confirmation.';
    elseif ($rs === 'failed') $notice = 'Le paiement n’a pas abouti. Aucun montant n’a été prélevé : vous pouvez réessayer ci-dessous.';
    else $notice = 'Paiement reçu : sa confirmation peut prendre quelques instants. Rechargez la page si l’état ne change pas.';
}
$state = ak_site_billing_status($row);
$live = in_array($state, ['pending_payment', 'active', 'cancel_scheduled', 'overdue'], true);
$site = ($ready && function_exists('ak_site_get')) ? ak_site_get($pdo, $org_id) : null;
$price = $ready ? ak_site_option_price($pdo) : null;
$elig = (!$live && $ready) ? ak_site_order_eligibility($pdo, $org_id) : null;
$method = ($elig && $elig['ok']) ? ak_site_payment_method($pdo, $org_id) : (($row && $row['payment_mode'] === 'stripe') ? 'stripe' : 'virement');
$vat_rate = function_exists('ak_vat_applicable_rate') ? (float)ak_vat_applicable_rate($pdo) : 0.0;
$csrf = function_exists('csrf_token') ? csrf_token() : ($_SESSION['csrf_token'] ?? '');
$fmt = fn(int $c) => function_exists('ak_price_eur') ? ak_price_eur($c) : number_format($c / 100, 2, ',', ' ') . ' €';
$date_fr = fn($d) => ($d && strtotime((string)$d)) ? date('d/m/Y', strtotime((string)$d)) : '';

// Factures de l'option (virement : invoices ; carte : asso_invoices_stripe)
$invoices = [];
if ($row && $ready) {
    try {
        if ($row['payment_mode'] === 'manual' && isset(ak_db_columns($pdo, 'invoices')['site_subscription_id'])) {
            $q = $pdo->prepare("SELECT i.id, i.invoice_number, i.description, COALESCE(NULLIF(i.amount_ttc_cents, 0), i.amount_cents) AS amount, i.status,
                                       i.issued_at, COALESCE(DATE(i.due_at), i.due_date) AS due, i.period_start, i.period_end, COALESCE(i.is_test_mode, 0) AS test
                                FROM invoices i JOIN asso_site_subscriptions s ON s.id = i.site_subscription_id
                                WHERE s.org_id = ? AND i.org_id = ? AND i.status <> 'draft' ORDER BY i.id DESC LIMIT 24");
            $q->execute([$org_id, $org_id]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $i) {
                $invoices[] = ['number' => $i['invoice_number'], 'label' => $i['description'], 'amount' => (int)$i['amount'], 'status' => $i['status'],
                               'date' => $i['issued_at'], 'due' => $i['due'], 'url' => $i['test'] ? '' : '/facture-abonnement-pdf?id=' . (int)$i['id'] . '&source=platform', 'hosted' => ''];
            }
        } elseif (!empty($row['stripe_subscription_id'])) {
            $q = $pdo->prepare("SELECT invoice_number, description, amount_cents, status, created_at, invoice_pdf_url, hosted_invoice_url, billing_reason
                                FROM asso_invoices_stripe WHERE org_id = ? AND stripe_subscription_id = ? AND COALESCE(status, '') <> 'draft' ORDER BY id DESC LIMIT 24");
            $q->execute([$org_id, (string)$row['stripe_subscription_id']]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $i) {
                if (($i['billing_reason'] ?? '') === 'subscription_create' && in_array($i['status'], ['open', 'void'], true)) continue;   // tentative de paiement
                $invoices[] = ['number' => $i['invoice_number'], 'label' => $i['description'] ?: 'Option Site internet', 'amount' => (int)$i['amount_cents'], 'status' => $i['status'],
                               'date' => $i['created_at'], 'due' => null, 'url' => (string)($i['invoice_pdf_url'] ?? ''), 'hosted' => (string)($i['hosted_invoice_url'] ?? '')];
            }
        }
    } catch (Throwable $e) {
        error_log('[mon-asso-plan-site] factures org #' . $org_id . ' : ' . $e->getMessage());
    }
}
$status_fr = ['pending' => 'À régler', 'overdue' => 'En retard', 'paid' => 'Payée', 'cancelled' => 'Annulée', 'refunded' => 'Remboursée',
              'open' => 'À régler', 'void' => 'Annulée', 'uncollectible' => 'Impayée'];

render_head('Option Site internet');
render_sidebar('mon-asso-plan');
$card = 'background:white;border:1px solid #E2E8F0;border-radius:14px;padding:24px 26px;margin-bottom:20px;max-width:760px;';
$btn = 'display:inline-flex;align-items:center;gap:7px;padding:11px 20px;border-radius:10px;text-decoration:none;font-weight:600;font-size:14px;cursor:pointer;';
?>
<main class="main">
  <nav class="crumbs">
    <a href="/dashboard">Dashboard</a>
    <span class="sep">›</span>
    <a href="/mon-asso-plan">Mon abonnement</a>
    <span class="sep">›</span>
    <span class="current">🌐 Site internet</span>
  </nav>

  <div class="main-head" style="margin-bottom:22px;">
    <div>
      <h1 style="margin:0 0 4px;">🌐 Option Site internet</h1>
      <p style="color:#64748B;margin:0;">Le site vitrine de votre association, préparé avec vous par l’équipe Assokit</p>
    </div>
  </div>

  <?php if (!empty($_SESSION['flash_success'])): ?>
    <div style="background:#D1FAE5;border:1px solid #A7F3D0;border-radius:10px;padding:12px 16px;margin-bottom:18px;color:#065F46;font-size:14px;max-width:760px;">✅ <?= $h($_SESSION['flash_success']) ?></div>
    <?php unset($_SESSION['flash_success']); ?>
  <?php endif; ?>
  <?php if (!empty($_SESSION['flash_error'])): ?>
    <div style="background:#FEE2E2;border:1px solid #FECACA;border-radius:10px;padding:12px 16px;margin-bottom:18px;color:#991B1B;font-size:14px;max-width:760px;">❌ <?= $h($_SESSION['flash_error']) ?></div>
    <?php unset($_SESSION['flash_error']); ?>
  <?php endif; ?>
  <?php if ($notice !== ''): ?>
    <div style="background:#EFF6FF;border:1px solid #BFDBFE;border-radius:10px;padding:12px 16px;margin-bottom:18px;color:#1E3A8A;font-size:14px;max-width:760px;">ℹ️ <?= $h($notice) ?></div>
  <?php endif; ?>

<?php if (!$ready): ?>
  <div style="<?= $card ?>">
    <p style="margin:0;color:#475569;font-size:14.5px;line-height:1.6;">L’option Site internet n’est pas encore disponible. Revenez très bientôt, ou contactez-nous pour en savoir plus.</p>
    <p style="margin:16px 0 0;"><a href="/mon-asso-plan" style="<?= $btn ?>background:white;color:#475569;border:1px solid #E2E8F0;">← Mon abonnement</a></p>
  </div>

<?php elseif (!$live): /* ===================== Pas de commande en cours ===================== */ ?>

  <?php if ($state === 'ended'): ?>
    <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:14px 18px;margin-bottom:18px;color:#475569;font-size:14px;max-width:760px;">
      Votre option précédente est arrêtée<?= !empty($row['ended_at']) ? ' depuis le ' . $h($date_fr($row['ended_at'])) : '' ?>. Votre site et son contenu sont conservés : une nouvelle commande le remet en ligne<?= $site && !empty($site['first_online_at']) ? '' : ' dès qu’il est prêt' ?>.
    </div>
  <?php endif; ?>

  <div style="<?= $card ?>">
    <h2 style="margin:0 0 6px;font-size:18px;">Ce que comprend l’option</h2>
    <ul style="margin:10px 0 16px;padding-left:20px;color:#334155;font-size:14.5px;line-height:1.75;">
      <li>Un site vitrine pour votre association, <strong>préparé avec vous par l’équipe Assokit</strong> : présentation, activités, actualités, contact, mentions légales.</li>
      <li>Hébergement, sécurité et mises à jour compris.</li>
      <li>Vous modifiez ensuite vos textes, vos photos et vos actualités quand vous le souhaitez, depuis Assokit.</li>
      <li>Adresse du site : <strong>assokit.fr/site/<em>votre-adresse</em></strong>. Le nom de domaine personnel n’est pas inclus.</li>
    </ul>
    <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:16px 18px;">
      <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;font-size:14.5px;padding:4px 0;">
        <span>Création du site <span style="color:#64748B;font-size:12.5px;">(non remboursable une fois le site préparé)</span></span>
        <strong style="white-space:nowrap;"><?= $h($price['setup_label'] ?? '') ?></strong>
      </div>
      <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;font-size:14.5px;padding:4px 0;">
        <span>Hébergement et gestion</span>
        <strong style="white-space:nowrap;"><?= $h($price['monthly_label'] ?? '') ?></strong>
      </div>
      <p style="margin:10px 0 0;font-size:13px;color:#475569;line-height:1.55;">
        <strong>Engagement de <?= (int)($price['min_months'] ?? 12) ?> mois à compter de la première mensualité</strong>, puis mensuel, résiliable à tout moment (effet à la fin du mois payé).
        <?= function_exists('ak_vat_note') ? $h(ak_vat_note($pdo)) : '' ?>
      </p>
    </div>
  </div>

  <?php if (!$elig || !$elig['ok']): ?>
    <div style="<?= $card ?>background:#FFFBEB;border-color:#FCD34D;">
      <p style="margin:0;color:#92400E;font-size:14.5px;line-height:1.6;"><?= $h($elig['message'] ?? 'L’option Site internet n’est pas disponible pour le moment.') ?></p>
      <?php if ($elig && in_array($elig['code'], ['trial', 'no_paid_plan', 'readonly'], true)): ?>
        <p style="margin:14px 0 0;"><a href="/mon-asso-plan#formules" style="<?= $btn ?>background:#047857;color:white;">Choisir ma formule</a></p>
      <?php elseif ($elig && $elig['code'] === 'closed'): ?>
        <p style="margin:14px 0 0;"><a href="/contact?subject=billing" style="<?= $btn ?>background:white;color:#475569;border:1px solid #E2E8F0;">📞 Nous contacter</a></p>
      <?php endif; ?>
    </div>
  <?php else:
    $slug_value = $site ? (string)$site['slug'] : (string)($_SESSION['ak_site_slug_draft'] ?? (function_exists('ak_site_suggest_slug') ? ak_site_suggest_slug($pdo, $org_id) : ''));
    unset($_SESSION['ak_site_slug_draft']);
    $terms_label = 'J’accepte l’engagement minimum de ' . (int)($price['min_months'] ?? 12) . ' mois de l’option Site internet (' . ($price['setup_label'] ?? '') . ' de création non remboursables, puis ' . ($price['monthly_label'] ?? '') . ') et les conditions générales (§ 4 bis).';
  ?>
    <form method="post" action="<?= $h($self) ?>" style="<?= $card ?>">
      <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
      <input type="hidden" name="action" value="order">
      <h2 style="margin:0 0 12px;font-size:18px;">Commander l’option</h2>
      <?php if ($site): ?>
        <p style="margin:0 0 16px;font-size:14px;color:#334155;">Adresse de votre site : <strong>assokit.fr/site/<?= $h($site['slug']) ?></strong></p>
      <?php else: ?>
        <label for="ak-site-slug" style="display:block;font-weight:600;font-size:14px;margin-bottom:6px;">Adresse de votre site</label>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:6px;">
          <span style="color:#64748B;font-size:14px;">assokit.fr/site/</span>
          <input id="ak-site-slug" name="slug" type="text" required maxlength="40" pattern="[a-z0-9][a-z0-9\-]{1,38}[a-z0-9]" value="<?= $h($slug_value) ?>"
                 style="flex:1;min-width:180px;padding:9px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:14px;" autocomplete="off">
        </div>
        <p style="margin:0 0 16px;font-size:12.5px;color:#64748B;">De 3 à 40 caractères : lettres minuscules sans accent, chiffres et tirets. Vous pourrez la faire modifier avant la mise en ligne.</p>
      <?php endif; ?>
      <label style="display:flex;gap:10px;align-items:flex-start;font-size:14px;color:#0F172A;line-height:1.55;margin-bottom:18px;cursor:pointer;">
        <input type="checkbox" name="accept_terms" value="1" required style="margin-top:4px;width:17px;height:17px;flex:none;">
        <span><?= $h($terms_label) ?> <a href="/cgu#option-site-internet" target="_blank" rel="noopener" style="color:#047857;">Lire les conditions</a></span>
      </label>
      <button type="submit" style="<?= $btn ?>border:none;background:linear-gradient(180deg,#059669 0%,#047857 100%);color:white;">
        <?= $method === 'stripe' ? 'Commander et payer par carte' : 'Commander (paiement par virement)' ?>
      </button>
      <p style="margin:12px 0 0;font-size:12.5px;color:#64748B;line-height:1.55;">
        <?= $method === 'stripe'
            ? 'Vous réglez ensuite par carte bancaire la création et la première mensualité ; les mensualités suivantes sont prélevées automatiquement chaque mois. Votre formule Assokit n’est pas modifiée.'
            : 'Vous recevez deux factures (création et première mensualité), à régler par virement ; les mensualités suivantes sont facturées chaque mois. Votre formule Assokit n’est pas modifiée.' ?>
      </p>
    </form>
  <?php endif; ?>

<?php else: /* ===================== Commande en cours ou option active ===================== */ ?>

  <div style="<?= $card ?>">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center;">
      <div>
        <div style="font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:#64748B;font-weight:600;">État</div>
        <div style="font-size:17px;font-weight:700;color:<?= $state === 'overdue' ? '#B91C1C' : ($state === 'pending_payment' ? '#92400E' : '#047857') ?>;"><?= $h(ak_site_billing_status_label($row)) ?></div>
      </div>
      <?php if ($site): ?>
        <div style="font-size:14px;color:#334155;">Adresse : <strong>assokit.fr/site/<?= $h($site['slug']) ?></strong><?= function_exists('ak_site_status_label') ? ' · ' . $h(ak_site_status_label($site)) : '' ?></div>
      <?php endif; ?>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin-top:16px;font-size:13.5px;color:#475569;">
      <div>Commande du <strong><?= $h($date_fr($row['ordered_at'])) ?></strong></div>
      <div>Création : <strong><?= $h($fmt((int)$row['setup_fee_cents'])) ?>&nbsp;HT</strong>, puis <strong><?= $h($fmt((int)$row['monthly_cents'])) ?>&nbsp;HT/mois</strong></div>
      <?php if (!empty($row['commitment_end_at'])): ?><div>Engagement jusqu’au <strong><?= $h($date_fr($row['commitment_end_at'])) ?></strong></div><?php endif; ?>
      <?php if (!empty($row['current_period_end']) && $state !== 'pending_payment'): ?><div>Prochaine échéance : <strong><?= $h($date_fr($row['current_period_end'])) ?></strong></div><?php endif; ?>
      <div>Paiement : <strong><?= $row['payment_mode'] === 'stripe' ? 'carte bancaire (prélèvement automatique)' : 'virement, sur facture' ?></strong></div>
    </div>
    <?php if (in_array($state, ['active', 'cancel_scheduled', 'overdue'], true) && $site): ?>
      <p style="margin:16px 0 0;"><a href="/mon-asso-site" style="<?= $btn ?>background:#047857;color:white;">✏️ Mon site internet</a></p>
    <?php endif; ?>
  </div>

  <?php if ($state === 'overdue'):
    $reg = $row['payment_mode'] === 'stripe' ? ak_get_site_regularize_url($pdo, $org_id) : null; ?>
    <div style="<?= $card ?>background:#FEF2F2;border-color:#FECACA;">
      <p style="margin:0 0 12px;color:#991B1B;font-size:14.5px;line-height:1.6;">
        ⚠️ Un paiement de votre option est en retard. Votre site reste en ligne<?= !empty($row['grace_period_end']) ? ' jusqu’au <strong>' . $h($date_fr($row['grace_period_end'])) . '</strong>' : '' ?> ; sans régularisation, il sera mis hors ligne (son contenu restera conservé).
      </p>
      <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <?php if ($reg): ?><a href="<?= $h($reg) ?>" target="_blank" rel="noopener" style="<?= $btn ?>background:#B91C1C;color:white;">Régulariser</a><?php endif; ?>
        <?php if ($row['payment_mode'] === 'stripe'): ?><a href="/mon-asso-paiement?action=update_card" style="<?= $btn ?>background:white;color:#991B1B;border:1px solid #FECACA;">💳 Changer ma carte bancaire</a><?php endif; ?>
        <?php if ($row['payment_mode'] === 'manual'): ?><span style="font-size:13.5px;color:#7F1D1D;">Réglez la facture en retard ci-dessous par virement (référence : numéro de facture).</span><?php endif; ?>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($state === 'pending_payment' && $row['payment_mode'] === 'stripe'):
    $stripe_ready = function_exists('ak_stripe_is_configured') && ak_stripe_is_configured($pdo);
    $stripe_pk = $stripe_ready ? ak_stripe_get_publishable_key($pdo) : null;
    $pm_types = function_exists('ak_stripe_payment_method_types') ? ak_stripe_payment_method_types($pdo) : ['card'];
    $s_split = ak_price_split((int)$row['setup_fee_cents'], $vat_rate);
    $m_split = ak_price_split((int)$row['monthly_cents'], $vat_rate);
    $first_ht = (int)$row['setup_fee_cents'] + (int)$row['monthly_cents'];
    $first_ttc = $s_split['ttc_cents'] + $m_split['ttc_cents'];   // TVA arrondie ligne par ligne, comme Stripe
    $pay_label = 'Payer ' . $fmt($first_ttc) . ($vat_rate > 0 ? ' TTC' : ' HT');
    $test_mode = $stripe_ready && ak_stripe_get_mode($pdo) === 'test';
  ?>
    <div style="<?= $card ?>">
      <h2 style="margin:0 0 6px;font-size:18px;">🔐 Paiement sécurisé</h2>
      <p style="color:#64748B;font-size:13.5px;margin:0 0 16px;line-height:1.55;">
        Aujourd’hui : création (<?= $h($fmt((int)$row['setup_fee_cents'])) ?>&nbsp;HT) et première mensualité (<?= $h($fmt((int)$row['monthly_cents'])) ?>&nbsp;HT), soit <strong><?= $h($fmt($first_ht)) ?>&nbsp;HT</strong><?= $vat_rate > 0 ? ' (' . $h($fmt($first_ttc)) . ' TTC)' : '' ?>.
        Ensuite <?= $h($fmt((int)$row['monthly_cents'])) ?>&nbsp;HT<?= $vat_rate > 0 ? ' (' . $h($fmt($m_split['ttc_cents'])) . ' TTC)' : '' ?> prélevés automatiquement chaque mois, à la même date.
      </p>
      <?php if (!$stripe_ready || !$stripe_pk): ?>
        <p style="margin:0;color:#92400E;font-size:14px;">Le paiement par carte est momentanément indisponible. Réessayez un peu plus tard, ou contactez-nous.</p>
      <?php else: ?>
        <?php if ($test_mode): ?>
          <div style="background:#FEF3C7;border:2px dashed #D97706;border-radius:12px;padding:10px 14px;margin-bottom:14px;color:#92400E;font-size:13.5px;">🧪 <strong>MODE TEST — aucun vrai prélèvement.</strong> Carte de test de Stripe : 4242 4242 4242 4242.</div>
        <?php endif; ?>
        <form id="ak-site-pay-form">
          <div id="payment-element" style="margin-bottom:16px;"></div>
          <div id="payment-message" style="display:none;padding:12px 14px;background:#FEE2E2;border:1px solid #FECACA;border-radius:8px;color:#991B1B;font-size:13px;margin-bottom:14px;"></div>
          <button id="submit-button" type="submit" style="width:100%;background:linear-gradient(180deg,#059669 0%,#047857 100%);color:white;padding:14px 24px;border:none;border-radius:12px;font-weight:600;font-size:15px;cursor:pointer;">
            <span id="button-text"><?= $h($pay_label) ?></span>
          </button>
          <p style="font-size:12px;color:#64748B;line-height:1.55;margin:12px 0 0;text-align:center;">
            En confirmant, vous autorisez le prélèvement de la création et de la première mensualité aujourd’hui, puis de la mensualité chaque mois.
            Engagement de <?= (int)$row['commitment_months'] ?> mois à compter de cette première mensualité, puis résiliable à tout moment (<a href="/cgu#option-site-internet" target="_blank" rel="noopener" style="color:#059669;">conditions générales, § 4 bis</a>).
          </p>
        </form>
        <script src="https://js.stripe.com/v3/"></script>
        <script>
        (function () {
          var stripe = Stripe(<?= json_encode($stripe_pk, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, { locale: 'fr' });
          var elements = stripe.elements({
            mode: 'subscription', amount: <?= (int)$first_ttc ?>, currency: 'eur',
            paymentMethodTypes: <?= json_encode(array_values($pm_types)) ?>,
            appearance: { theme: 'stripe', variables: { colorPrimary: '#059669', borderRadius: '8px', fontFamily: 'system-ui, sans-serif' } }
          });
          var pe = elements.create('payment', { layout: 'tabs', defaultValues: { billingDetails: {
            email: <?= json_encode((string)($user['email'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            name: <?= json_encode(trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>
          } } });
          pe.mount('#payment-element');
          var form = document.getElementById('ak-site-pay-form');
          var btn = document.getElementById('submit-button');
          var txt = document.getElementById('button-text');
          var msg = document.getElementById('payment-message');
          var LABEL = <?= json_encode($pay_label, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
          var CSRF = <?= json_encode((string)$csrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
          function busy(on) { btn.disabled = on; txt.textContent = on ? 'Traitement en cours…' : LABEL; }
          function show(m) { msg.textContent = m; msg.style.display = 'block'; }
          form.addEventListener('submit', async function (e) {
            e.preventDefault();
            busy(true); msg.style.display = 'none';
            try {
              var sub = await elements.submit();
              if (sub.error) { show(sub.error.message || 'Vérifiez les informations de paiement.'); busy(false); return; }
              var resp = await fetch('/stripe-create-site-payment', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ csrf_token: CSRF })
              });
              var data = {};
              try { data = await resp.json(); } catch (x) { data = { error: 'Réponse inattendue du serveur. Aucun montant n’a été prélevé.' }; }
              var err = (data.ok === false && data.message) ? data.message : data.error;
              if (err || !data.clientSecret) {
                show(err || 'Le paiement n’a pas pu être préparé. Aucun montant n’a été prélevé.');
                busy(false);
                if (data.redirect) setTimeout(function () { window.location.href = data.redirect; }, 3000);
                return;
              }
              var res = await stripe.confirmPayment({ elements: elements, clientSecret: data.clientSecret,
                confirmParams: { return_url: window.location.origin + '/mon-asso-plan-site?retour=paiement' } });
              if (res.error) { show((res.error.message || 'Le paiement n’a pas abouti.') + ' Aucun montant n’a été prélevé.'); busy(false); }
            } catch (x) {
              show('Erreur réseau : vérifiez votre connexion puis réessayez. Aucun montant n’a été prélevé.');
              busy(false);
            }
          });
        })();
        </script>
      <?php endif; ?>
    </div>
  <?php elseif ($state === 'pending_payment'): ?>
    <div style="<?= $card ?>">
      <p style="margin:0;color:#475569;font-size:14.5px;line-height:1.6;">
        Votre commande est enregistrée. <?= $invoices ? 'Réglez les deux factures ci-dessous par virement (référence : numéro de facture).' : 'Vos factures vous seront adressées très prochainement.' ?>
        Dès réception du règlement, notre équipe prépare votre site avec vous. Engagement de <?= (int)$row['commitment_months'] ?> mois à compter de la première mensualité.
      </p>
    </div>
  <?php endif; ?>

  <?php if ($invoices): ?>
    <div style="<?= $card ?>">
      <h2 style="margin:0 0 12px;font-size:16px;">🧾 Factures de l’option</h2>
      <div style="overflow-x:auto;">
      <table style="width:100%;border-collapse:collapse;font-size:13.5px;">
        <thead><tr style="text-align:left;color:#64748B;font-size:12px;text-transform:uppercase;letter-spacing:.04em;">
          <th style="padding:6px 8px;">Numéro</th><th style="padding:6px 8px;">Objet</th><th style="padding:6px 8px;">Date</th><th style="padding:6px 8px;text-align:right;">Montant</th><th style="padding:6px 8px;">État</th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($invoices as $i): ?>
          <tr style="border-top:1px solid #F1F5F9;">
            <td style="padding:8px;white-space:nowrap;"><?= $h($i['number'] ?: '—') ?></td>
            <td style="padding:8px;"><?= $h($i['label']) ?></td>
            <td style="padding:8px;white-space:nowrap;"><?= $h($date_fr($i['date'])) ?><?= $i['due'] && in_array($i['status'], ['pending', 'overdue'], true) ? '<br><span style="color:#64748B;font-size:12px;">échéance ' . $h($date_fr($i['due'])) . '</span>' : '' ?></td>
            <td style="padding:8px;text-align:right;white-space:nowrap;"><?= $h($fmt((int)$i['amount'])) ?></td>
            <td style="padding:8px;white-space:nowrap;"><?= $h($status_fr[$i['status']] ?? $i['status']) ?></td>
            <td style="padding:8px;white-space:nowrap;">
              <?php if ($i['url'] !== ''): ?><a href="<?= $h($i['url']) ?>" target="_blank" rel="noopener" style="color:#059669;font-weight:600;text-decoration:none;">📥 PDF</a><?php endif; ?>
              <?php if ($i['hosted'] !== '' && $i['status'] === 'open'): ?> <a href="<?= $h($i['hosted']) ?>" target="_blank" rel="noopener" style="color:#059669;font-weight:600;text-decoration:none;">Payer</a><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($state === 'pending_payment' && ($row['payment_mode'] === 'stripe' || !$invoices)): ?>
    <form method="post" action="<?= $h($self) ?>" style="max-width:760px;margin:0 0 20px;" onsubmit="return confirm('Abandonner cette commande ? Aucun montant n’a été prélevé ; le brouillon de votre site est conservé.');">
      <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
      <input type="hidden" name="action" value="abandon">
      <button type="submit" style="<?= $btn ?>background:white;color:#64748B;border:1px solid #E2E8F0;">Abandonner la commande</button>
    </form>
  <?php endif; ?>

  <?php if (in_array($state, ['active', 'cancel_scheduled', 'overdue'], true)):
    $eff = $state === 'cancel_scheduled' ? (string)$row['cancel_effective_on'] : (string)ak_site_cancel_effective_date($row);
    $in_commit = !empty($row['commitment_end_at']) && $eff === substr((string)$row['commitment_end_at'], 0, 10) && date('Y-m-d') < $eff;
  ?>
    <div id="resiliation" style="<?= $card ?>">
      <h2 style="margin:0 0 10px;font-size:16px;">Résiliation de l’option</h2>
      <?php if ($state === 'cancel_scheduled'): ?>
        <p style="margin:0 0 14px;color:#92400E;font-size:14.5px;line-height:1.6;">
          🛑 Résiliation programmée : votre site restera en ligne et facturé jusqu’au <strong><?= $h($date_fr($eff)) ?></strong>. Il sera ensuite mis hors ligne ; son contenu restera conservé.
        </p>
        <form method="post" action="<?= $h($self) ?>#resiliation">
          <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
          <input type="hidden" name="action" value="undo_cancel">
          <button type="submit" style="<?= $btn ?>background:#047857;color:white;border:none;">Annuler la résiliation</button>
        </form>
      <?php elseif ($eff !== ''): ?>
        <details>
          <summary style="cursor:pointer;color:#475569;font-size:14px;">Résilier l’option Site internet…</summary>
          <p style="margin:12px 0 14px;color:#334155;font-size:14.5px;line-height:1.6;">
            Votre site restera en ligne et facturé jusqu’au <strong><?= $h($date_fr($eff)) ?></strong><?= $in_commit ? ' (fin de votre engagement de ' . (int)$row['commitment_months'] . ' mois)' : ' (fin du mois payé)' ?>.
            Il sera ensuite mis hors ligne ; son contenu restera conservé. Votre formule Assokit n’est pas concernée.
          </p>
          <form method="post" action="<?= $h($self) ?>#resiliation">
            <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
            <input type="hidden" name="action" value="cancel">
            <button type="submit" style="<?= $btn ?>background:white;color:#991B1B;border:1px solid #FECACA;">Confirmer la résiliation au <?= $h($date_fr($eff)) ?></button>
          </form>
        </details>
      <?php else: ?>
        <p style="margin:0;color:#475569;font-size:14px;">Pour résilier votre option, contactez-nous.</p>
      <?php endif; ?>
    </div>
  <?php endif; ?>

<?php endif; ?>

  <p style="max-width:760px;"><a href="/mon-asso-plan" style="color:#64748B;font-size:13px;text-decoration:none;">← Mon abonnement</a></p>
</main>
<?php render_foot(); ?>
