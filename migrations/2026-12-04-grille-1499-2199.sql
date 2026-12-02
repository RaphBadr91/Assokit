SET NAMES utf8mb4;
-- ============================================================
-- Grille du 04/12/2026 : Essentiel 14,99 € HT (20 membres), Pro 21,99 € HT (500 membres),
-- offre fondateur 14,99 € HT
-- ============================================================
-- Décision du fondateur :
--   - Essentiel (ak-essentiel) : 14,99 € HT/mois (1499), jusqu'à 20 membres, bureau compris
--     (avant : 19,99 € HT et 50 membres) ; 3 gestionnaires, inchangé ;
--   - Pro (slug technique « assokit ») : 21,99 € HT/mois (2199), jusqu'à 500 membres
--     (avant : 20,99 €, et 29,99 € encore avant) ; 10 gestionnaires, inchangé ;
--   - offre fondateur (slug « fondateur », masquée) : 14,99 € HT/mois (1499), prix et fonctions
--     garantis 12 mois, fonctions et limites actuelles gardées (avant : 20,99 €, puis 29,99 €). Ce
--     n'est plus le prix de Pro : la ligne a son propre prix Stripe (stripe-setup-helpers.php) ;
--   - Équipe (59,99 €, 3 000 membres), Sur-mesure, l'essai Pro de 14 jours et l'option Site internet
--     ne changent pas.
--
-- 2026-11-09-grille-tarifaire.sql pose déjà ces valeurs sur une base où elle n'a jamais tourné. Cette
-- migration met à la grille une base où une ANCIENNE version de 2026-11-09 a tourné (production :
-- ak-essentiel 1999 et 50 membres, fondateur 2099) :
--   1) asso_plans : ak-essentiel 1999 → 1499 et 50 (ou 100) → 20 membres ; assokit 2099 ou 2999 → 2199
--      seulement si elle est déjà devenue Pro (grille_version >= 202611 ; la formule historique à
--      49,99 € n'est jamais touchée : la relance de 2026-11-09 la transforme en Pro à 2199) ;
--      fondateur 2099 ou 2999 → 1499 ;
--   2) organizations.monthly_price_cents (échéancier historique facturé par cron-job-renouvellements.php,
--      qui exige qu'il soit égal au prix de la formule) : 2099 / 2999 → 1499 pour les associations dont la
--      formule courante est l'offre fondateur ; 1999 → 1499 pour celles sur Essentiel ;
--   3) subscriptions.price_ht (ancienne table : bandeau d'essai, fiche du cockpit) : 20,99 / 29,99 → 14,99
--      (offre fondateur) ; 19,99 → 14,99 (Essentiel) ; 20,99 / 29,99 → 21,99 pour les essais (prix annoncé
--      après l'essai : rien n'est facturé).
-- Les étapes 2 et 3 ne s'appliquent que lorsque la formule concernée est bien au nouveau prix en base.
-- PAS de hausse automatique pour une association déjà abonnée à Pro à 20,99 € (aucune en production :
-- Pro n'y existe pas encore) : son ancien montant (organizations.monthly_price_cents, subscriptions.price_ht)
-- n'est pas touché, le renouvellement des comptes historiques le signale « à confirmer », et
-- cli-rattacher-fondateur.php (partie 3) la liste : toute hausse s'annonce par e-mail 30 jours avant
-- (CGU, article 4).
-- Les associations qui paient par carte (abonnement Stripe en cours) ne sont pas touchées : Stripe garde
-- leur prix (aucune aujourd'hui ; relancez « Configurer Stripe automatiquement » : nouveaux prix créés,
-- anciens archivés).
-- Jamais touchés : les factures déjà émises (tables invoices, asso_invoices), les notes d'abonnement, les
-- dates de garantie, les prix Stripe, les membres (rien n'est supprimé).
--
-- Association Essentiel qui a déjà plus de 20 membres : elle les garde tous (aucune donnée supprimée, aucun
-- accès retiré) ; seul l'ajout d'un nouveau membre est refusé (ak_can_add_adherent, plan-helpers.php :
-- « Limite atteinte : 23/20 membres (bureau compris) avec la formule Essentiel », lien « Passer à Pro »), et
-- passer d'une autre formule à Essentiel est refusé tant qu'elle en a plus de 20 (ak_pc_usage_blockers).
-- Pour un abonnement Essentiel EN COURS, la baisse de 50 à 20 membres est une réduction de volume : à
-- annoncer par e-mail 30 jours avant (CGU, article 4). Liste : migrations/2026-12-04-verif-essentiel-20-membres.sql.
--
-- Base sans la grille (2026-11-09-grille-tarifaire.sql pas encore lancée) : rien n'est modifié, aucune
-- erreur (chaque instruction se réduit à « DO 0 ») ; la 2026-11-09 posera la nouvelle grille.
-- Idempotent : chaque mise à jour ne vise que les anciennes valeurs EXACTES (1999, 50 / 100 membres, 2099,
-- 2999, 19,99, 20,99, 29,99) ; une relance ne change rien, et un prix modifié ensuite dans Pilotage › Plans
-- tarifaires n'est jamais écrasé. Aucun DELETE, aucun changement de slug. Cible : MariaDB 10.x.
-- Ordre en production : après 2026-12-03-formule-historique-pro.sql et AVANT cli-rattacher-fondateur.php
-- (le script refuse de rattacher à l'ancien prix de l'offre fondateur) ; à RELANCER à la fin de la
-- procédure, après la relance de 2026-11-09 : Pro est alors à 2199 en base et l'étape 3c met les essais de
-- l'ancienne table subscriptions (29,99 ou 20,99) à 21,99. Une nouvelle relance ne change plus rien.
-- Lancement : /usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql
-- ============================================================

-- Colonnes de la grille dans asso_plans : 5 si toutes existent.
SET @ak_grille = (SELECT COUNT(*) FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asso_plans'
                    AND COLUMN_NAME IN ('slug', 'price_cents', 'grille_version', 'updated_at', 'limit_adherents'));

-- ---------- 1a) Essentiel : 1999 → 1499 (grille en base) ----------
SET @ak_sql = IF(@ak_grille = 5,
  'UPDATE asso_plans SET price_cents = 1499, updated_at = NOW() WHERE slug = ''ak-essentiel'' AND COALESCE(grille_version, 0) >= 202611 AND price_cents = 1999',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 1b) Essentiel : 50 (ou 100) → 20 membres, bureau compris ----------
SET @ak_sql = IF(@ak_grille = 5,
  'UPDATE asso_plans SET limit_adherents = 20, updated_at = NOW() WHERE slug = ''ak-essentiel'' AND COALESCE(grille_version, 0) >= 202611 AND limit_adherents IN (50, 100)',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 1c) Pro (assokit déjà transformée) : 2099 ou 2999 → 2199 ----------
SET @ak_sql = IF(@ak_grille = 5,
  'UPDATE asso_plans SET price_cents = 2199, updated_at = NOW() WHERE slug = ''assokit'' AND COALESCE(grille_version, 0) >= 202611 AND price_cents IN (2099, 2999)',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 1d) Offre fondateur : 2099 ou 2999 → 1499 ----------
SET @ak_sql = IF(@ak_grille = 5,
  'UPDATE asso_plans SET price_cents = 1499, updated_at = NOW() WHERE slug = ''fondateur'' AND price_cents IN (2099, 2999)',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- Associations qui paient par carte (abonnement Stripe en cours) : exclues des étapes 2 et 3.
-- Colonnes de 2026-10-28-stripe-mise-en-service.sql ; absentes, aucune association n'est exclue.
SET @ak_stripe_cols = (SELECT COUNT(*) FROM information_schema.COLUMNS
                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asso_subscriptions'
                         AND COLUMN_NAME IN ('payment_mode', 'stripe_subscription_id'));
SET @ak_not_stripe = IF(@ak_stripe_cols = 2,
  ' AND NOT EXISTS (SELECT 1 FROM asso_subscriptions sx WHERE sx.org_id = o.id AND sx.payment_mode = ''stripe'' AND COALESCE(sx.stripe_subscription_id, '''') <> '''' AND COALESCE(sx.status, '''') <> ''cancelled'')',
  '');

-- ---------- 2a) organizations.monthly_price_cents : formule courante fondateur ou Essentiel ----------
-- Formule courante = même ordre qu'ak_sub_order (trial-helpers.php) : active, puis essai, puis la plus récente.
SET @ak_orgcols = (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'organizations'
                     AND COLUMN_NAME IN ('monthly_price_cents', 'plan'));
SET @ak_sql = IF(@ak_grille = 5 AND @ak_orgcols = 2,
  CONCAT('UPDATE organizations o
     JOIN asso_subscriptions s ON s.id = (
         SELECT s2.id FROM asso_subscriptions s2 JOIN asso_plans p2 ON p2.id = s2.plan_id
         WHERE s2.org_id = o.id
         ORDER BY (s2.status = ''active'') DESC, (s2.status = ''trial'') DESC, s2.id DESC LIMIT 1)
     JOIN asso_plans p ON p.id = s.plan_id
   SET o.monthly_price_cents = 1499
   WHERE p.price_cents = 1499
     AND ((p.slug = ''fondateur'' AND o.monthly_price_cents IN (2099, 2999))
          OR (p.slug = ''ak-essentiel'' AND o.monthly_price_cents = 1999))', @ak_not_stripe),
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 2b) Comptes historiques sans ligne d'abonnement (ancien libellé organizations.plan) ----------
SET @ak_sql = IF(@ak_grille = 5 AND @ak_orgcols = 2,
  'UPDATE organizations o
   SET o.monthly_price_cents = 1499
   WHERE ((o.plan = ''fondateur'' AND o.monthly_price_cents IN (2099, 2999))
          OR (o.plan = ''ak-essentiel'' AND o.monthly_price_cents = 1999))
     AND NOT EXISTS (SELECT 1 FROM asso_subscriptions s WHERE s.org_id = o.id)
     AND EXISTS (SELECT 1 FROM asso_plans p WHERE p.slug = o.plan AND p.price_cents = 1499)',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 3) Ancienne table subscriptions (price_ht, en euros) ----------
SET @ak_subcols = (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscriptions'
                     AND COLUMN_NAME IN ('org_id', 'price_ht', 'status'));
-- Formule courante de l'association (même ordre qu'ak_sub_order), '' si elle n'a aucune ligne d'abonnement
SET @ak_cur_slug = '(SELECT p.slug FROM asso_subscriptions s2 JOIN asso_plans p ON p.id = s2.plan_id
                     WHERE s2.org_id = o.id
                     ORDER BY (s2.status = ''active'') DESC, (s2.status = ''trial'') DESC, s2.id DESC LIMIT 1)';

-- 3a) Offre fondateur : 20,99 / 29,99 → 14,99 (seulement si l'offre est à 1499 en base)
SET @ak_sql = IF(@ak_grille = 5 AND @ak_subcols = 3,
  CONCAT('UPDATE subscriptions o_sub
   JOIN organizations o ON o.id = o_sub.org_id
   SET o_sub.price_ht = 14.99
   WHERE o_sub.price_ht IN (20.99, 29.99)
     AND EXISTS (SELECT 1 FROM asso_plans pf WHERE pf.slug = ''fondateur'' AND pf.price_cents = 1499)
     AND COALESCE(', @ak_cur_slug, ', '''') = ''fondateur''', @ak_not_stripe),
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- 3b) Essentiel : 19,99 → 14,99 (seulement si Essentiel est à 1499 en base)
SET @ak_sql = IF(@ak_grille = 5 AND @ak_subcols = 3,
  CONCAT('UPDATE subscriptions o_sub
   JOIN organizations o ON o.id = o_sub.org_id
   SET o_sub.price_ht = 14.99
   WHERE o_sub.price_ht = 19.99
     AND EXISTS (SELECT 1 FROM asso_plans pe WHERE pe.slug = ''ak-essentiel'' AND pe.price_cents = 1499)
     AND COALESCE(', @ak_cur_slug, ', '''') = ''ak-essentiel''', @ak_not_stripe),
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- 3c) Essais (ligne d'essai, ou formule courante Essai Pro) : 20,99 / 29,99 → 21,99, le prix annoncé après
-- l'essai (créées par l'inscription, trial-helpers.php, ou par l'appli du Fondateur, au prix de Pro).
-- Seulement si Pro est à 2199 en base ; jamais une association abonnée (Pro, offre fondateur, Essentiel,
-- Équipe, Sur-mesure : formule courante payante), pour laquelle ce serait une hausse.
SET @ak_sql = IF(@ak_grille = 5 AND @ak_subcols = 3,
  CONCAT('UPDATE subscriptions o_sub
   JOIN organizations o ON o.id = o_sub.org_id
   SET o_sub.price_ht = 21.99
   WHERE o_sub.price_ht IN (20.99, 29.99)
     AND EXISTS (SELECT 1 FROM asso_plans pp WHERE pp.slug = ''assokit'' AND COALESCE(pp.grille_version, 0) >= 202611 AND pp.price_cents = 2199)
     AND (COALESCE(', @ak_cur_slug, ', '''') = ''pro-essai''
          OR (o_sub.status = ''trial''
              AND COALESCE(', @ak_cur_slug, ', '''') NOT IN (''assokit'', ''fondateur'', ''ak-essentiel'', ''ak-equipe'', ''sur-mesure'')))', @ak_not_stripe),
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;
