-- =====================================================================================================
-- QUI A RÉSILIÉ L'ABONNEMENT D'UNE ASSOCIATION ?  — requêtes en LECTURE SEULE (SELECT uniquement)
-- -----------------------------------------------------------------------------------------------------
-- À lancer dans phpMyAdmin (onglet SQL), sur la base du site. Rien n'est modifié.
-- Remplacez LATITUDE 91 par une partie du nom de l'association (un endroit dans chacune des trois requêtes).
-- Lancez-les une par une (sélectionnez le texte d'une requête, puis « Exécuter ») : la requête 1 suffit le plus souvent.
-- Heures : celles du serveur MySQL, sauf la colonne « qui_ou_quoi » des lignes « Journal Assokit »,
-- qui donne la date et l'heure de Paris.
--
-- Requête 1 : la chronologie complète, la plus récente en haut. Sources :
--   · Journal Assokit (assokit_activity_log, type « abonnement », event_action « abonnement_… ») : l'origine
--     écrite depuis la mise en place de « qui résilie » (personne, cockpit, Stripe, automatique), la même phrase
--     que dans l'alerte au Fondateur ;
--   · Action / Page vue (assokit_activity_log) : pour les résiliations plus anciennes, qui a ouvert la page
--     « Annuler mon abonnement » ou envoyé le formulaire de l'ancienne page Abonnement (e-mail du compte,
--     IP, navigateur). Attention : pendant une connexion « en tant que », c'est le compte incarné qui apparaît
--     (voir la requête 3) ;
--   · Base (asso_subscriptions.cancelled_at) : la date enregistrée de la résiliation, la fin d'accès ;
--   · E-mail (cron_envois, clés resil:… / arret:… / annul-essai:…) : quand la confirmation est partie ;
--   · Événement Stripe (asso_stripe_events) : ce que Stripe a transmis — métadonnées posées par Assokit
--     (cancel_source, cancel_requested_by), motif (cancellation_details.reason / feedback / comment) et
--     identifiant de la requête Stripe (« aucune » = action automatique de Stripe ; sinon cherchez-le dans
--     le tableau de bord Stripe › Développeurs › Journaux pour voir s'il vient du portail client, du tableau
--     de bord ou de l'API).
-- Requête 2 : les actions du Fondateur (cockpit web ET appli Fondateur) sur l'association — résiliation,
--   arrêt Stripe, suppression, suspension, refus — d'après le journal plateforme (platform_activity_log).
-- Requête 3 : les connexions « en tant que » (impersonation).
-- =====================================================================================================

WITH asso AS (
    SELECT o.id, o.name, o.stripe_customer_id
    FROM organizations o
    WHERE o.name LIKE '%LATITUDE 91%'
)
SELECT * FROM (
    -- Journal Assokit : origine de chaque résiliation (depuis « qui résilie »)
    SELECT l.created_at AS quand,
           CONVERT('Journal Assokit' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS source,
           CONVERT(CONCAT(a.name, ' — ', l.event_action) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS evenement,
           CONVERT(CONCAT(JSON_UNQUOTE(JSON_EXTRACT(l.event_meta, '$.qui')), ' [', JSON_UNQUOTE(JSON_EXTRACT(l.event_meta, '$.origine')), ']') USING utf8mb4) COLLATE utf8mb4_unicode_ci AS qui_ou_quoi,
           CONVERT(CONCAT_WS(' · ', l.event_target,
                   CONCAT('fin d’accès ', NULLIF(JSON_UNQUOTE(JSON_EXTRACT(l.event_meta, '$.fin')), 'null')),
                   CONCAT('compte ', l.user_email, ' (', l.user_role, ')'), CONCAT('IP ', NULLIF(l.ip, ''))) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS detail
    FROM assokit_activity_log l
    JOIN asso a ON a.id = l.organization_id
    WHERE l.event_type = 'abonnement' AND l.event_action LIKE 'abonnement\_%'

    UNION ALL
    -- Traces plus anciennes : page « Annuler mon abonnement » ouverte, formulaire de l'ancienne page Abonnement
    SELECT l.created_at,
           CONVERT(IF(l.event_type = 'pageview', 'Page vue', 'Action') USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT(a.name, ' — ', COALESCE(l.method, ''), ' ', COALESCE(l.event_action, l.path, '')) USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT_WS(' ', l.user_email, CONCAT('(', l.user_role, ')')) USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT_WS(' · ', CONCAT('IP ', NULLIF(l.ip, '')), LEFT(l.user_agent, 90)) USING utf8mb4) COLLATE utf8mb4_unicode_ci
    FROM assokit_activity_log l
    JOIN asso a ON a.id = l.organization_id
    WHERE (l.event_type = 'pageview' AND l.path LIKE '/mon-asso-annuler-abonnement%')
       OR (l.event_type = 'action' AND l.event_action LIKE 'action-abonnement%')

    UNION ALL
    -- Base : date de résiliation enregistrée sur la ligne d'abonnement
    SELECT s.cancelled_at,
           CONVERT('Base (asso_subscriptions)' USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT(a.name, ' — résiliation enregistrée, statut ', COALESCE(s.status, '?'), IF(COALESCE(s.cancel_at_period_end, 0) = 1, ', à la fin de la période', '')) USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT('paiement : ', COALESCE(s.payment_mode, '?')) USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT_WS(' · ', NULLIF(s.stripe_subscription_id, ''), CONCAT('fin d’accès ', s.current_period_end), CONCAT('ligne ', s.id)) USING utf8mb4) COLLATE utf8mb4_unicode_ci
    FROM asso_subscriptions s
    JOIN asso a ON a.id = s.org_id
    WHERE s.cancelled_at IS NOT NULL

    UNION ALL
    -- E-mails de confirmation (carnet anti-doublon)
    SELECT c.sent_at,
           CONVERT('E-mail (cron_envois)' USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT(a.name, ' — ', CASE
               WHEN c.cle LIKE 'resil:%' THEN 'confirmation « Résiliation de votre abonnement Assokit enregistrée »'
               WHEN c.cle LIKE 'arret:%' THEN 'e-mail « Votre abonnement Assokit est arrêté »'
               ELSE 'confirmation d’annulation pendant l’essai' END) USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(c.cle USING utf8mb4) COLLATE utf8mb4_unicode_ci
    FROM cron_envois c
    JOIN asso a ON a.id = c.org_id
    WHERE c.job = 'stripe' AND (c.cle LIKE 'resil:%' OR c.cle LIKE 'arret:%' OR c.cle LIKE 'annul-essai:%')

    UNION ALL
    -- Événements Stripe reçus : résiliation programmée (cancel_at_period_end / cancel_at modifié) ou arrêt
    SELECT e.created_at,
           CONVERT('Événement Stripe' USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT(a.name, ' — ', e.event_type,
                   IF(JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.cancel_at_period_end')) = 'true', ' (résiliation à la fin de la période)', '')) USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CASE
               WHEN JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.metadata.cancel_source')) IN ('espace_admin', 'espace_fondateur', 'cockpit')
                   THEN CONCAT('Assokit (', JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.metadata.cancel_source')), ') : ',
                               COALESCE(u.email, CONCAT('compte n°', JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.metadata.cancel_requested_by')))),
                               ' — vérifiez la date : métadonnées posées le ',
                               COALESCE(FROM_UNIXTIME(JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.metadata.cancel_requested_at'))), '?'))
               WHEN JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.cancellation_details.reason')) = 'payment_failed' THEN 'Stripe, automatiquement : paiements refusés (fin des relances)'
               WHEN JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.cancellation_details.reason')) = 'payment_disputed' THEN 'Stripe, automatiquement : paiement contesté (litige)'
               WHEN JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.cancellation_details.reason')) = 'cancellation_requested' THEN 'demande de résiliation sans métadonnées Assokit : portail client, tableau de bord Stripe ou API (dont l’ancienne page Assokit, avant ce suivi : voir la ligne « Base »)'
               ELSE 'non précisé par Stripe' END USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONVERT(CONCAT_WS(' · ',
                   CONCAT('motif ', NULLIF(JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.cancellation_details.feedback')), 'null')),
                   CONCAT('commentaire « ', NULLIF(JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.cancellation_details.comment')), 'null'), ' »'),
                   CONCAT('requête Stripe ', COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.request.id')), 'null'), 'aucune (automatique)')),
                   JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.id'))) USING utf8mb4) COLLATE utf8mb4_unicode_ci
    FROM asso_stripe_events e
    JOIN asso a ON a.id = e.org_id
                OR (e.org_id IS NULL AND a.stripe_customer_id IS NOT NULL AND a.stripe_customer_id <> ''
                    AND JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.customer')) = a.stripe_customer_id)
    LEFT JOIN users u ON u.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(e.payload_json, '$.data.object.metadata.cancel_requested_by')) AS UNSIGNED)
    WHERE e.event_type IN ('customer.subscription.updated', 'customer.subscription.deleted')
      AND (e.event_type = 'customer.subscription.deleted'
           OR JSON_EXTRACT(e.payload_json, '$.data.previous_attributes.cancel_at_period_end') IS NOT NULL
           OR JSON_EXTRACT(e.payload_json, '$.data.previous_attributes.cancel_at') IS NOT NULL)
) chronologie
ORDER BY quand DESC
LIMIT 200;


-- =====================================================================================================
-- Requête 2 : actions du Fondateur sur l'association, au cockpit web ou depuis l'appli Fondateur (journal
-- plateforme, rempli par sa_log_action). C'est la seule trace d'une résiliation faite depuis l'appli Fondateur
-- (« Résilier ») ou d'une association résiliée au cockpit avant la mise en place de « qui résilie ».
-- Si phpMyAdmin répond que la table platform_activity_log n'existe pas, ignorez cette requête.
-- =====================================================================================================
SELECT l.created_at AS quand,
       IF(l.details_json LIKE '%"source":"appli"%', 'appli Fondateur', 'cockpit web') AS depuis,
       CASE l.action
           WHEN 'cancel_org'              THEN 'association résiliée (et abonnement Stripe arrêté s’il y en avait un)'
           WHEN 'founder_resiliate'       THEN 'association résiliée depuis l’appli Fondateur (ancien code)'
           WHEN 'founder_suspend'         THEN 'association suspendue depuis l’appli Fondateur (ancien code)'
           WHEN 'founder_reject'          THEN 'inscription refusée depuis l’appli Fondateur (ancien code)'
           WHEN 'stripe_cancel'           THEN 'abonnement Stripe arrêté'
           WHEN 'stripe_marked_cancelled' THEN 'abonnement noté « annulé dans Stripe »'
           WHEN 'delete_org'              THEN 'association supprimée (et abonnement Stripe arrêté)'
           WHEN 'suspend_org'             THEN 'association suspendue'
           WHEN 'reject_org'              THEN 'inscription refusée'
           ELSE l.action END AS action_faite,
       COALESCE(u.email, CONCAT('compte n° ', l.super_admin_id)) AS par_qui,
       a.name AS association,
       LEFT(l.details_json, 300) AS details,
       l.ip_address AS ip
FROM platform_activity_log l
JOIN organizations a ON a.id = l.target_org_id
LEFT JOIN users u ON u.id = l.super_admin_id
WHERE a.name LIKE '%LATITUDE 91%'
  AND l.action IN ('cancel_org', 'stripe_cancel', 'stripe_marked_cancelled', 'delete_org', 'suspend_org', 'reject_org',
                   'founder_resiliate', 'founder_suspend', 'founder_reject')
ORDER BY l.created_at DESC
LIMIT 100;


-- =====================================================================================================
-- Requête 3 (facultative) : connexions « en tant que » (impersonation) du Fondateur sur un compte de
-- l'association, et pages d'abonnement ouvertes pendant ces connexions. Si phpMyAdmin répond que la table
-- impersonation_sessions n'existe pas, aucune impersonation n'a jamais eu lieu : ignorez cette requête.
-- =====================================================================================================
SELECT s.started_at AS debut, s.ended_at AS fin,
       fa.email AS fondateur, cible.email AS en_tant_que, s.reason AS motif_saisi,
       (SELECT GROUP_CONCAT(CONCAT(DATE_FORMAT(x.created_at, '%d/%m %H:%i'), ' ', x.method, ' ', x.url) ORDER BY x.id SEPARATOR ' | ')
          FROM impersonation_actions_log x
         WHERE x.session_id = s.id AND (x.url LIKE '%abonnement%' OR x.url LIKE '%mon-asso-plan%')) AS pages_abonnement
FROM impersonation_sessions s
JOIN users cible ON cible.id = s.target_user_id
JOIN organizations o ON o.id = cible.org_id
LEFT JOIN users fa ON fa.id = s.admin_user_id
WHERE o.name LIKE '%LATITUDE 91%'
ORDER BY s.started_at DESC
LIMIT 50;
