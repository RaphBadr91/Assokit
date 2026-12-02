SET NAMES utf8mb4;
-- ============================================================
-- Pro et offre fondateur : 20,99 € HT/mois (au lieu de 29,99 €)
-- ============================================================
-- REMPLACÉE par la grille du 04/12/2026 (migrations/2026-12-04-grille-1499-2199.sql) : Essentiel 14,99 € HT
-- et 20 membres, Pro 21,99 € HT, offre fondateur 14,99 € HT. Gardée telle quelle (déjà lancée en production) :
-- elle ne vise que les valeurs EXACTES 2999 / 29,99 et n'écrit 2099 que sur une ligne encore à 2999. Relancée
-- après 2026-12-04 (ou après la relance de 2026-11-09, qui pose 2199), elle ne change rien. Sur une base où
-- une ligne serait encore à 2999, lancez 2026-12-04 ensuite : elle remet 2099 à la nouvelle grille.
--
-- Décision du fondateur du 02/12/2026 : la formule Pro (slug technique « assokit ») passe à
-- 20,99 € HT/mois (2099 centimes), et l'offre fondateur (slug « fondateur », masquée) suit le
-- prix de Pro : 20,99 € HT/mois, prix et fonctions toujours garantis 12 mois. Essentiel
-- (19,99 €), Équipe (59,99 €), Sur-mesure, l'essai et l'option Site internet ne changent pas.
--
-- 2026-11-09-grille-tarifaire.sql pose déjà 2099 sur une base où elle n'a jamais tourné. Cette
-- migration corrige une base où la PREMIÈRE version de 2026-11-09 (2999) a déjà tourné, et où
-- cli-rattacher-fondateur.php a pu rattacher des associations à 29,99 € :
--   1) asso_plans : assokit à 2099 si elle porte déjà la grille (grille_version >= 202611) et
--      vaut encore 2999 ; fondateur à 2099 si elle vaut encore 2999 ;
--   2) organizations.monthly_price_cents (échéancier historique facturé par
--      cron-job-renouvellements.php, qui exige qu'il soit égal au prix de la formule) : 2999 →
--      2099 pour les associations dont la formule courante est Pro ou l'offre fondateur ;
--   3) subscriptions.price_ht (ancienne table : bandeau d'essai, fiche du cockpit) : 29,99 →
--      20,99 pour les lignes d'essai et pour les associations dont la formule courante est Pro,
--      l'essai Pro ou l'offre fondateur.
-- Les étapes 2 et 3 ne s'appliquent que lorsque la formule concernée est bien à 2099 en base.
-- Les associations qui paient par carte (abonnement Stripe en cours) ne sont pas touchées :
-- Stripe garde leur prix (aucune aujourd'hui).
-- Jamais touchées : les factures déjà émises (tables invoices, asso_invoices), les notes
-- d'abonnement, les dates de garantie, les prix Stripe (relancez « Configurer Stripe
-- automatiquement » : un nouveau prix à 20,99 € est créé, l'ancien archivé).
--
-- Base sans la grille (2026-11-09-grille-tarifaire.sql pas encore lancée) : rien n'est modifié,
-- aucune erreur (chaque instruction se réduit à « DO 0 ») ; la 2026-11-09 posera 2099.
-- Idempotent : chaque mise à jour ne vise que l'ancienne valeur exacte (2999 / 29,99) ; une
-- relance ne change rien, et un prix modifié ensuite dans Pilotage › Plans tarifaires n'est
-- jamais écrasé. Aucun DELETE, aucun changement de slug. Cible : MariaDB 10.x.
-- Ordre : après 2026-11-09-grille-tarifaire.sql (et, s'il y a lieu, après
-- cli-rattacher-fondateur.php --apply puis la relance de 2026-11-09).
-- Lancement : /usr/local/bin/php migrations/run.php 2026-12-02-pro-20-99.sql
-- ============================================================

-- Colonnes de la grille dans asso_plans (slug, price_cents, grille_version, updated_at) : 4 si toutes existent.
SET @ak_grille = (SELECT COUNT(*) FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asso_plans'
                    AND COLUMN_NAME IN ('slug', 'price_cents', 'grille_version', 'updated_at'));

-- ---------- 1a) Pro (assokit) : 2999 → 2099, seulement si la grille est en base ----------
SET @ak_sql = IF(@ak_grille = 4,
  'UPDATE asso_plans SET price_cents = 2099, updated_at = NOW() WHERE slug = ''assokit'' AND COALESCE(grille_version, 0) >= 202611 AND price_cents = 2999',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 1b) Offre fondateur : 2999 → 2099 (toujours au prix de Pro) ----------
SET @ak_sql = IF(@ak_grille = 4,
  'UPDATE asso_plans SET price_cents = 2099, updated_at = NOW() WHERE slug = ''fondateur'' AND price_cents = 2999',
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

-- ---------- 2a) organizations.monthly_price_cents : formule courante Pro ou fondateur ----------
-- Formule courante = même ordre qu'ak_sub_order (trial-helpers.php) : active, puis essai, puis la plus récente.
SET @ak_orgcols = (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'organizations'
                     AND COLUMN_NAME IN ('monthly_price_cents', 'plan'));
SET @ak_sql = IF(@ak_grille = 4 AND @ak_orgcols = 2,
  CONCAT('UPDATE organizations o
     JOIN asso_subscriptions s ON s.id = (
         SELECT s2.id FROM asso_subscriptions s2 JOIN asso_plans p2 ON p2.id = s2.plan_id
         WHERE s2.org_id = o.id
         ORDER BY (s2.status = ''active'') DESC, (s2.status = ''trial'') DESC, s2.id DESC LIMIT 1)
     JOIN asso_plans p ON p.id = s.plan_id
   SET o.monthly_price_cents = 2099
   WHERE o.monthly_price_cents = 2999
     AND p.slug IN (''assokit'', ''fondateur'') AND p.price_cents = 2099', @ak_not_stripe),
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 2b) Comptes historiques sans ligne d'abonnement (ancien libellé organizations.plan) ----------
SET @ak_sql = IF(@ak_grille = 4 AND @ak_orgcols = 2,
  'UPDATE organizations o
   SET o.monthly_price_cents = 2099
   WHERE o.monthly_price_cents = 2999
     AND o.plan IN (''assokit'', ''fondateur'')
     AND NOT EXISTS (SELECT 1 FROM asso_subscriptions s WHERE s.org_id = o.id)
     AND EXISTS (SELECT 1 FROM asso_plans p WHERE p.slug = o.plan AND p.price_cents = 2099)',
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

-- ---------- 3) Ancienne table subscriptions : price_ht 29,99 → 20,99 ----------
-- Lignes d'essai (créées par l'inscription, trial-helpers.php, ou par l'appli du fondateur,
-- api/app-founder-create-org.php, au prix de Pro), et lignes des associations dont la formule
-- courante est Pro, l'essai Pro ou l'offre fondateur. Seulement si Pro est à 2099 en base.
SET @ak_subcols = (SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscriptions'
                     AND COLUMN_NAME IN ('org_id', 'price_ht', 'status'));
SET @ak_sql = IF(@ak_grille = 4 AND @ak_subcols = 3,
  CONCAT('UPDATE subscriptions o_sub
   JOIN organizations o ON o.id = o_sub.org_id
   SET o_sub.price_ht = 20.99
   WHERE o_sub.price_ht = 29.99
     AND EXISTS (SELECT 1 FROM asso_plans pp WHERE pp.slug = ''assokit'' AND COALESCE(pp.grille_version, 0) >= 202611 AND pp.price_cents = 2099)
     AND (o_sub.status = ''trial''
          OR EXISTS (SELECT 1 FROM asso_subscriptions s JOIN asso_plans p ON p.id = s.plan_id
                     WHERE s.id = (SELECT s2.id FROM asso_subscriptions s2 JOIN asso_plans p2 ON p2.id = s2.plan_id
                                   WHERE s2.org_id = o.id
                                   ORDER BY (s2.status = ''active'') DESC, (s2.status = ''trial'') DESC, s2.id DESC LIMIT 1)
                       AND p.slug IN (''assokit'', ''fondateur'', ''pro-essai'')))', @ak_not_stripe),
  'DO 0');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;
