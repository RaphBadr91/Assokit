<?php
/**
 * Assokit — CRON Verification fin d'essai gratuit (AK_TRIAL_DAYS, 14 j)
 * À LANCER TOUTES LES 10 MINUTES (et non plus 1x par jour). Les rappels
 * sont notés dans cron_envois : les relancer souvent n'en envoie pas
 * davantage, chaque échéance ne part qu'une fois.
 *   /usr/local/bin/php /home/pura7044/public_html/cron-trial-check.php
 *
 * - essai terminé (trial_ends_at < NOW()) → ancienne ligne 'suspended', association passée
 *   en Démarrage, formule technique d'un essai terminé (ak_trial_expire, la même bascule que cron-job-essai, au même
 *   instant) + e-mail de fin ; jamais pour un client payant, ni d'e-mail à une association
 *   résiliée ou suspendue à la main
 * - J+2 (2 jours après l'inscription) → e-mail d'aide : 3 réglages concrets, aucun prix (section 2 ter)
 * - J-7 → selon l'usage réel depuis le début de l'essai : chiffres + formules (essai actif) ou aide (peu actif)
 * - J-3 et J-1 → e-mail de rappel (essais en cours seulement), avec l'invitation à activer
 *   l'abonnement (« 0 € aujourd’hui, premier prélèvement à la fin de l'essai » tant que c'est possible)
 * - le jour de la fin, un seul e-mail : celui de fin d'essai (l'ancien rappel J-0 du même jour est fusionné
 *   avec lui ; 6 e-mails d'essai au total, comme avant : J+2, J-7, J-3, J-1, fin, J+3)
 * - 3 à 10 jours après une fin d'essai naturelle sans formule → UN e-mail « vos données vous attendent »
 *   (section 1 quater, clé « apres3:<date de fin> »)
 * - aucune connexion d'un administrateur depuis 7 jours pendant l'essai → au J-7, le rappel prend la forme
 *   « reconnexion » ; dans un essai plus long, UN e-mail d'inactivité à distance des autres (section 2 quater,
 *   clé « inactif:<jour d'inscription> », relances-achat-helpers.php)
 * Textes de tous ces e-mails : ak_trial_email_build() (fonction sans effet de bord ; définir
 * AK_TRIAL_CHECK_LIB avant d'inclure ce fichier pour n'en charger que les fonctions).
 * Envoi de ces e-mails (J+2, J-7, J-3, J-1, fin, J+3) : ak_trial_mail_send() → ak_marketing_send() (marketing-helpers.php) :
 * garde commune (démos, comptes d'examen, adresses désinscrites, demandes iPhone en attente…), lien de
 * désinscription signé en pied et en-têtes List-Unsubscribe. Le rappel de premier prélèvement (2 bis) est un
 * e-mail lié au compte : il part toujours, sans lien de désinscription.
 * - abonnement souscrit pendant l'essai (carte ou mandat SEPA enregistré, premier prélèvement à la fin
 *   de l'essai) : ni fin d'essai ni rappels « choisissez votre formule », mais UN rappel à J-3
 *   « premier prélèvement le … » ; après la fin de l'essai, l'abonnement est relu chez Stripe tant que
 *   le premier prélèvement n'est pas connu (webhook en retard)
 * - abonnement résilié arrivé à échéance → plan gratuit Démarrage (ak_sub_expire_cancelled)
 * - demande de création d'espace (app iPhone) sans décision depuis 24 h → un rappel au Fondateur
 *   (signup-review-helpers.php)
 * - préavis de l'accès limité envoyé (cli-preavis-lecture-seule.php) : rappel 7 jours avant la date d'effet
 *   aux associations concernées (section 3 bis, relances-achat-helpers.php ; e-mail lié au contrat)
 * Idempotent : chaque fin d'essai et chaque rappel ne part qu'une fois (cron_envois).
 */
require_once __DIR__ . '/config.php';
@require_once __DIR__ . '/resend-helper.php';
// ak_asso_send_resend / ak_email_template_wrap : sans ces deux fonctions, aucun
// rappel ni e-mail de fin d'essai ne partait (function_exists() renvoyait false).
@require_once __DIR__ . '/projet-email-helpers.php';
@require_once __DIR__ . '/asso-invoice-email-helpers.php';
require_once __DIR__ . '/trial-helpers.php';
// Prix des formules dans les e-mails (grille 2026 : Essentiel, Pro, Équipe ; HT, note de TVA)
require_once __DIR__ . '/includes-pricing.php';

if (!function_exists('ak_trial_mail_offer')) {
    /**
     * Fin du corps des e-mails d'essai qui présentent les formules (HTML) : Pro mis en avant (« Gardez tout pour
     * 21,99 € HT/mois »), l'année si sa vente est ouverte (12 mois payés 10), Essentiel et Équipe proposés,
     * Sur-mesure sur devis, ce qui se passe sans formule (accès limité, une fois annoncé), puis la note de TVA.
     * $ended : e-mail de fin d'essai ou rappel avant la fin. Jamais de « dernière chance », ni de prix barré, ni de
     * remise ; aucun lien de paiement (le bouton mène à /mon-asso-plan, site uniquement). Prix lus en base.
     */
    function ak_trial_mail_offer(PDO $pdo, bool $ended): string {
        require_once __DIR__ . '/relances-achat-helpers.php';
        $pro = ak_ra_price($pdo, 'assokit');
        $ess = ak_ra_price($pdo, 'ak-essentiel');
        $equ = ak_ra_price($pdo, 'ak-equipe');
        // Limite de membres d'Essentiel lue en base (vide = sans plafond, rien n'est cité) ; « 1 membre » au singulier
        $ess_lim = ak_pricing_state($pdo)['plans']['ak-essentiel']['adherents'] ?? null;
        $ess_txt = $ess_lim === null ? '' : ', jusqu’à ' . ak_ra_nb((int)$ess_lim) . ' membre' . ((int)$ess_lim > 1 ? 's' : '') . ', bureau compris';
        // Prix par jour CALCULÉ (mois de 30 jours, comme tarifs.php : 21,99 € → « environ 0,73 € HT par jour »),
        // seulement sur la grille de référence : jamais une phrase fausse après un réglage dans Pilotage
        $pro_cents = (int)ak_plan_price('assokit', $pdo)['ht_cents'];
        $per_day = (ak_grid_is_reference($pdo) && $pro_cents > 0)
            ? ", soit environ " . ak_price_eur((int)round($pro_cents / 30)) . "\u{00A0}HT par jour" : '';
        $h = 'ak_ra_e';
        $annual = ak_ra_annual_sentence($pdo, 'assokit');
        $ro = ak_ra_readonly_sentence($pdo);
        if ($ended) {
            $html = ak_ra_p("Pour reprendre exactement où vous en étiez, avec les relances qui partent sans vous, "
                  . "<strong>gardez tout pour " . $h($pro) . "</strong> avec Pro. Sans engagement, résiliable à tout moment."
                  . ($annual !== '' ? ' ' . $annual : ''))
                  . ak_ra_p("Vous hésitez ? Essentiel (" . $h($ess) . ") et Équipe (" . $h($equ) . ") sont sur la même page. "
                  . "Pour une grande fédération, un réseau ou une collectivité territoriale, le Sur-mesure est sur devis. Répondez à cet e-mail : nous vous aidons à choisir.");
        } else {
            $html = ak_ra_p("Pour que tout continue comme aujourd’hui (relances automatiques, factures récurrentes, devis signés en ligne, copilote IA), "
                  . "<strong>gardez tout pour " . $h($pro) . "</strong> avec Pro" . $h($per_day) . ", sans engagement. Vous n’avez rien à ressaisir."
                  . ($annual !== '' ? ' ' . $annual : ''))
                  . ak_ra_p("Vous gérez surtout à la main ? <strong>Essentiel</strong> (" . $h($ess . $ess_txt) . ") garde toute votre gestion, avec la relance en un clic. "
                  . "Vous êtes plusieurs à gérer chaque jour, ou vous êtes une petite fédération ? <strong>Équipe</strong> (" . $h($equ) . ") donne à chacun ses priorités du jour.")
                  . ak_ra_p("Si vous ne choisissez rien, rien n’est prélevé, et vos données restent conservées et exportables." . ($ro !== '' ? ' ' . $h($ro) : ''))
                  . ak_ra_p("Une question ? Répondez simplement à cet e-mail : une personne de l’équipe vous répond en moins de 24\u{00A0}h ouvrées.");
        }
        if ($ended && $ro !== '') $html .= ak_ra_p($h($ro));
        return $html . ak_ra_vat_note_html($pdo);
    }
}

if (!function_exists('ak_trial_email_load')) {
    /**
     * Fonctions lues par les e-mails d'essai (offre d'activation, « Vous gardez … ») : chargées avant le premier
     * e-mail, quelle que soit la section du cron qui l'envoie (fin d'essai et J+3 passent avant les rappels).
     */
    function ak_trial_email_load(): void {
        static $done = false;
        if ($done) return;
        $done = true;
        foreach (['app-context.php', 'plan-helpers.php', 'stripe-config-helpers.php', 'stripe-helpers.php', 'stripe-sync-helpers.php',
                  'stripe-plan-change-helpers.php', 'trial-activation-helpers.php'] as $f) {
            if (is_file(__DIR__ . '/' . $f)) { try { require_once __DIR__ . '/' . $f; } catch (Throwable $e) {} }
        }
    }
}

if (!function_exists('ak_trial_email_offer')) {
    /**
     * Offre d'activation au moment de l'envoi (trial-activation-helpers.php, même calcul que la page de
     * paiement), ou null : fichier absent, Stripe non prêt, formule non vendable… (e-mails d'avant).
     */
    function ak_trial_email_offer(PDO $pdo, int $org_id): ?array {
        ak_trial_email_load();
        if (!function_exists('ak_trial_activation_offer')) return null;
        try {
            $o = ak_trial_activation_offer($pdo, $org_id);
        } catch (Throwable $e) {
            return null;
        }
        return (!empty($o['show']) && in_array((string)($o['mode'] ?? ''), ['setup', 'payment'], true)) ? $o : null;
    }
}

if (!function_exists('ak_trial_email_build')) {
    /**
     * Objet et corps (HTML complet) des e-mails d'essai, sans effet de bord (lecture seule de la base) :
     *   'j2'                   : aide, 2 jours après l'inscription (3 réglages concrets, AUCUN prix) ;
     *   'j7'                   : selon l'usage réel depuis le début de l'essai (ak_ra_is_active) :
     *                            actif → ses vrais chiffres + « Avec Pro, profitez-en chaque mois pour… » + formules ;
     *                            peu actif → aide pour démarrer (aucun prix) ;
     *   'j3', 'j1'             : rappels avant la fin (essai en cours) ;
     *   'fin'                  : fin d'essai (tient lieu du rappel « dernier jour » : un seul e-mail ce jour-là) ;
     *   'apres3'               : 3 jours après la fin, sans formule choisie ;
     *   'inactif'              : aucune connexion d'un administrateur depuis 7 jours pendant l'essai (relances-achat-helpers.php,
     *                            ak_ra_inactif_essai_mail : jours restants, ce qu'Assokit fait, bouton « Me reconnecter », aucun prix) ;
     *                            'j7' avec $row['reconnexion'] = true prend cette forme (J-7 d'une association inactive).
     * $row : org_id, org_name, trial_ends_at. Bouton unique : https://assokit.fr/mon-asso-plan?src=essai-<type> pour les
     * e-mails qui présentent les formules (jamais de lien de paiement direct) ; page utile du site pour l'aide.
     * Prix lus en base, chiffres réels (brouillons exclus), aucune remise. Signature « L'équipe Assokit ».
     * @return array{subject: string, html: string, cta_label: string, cta_url: string, src: string}
     */
    function ak_trial_email_build(PDO $pdo, string $kind, array $row, string $first_name): array {
        ak_trial_email_load();
        require_once __DIR__ . '/relances-achat-helpers.php';
        $e = 'ak_ra_e';
        $org_id = (int)($row['org_id'] ?? 0);
        $org_name = (string)($row['org_name'] ?? '');
        $org = $e($org_name);
        $end_ts = !empty($row['trial_ends_at']) ? strtotime((string)$row['trial_ends_at']) : false;
        $end_fr = $end_ts ? ak_ra_date_fr($end_ts) : '';
        $stripe = function_exists('ak_stripe_is_configured') && ak_stripe_is_configured($pdo);
        $src = 'essai-' . $kind;
        $subject = '';
        $body = '';
        $preheader = '';
        $cta = 'Choisir ma formule';
        $url = ak_ra_plan_url($src);
        // Activation au moment de l'envoi : « 0 € aujourd’hui » SEULEMENT si le premier prélèvement tombe à la fin de
        // l'essai (mode setup, plus de 48 h avant la fin) ; sinon (J-1) jamais « 0 € ».
        $activation = function () use ($pdo, $org_id, $e, &$cta): string {
            $o = ak_trial_email_offer($pdo, $org_id);
            if ($o && $o['mode'] === 'setup' && (string)$o['first_charge_fr'] !== '') {
                $cta = 'Activer mon abonnement';
                // Dates en toutes lettres, comme le reste de l'e-mail ; « sans engagement » est déjà dit une fois ailleurs
                $charge_ts = (int)($o['first_charge_ts'] ?? 0);
                $charge_fr = $charge_ts > 0 ? ak_ra_date_fr($charge_ts) : (string)$o['first_charge_fr'];
                return ak_ra_p("<strong>Activez votre abonnement dès maintenant : 0 € aujourd’hui.</strong> "
                    . "Premier prélèvement le " . $e($charge_fr) . ", à la fin de l’essai."
                    // Rappel J-3 (cron § 2 bis) : seulement pour une carte enregistrée plus de 3 jours avant le prélèvement,
                    // et seulement s'il reste au moins un jour pour en bénéficier (en pratique l'e-mail J-7).
                    . ((!empty($o['reminder_3d']) && $charge_ts - time() > 4 * 86400)
                       ? " Si vous activez avant le " . $e(ak_ra_date_fr($charge_ts - 3 * 86400)) . ", vous recevrez un rappel par e-mail 3 jours avant le prélèvement." : ''));
            }
            if ($o) {
                $cta = 'Activer mon abonnement';
                return ak_ra_p("<strong>Activez votre abonnement en 2 minutes : vous gardez tout, sans interruption.</strong>");
            }
            return '';
        };
        $help = "Besoin d’un coup de main ? Répondez simplement à cet e-mail, ou écrivez-nous depuis votre espace, rubrique Support : "
              . "une personne de l’équipe vous répond en moins de 24\u{00A0}h ouvrées.";

        if ($kind === 'inactif' || ($kind === 'j7' && !empty($row['reconnexion']))) {
            // Inactivité (ou J-7 « reconnexion ») : texte et bouton propres, page de connexion du site (aucun lien de connexion automatique)
            $m = ak_ra_inactif_essai_mail($pdo, $row, $first_name);
            return ['subject' => $m['subject'], 'html' => $m['html'], 'cta_label' => $m['cta_label'], 'cta_url' => $m['cta_url'], 'src' => $m['src']];
        } elseif ($kind === 'j2') {
            // Aide : trois réglages concrets qui existent sur le site, choisis parmi ceux qui ne sont pas encore faits
            $steps = ak_ra_j2_steps($pdo, $org_id);
            $n = count($steps);
            $subject = ($n >= 3 ? '3 choses' : ($n === 2 ? '2 choses' : 'Une chose')) . ' qu’Assokit peut faire pour ' . $org_name . ' dès cette semaine';
            $preheader = 'Quelques minutes de réglage, des heures gagnées chaque mois.';
            $body = ak_ra_p("Bienvenue sur Assokit ! Votre essai gratuit de la formule Pro est en cours pour <strong>" . $org . "</strong>"
                    . ($end_fr !== '' ? " jusqu’au " . $e($end_fr) : '') . ".")
                  . ak_ra_p(($n > 1 ? "Voici " . $n . " réglages qui font gagner du temps dès les premiers jours ; comptez quelques minutes pour chacun :"
                                    : "Voici un réglage qui fait gagner du temps dès les premiers jours :"), 'margin-bottom:6px;')
                  . ak_ra_steps_html($steps, $src)
                  . ak_ra_p($help);
            $cta = 'Ouvrir mon espace';
            $url = ak_ra_url('/dashboard', $src);
        } elseif ($kind === 'j7') {
            $facts = ak_ra_trial_facts($pdo, $org_id);
            if (ak_ra_is_active($facts)) {
                $src = 'essai-j7-actif';
                $url = ak_ra_plan_url($src);
                // Neutre sur la durée : un essai prolongé par le Fondateur n'est plus dans sa « première semaine »
                $subject = "Votre essai Assokit, en chiffres";
                $preheader = "Ce qui s’est passé pour " . $org_name . " depuis le début de votre essai.";
                $lines = array_map($e, ak_facts_sentences($facts, '', $org_name));
                $body = ak_ra_p("Votre essai de la formule Pro se termine le <strong>" . $e($end_fr) . "</strong> pour <strong>" . $org . "</strong>. "
                        . "Voici ce qui s’est passé depuis le début :", 'margin-bottom:4px;')
                      . ak_ra_list($lines)
                      . ak_ra_p("<strong>Avec Pro, profitez-en chaque mois pour :</strong>", 'margin-bottom:4px;')
                      . ak_ra_list([
                            'laisser Assokit relancer à votre place les factures impayées et les cotisations ;',
                            'créer automatiquement vos factures récurrentes ;',
                            'faire signer vos devis en ligne, puis les transformer en facture en un clic ;',
                            'demander au copilote ce qui reste à faire cette semaine.',
                        ])
                      . ak_ra_p("Pro : <strong>" . $e(ak_ra_price($pdo, 'assokit')) . "</strong>, sans engagement, annulable à tout moment. Vous n’avez rien à ressaisir."
                        . (($an = ak_ra_annual_sentence($pdo, 'assokit')) !== '' ? ' ' . $an : ''))
                      . $activation()
                      . ak_ra_p("Vous gérez surtout à la main ? <strong>Essentiel</strong> (" . $e(ak_ra_price($pdo, 'ak-essentiel')) . ") garde toute votre gestion. "
                        . "Vous êtes plusieurs à gérer chaque jour ? <strong>Équipe</strong> (" . $e(ak_ra_price($pdo, 'ak-equipe')) . ") donne à chacun ses priorités du jour.")
                      . ak_ra_p("Si vous ne choisissez rien, rien n’est prélevé." . (($ro = ak_ra_readonly_sentence($pdo)) !== '' ? ' ' . $e($ro) : ''))
                      . ak_ra_vat_note_html($pdo);
            } else {
                // Peu d'usage : de l'aide, pas de prix
                $src = 'essai-j7-aide';
                $steps = array_slice(ak_ra_j2_steps($pdo, $org_id), 0, 2);
                $subject = "Encore 7 jours d’essai : on vous aide à démarrer ?";
                $preheader = "Deux réglages pour voir ce qu’Assokit peut faire pour " . $org_name . ".";
                $body = ak_ra_p("Votre essai gratuit de la formule Pro se termine le <strong>" . $e($end_fr) . "</strong> pour <strong>" . $org . "</strong>. "
                        . "Il vous reste une semaine pour voir ce qu’Assokit peut faire pour vous. Le plus rapide pour commencer :", 'margin-bottom:6px;')
                      . ak_ra_steps_html($steps, $src)
                      . ak_ra_p("Vous préférez qu’on vous accompagne ? Répondez simplement à cet e-mail : nous pouvons vous aider à importer vos membres ou à faire vos premiers réglages.")
                      . ak_ra_p("Votre essai est gratuit et sans engagement : à sa fin, rien n’est prélevé sans votre accord.");
                $cta = 'Ouvrir mon espace';
                $url = ak_ra_url('/dashboard', $src);
            }
        } elseif (in_array($kind, ['j3', 'j1'], true)) {
            $days = (int)substr($kind, 1);
            if ($days === 1) {
                $subject = "Votre essai se termine demain";
                $corps = "Votre essai de la formule Pro se termine <strong>demain</strong> pour ";
            } else {
                // Texte du kit (J-3)
                $subject = "Plus que 3 jours d’essai : on garde ce que vous avez construit ?";
                $corps = "Votre essai de la formule Pro se termine le <strong>" . $e($end_fr) . "</strong> pour ";
            }
            $lines = ak_facts_sentences(ak_ra_trial_facts($pdo, $org_id), 'Depuis le début de votre essai,', $org_name);
            $body = ak_ra_p($corps . "<strong>" . $org . "</strong>.")
                  . ($lines ? ak_ra_p($e(implode(' ', $lines))) : '');
            $body .= $activation();
            $body .= ak_trial_mail_offer($pdo, false);
        } elseif ($kind === 'fin') {
            // « aujourd'hui », ou « le 17 janvier 2027 » si l'e-mail part après le jour de fin
            $quand = ($end_ts && date('Y-m-d', $end_ts) !== date('Y-m-d')) ? "le " . $end_fr : "aujourd’hui";
            $kept = ak_ra_kept_sentence($pdo, $org_id);
            $subject = "Votre essai est terminé : vos données vous attendent";
            $body = ak_ra_p("Votre essai s’est terminé " . $e($quand) . " pour <strong>" . $org . "</strong>. Rien n’a été prélevé.")
                  . ($kept !== '' ? ak_ra_p($e($kept)) : '')
                  // L'association n'a jamais souscrit : « choisir », pas « réactiver » ; « sans engagement » est dit une
                  // seule fois, dans l'offre qui suit (ak_trial_mail_offer)
                  . ak_ra_p("<strong>Vos données sont intactes : choisissez votre formule en 2 minutes</strong>" . ($stripe ? " (paiement sécurisé par Stripe)" : '') . ".")
                  . ak_trial_mail_offer($pdo, true);
            $cta = 'Choisir ma formule';
        } elseif ($kind === 'apres3') {
            $subject = "Vos données vous attendent toujours sur Assokit";
            $kept = ak_ra_kept_sentence($pdo, $org_id, true);
            $an = ak_ra_annual_sentence($pdo, 'assokit');
            $ro = ak_ra_readonly_sentence($pdo);
            $body = ak_ra_p("Votre essai s’est terminé" . ($end_fr !== '' ? " le " . $e($end_fr) : '') . " pour <strong>" . $org . "</strong>. "
                    . "Tout est resté en place : vos réglages et vos données" . ($kept !== '' ? ' (' . $e($kept) . ')' : '') . ".")
                  . ak_ra_p("<strong>Choisissez votre formule en 2 minutes</strong> et reprenez exactement où vous en étiez. "
                    . ($stripe ? "Paiement sécurisé par Stripe, " : '') . "sans engagement, annulable à tout moment.")
                  . ak_ra_p("Pro : <strong>" . $e(ak_ra_price($pdo, 'assokit')) . "</strong>. Essentiel (" . $e(ak_ra_price($pdo, 'ak-essentiel')) . ") et Équipe ("
                    . $e(ak_ra_price($pdo, 'ak-equipe')) . ") sont sur la même page." . ($an !== '' ? ' ' . $an : ''))
                  . ($ro !== '' ? ak_ra_p($e($ro)) : '')
                  . ak_ra_p($help)
                  . ak_ra_vat_note_html($pdo);
            $cta = 'Choisir ma formule';
        } else {
            throw new InvalidArgumentException('ak_trial_email_build : type inconnu');
        }

        $html = ak_ra_wrap($first_name, $body, $url, $cta, $org_name, $preheader);
        return ['subject' => $subject, 'html' => $html, 'cta_label' => $cta, 'cta_url' => $url, 'src' => $src];
    }
}

if (!function_exists('ak_trial_mail_send')) {
    /**
     * Envoie un e-mail d'essai ('j2', 'j7', 'j3', 'j1', 'fin', 'apres3', 'inactif') à UN administrateur, par le socle des
     * e-mails commerciaux (marketing-helpers.php, ak_marketing_send) :
     *   - garde : rien vers un compte ou une association de démonstration ou d'examen, une adresse désinscrite,
     *     une demande d'espace iPhone en attente, une association suspendue à la main ou fermée ;
     *   - pied « Vous recevez cet e-mail parce que vous administrez … Me désinscrire » et en-têtes
     *     List-Unsubscribe ; calendrier « essai » (hors plafond d'un e-mail commercial par mois) ; journal.
     * Journal (marketing_envois.kind) : « essai-<type> », « essai-inactif », et « essai-j7-inactif » pour le J-7 « reconnexion ».
     * @param array $row    org_id, org_name, trial_ends_at (et 'reconnexion' => true pour le J-7 d'une association inactive)
     * @param array $admin  email, first_name
     * @return array{status: string, reason: ?string}  'sent' | 'blocked' (garde : ne pas réessayer) | 'failed'
     */
    function ak_trial_mail_send(PDO $pdo, array $row, array $admin, string $kind): array {
        if (!is_file(__DIR__ . '/marketing-helpers.php')) return ['status' => 'failed', 'reason' => 'marketing-helpers.php absent'];
        require_once __DIR__ . '/marketing-helpers.php';
        $org_id = (int) ($row['org_id'] ?? 0);
        $email = (string) ($admin['email'] ?? '');
        // Garde d'abord : l'e-mail n'est même pas composé pour une adresse refusée
        $why = ak_marketing_block_reason($pdo, $org_id, $email);
        if ($why !== null) return ['status' => 'blocked', 'reason' => $why];
        $m = ak_trial_email_build($pdo, $kind, $row, (string) ($admin['first_name'] ?? ''));
        $jk = ($kind === 'j7' && !empty($row['reconnexion'])) ? 'j7-inactif' : $kind;
        $r = ak_marketing_send($pdo, $org_id, $email, $m['subject'], $m['html'],
            ['kind' => 'essai-' . $jk, 'calendrier' => 'essai', 'org_name' => (string) ($row['org_name'] ?? ''),
             'reply_to' => function_exists('ak_ra_reply_to') ? ak_ra_reply_to() : 'contact@assokit.fr']);
        return ['status' => $r['status'], 'reason' => $r['reason']];
    }
}

// Bibliothèque seulement (tests, autres scripts) : les fonctions ci-dessus, sans lancer le cron
if (defined('AK_TRIAL_CHECK_LIB')) return;

// php-cgi (/usr/bin/php sur O2Switch) : PHP_SAPI vaut « cgi-fcgi », sans REQUEST_METHOD ; c'est aussi la ligne de commande
$is_cli = (PHP_SAPI === 'cli') || !isset($_SERVER['REQUEST_METHOD']);
$has_key = is_string($_GET['key'] ?? null) && defined('CRON_SECRET') && (string)CRON_SECRET !== '' && hash_equals((string)CRON_SECRET, $_GET['key']);
if (!$is_cli && !$has_key) { http_response_code(403); die('Forbidden'); }

echo "[" . date('Y-m-d H:i:s') . "] CRON trial-check demarre\n";

// Relevé des prix des pages vitrines sans base (uploads/offer-price.json : accueil, pages « logiciel-… ») :
// réécrit à chaque passage s'il diffère de la base (sinon rien n'est écrit). Après un changement de prix
// en base (migration ou Pilotage), ces pages sont donc à jour en 10 minutes au plus, sans visite de /tarifs.
try { ak_pricing_state($pdo); } catch (Throwable $e) { /* relevé non réécrit : les pages gardent le précédent */ }

require_once __DIR__ . '/cron-lots.php';
if (!ak_lot_demarrer($pdo, 'trial-check')) exit(0);

// 0. Abonnements souscrits pendant l'essai dont l'essai est fini depuis plus de 2 heures : Stripe a dû
// prélever le premier mois (une heure environ après la fin de l'essai). Sans nouvelle (webhook en retard
// ou perdu), l'abonnement est relu chez Stripe : payé → actif ; refusé → en retard ; arrêté → note retirée
// (la fin d'essai normale suit). Passé AK_TRIAL_CARD_GRACE_DAYS jours sans réponse, la fin d'essai reprend.
if (isset(ak_db_columns($pdo, 'organizations')['stripe_trial_sub_id'])) {
    @require_once __DIR__ . '/stripe-config-helpers.php';
    @require_once __DIR__ . '/stripe-helpers.php';
    require_once __DIR__ . '/stripe-sync-helpers.php';
    if (function_exists('ak_stripe_get_secret_key') && ak_stripe_get_secret_key($pdo)) {
        $relus = 0;
        $q = $pdo->query("SELECT id, stripe_trial_sub_id FROM organizations
                          WHERE COALESCE(stripe_trial_sub_id, '') <> '' AND deleted_at IS NULL
                            AND trial_ends_at IS NOT NULL AND trial_ends_at < NOW() - INTERVAL 2 HOUR
                          ORDER BY trial_ends_at ASC LIMIT " . max(1, (int) ak_lot_place()));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!ak_lot_encore()) break;
            ak_lot_fait();
            try {
                $err = null;
                $sub = ak_stripe_fetch_subscription($pdo, (string) $row['stripe_trial_sub_id'], $err);
                if ($sub === false) { echo "  ! Org #" . $row['id'] . " : Stripe injoignable (" . $err . ")\n"; continue; }
                if ($sub === null) ak_stripe_trial_clear($pdo, (int) $row['id'], (string) $row['stripe_trial_sub_id']);
                else ak_handle_subscription_event($pdo, $sub, 'customer.subscription.updated');
                $relus++;
            } catch (Throwable $e) { error_log('[cron-trial-check] relecture abonnement d’essai org #' . $row['id'] . ': ' . get_class($e) . ' ' . $e->getMessage()); }
        }
        if ($relus) echo "→ " . $relus . " abonnement(s) souscrit(s) pendant l'essai relu(s) chez Stripe\n";
    }
}

// 1. Essais terminés → ancienne ligne « suspended », plan Démarrage, e-mail de fin
//
// Abonnement souscrit pendant l'essai (ak_org_no_trial_card_sql) : Stripe prélève le premier mois à la fin
// de l'essai ; l'association n'est pas basculée (le paiement termine l'essai), sauf sans nouvelle de Stripe
// AK_TRIAL_CARD_GRACE_DAYS jours après.
//
// Premier prélèvement SEPA en cours de vérification par la banque (ak_org_not_payment_pending_sql) :
// l'essai attend la réponse de la banque, il n'est pas terminé pendant ce temps.
//
// Un client payant n'est jamais concerné (son ancienne ligne a pu rester « trial ») : il ne
// reçoit pas « votre essai a pris fin ». Une association résiliée, ou suspendue à la main
// (suspended_reason renseigné par le cockpit ou l'appli), voit sa ligne basculer sans e-mail.
$has_reason = isset(ak_db_columns($pdo, 'organizations')['suspended_reason']);
$stmt = $pdo->query("
    SELECT s.id AS sub_id, s.org_id, o.name AS org_name, o.trial_ends_at, o.status AS org_status,
           " . ($has_reason ? "o.suspended_reason" : "NULL") . " AS suspended_reason
    FROM subscriptions s
    JOIN organizations o ON o.id = s.org_id
    WHERE s.status = 'trial'
      AND o.trial_ends_at IS NOT NULL
      AND o.trial_ends_at < NOW()
      AND o.deleted_at IS NULL
      AND " . ak_org_not_payment_pending_sql($pdo) . "
      AND " . ak_org_no_trial_card_sql($pdo) . "
      AND NOT EXISTS (SELECT 1 FROM asso_subscriptions a JOIN asso_plans p ON p.id = a.plan_id
                      WHERE a.org_id = o.id AND " . ak_paid_sub_sql($pdo, 'a', 'p') . ")
    ORDER BY o.trial_ends_at ASC
    LIMIT " . (int) ak_lot_place());
$expired = $stmt->fetchAll();
echo "→ " . count($expired) . " essai(s) expire(s)\n";

$updated = 0;
foreach ($expired as $row) {
    if (!ak_lot_encore()) break;
    ak_lot_fait();
    try {
        $pdo->prepare("UPDATE subscriptions SET status='suspended'"
                      . (isset(ak_db_columns($pdo, 'subscriptions')['updated_at']) ? ", updated_at=NOW()" : "")
                      . " WHERE id=?")
            ->execute([$row['sub_id']]);
        $updated++;
        // Statut lu AVANT la bascule : « trial » (ou « suspended » posé par la fin d'essai, sans motif) = fin naturelle
        $by_hand = $row['org_status'] === 'cancelled'
                || ($row['org_status'] === 'suspended' && trim((string) $row['suspended_reason']) !== '');
        ak_trial_expire($pdo, (int) $row['org_id']);
        echo "  ✓ Org #" . $row['org_id'] . " " . $row['org_name'] . " → suspended" . ($by_hand ? " (sans e-mail : " . $row['org_status'] . " à la main)" : "") . "\n";
        if ($by_hand) continue;

        // Une seule fois par fin d'essai, même si l'association a plusieurs anciennes lignes
        $fin = date('Y-m-d', strtotime((string) $row['trial_ends_at']));
        if (!ak_envoi_reserver($pdo, 'trial-check', (int) $row['org_id'], 'fin:' . $fin)) continue;
        // Un seul e-mail le jour de la fin : si l'ancien rappel « dernier jour » (J-0, avant la fusion) est déjà
        // parti pour cette date, l'e-mail de fin n'est pas envoyé en plus (bascule faite, rien d'autre).
        if (ak_db_columns($pdo, 'cron_envois')) {
            try {
                $j0 = $pdo->prepare("SELECT COUNT(*) FROM cron_envois WHERE job = 'trial-check' AND org_id = ? AND cle = ? AND DATE(sent_at) = CURDATE()");
                $j0->execute([(int) $row['org_id'], 'j0:' . $fin]);
                if ((int) $j0->fetchColumn() > 0) { echo "  · Org #" . $row['org_id'] . " : rappel du dernier jour déjà parti aujourd'hui, pas d'e-mail de fin en plus\n"; continue; }
            } catch (Throwable $e) {}
        }
        // La durée n'est plus annoncée : un essai prolongé ou ouvert par le fondateur ne dure pas AK_TRIAL_DAYS jours

        $admins = $pdo->prepare("SELECT email, first_name FROM users WHERE org_id=? AND role='admin' AND is_active=1");
        $admins->execute([$row['org_id']]);
        if (function_exists('ak_email_template_wrap')) {
            foreach ($admins->fetchAll() as $a) {
                if (!filter_var($a['email'], FILTER_VALIDATE_EMAIL)) continue;
                try {
                    // Fin d'essai (ak_trial_email_build 'fin') : « aujourd'hui », ou « le JJ/MM/AAAA » si l'e-mail
                    // part après le jour de fin ; « Choisir ma formule » vers /mon-asso-plan.
                    // Garde, pied de désinscription et List-Unsubscribe : ak_trial_mail_send (marketing-helpers.php).
                    $r = ak_trial_mail_send($pdo, $row, $a, 'fin');
                    if ($r['status'] === 'blocked') echo "  · Org #" . $row['org_id'] . " : e-mail de fin non envoyé à un administrateur (" . $r['reason'] . ")\n";
                    elseif ($r['status'] === 'failed') error_log('[cron-trial-check] email expire: ' . $r['reason']);
                } catch (Throwable $e) { error_log('[cron-trial-check] email expire: ' . $e->getMessage()); }
            }
        }
    } catch (Throwable $e) { error_log('[cron-trial-check] bascule: ' . $e->getMessage()); }
}

// 1 bis. Essais terminés sans ancienne ligne « trial » (association créée hors inscription,
// suspendue puis réactivée, ligne d'essai annulée à tort…) : même bascule, sans e-mail.
// cron-job-essai fait le même rattrapage ; ici, il a lieu dans les 10 minutes.
$rattrapes = 0;
foreach (ak_trial_expired_org_ids($pdo, max(1, (int) ak_lot_place())) as $oid) {
    if (!ak_lot_encore()) break;
    ak_lot_fait();
    try {
        if (ak_trial_expire($pdo, $oid)) $rattrapes++;
    } catch (Throwable $e) { error_log('[cron-trial-check] rattrapage org #' . $oid . ': ' . get_class($e)); }
}
// Peut aussi reprendre une association de l'étape 1 dont la ligne d'essai a été recréée entre-temps
// (page ouverte pendant le passage) : le libellé ne présume pas de l'ancienne table.
if ($rattrapes) echo "→ " . $rattrapes . " ligne(s) d'essai passée(s) en Démarrage (rattrapage)\n";

// 1 ter. Abonnements résiliés arrivés à échéance → plan gratuit Démarrage (comme une fin d'essai,
// sans e-mail : la date a été annoncée à la résiliation). La page la fait aussi à la première visite.
if (ak_lot_encore()) {
    $resilies = ak_sub_expire_cancelled($pdo, null, max(1, (int) ak_lot_place()));
    if ($resilies) {
        ak_lot_fait($resilies);
        echo "→ " . $resilies . " abonnement(s) résilié(s) passé(s) au plan Démarrage\n";
    }
}

// 1 quater. Après la fin (J+3) : UN e-mail « vos données vous attendent » par fin d'essai, 3 à 10 jours après
// une fin NATURELLE sans formule choisie (ni résiliée, ni suspendue à la main, ni démo, ni abonnement souscrit
// pendant l'essai, ni paiement SEPA en cours, ni client payant). Une conversion efface trial_ends_at : elle
// sort d'elle-même de la sélection. Clé : « apres3:<date de fin> » (une prolongation puis une nouvelle fin
// en redonne un). Administrateurs actifs seulement.
if (ak_lot_encore()) {
    $ocols = ak_db_columns($pdo, 'organizations');
    $stmt = $pdo->query("
        SELECT o.id AS org_id, o.name AS org_name, o.trial_ends_at
        FROM organizations o
        WHERE o.trial_ends_at IS NOT NULL
          AND o.trial_ends_at BETWEEN NOW() - INTERVAL 10 DAY AND NOW() - INTERVAL 3 DAY
          AND o.deleted_at IS NULL
          AND o.status <> 'cancelled'
          AND " . (isset($ocols['slug']) ? "(o.slug IS NULL OR o.slug NOT LIKE 'demo-%')" : "1") . "
          AND " . (isset($ocols['suspended_reason']) ? "TRIM(COALESCE(o.suspended_reason, '')) = ''" : "1") . "
          AND " . (isset($ocols['stripe_trial_sub_id']) ? "COALESCE(o.stripe_trial_sub_id, '') = ''" : "1") . "
          AND " . ak_org_not_payment_pending_sql($pdo) . "
          AND NOT EXISTS (SELECT 1 FROM asso_subscriptions a JOIN asso_plans p ON p.id = a.plan_id
                          WHERE a.org_id = o.id AND " . ak_paid_sub_sql($pdo, 'a', 'p') . ")"
        . (ak_db_columns($pdo, 'cron_envois') ? "
          AND NOT EXISTS (SELECT 1 FROM cron_envois e WHERE e.job = 'trial-check' AND e.org_id = o.id
                          AND e.cle = CONCAT('apres3:', DATE_FORMAT(o.trial_ends_at, '%Y-%m-%d')))" : "") . "
        ORDER BY o.trial_ends_at ASC
        LIMIT " . max(1, (int) ak_lot_place()));
    $rs = $stmt->fetchAll();
    $apres = 0;
    foreach ($rs as $row) {
        if (!ak_lot_encore()) break;
        ak_lot_fait();
        $cle = 'apres3:' . date('Y-m-d', strtotime((string) $row['trial_ends_at']));
        if (!ak_envoi_reserver($pdo, 'trial-check', (int) $row['org_id'], $cle)) continue;
        $parti = false;
        $admins = $pdo->prepare("SELECT email, first_name FROM users WHERE org_id=? AND role='admin' AND is_active=1");
        $admins->execute([$row['org_id']]);
        if (function_exists('ak_email_template_wrap')) {
            foreach ($admins->fetchAll() as $a) {
                if (!filter_var($a['email'], FILTER_VALIDATE_EMAIL)) continue;
                try {
                    // Refus de la garde (démo, désinscrit…) : traité, la relance n'est pas reportée
                    $r = ak_trial_mail_send($pdo, $row, $a, 'apres3');
                    if ($r['status'] !== 'failed') $parti = true;
                    if ($r['status'] === 'blocked') echo "  · Org #" . $row['org_id'] . " : relance après la fin non envoyée à un administrateur (" . $r['reason'] . ")\n";
                    elseif ($r['status'] === 'failed') error_log('[cron-trial-check] après la fin: ' . $r['reason']);
                } catch (Throwable $e) { error_log('[cron-trial-check] après la fin: ' . $e->getMessage()); }
            }
        }
        if ($parti) {
            $apres++;
        } else {
            ak_envoi_rendre($pdo, 'trial-check', (int) $row['org_id'], $cle);
            echo "  ! Org #" . $row['org_id'] . " : aucun e-mail parti, relance après la fin reportée\n";
        }
    }
    echo "→ Après la fin (J+3) : " . $apres . " relance(s)\n";
}

// 2. Rappels J-7, J-3 et J-1 (J-0 fusionné avec l'e-mail de fin d'essai)
//
// J-7 et J-0 viennent de cron-job-essai, qui envoyait les mêmes rappels
// en parallèle depuis organizations : une association à J-3 recevait
// donc deux e-mails. Ce cron-ci est désormais le seul à les envoyer, à
// partir de l'ancienne table subscriptions (une ligne « trial » par essai :
// ak_legacy_sub_trial la crée quand le fondateur ouvre ou prolonge un essai).
// Le bandeau, lui, lit ak_org_plan_state(), comme les badges.
//
// Ils sont DÉPLACÉS et non supprimés : ne garder que J-3 et J-1 aurait
// fait disparaître sans bruit l'alerte d'une semaine avant et celle du
// dernier jour.
// Seuls les essais EN COURS sont relancés : ni une association suspendue ou résiliée à la main,
// ni un client payant dont l'ancienne ligne serait restée « trial », ni une association dont le
// premier prélèvement SEPA est en cours de vérification (elle a déjà payé : « choisissez votre
// formule » l'inviterait à payer une seconde fois), ni une association qui a souscrit pendant l'essai
// (carte enregistrée : elle reçoit à la place le rappel « premier prélèvement le … », section 2 bis).
// J-0 n'est plus envoyé : le dernier jour, l'e-mail de fin d'essai (section 1) est le seul e-mail (fusion J-0 / fin,
// qui partaient le même jour). Le nombre total d'e-mails d'essai ne change pas avec le nouvel e-mail J+2.
foreach ([7, 3, 1] as $days_left) {
    // trial_ends_at est ramenée : elle sert de clé de dédoublonnage.
    // Sans elle, la clé serait « j3: » pour tout le monde et le premier
    // rappel envoyé bloquerait tous les autres.
    $stmt = $pdo->prepare("
        SELECT s.id AS sub_id, s.org_id, o.name AS org_name, o.trial_ends_at
        FROM subscriptions s
        JOIN organizations o ON o.id = s.org_id
        WHERE s.status = 'trial'
          AND o.deleted_at IS NULL
          AND o.status NOT IN ('suspended', 'cancelled')
          AND o.trial_ends_at >= NOW()
          AND DATE(o.trial_ends_at) = DATE(DATE_ADD(NOW(), INTERVAL ? DAY))
          AND " . ak_org_not_payment_pending_sql($pdo) . "
          AND " . (isset(ak_db_columns($pdo, 'organizations')['stripe_trial_sub_id']) ? "COALESCE(o.stripe_trial_sub_id, '') = ''" : "1") . "
          AND NOT EXISTS (SELECT 1 FROM asso_subscriptions a JOIN asso_plans p ON p.id = a.plan_id
                          WHERE a.org_id = o.id AND " . ak_paid_sub_sql($pdo, 'a', 'p') . ")
        ORDER BY s.org_id
        LIMIT " . (int) ak_lot_place() . "
    ");
    $stmt->execute([$days_left]);
    $rs = $stmt->fetchAll();
    echo "→ J-" . $days_left . " : " . count($rs) . " rappel(s)\n";

    foreach ($rs as $row) {
        if (!ak_lot_encore()) break 2;
        ak_lot_fait();

        // Ce cron ne notait rien : il comptait sur le fait de ne tourner
        // qu'une fois par jour. Lancé toutes les dix minutes pour tenir
        // 10 000 associations, il enverrait le même rappel 96 fois.
        //
        // La clé porte la date d'échéance et non celle du jour : le
        // rappel J-3 d'un essai donné n'est dû qu'une fois, quelle que
        // soit l'heure à laquelle le cron passe.
        $cle = 'j' . $days_left . ':' . date('Y-m-d', strtotime((string) $row['trial_ends_at']));
        if (!ak_envoi_reserver($pdo, 'trial-check', (int) $row['org_id'], $cle)) {
            continue;   // déjà parti
        }
        $parti = false;
        // J-7 d'une association dont aucun administrateur ne s'est connecté depuis 7 jours (l'inscription compte comme
        // jour 0) : le J-7 prend la forme « reconnexion » et tient lieu de l'e-mail d'inactivité de l'essai (§ 2 quater).
        $row['reconnexion'] = false;
        if ($days_left === 7 && is_file(__DIR__ . '/relances-achat-helpers.php')) {
            try {
                require_once __DIR__ . '/relances-achat-helpers.php';
                $row['reconnexion'] = ak_ra_j7_reconnexion($pdo, (int) $row['org_id']);
            } catch (Throwable $e) { error_log('[cron-trial-check] J-7 reconnexion: ' . get_class($e)); }
        }

        $admins = $pdo->prepare("SELECT email, first_name FROM users WHERE org_id=? AND role='admin' AND is_active=1");
        $admins->execute([$row['org_id']]);
        if (function_exists('ak_email_template_wrap')) {
            foreach ($admins->fetchAll() as $a) {
                if (!filter_var($a['email'], FILTER_VALIDATE_EMAIL)) continue;
                try {
                    // Texte : ak_trial_email_build (activation « 0 € aujourd’hui » tant que possible, volumes réels, offre).
                    // Garde, pied de désinscription, List-Unsubscribe : ak_trial_mail_send. Refus de la garde = traité.
                    $r = ak_trial_mail_send($pdo, $row, $a, 'j' . $days_left);
                    if ($r['status'] !== 'failed') $parti = true;
                    if ($r['status'] === 'blocked') echo "  · Org #" . $row['org_id'] . " : rappel J-" . $days_left . " non envoyé à un administrateur (" . $r['reason'] . ")\n";
                    elseif ($r['status'] === 'failed') error_log('[cron-trial-check] rappel: ' . $r['reason']);
                } catch (Throwable $e) { error_log('[cron-trial-check] rappel: ' . $e->getMessage()); }
            }
        }

        // Rien n'est parti : on rend la réservation, sinon une panne de
        // messagerie d'une minute ferait sauter le rappel pour de bon.
        if (!$parti) {
            ak_envoi_rendre($pdo, 'trial-check', (int) $row['org_id'], $cle);
            echo "  ! Org #" . $row['org_id'] . " : aucun e-mail parti, rappel reporté\n";
        } elseif (!empty($row['reconnexion'])) {
            // Compte comme l'e-mail d'inactivité de cet essai : il ne repartira pas en plus
            ak_envoi_reserver($pdo, 'trial-check', (int) $row['org_id'], ak_ra_inactif_essai_cle($pdo, (int) $row['org_id']));
            echo "  · Org #" . $row['org_id'] . " : J-7 sous la forme « reconnexion » (aucune connexion depuis 7 jours)\n";
        }
    }
}

// 2 ter. J+2 : UN e-mail d'aide, 2 à 4 jours après la création de l'association, pendant un essai en cours qui a
// encore plus de 9 jours devant lui : le rappel J-7 ne tombe jamais le même jour ni le lendemain (un essai court ou
// raccourci n'en reçoit pas : J-7, J-3 et J-1 suffisent ; l'essai habituel de 14-15 jours le reçoit). Trois réglages
// concrets du site, choisis parmi ceux qui ne sont pas encore faits ; AUCUN prix. Mêmes exclusions que les rappels
// J-7/J-3/J-1 : ni client payant, ni souscription pendant l'essai (stripe_trial_sub_id), ni premier prélèvement SEPA
// en vérification, seulement une ligne d'essai « trial » ; ni association suspendue ou résiliée (demande d'espace
// iPhone en attente comprise : suspendue tant qu'elle n'est pas validée).
// Clé : « j2:<date de création> ». Garde commune (démos, examens, désinscrits) : ak_trial_mail_send.
if (ak_lot_encore() && isset(ak_db_columns($pdo, 'organizations')['created_at'])) {
    $carnet = (bool) ak_db_columns($pdo, 'cron_envois');
    $stmt = $pdo->query("
        SELECT o.id AS org_id, o.name AS org_name, o.trial_ends_at, o.created_at
        FROM organizations o
        WHERE o.deleted_at IS NULL
          AND o.status NOT IN ('suspended', 'cancelled')
          AND o.created_at <= NOW() - INTERVAL 2 DAY
          AND o.created_at >  NOW() - INTERVAL 4 DAY
          AND o.trial_ends_at IS NOT NULL
          AND o.trial_ends_at > NOW() + INTERVAL 9 DAY
          AND EXISTS (SELECT 1 FROM subscriptions s WHERE s.org_id = o.id AND s.status = 'trial')
          AND " . ak_org_not_payment_pending_sql($pdo) . "
          AND " . (isset(ak_db_columns($pdo, 'organizations')['stripe_trial_sub_id']) ? "COALESCE(o.stripe_trial_sub_id, '') = ''" : "1") . "
          AND NOT EXISTS (SELECT 1 FROM asso_subscriptions a JOIN asso_plans p ON p.id = a.plan_id
                          WHERE a.org_id = o.id AND " . ak_paid_sub_sql($pdo, 'a', 'p') . ")"
        . ($carnet ? "
          AND NOT EXISTS (SELECT 1 FROM cron_envois e WHERE e.job = 'trial-check' AND e.org_id = o.id
                          AND e.cle = CONCAT('j2:', DATE_FORMAT(o.created_at, '%Y-%m-%d')))" : "") . "
        ORDER BY o.created_at ASC
        LIMIT " . max(1, (int) ak_lot_place()));
    $rs = $stmt->fetchAll();
    $aides = 0;
    foreach ($rs as $row) {
        if (!ak_lot_encore()) break;
        ak_lot_fait();
        $cle = 'j2:' . date('Y-m-d', strtotime((string) $row['created_at']));
        if (!ak_envoi_reserver($pdo, 'trial-check', (int) $row['org_id'], $cle)) continue;
        $parti = false;
        $admins = $pdo->prepare("SELECT email, first_name FROM users WHERE org_id=? AND role='admin' AND is_active=1");
        $admins->execute([$row['org_id']]);
        foreach ($admins->fetchAll() as $a) {
            if (!filter_var($a['email'], FILTER_VALIDATE_EMAIL)) continue;
            try {
                $r = ak_trial_mail_send($pdo, $row, $a, 'j2');
                if ($r['status'] !== 'failed') $parti = true;
                if ($r['status'] === 'blocked') echo "  · Org #" . $row['org_id'] . " : e-mail d'aide J+2 non envoyé à un administrateur (" . $r['reason'] . ")\n";
                elseif ($r['status'] === 'failed') error_log('[cron-trial-check] aide J+2: ' . $r['reason']);
            } catch (Throwable $e) { error_log('[cron-trial-check] aide J+2: ' . $e->getMessage()); }
        }
        if ($parti) $aides++;
        else { ak_envoi_rendre($pdo, 'trial-check', (int) $row['org_id'], $cle); echo "  ! Org #" . $row['org_id'] . " : aucun e-mail parti, aide J+2 reportée\n"; }
    }
    echo "→ Aide J+2 : " . $aides . " e-mail(s)\n";
}

// 2 quater. Inactivité pendant l'essai : UN e-mail « Encore N jours pour profiter de votre essai Assokit » par essai,
// quand aucun administrateur actif ne s'est connecté depuis 7 jours (site, app, journal ; l'inscription compte comme
// jour 0). Jamais le même jour qu'un autre e-mail d'essai, ni dans les 2 jours avant ou après un autre e-mail d'essai
// (parti, ou programmé : J+2, J-7, J-3, J-1, fin ; rappel du préavis), ni dans les 2 derniers jours de l'essai : dans un
// essai habituel de 14 jours, c'est donc le J-7 qui prend la forme « reconnexion » (section 2) ; cet e-mail-ci ne part
// que dans un essai plus long (prolongé par le Fondateur), décalé au premier jour possible. Règles et textes :
// relances-achat-helpers.php (ak_ra_inactif_essai_motif, ak_ra_inactif_essai_mail). Mêmes exclusions SQL que les rappels
// (client payant, souscription pendant l'essai, paiement SEPA en vérification, essai en cours seulement). Clé :
// « inactif:<jour d'inscription> » (la même que le J-7 « reconnexion »). Garde commune : ak_trial_mail_send.
if (ak_lot_encore() && is_file(__DIR__ . '/relances-achat-helpers.php') && ak_db_columns($pdo, 'cron_envois')) {
    try {
        require_once __DIR__ . '/relances-achat-helpers.php';
        if (ak_ra_inactivite_on($pdo)) {
            $ocols = ak_db_columns($pdo, 'organizations');
            // Présélection (règles complètes : ak_ra_inactif_essai_motif) : à 9 jours ou moins de la fin, J-7, J-3, J-1 ou la
            // fin tombent toujours à 2 jours ou moins ; inscrite il y a au moins 7 jours ; aucun administrateur passé par la
            // page de connexion depuis 7 jours. Un essai habituel de 14 jours n'est donc jamais retenu ici (c'est son J-7).
            $stmt = $pdo->query("
                SELECT o.id AS org_id, o.name AS org_name, o.trial_ends_at, " . (isset($ocols['created_at']) ? "o.created_at" : "NULL AS created_at") . "
                FROM organizations o
                WHERE o.deleted_at IS NULL
                  AND o.status NOT IN ('suspended', 'cancelled')
                  AND o.trial_ends_at IS NOT NULL
                  AND DATE(o.trial_ends_at) >= CURDATE() + INTERVAL 10 DAY
                  AND " . (isset($ocols['created_at']) ? "o.created_at < CURDATE() - INTERVAL 6 DAY" : "1") . "
                  AND " . (isset(ak_db_columns($pdo, 'users')['last_login_at'])
                      ? "NOT EXISTS (SELECT 1 FROM users u WHERE u.org_id = o.id AND u.role = 'admin' AND u.is_active = 1
                                     AND u.last_login_at >= CURDATE() - INTERVAL 6 DAY)" : "1") . "
                  AND EXISTS (SELECT 1 FROM subscriptions s WHERE s.org_id = o.id AND s.status = 'trial')
                  AND " . ak_org_not_payment_pending_sql($pdo) . "
                  AND " . (isset($ocols['stripe_trial_sub_id']) ? "COALESCE(o.stripe_trial_sub_id, '') = ''" : "1") . "
                  AND NOT EXISTS (SELECT 1 FROM asso_subscriptions a JOIN asso_plans p ON p.id = a.plan_id
                                  WHERE a.org_id = o.id AND " . ak_paid_sub_sql($pdo, 'a', 'p') . ")
                  AND NOT EXISTS (SELECT 1 FROM cron_envois e WHERE e.job = 'trial-check' AND e.org_id = o.id AND e.cle LIKE 'inactif:%'
                                  AND e.sent_at >= o.trial_ends_at - INTERVAL 60 DAY)
                ORDER BY o.trial_ends_at ASC
                LIMIT 1000");
            $rs = $stmt->fetchAll();
            $inactifs = 0;
            foreach ($rs as $row) {
                if (!ak_lot_encore()) break;
                if (ak_ra_inactif_essai_motif($pdo, $row) !== null) continue;   // pas aujourd'hui (réexaminé au prochain passage)
                $cle = ak_ra_inactif_essai_cle($pdo, (int) $row['org_id']);
                if (!ak_envoi_reserver($pdo, 'trial-check', (int) $row['org_id'], $cle)) continue;
                ak_lot_fait();
                $parti = false;
                $admins = $pdo->prepare("SELECT email, first_name FROM users WHERE org_id=? AND role='admin' AND is_active=1");
                $admins->execute([$row['org_id']]);
                foreach ($admins->fetchAll() as $a) {
                    if (!filter_var($a['email'], FILTER_VALIDATE_EMAIL)) continue;
                    try {
                        $r = ak_trial_mail_send($pdo, $row, $a, 'inactif');
                        if ($r['status'] !== 'failed') $parti = true;
                        if ($r['status'] === 'blocked') echo "  · Org #" . $row['org_id'] . " : e-mail d'inactivité non envoyé à un administrateur (" . $r['reason'] . ")\n";
                        elseif ($r['status'] === 'failed') error_log('[cron-trial-check] inactivité: ' . $r['reason']);
                    } catch (Throwable $e) { error_log('[cron-trial-check] inactivité: ' . $e->getMessage()); }
                }
                if ($parti) $inactifs++;
                else { ak_envoi_rendre($pdo, 'trial-check', (int) $row['org_id'], $cle); echo "  ! Org #" . $row['org_id'] . " : aucun e-mail parti, e-mail d'inactivité reporté\n"; }
            }
            echo "→ Inactivité pendant l'essai : " . $inactifs . " e-mail(s)\n";
        }
    } catch (Throwable $e) { error_log('[cron-trial-check] inactivité: ' . get_class($e) . ' ' . $e->getMessage()); }
}

// 2 bis. Abonnement souscrit pendant l'essai : UN rappel au plus 3 jours avant le premier prélèvement (date et
// montant, annulation possible sans frais d'ici là). Fenêtre « dans les 3 jours » et non « à J-3 pile » : une
// souscription faite entre 48 et 72 heures avant la fin de l'essai, ou un cron arrêté ce jour-là, n'en privait
// pas l'association. Souscription faite dans ces 3 jours : l'e-mail de confirmation (« … est souscrit », date et
// montant) en tient lieu, pas de second e-mail. Clé : la date du prélèvement (une prolongation de l'essai déplace
// le prélèvement, et donc le rappel).
if (isset(ak_db_columns($pdo, 'organizations')['stripe_trial_sub_id']) && ak_lot_encore()) {
    $charge_sql = "COALESCE(o.stripe_trial_charge_at, o.trial_ends_at)";
    $carnet = (bool) ak_db_columns($pdo, 'cron_envois');
    $tax_col = isset(ak_db_columns($pdo, 'organizations')['stripe_trial_charge_tax_cents']) ? "o.stripe_trial_charge_tax_cents" : "NULL";
    $stmt = $pdo->query("
        SELECT o.id AS org_id, o.name AS org_name, o.trial_ends_at, o.stripe_trial_sub_id, o.stripe_trial_charge_at, o.stripe_trial_charge_cents,
               $tax_col AS stripe_trial_charge_tax_cents, o.stripe_trial_pm_type
        FROM organizations o
        WHERE COALESCE(o.stripe_trial_sub_id, '') <> ''
          AND o.deleted_at IS NULL
          AND o.status NOT IN ('suspended', 'cancelled')
          AND $charge_sql > NOW()
          AND $charge_sql <= DATE_ADD(NOW(), INTERVAL 3 DAY)"
        . ($carnet ? "
          AND NOT EXISTS (SELECT 1 FROM cron_envois e WHERE e.job = 'trial-check' AND e.org_id = o.id
                          AND e.cle = CONCAT('prelev3:', DATE_FORMAT($charge_sql, '%Y-%m-%d')))
          AND NOT EXISTS (SELECT 1 FROM cron_envois e WHERE e.job = 'stripe' AND e.org_id = o.id
                          AND e.cle = LEFT(CONCAT('souscrit:', o.stripe_trial_sub_id), 60)
                          AND e.sent_at >= DATE_SUB($charge_sql, INTERVAL 3 DAY))" : "") . "
        ORDER BY $charge_sql ASC
        LIMIT " . (int) ak_lot_place());
    $rs = $stmt->fetchAll();
    echo "→ Premier prélèvement dans les 3 jours : " . count($rs) . " rappel(s)\n";
    foreach ($rs as $row) {
        if (!ak_lot_encore()) break;
        ak_lot_fait();
        $at = (string) ($row['stripe_trial_charge_at'] ?: $row['trial_ends_at']);
        $cle = 'prelev3:' . date('Y-m-d', strtotime($at));
        if (!ak_envoi_reserver($pdo, 'trial-check', (int) $row['org_id'], $cle)) continue;
        $date = date('d/m/Y', strtotime($at));
        // « TTC » d'après l'abonnement souscrit (TVA notée à la souscription), pas l'interrupteur de TVA du jour
        $amount = ak_trial_card_amount($pdo, [
            'charge_cents' => $row['stripe_trial_charge_cents'] !== null ? (int) $row['stripe_trial_charge_cents'] : null,
            'charge_tax_cents' => $row['stripe_trial_charge_tax_cents'] !== null ? (int) $row['stripe_trial_charge_tax_cents'] : null]);
        $moyen = $row['stripe_trial_pm_type'] === 'sepa_debit' ? 'sur votre compte (mandat SEPA enregistré)' : 'sur la carte enregistrée';
        // Souscription annuelle (annual-billing-helpers.php) : « puis chaque année » ; mensuelle : texte d'avant
        // (Stripe illisible alors qu'un annuel peut exister : « puis à chaque échéance », jamais « chaque mois » à tort)
        $chaque = 'chaque mois à la même date';
        if (is_file(__DIR__ . '/annual-billing-helpers.php')) {
            require_once __DIR__ . '/annual-billing-helpers.php';
            $chaque = ak_annual_each_phrase(ak_annual_stripe_sub_cycle_known($pdo, (string) $row['stripe_trial_sub_id']));
        }
        // E-mail de facturation (adresse de facturation et administrateurs), comme les autres e-mails d'abonnement
        $parti = false;
        try {
            $parti = ak_stripe_notify_org($pdo, (int) $row['org_id'], '📅 Premier prélèvement de votre abonnement Assokit le ' . $date,
                '<p>Bonjour,</p><p>Votre essai gratuit se termine bientôt pour « ' . htmlspecialchars($row['org_name']) . ' », et votre abonnement Assokit est déjà souscrit.</p>'
                . '<p>Le premier prélèvement' . ($amount !== '' ? ' de <strong>' . htmlspecialchars($amount) . '</strong>' : '') . ' aura lieu le <strong>' . htmlspecialchars($date) . '</strong> ' . $moyen
                . ', puis ' . $chaque . '. Vous n’avez rien à faire.</p>'
                . '<p>Vous pouvez encore annuler sans frais avant cette date, depuis la page « Mon abonnement » : aucun montant ne sera prélevé.</p>',
                'Voir mon abonnement', 'https://assokit.fr/mon-asso-plan');
        } catch (Throwable $e) { error_log('[cron-trial-check] rappel prélèvement: ' . $e->getMessage()); }
        if (!$parti) {
            ak_envoi_rendre($pdo, 'trial-check', (int) $row['org_id'], $cle);
            echo "  ! Org #" . $row['org_id'] . " : aucun e-mail parti, rappel de prélèvement reporté\n";
        }
    }
}

// 3. Demandes de création d'espace faites dans l'app iPhone, sans décision depuis 24 h : UN rappel au
// Fondateur par demande (e-mail avec des liens Valider / Refuser neufs, et cloche). Le carnet
// cron_envois (clé « rappel-24h ») garantit qu'il ne part qu'une fois, même toutes les 10 minutes.
if (ak_lot_encore()) {
    try {
        require_once __DIR__ . '/signup-review-helpers.php';
        $rappels = ak_signup_review_remind_due($pdo, max(1, (int) ak_lot_place()));
        if ($rappels) ak_lot_fait($rappels);
        echo "→ " . $rappels . " rappel(s) de demande d'espace à valider (24 h)\n";
    } catch (Throwable $e) { error_log('[cron-trial-check] rappels demandes: ' . get_class($e)); }
}

// 3 bis. Préavis de l'accès limité (cli-preavis-lecture-seule.php) : 7 jours avant la date d'effet enregistrée en
// base, UN rappel aux associations alors concernées (Démarrage, essai en cours sans souscription), hors démos et
// comptes d'examen. E-mail lié au contrat (CGU § 12) : il part aussi aux adresses désinscrites des offres (version
// sans offre). « Comme annoncé… » seulement pour une association qui a reçu le préavis (clé « preavis-recu:<date> ») ;
// les autres reçoivent une première annonce. Délai réel calculé à l'envoi (« dans N jours », « demain »).
// Carnet cron_envois (job « lecture-seule », clé « rappel7:<date d'effet> »). Sans date en base : rien.
if (ak_lot_encore() && is_file(__DIR__ . '/relances-achat-helpers.php')) {
    try {
        require_once __DIR__ . '/relances-achat-helpers.php';
        $effet = function_exists('ak_lecture_seule_effet_ts') ? ak_lecture_seule_effet_ts($pdo) : null;
        if ($effet && time() >= $effet - 7 * 86400 && time() < $effet) {
            $st = ak_ra_preavis_run($pdo, $effet, true, false, max(1, (int) ak_lot_place()), null,
                function (): bool { if (!ak_lot_encore()) return false; ak_lot_fait(); return true; });
            echo "→ Rappel du préavis d'accès limité (" . date('d/m/Y', $effet) . ") : " . $st['envoyees'] . " association(s)\n";
        }
    } catch (Throwable $e) { error_log('[cron-trial-check] rappel préavis: ' . get_class($e)); }
}

echo $updated . " abonnement(s) bascule(s) en suspendu\n";
ak_lot_terminer($pdo);
