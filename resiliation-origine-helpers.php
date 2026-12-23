<?php
/**
 * resiliation-origine-helpers.php — QUI (ou QUOI) a résilié un abonnement Assokit
 * --------------------------------------------------------------------------------
 * Chaque résiliation (programmée ou arrêt) dit son origine, avec la date et l'heure de Paris :
 *   - dans l'alerte au Fondateur (ak_stripe_notify_founder) ;
 *   - dans la confirmation à l'association (ak_stripe_notify_resiliation / ak_stripe_notify_stop /
 *     ak_stripe_notify_trial_cancelled, stripe-sync-helpers.php), en une phrase sobre, sans identifiant technique ;
 *   - dans le journal assokit_activity_log (event_type « abonnement », event_action « abonnement_… »), pour
 *     fondateur-activity.php (type « abonnement ») et la requête de contrôle en lecture seule (docs/qui-a-resilie.sql).
 *     Type à part (comme « account » pour les suppressions de compte) : ces lignes n'apparaissent ni dans le
 *     « Journal de l'équipe » de l'association (site et app : event_type « action » seulement), ni dans les calculs
 *     de connexion ; user_id n'est rempli que pour la personne qui agit elle-même, dans sa propre requête
 *     (jamais pour le webhook, le cockpit ou une connexion « en tant que » : sinon l'association paraîtrait active).
 *
 * Origines (clé « kind ») :
 *   admin                    un compte de l'association, depuis son espace (mon-asso-annuler-abonnement, action-abonnement)
 *   fondateur_impersonation  l'équipe Assokit, depuis le cockpit, connectée en tant qu'un compte de l'association
 *   fondateur_cockpit        l'équipe Assokit, action du cockpit (fiche de l'association) ; sans acteur quand la
 *                            personne n'est pas transmise (suspension depuis l'appli Fondateur, relecture de Stripe)
 *   espace_non_trace         depuis l'espace Assokit, personne non tracée (résiliation faite avant la mise en place
 *                            de ce suivi : la ligne locale portait déjà la date de résiliation, sans métadonnées)
 *   stripe                   depuis Stripe, sans action tracée dans Assokit (portail client, tableau de bord ou API)
 *   auto_stripe              automatiquement par Stripe (fin des relances après des paiements refusés, litige)
 *   auto_assokit             automatiquement par Assokit (raison donnée par l'appelant)
 *   inconnue                 rien ne permet de le dire : on l'écrit honnêtement
 *
 * Résolution (ak_resil_origin_for_sub, webhook et relectures de Stripe) : contexte de la requête (page Assokit
 * qui agit) > [sauf motif ou commentaire saisi chez Stripe, qu'Assokit ne pose jamais] métadonnées posées par
 * Assokit sur l'abonnement Stripe (metadata[cancel_source], [cancel_requested_by], [cancel_requested_at],
 * [cancel_as_user]), si elles datent de cette résiliation (canceled_at) > journal Assokit récent pour cet
 * abonnement > ligne locale déjà résiliée par une page Assokit (espace_non_trace) > cancellation_details de
 * Stripe > abonnement en retard (impayés) > inconnue.
 *
 * Chargé par stripe-sync-helpers.php au moment d'écrire un e-mail de résiliation (ak_resil_load), donc aussi
 * pendant une requête de l'appli Fondateur qui suspend ou résilie (api/app-founder-action.php) : rien de visible
 * dans l'app, seulement le texte des e-mails et le journal. Aucune écriture hors assokit_activity_log, aucune migration.
 */

if (!function_exists('ak_resil_context')) {
    /**
     * Origine de la résiliation en cours dans CETTE requête (posée par la page qui agit, avant ses appels).
     * Jamais déduite de la session : une relecture de Stripe faite pendant la visite d'un administrateur ne doit
     * pas lui attribuer une résiliation faite dans le portail Stripe.
     * @param array|null $set origine à retenir ; [] efface ; null lit seulement
     */
    function ak_resil_context(?array $set = null): ?array {
        static $ctx = null;
        if ($set !== null) $ctx = $set ?: null;
        return $ctx;
    }
}

if (!function_exists('ak_resil_user')) {
    /**
     * Compte (id, nom, e-mail, rôle) d'après users ; null s'il n'existe plus. Compte supprimé depuis (deleted_at,
     * adresse anonymisée « …@anonyme.assokit.local », ou adresse libérée « deleted_<id>[_<ts>]__… ») : 'gone',
     * sans adresse (jamais d'adresse technique affichée), nom gardé s'il n'a pas été anonymisé.
     */
    function ak_resil_user(PDO $pdo, int $id): ?array {
        if ($id <= 0) return null;
        try {
            $cols = function_exists('ak_db_columns') ? ak_db_columns($pdo, 'users') : [];
            $sel = ['id', 'email'];
            foreach (['first_name', 'last_name', 'role', 'is_founder', 'is_super_admin', 'org_id', 'deleted_at'] as $c) {
                $sel[] = (!$cols || isset($cols[$c])) ? $c : "NULL AS $c";
            }
            $q = $pdo->prepare("SELECT " . implode(', ', $sel) . " FROM users WHERE id = ?");
            $q->execute([$id]);
            $u = $q->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
        if (!$u) return null;
        $name = trim((string)($u['first_name'] ?? '') . ' ' . (string)($u['last_name'] ?? ''));
        $email = (string)($u['email'] ?? '');
        $anonymised = (bool)preg_match('/@anonyme\.assokit\.local$/i', $email);
        $freed = (bool)preg_match('/^deleted_\d+(_\d+)?__/', $email);
        $gone = !empty($u['deleted_at']) || $anonymised || $freed;
        if ($gone) {
            $email = '';
            if ($anonymised || preg_match('/^compte\s+supprim/iu', $name)) $name = '';
        }
        $sys = (string)($u['role'] ?? '');
        if (!empty($u['is_founder'])) $sys = 'founder';
        elseif (!empty($u['is_super_admin']) && $sys !== 'admin') $sys = 'super_admin';
        return [
            'id' => (int)$u['id'], 'name' => $name, 'email' => $email,
            'role' => ak_resil_role_label($u), 'role_sys' => $sys,
            'founder' => !empty($u['is_founder']) || !empty($u['is_super_admin']) || in_array((string)($u['role'] ?? ''), ['super_admin', 'founder'], true),
        ] + ($gone ? ['gone' => true] : []);
    }
}

if (!function_exists('ak_resil_role_label')) {
    function ak_resil_role_label(array $u): string {
        if (!empty($u['is_founder']) || (string)($u['role'] ?? '') === 'founder') return 'Fondateur';
        $map = ['admin' => 'administrateur', 'coordinator' => 'coordinateur', 'referent' => 'référent', 'member' => 'membre',
                'follower' => 'suiveur', 'super_admin' => 'super-admin', 'tresorier' => 'trésorier'];
        $r = (string)($u['role'] ?? '');
        if (!empty($u['is_super_admin']) && $r !== 'admin') return 'super-admin';
        return $map[$r] ?? ($r !== '' ? $r : 'rôle inconnu');
    }
}

if (!function_exists('ak_resil_origin_from_session')) {
    /**
     * Origine d'une action faite MAINTENANT par la personne connectée.
     * $where : 'espace' (pages de l'association) ou 'cockpit' (pages du Fondateur).
     * Impersonation (super-admin-impersonate.php) : l'acteur est le Fondateur, « en tant que » le compte incarné.
     */
    function ak_resil_origin_from_session(PDO $pdo, string $where = 'espace'): array {
        $s = $_SESSION ?? [];
        $o = ['kind' => 'inconnue', 'ts' => time(), 'actor' => null, 'as' => null, 'via' => 'session', 'where' => $where];
        if (!empty($s['impersonation_target_user_id']) && !empty($s['impersonation_admin_user_id'])) {
            $o['kind'] = 'fondateur_impersonation';
            $o['actor'] = ak_resil_user($pdo, (int)$s['impersonation_admin_user_id']);
            $o['as'] = ak_resil_user($pdo, (int)$s['impersonation_target_user_id']);
            return $o;
        }
        $o['actor'] = ak_resil_user($pdo, (int)($s['user_id'] ?? 0));
        if ($o['actor']) $o['kind'] = $where === 'cockpit' ? 'fondateur_cockpit' : 'admin';
        return $o;
    }
}

if (!function_exists('ak_resil_auto')) {
    /** Origine automatique. $by : 'stripe' ou 'assokit' ; $reason : texte court (« fin des relances… »). */
    function ak_resil_auto(string $by, string $reason, ?int $ts = null, string $code = ''): array {
        return ['kind' => $by === 'stripe' ? 'auto_stripe' : 'auto_assokit', 'ts' => $ts ?: time(), 'reason' => $reason,
                'code' => $code, 'actor' => null, 'as' => null, 'via' => 'deduit'];
    }
}

if (!function_exists('ak_resil_unknown')) {
    function ak_resil_unknown(?int $ts = null): array {
        return ['kind' => 'inconnue', 'ts' => $ts ?: time(), 'actor' => null, 'as' => null, 'via' => 'aucune'];
    }
}

if (!function_exists('ak_resil_stripe_metadata')) {
    /**
     * Paramètres à ajouter à NOS appels POST /v1/subscriptions/{id} de résiliation (metadata[…] : chaînes
     * de moins de 500 caractères, clés de moins de 40, paramètre standard de l'API Stripe). Rien pour une
     * origine sans personne identifiée.
     */
    function ak_resil_stripe_metadata(?array $o): array {
        if (!$o || empty($o['actor']['id'])) return [];
        $src = ['admin' => 'espace_admin', 'fondateur_impersonation' => 'espace_fondateur', 'fondateur_cockpit' => 'cockpit'][$o['kind']] ?? '';
        if ($src === '') return [];
        $p = [
            'metadata[cancel_source]' => $src,
            'metadata[cancel_requested_by]' => (string)(int)$o['actor']['id'],
            'metadata[cancel_requested_at]' => (string)(int)$o['ts'],
            // Toujours écrit (vide hors impersonation) : une ancienne valeur ne survit pas à une nouvelle demande
            'metadata[cancel_as_user]' => !empty($o['as']['id']) ? (string)(int)$o['as']['id'] : '',
        ];
        return $p;
    }
}

if (!function_exists('ak_resil_origin_from_metadata')) {
    /**
     * Origine d'après les métadonnées posées par Assokit (null si absentes ou d'une demande précédente :
     * canceled_at de Stripe hors de [cancel_requested_at − 1 min ; + 5 min] — résiliation annulée puis refaite
     * dans le portail, par exemple ; Stripe date canceled_at de l'appel, juste après cancel_requested_at).
     */
    function ak_resil_origin_from_metadata(PDO $pdo, array $sub): ?array {
        $m = is_array($sub['metadata'] ?? null) ? $sub['metadata'] : [];
        $src = (string)($m['cancel_source'] ?? '');
        $by = (int)($m['cancel_requested_by'] ?? 0);
        $at = (int)($m['cancel_requested_at'] ?? 0);
        if ($src === '' || $by <= 0) return null;
        $canceled_at = (int)($sub['canceled_at'] ?? 0);
        if ($at > 0 && $canceled_at > 0 && ($canceled_at < $at - 60 || $canceled_at > $at + 300)) return null;
        $kind = ['espace_admin' => 'admin', 'espace_fondateur' => 'fondateur_impersonation', 'cockpit' => 'fondateur_cockpit'][$src] ?? null;
        if (!$kind) return null;
        $o = ['kind' => $kind, 'ts' => $at ?: ($canceled_at ?: time()), 'actor' => ak_resil_user($pdo, $by), 'as' => null, 'via' => 'metadata'];
        if (!$o['actor']) $o['actor'] = ['id' => $by, 'name' => '', 'email' => '', 'role' => '', 'role_sys' => '', 'founder' => $kind !== 'admin', 'gone' => true];
        if ($kind === 'fondateur_impersonation' && (int)($m['cancel_as_user'] ?? 0) > 0) $o['as'] = ak_resil_user($pdo, (int)$m['cancel_as_user']);
        return $o;
    }
}

if (!function_exists('ak_resil_origin_from_journal')) {
    /**
     * Origine notée au journal par une page Assokit pour cet abonnement (DELETE sans métadonnées possibles,
     * métadonnées refusées…) : ligne de moins de 3 jours, et proche de canceled_at si Stripe le donne.
     */
    function ak_resil_origin_from_journal(PDO $pdo, int $org_id, string $ref, ?int $canceled_at = null): ?array {
        if ($ref === '') return null;
        try {
            $q = $pdo->prepare("SELECT event_meta FROM assokit_activity_log
                                WHERE organization_id = ? AND event_type = 'abonnement' AND event_action LIKE 'abonnement\\_%' AND event_target = ?
                                  AND created_at >= NOW() - INTERVAL 3 DAY
                                ORDER BY id DESC LIMIT 5");
            $q->execute([$org_id, $ref]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $raw) {
                $m = json_decode((string)$raw, true);
                $o = is_array($m['o'] ?? null) ? $m['o'] : null;
                if (!$o || !in_array($o['kind'] ?? '', ['admin', 'fondateur_impersonation', 'fondateur_cockpit', 'auto_assokit'], true)) continue;
                if ($canceled_at && !empty($o['ts']) && ($canceled_at < (int)$o['ts'] - 60 || $canceled_at > (int)$o['ts'] + 300)) continue;
                $o['via'] = 'journal';
                return $o;
            }
        } catch (Throwable $e) {
            // Journal absent : rien à en tirer
        }
        return null;
    }
}

if (!function_exists('ak_resil_origin_for_sub')) {
    /**
     * Origine d'une résiliation constatée sur un abonnement Stripe (webhook customer.subscription.updated /
     * deleted, ou relecture). $was_overdue : la ligne était en retard de paiement (arrêt après les relances).
     * $local : la ligne asso_subscriptions telle qu'elle était AVANT cet événement (cancel_at_period_end,
     * cancelled_at, status). Une page Assokit pose cancelled_at dès la demande ; la synchronisation avec Stripe
     * ne le pose qu'à l'arrêt : une ligne non arrêtée qui le porte déjà a été résiliée depuis l'espace Assokit.
     */
    function ak_resil_origin_for_sub(PDO $pdo, int $org_id, array $sub, bool $was_overdue = false, ?array $local = null): array {
        if ($ctx = ak_resil_context()) return $ctx;
        $cd = is_array($sub['cancellation_details'] ?? null) ? $sub['cancellation_details'] : [];
        $reason = (string)($cd['reason'] ?? '');
        $feedback = (string)($cd['feedback'] ?? '');
        $comment = trim((string)($cd['comment'] ?? ''));
        $canceled_at = (int)($sub['canceled_at'] ?? 0) ?: null;
        // Motif ou commentaire saisi chez Stripe (Assokit n'en pose jamais) : demande faite dans le portail ou le
        // tableau de bord Stripe, même si d'anciennes métadonnées ou une ligne de journal Assokit existent
        $typed_at_stripe = $feedback !== '' || $comment !== '';
        if (!$typed_at_stripe) {
            if ($o = ak_resil_origin_from_metadata($pdo, $sub)) return $o;
            if ($o = ak_resil_origin_from_journal($pdo, $org_id, (string)($sub['id'] ?? ''), $canceled_at)) return $o;
            if ($local && in_array($reason, ['', 'cancellation_requested'], true) && !empty($local['cancel_at_period_end'])
                && !empty($local['cancelled_at']) && ($local['status'] ?? '') !== 'cancelled') {
                $lts = strtotime((string)$local['cancelled_at']) ?: null;
                // Même demande (6 h de marge : fuseau du serveur MySQL et de PHP éventuellement différents)
                if (!$canceled_at || !$lts || abs($canceled_at - $lts) <= 6 * 3600) {
                    return ['kind' => 'espace_non_trace', 'ts' => $canceled_at ?: ($lts ?: time()), 'actor' => null, 'as' => null, 'via' => 'local'];
                }
            }
        }
        if ($reason === 'payment_failed') return ak_resil_auto('stripe', 'fin des relances après des paiements refusés', $canceled_at, 'payment_failed');
        if ($reason === 'payment_disputed') return ak_resil_auto('stripe', 'paiement contesté auprès de la banque (litige)', $canceled_at, 'payment_disputed');
        if ($reason === 'cancellation_requested' || $typed_at_stripe) {
            return ['kind' => 'stripe', 'ts' => $canceled_at ?: time(), 'actor' => null, 'as' => null, 'via' => 'stripe',
                    'feedback' => $feedback, 'comment' => $comment];
        }
        if ($was_overdue) return ak_resil_auto('stripe', 'fin des relances après des paiements refusés', $canceled_at, 'overdue');
        return ak_resil_unknown($canceled_at);
    }
}

if (!function_exists('ak_resil_paris')) {
    /** [« 23/12/2026 », « 08:16 »] à l'heure de Paris, quel que soit le réglage du serveur. */
    function ak_resil_paris(int $ts): array {
        $d = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Paris'));
        return [$d->format('d/m/Y'), $d->format('H:i')];
    }
}

if (!function_exists('ak_resil_feedback_label')) {
    /** Motif choisi dans le portail client Stripe (cancellation_details.feedback). */
    function ak_resil_feedback_label(string $f): string {
        return [
            'too_expensive' => 'trop cher', 'missing_features' => 'fonctionnalités manquantes', 'switched_service' => 'passage à un autre service',
            'unused' => 'pas assez utilisé', 'customer_service' => 'service client', 'too_complex' => 'trop compliqué',
            'low_quality' => 'qualité insuffisante', 'other' => 'autre raison',
        ][$f] ?? '';
    }
}

if (!function_exists('ak_resil_team_origin')) {
    /**
     * L'équipe Assokit a agi, sans que la personne soit transmise (suspension depuis l'appli Fondateur, ou abonnement
     * d'essai arrêté plus tard, à la relecture de Stripe, parce que l'espace est suspendu). $note : 'suspension'.
     */
    function ak_resil_team_origin(string $note = '', ?int $ts = null): array {
        return ['kind' => 'fondateur_cockpit', 'ts' => $ts ?: time(), 'actor' => null, 'as' => null, 'via' => 'deduit', 'note' => $note];
    }
}

if (!function_exists('ak_resil_person')) {
    /**
     * « Marie Dupont (marie@x.fr) » ; $with_role : « …, administrateur) ». $for_org : texte pour l'association
     * (jamais de numéro de compte). Compte supprimé depuis : jamais d'adresse.
     */
    function ak_resil_person(?array $u, bool $with_role = false, bool $for_org = false): string {
        if (!$u || !empty($u['gone'])) {
            $name = $u ? trim((string)($u['name'] ?? '')) : '';
            if ($for_org) return $name !== '' ? $name . ' (compte supprimé depuis)' : 'un membre de votre association (compte supprimé depuis)';
            $num = $u && !empty($u['id']) ? 'compte n° ' . (int)$u['id'] . ', ' : '';
            return $name !== '' ? $name . ' (' . $num . 'supprimé depuis la demande)' : ($num !== '' ? $num . 'supprimé depuis la demande' : 'un compte supprimé depuis la demande');
        }
        $name = trim((string)($u['name'] ?? ''));
        $bits = [];
        if (($u['email'] ?? '') !== '') $bits[] = (string)$u['email'];
        if ($with_role && ($u['role'] ?? '') !== '') $bits[] = (string)$u['role'];
        if ($name === '') return $bits ? implode(', ', $bits) : 'un compte sans nom';
        return $name . ($bits ? ' (' . implode(', ', $bits) . ')' : '');
    }
}

if (!function_exists('ak_resil_org_sentence')) {
    /**
     * Phrase pour l'association (texte brut, à échapper). $noun : 'resiliation' | 'arret' | 'annulation'.
     * Jamais d'identifiant technique.
     */
    function ak_resil_org_sentence(array $o, string $noun = 'resiliation'): string {
        [$d, $h] = ak_resil_paris((int)($o['ts'] ?? time()));
        $when = 'le ' . $d . ' à ' . $h;
        $N = ['resiliation' => ['Résiliation', 'demandée', 'enregistrée'], 'arret' => ['Arrêt', 'demandé', 'enregistré'],
              'annulation' => ['Annulation', 'demandée', 'enregistrée']][$noun] ?? ['Résiliation', 'demandée', 'enregistrée'];
        switch ($o['kind'] ?? 'inconnue') {
            case 'admin':
                return $N[0] . ' ' . $N[1] . ' par ' . ak_resil_person($o['actor'] ?? null, false, true) . ' ' . $when . ' depuis votre espace Assokit.';
            case 'fondateur_impersonation':
                $as = !empty($o['as']) && empty($o['as']['gone']) && trim((string)($o['as']['name'] ?? '')) !== ''
                    ? ' (connectée avec le compte de ' . trim((string)$o['as']['name']) . ')' : '';
                return $N[0] . ' ' . $N[2] . ' par l’équipe Assokit ' . $when . ' depuis votre espace' . $as . '.';
            case 'fondateur_cockpit':
                return $N[0] . ' ' . $N[2] . ' par l’équipe Assokit ' . $when . (($o['note'] ?? '') === 'suspension' ? ' (espace suspendu)' : '') . '.';
            case 'espace_non_trace':
                return $N[0] . ' ' . $N[1] . ' depuis votre espace Assokit ' . $when . '.';
            case 'stripe':
                $f = ak_resil_feedback_label((string)($o['feedback'] ?? ''));
                return $N[0] . ' ' . $N[1] . ' depuis Stripe (portail client ou tableau de bord Stripe) ' . $when . '.'
                     . ($f !== '' ? ' Motif indiqué : ' . $f . '.' : '');
            case 'auto_stripe':
            case 'auto_assokit':
                $r = (string)($o['reason'] ?? '');
                return $N[0] . ' automatique ' . $when . ($r !== '' ? ' : ' . $r : '') . '.';
            default:
                return 'Origine de la demande non identifiée (' . mb_strtolower($N[0]) . ' ' . $N[2] . ' ' . $when . '). '
                     . 'Si personne de votre association n’en est à l’origine, contactez-nous.';
        }
    }
}

if (!function_exists('ak_resil_founder_sentence')) {
    /** Phrase pour le Fondateur (texte brut, à échapper) : qui ou quoi, d'où, date et heure de Paris. */
    function ak_resil_founder_sentence(array $o): string {
        [$d, $h] = ak_resil_paris((int)($o['ts'] ?? time()));
        $when = 'le ' . $d . ' à ' . $h . ' (heure de Paris)';
        $via = ['metadata' => ' — d’après les métadonnées posées par Assokit sur l’abonnement Stripe',
                'journal' => ' — d’après le journal Assokit'][$o['via'] ?? ''] ?? '';
        switch ($o['kind'] ?? 'inconnue') {
            case 'admin':
                return ak_resil_person($o['actor'] ?? null, true) . ', depuis l’espace Assokit de l’association, ' . $when . $via . '.';
            case 'fondateur_impersonation':
                return 'l’équipe Assokit — ' . ak_resil_person($o['actor'] ?? null, true) . ' — depuis le cockpit, en se connectant en tant que '
                     . ak_resil_person($o['as'] ?? null, true) . ', ' . $when . $via . '.';
            case 'fondateur_cockpit':
                $susp = ($o['note'] ?? '') === 'suspension';
                if (empty($o['actor'])) {
                    return 'l’équipe Assokit (personne non transmise' . ($susp ? ' : suspension depuis l’appli Fondateur, ou abonnement arrêté à la relecture de Stripe parce que l’espace est suspendu' : '')
                         . '), ' . $when . '.';
                }
                return 'l’équipe Assokit — ' . ak_resil_person($o['actor'], true) . ' — action du cockpit' . ($susp ? ' (suspension de l’espace)' : '') . ', ' . $when . $via . '.';
            case 'espace_non_trace':
                return 'depuis l’espace Assokit de l’association, personne non tracée (résiliation faite avant la mise en place de ce suivi : '
                     . 'la date de résiliation était déjà enregistrée par la page Assokit, sans métadonnées chez Stripe), demandée ' . $when . '.';
            case 'stripe':
                $f = ak_resil_feedback_label((string)($o['feedback'] ?? ''));
                $c = trim((string)($o['comment'] ?? ''));
                return 'depuis Stripe, sans action tracée dans Assokit (portail client, tableau de bord Stripe ou API), ' . $when . '.'
                     . ($f !== '' ? ' Motif choisi par le client : ' . $f . '.' : '')
                     . ($c !== '' ? ' Commentaire du client : « ' . mb_substr($c, 0, 500) . ' »' : '')
                     . ($f === '' && $c === '' ? ' Aucun motif ni commentaire transmis par Stripe.' : '');
            case 'auto_stripe':
                return 'automatiquement par Stripe : ' . (string)($o['reason'] ?? 'raison non précisée') . ', ' . $when . '.';
            case 'auto_assokit':
                return 'automatiquement par Assokit : ' . (string)($o['reason'] ?? 'raison non précisée') . ', ' . $when . '.';
            default:
                return 'non identifiée (ni action Assokit tracée, ni information de Stripe), constatée ' . $when . '.';
        }
    }
}

if (!function_exists('ak_resil_founder_html')) {
    /**
     * Paragraphe HTML pour l'alerte au Fondateur. $label (« Résiliée par », « Arrêté par »…) pour une personne ;
     * « Origine » pour Stripe, l'automatique et l'origine non identifiée.
     */
    function ak_resil_founder_html(array $o, string $label = 'Résiliée par'): string {
        if (!in_array($o['kind'] ?? '', ['admin', 'fondateur_impersonation', 'fondateur_cockpit'], true)) $label = 'Origine';
        return '<p><strong>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ' :</strong> '
             . htmlspecialchars(ak_resil_founder_sentence($o), ENT_QUOTES, 'UTF-8') . '</p>';
    }
}

if (!function_exists('ak_resil_org_html')) {
    function ak_resil_org_html(array $o, string $noun = 'resiliation'): string {
        return '<p style="color:#475569">' . htmlspecialchars(ak_resil_org_sentence($o, $noun), ENT_QUOTES, 'UTF-8') . '</p>';
    }
}

if (!function_exists('ak_resil_journal')) {
    /**
     * Trace durable dans assokit_activity_log (lue par fondateur-activity.php, type « abonnement »).
     * Mêmes colonnes qu'activity_log_action, écrite ici directement : activity_log_action prend l'utilisateur et
     * l'association de la session (faux dans le cockpit et en impersonation) et ne fait rien sans session
     * (webhook Stripe, crons). event_type « abonnement » (et non « action ») : jamais dans le « Journal de
     * l'équipe » de l'association (site et app), ni compté comme une connexion. user_id : seulement la personne
     * de l'association qui agit elle-même, dans sa propre requête ; NULL pour le webhook, une relecture, le
     * cockpit et une connexion « en tant que » (la personne reste dans user_email et event_meta), sinon
     * l'association paraîtrait active ce jour-là (relances-achat-helpers.php, fondateur-connexions.php).
     * user_role : rôle système (admin, founder, super_admin…) ou « systeme ». Une seule ligne par $cle (clé du
     * carnet cron_envois de l'e-mail, ou clé propre), même si l'e-mail est réessayé. Jamais bloquant.
     * $event : 'abonnement_resiliation' | 'abonnement_arret' | 'abonnement_annulation_essai' | 'abonnement_fin'.
     */
    function ak_resil_journal(PDO $pdo, int $org_id, array $o, string $event, string $ref, string $cle, array $extra = []): void {
        try {
            $chk = $pdo->prepare("SELECT 1 FROM assokit_activity_log WHERE organization_id = ? AND event_type = 'abonnement' AND event_action = ?
                                  AND event_target = ? AND event_meta LIKE ? LIMIT 1");
            // '"cle":"resil:sub_…:20270123"' (MariaDB garde le JSON tel qu'écrit), jokers de LIKE échappés
            $needle = substr((string)json_encode(['cle' => $cle], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
            $chk->execute([$org_id, $event, mb_substr($ref, 0, 255), '%' . addcslashes($needle, '%_\\') . '%']);
            if ($chk->fetchColumn()) return;
            [$d, $h] = ak_resil_paris((int)($o['ts'] ?? time()));
            $actor = is_array($o['actor'] ?? null) ? $o['actor'] : null;
            $gone = $actor && !empty($actor['gone']);
            // 'qui' en premier : fondateur-activity.php n'affiche que le début de event_meta
            $meta = [
                'qui' => ak_resil_founder_sentence($o),
                'date_paris' => $d . ' ' . $h,
                'origine' => (string)($o['kind'] ?? 'inconnue'),
                'cle' => $cle,
            ] + $extra + ['o' => $o];
            $self = ($o['kind'] ?? '') === 'admin' && ($o['via'] ?? '') === 'session' && $actor && !empty($actor['id']) && !$gone;
            $ins = $pdo->prepare("INSERT INTO assokit_activity_log
                (user_id, user_email, user_role, organization_id, event_type, event_action, event_target, event_meta, path, method, ip, user_agent, session_id)
                VALUES (?, ?, ?, ?, 'abonnement', ?, ?, ?, ?, ?, ?, ?, NULL)");
            $ins->execute([
                $self ? (int)$actor['id'] : null,
                $actor && !$gone && ($actor['email'] ?? '') !== '' ? mb_substr((string)$actor['email'], 0, 255) : null,
                $actor && ($actor['role_sys'] ?? '') !== '' ? mb_substr((string)$actor['role_sys'], 0, 50) : 'systeme',
                $org_id > 0 ? $org_id : null,
                mb_substr($event, 0, 100),
                mb_substr($ref, 0, 255),
                json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                PHP_SAPI === 'cli' ? 'cli:' . basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) : mb_substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 500),
                PHP_SAPI === 'cli' ? 'CLI' : mb_substr((string)($_SERVER['REQUEST_METHOD'] ?? ''), 0, 10),
                PHP_SAPI === 'cli' ? '' : mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                PHP_SAPI === 'cli' ? '' : mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            ]);
        } catch (Throwable $e) {
            error_log('[resiliation-origine] journal org #' . $org_id . ' : ' . get_class($e) . ' ' . $e->getMessage());
        }
    }
}
