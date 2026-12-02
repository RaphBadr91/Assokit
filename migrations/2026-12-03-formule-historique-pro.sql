SET NAMES utf8mb4;
-- ============================================================
-- Formule historique à 49,99 € enregistrée sous le slug « pro » : elle redevient « assokit »
-- ============================================================
-- Toute la grille (migrations/2026-11-09-grille-tarifaire.sql, 2026-12-02-pro-20-99.sql,
-- cli-rattacher-fondateur.php, ak_fondateur_candidates, ak_pricing_state, Tarifs, upsell…) désigne
-- la formule historique, puis Pro, par le slug technique « assokit ». En production, cette ligne
-- s'appelle « pro » (n° 2, 49,99 € HT) et il n'existe aucune ligne « assokit ». Conséquences de la
-- première exécution de 2026-11-09 sur cette base :
--   - 6a : l'offre fondateur a été créée par le REPLI (volumes d'Équipe), pas recopiée de la ligne
--     historique ;
--   - 6d : la ligne « pro » a été masquée ET marquée grille_version = 202611 (« ancienne ligne
--     masquée une fois ») : marquée ainsi, elle passerait pour « déjà transformée en Pro » ;
--   - 6e : sans ligne « assokit », Pro n'existe pas : /tarifs affiche la valeur de repli,
--     cli-rattacher-fondateur.php et cli-maj-prix-articles.php s'arrêtent.
--
-- Cette migration remet la base dans l'état que la procédure normale attend :
--   1) la ligne historique « pro » (49,99 € ou proche, ni essai ni devis) reprend le slug
--      « assokit » ; sa marque grille_version, posée par l'étape 6d (masquage), est effacée :
--      la ligne redevient « formule historique, pas encore transformée en Pro ». Elle reste
--      masquée (is_visible = 0, comme aujourd'hui), avec son nom, son prix, ses limites, ses
--      fonctions et ses abonnés. Rien d'autre ne change : ni organizations.plan (l'ancien libellé
--      « pro » est déjà lu comme Pro / assokit : ak_legacy_plan_row, ak_legacy_plan_equiv), ni les
--      abonnements, ni les factures ;
--   2) l'offre fondateur reçoit AU MOINS les limites et les fonctions de la ligne historique
--      (règle « fonctions actuelles gardées ») : pour chaque limite que l'étape 6a recopie
--      (membres, comptes, factures, devis, contacts, crédits IA, e-mails), la plus grande des deux
--      valeurs (vide = illimité l'emporte) ; pour chaque fonction, 1 si l'une des deux l'a. Rien
--      n'est jamais baissé. Seulement tant que la ligne historique n'est pas transformée en Pro et
--      qu'aucune association n'est rattachée à l'offre fondateur (une valeur réglée ensuite dans
--      Pilotage › Plans tarifaires n'est donc jamais écrasée).
--
-- Suite de la procédure (docs/stripe-mise-en-service.md, « Formule historique enregistrée
-- sous le slug pro ») : 2026-12-04-grille-1499-2199.sql (offre fondateur à 14,99 € HT, Essentiel à
-- 14,99 € HT et 20 membres), cli-rattacher-fondateur.php (liste, puis --apply --email), relance de
-- 2026-11-09-grille-tarifaire.sql (la ligne assokit devient Pro à 21,99 € HT, visible), puis
-- 2026-11-11, 2026-12-02 (sans effet) et 2026-12-04 (relance nécessaire : essais de l'ancienne table
-- subscriptions au prix de Pro, 21,99).
--
-- L'étape 1 est sans effet sur une base où une ligne « assokit » existe (installation normale, ou
-- cette migration déjà passée) ou sans ligne « pro » payante. L'étape 2 ne joue que tant que la
-- ligne assokit est encore la formule historique (39,99 à 59,99 €, grille_version vide) et que
-- personne n'est rattaché à l'offre fondateur, et seulement à la hausse (sur une installation
-- normale, l'offre a été recopiée de cette ligne : rien ne change, sauf une fonction que la ligne
-- historique aurait et que l'étape 6c a retirée). Sans les colonnes de la grille, chaque
-- instruction se réduit à « DO 0 ». Idempotent : une relance ne change rien. Aucun DELETE.
-- Cible : MariaDB 10.x.
-- Lancement : /usr/local/bin/php migrations/run.php 2026-12-03-formule-historique-pro.sql
-- ============================================================

-- Colonnes nécessaires dans asso_plans : 6 si elles existent toutes.
SET @ak_grille = (SELECT COUNT(*) FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asso_plans'
                    AND COLUMN_NAME IN ('slug', 'price_cents', 'grille_version', 'updated_at', 'is_trial', 'is_custom_quote'));

-- ---------- 1) « pro » (formule historique payante) → « assokit », marque de la grille effacée ----------
-- Seulement si AUCUNE ligne « assokit » n'existe. Prix entre 39,99 € et 59,99 € HT : jamais une
-- ligne Pro de la grille (21,99 €, 20,99 € ou 29,99 €). La plus ancienne si plusieurs.
SET @ak_sql = IF(@ak_grille = 6,
  'UPDATE asso_plans SET slug = ''assokit'', grille_version = NULL, updated_at = NOW()
   WHERE slug = ''pro'' AND price_cents BETWEEN 3999 AND 5999
     AND COALESCE(is_trial, 0) = 0 AND COALESCE(is_custom_quote, 0) = 0
     AND NOT EXISTS (SELECT 1 FROM (SELECT slug FROM asso_plans) x WHERE x.slug = ''assokit'')
   ORDER BY id LIMIT 1',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 2) Offre fondateur : au moins les limites et les fonctions de la ligne historique ----------
-- Mêmes limites que celles que l'étape 6a recopie sur une installation normale. Les trois autres
-- volumes restent ceux que l'étape 6a pose dans tous les cas, ligne historique ou repli, et ne sont
-- volontairement PAS repris de la ligne historique :
--   - limit_mail_ai_batches_per_month = 500 lots de tri IA par mois (7 500 conversations) : la colonne
--     n'existait pas avant la grille et vaut « vide » (illimité) sur la ligne historique par accident
--     d'ajout de colonne. Recopier ce vide donnerait à l'offre fondateur un tri IA sans plafond, plus
--     que Sur-mesure (1 000) ; au-delà de 500 lots, le tri se fait par règles (mail_priority_fallback),
--     la fonction n'est pas retirée. Valeur modifiable dans Pilotage › Plans tarifaires ;
--   - limit_managers : vide (illimité) sur les deux lignes, rien à reprendre ;
--   - limit_ai_image_per_month = 0 : aucun outil de génération d'image n'existe.
-- Colonnes de la grille dans asso_plans (2026-11-09, étapes 1 et 2) : 26 si toutes existent.
SET @ak_cols = (SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asso_plans'
                  AND COLUMN_NAME IN ('limit_adherents', 'limit_users', 'limit_invoices_total', 'limit_quotes_total',
                                      'limit_contacts', 'limit_ai_text_per_month', 'limit_emails_per_month',
                                      'feature_recurring_invoices', 'feature_signature_quotes', 'feature_email_diffusion',
                                      'feature_advanced_stats', 'feature_ai_assistant', 'feature_mail_inbox',
                                      'feature_mail_ai_sort', 'feature_ai_daily_all', 'feature_anomalies',
                                      'feature_team_planning', 'feature_prospection', 'feature_activity_log',
                                      'feature_shared_inbox', 'feature_treasurer_digest', 'feature_priority_support',
                                      'feature_custom_domain', 'feature_dedicated_support', 'grille_version', 'updated_at'));
-- Abonnements et anciens libellés déjà rattachés à l'offre fondateur : 0 exigé (sinon rien ne change).
SET @ak_subplan = (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asso_subscriptions' AND COLUMN_NAME = 'plan_id');
SET @ak_orgplan = (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'organizations' AND COLUMN_NAME = 'plan');
SET @ak_sql = IF(@ak_cols = 26 AND @ak_subplan = 1 AND @ak_orgplan = 1,
  'UPDATE asso_plans f
     JOIN asso_plans a ON a.slug = ''assokit'' AND COALESCE(a.grille_version, 0) < 202611 AND a.price_cents BETWEEN 3999 AND 5999
   SET f.limit_adherents         = IF(f.limit_adherents IS NULL OR a.limit_adherents IS NULL, NULL, GREATEST(f.limit_adherents, a.limit_adherents)),
       f.limit_users             = IF(f.limit_users IS NULL OR a.limit_users IS NULL, NULL, GREATEST(f.limit_users, a.limit_users)),
       f.limit_invoices_total    = IF(f.limit_invoices_total IS NULL OR a.limit_invoices_total IS NULL, NULL, GREATEST(f.limit_invoices_total, a.limit_invoices_total)),
       f.limit_quotes_total      = IF(f.limit_quotes_total IS NULL OR a.limit_quotes_total IS NULL, NULL, GREATEST(f.limit_quotes_total, a.limit_quotes_total)),
       f.limit_contacts          = IF(f.limit_contacts IS NULL OR a.limit_contacts IS NULL, NULL, GREATEST(f.limit_contacts, a.limit_contacts)),
       f.limit_ai_text_per_month = IF(f.limit_ai_text_per_month IS NULL OR a.limit_ai_text_per_month IS NULL, NULL, GREATEST(f.limit_ai_text_per_month, a.limit_ai_text_per_month)),
       f.limit_emails_per_month  = IF(f.limit_emails_per_month IS NULL OR a.limit_emails_per_month IS NULL, NULL, GREATEST(f.limit_emails_per_month, a.limit_emails_per_month)),
       f.feature_recurring_invoices = GREATEST(f.feature_recurring_invoices, a.feature_recurring_invoices),
       f.feature_signature_quotes   = GREATEST(f.feature_signature_quotes, a.feature_signature_quotes),
       f.feature_email_diffusion    = GREATEST(f.feature_email_diffusion, a.feature_email_diffusion),
       f.feature_advanced_stats     = GREATEST(f.feature_advanced_stats, a.feature_advanced_stats),
       f.feature_ai_assistant       = GREATEST(f.feature_ai_assistant, a.feature_ai_assistant),
       f.feature_mail_inbox         = GREATEST(f.feature_mail_inbox, a.feature_mail_inbox),
       f.feature_mail_ai_sort       = GREATEST(f.feature_mail_ai_sort, a.feature_mail_ai_sort),
       f.feature_ai_daily_all       = GREATEST(f.feature_ai_daily_all, a.feature_ai_daily_all),
       f.feature_anomalies          = GREATEST(f.feature_anomalies, a.feature_anomalies),
       f.feature_team_planning      = GREATEST(f.feature_team_planning, a.feature_team_planning),
       f.feature_prospection        = GREATEST(f.feature_prospection, a.feature_prospection),
       f.feature_activity_log       = GREATEST(f.feature_activity_log, a.feature_activity_log),
       f.feature_shared_inbox       = GREATEST(f.feature_shared_inbox, a.feature_shared_inbox),
       f.feature_treasurer_digest   = GREATEST(f.feature_treasurer_digest, a.feature_treasurer_digest),
       f.feature_priority_support   = GREATEST(f.feature_priority_support, a.feature_priority_support),
       f.feature_custom_domain      = GREATEST(f.feature_custom_domain, a.feature_custom_domain),
       f.feature_dedicated_support  = GREATEST(f.feature_dedicated_support, a.feature_dedicated_support),
       f.updated_at = NOW()
   WHERE f.slug = ''fondateur''
     AND NOT EXISTS (SELECT 1 FROM asso_subscriptions s WHERE s.plan_id = f.id)
     AND NOT EXISTS (SELECT 1 FROM organizations o WHERE o.plan = ''fondateur'')
     AND NOT (    (f.limit_adherents IS NULL OR (a.limit_adherents IS NOT NULL AND f.limit_adherents >= a.limit_adherents))
              AND (f.limit_users IS NULL OR (a.limit_users IS NOT NULL AND f.limit_users >= a.limit_users))
              AND (f.limit_invoices_total IS NULL OR (a.limit_invoices_total IS NOT NULL AND f.limit_invoices_total >= a.limit_invoices_total))
              AND (f.limit_quotes_total IS NULL OR (a.limit_quotes_total IS NOT NULL AND f.limit_quotes_total >= a.limit_quotes_total))
              AND (f.limit_contacts IS NULL OR (a.limit_contacts IS NOT NULL AND f.limit_contacts >= a.limit_contacts))
              AND (f.limit_ai_text_per_month IS NULL OR (a.limit_ai_text_per_month IS NOT NULL AND f.limit_ai_text_per_month >= a.limit_ai_text_per_month))
              AND (f.limit_emails_per_month IS NULL OR (a.limit_emails_per_month IS NOT NULL AND f.limit_emails_per_month >= a.limit_emails_per_month))
              AND f.feature_recurring_invoices >= a.feature_recurring_invoices AND f.feature_signature_quotes >= a.feature_signature_quotes
              AND f.feature_email_diffusion >= a.feature_email_diffusion AND f.feature_advanced_stats >= a.feature_advanced_stats
              AND f.feature_ai_assistant >= a.feature_ai_assistant AND f.feature_mail_inbox >= a.feature_mail_inbox
              AND f.feature_mail_ai_sort >= a.feature_mail_ai_sort AND f.feature_ai_daily_all >= a.feature_ai_daily_all
              AND f.feature_anomalies >= a.feature_anomalies AND f.feature_team_planning >= a.feature_team_planning
              AND f.feature_prospection >= a.feature_prospection AND f.feature_activity_log >= a.feature_activity_log
              AND f.feature_shared_inbox >= a.feature_shared_inbox AND f.feature_treasurer_digest >= a.feature_treasurer_digest
              AND f.feature_priority_support >= a.feature_priority_support AND f.feature_custom_domain >= a.feature_custom_domain
              AND f.feature_dedicated_support >= a.feature_dedicated_support)',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;
