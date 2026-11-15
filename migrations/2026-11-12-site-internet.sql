SET NAMES utf8mb4;
-- ============================================================
-- Migration : option « Site internet Assokit » (unique migration du chantier)
-- Cible : MariaDB 10.x. Idempotente (IF NOT EXISTS, INSERT IGNORE, ALTER conditionnel) :
-- relançable sans erreur ni doublon. Indépendante de la grille tarifaire (avant ou après).
-- Lancement : php migrations/run.php 2026-11-12-site-internet.sql (ou --all)
--
-- Tables créées :
--   - asso_options            : prix des options lus en base (ligne « site-internet » : 60 € HT de
--                               création, 15 € HT/mois, 12 mois d'engagement) ; modifiable par le
--                               fondateur (fondateur-pricing.php). Un nouveau prix ne concerne que les
--                               nouvelles commandes : les montants sont figés sur chaque commande.
--   - org_sites               : un site par association (contenu brouillon / publié, adresse, publication).
--   - org_site_images         : images envoyées pour le site (ré-encodées, uploads/sites/<org_id>/).
--   - org_site_log            : journal des actions sur le site et sa facturation.
--   - asso_site_subscriptions : facturation de l'option (Stripe ou virement), engagement de 12 mois.
-- Colonne ajoutée : invoices.site_subscription_id (+ index), seulement si la table invoices existe.
-- Aucune donnée existante n'est modifiée.
-- ============================================================

-- ---------- 1) Prix des options ----------
CREATE TABLE IF NOT EXISTS asso_options (
  slug              VARCHAR(40)  NOT NULL,
  label             VARCHAR(120) NOT NULL,
  setup_cents       INT NOT NULL DEFAULT 0,
  monthly_cents     INT NOT NULL DEFAULT 0,
  commitment_months TINYINT UNSIGNED NOT NULL DEFAULT 0,
  is_sellable       TINYINT(1) NOT NULL DEFAULT 1,
  updated_at        DATETIME NULL,
  PRIMARY KEY (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO asso_options (slug, label, setup_cents, monthly_cents, commitment_months, is_sellable, updated_at)
VALUES ('site-internet', 'Site internet Assokit', 6000, 1500, 12, 1, NOW());

-- ---------- 2) Sites des associations ----------
CREATE TABLE IF NOT EXISTS org_sites (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id               INT UNSIGNED NOT NULL,
  slug                 VARCHAR(40)  NOT NULL,
  previous_slug        VARCHAR(40)  NULL,
  status               VARCHAR(20)  NOT NULL DEFAULT 'draft',
  offline_reason       VARCHAR(30)  NULL,
  content_draft        MEDIUMTEXT   NULL,
  content_live         MEDIUMTEXT   NULL,
  theme                VARCHAR(30)  NOT NULL DEFAULT 'classique',
  color_primary        CHAR(7)      NULL,
  color_secondary      CHAR(7)      NULL,
  seo_indexable        TINYINT(1)   NOT NULL DEFAULT 1,
  draft_updated_at     DATETIME     NULL,
  draft_updated_by     INT UNSIGNED NULL,
  published_at         DATETIME     NULL,
  published_by_user_id INT UNSIGNED NULL,
  first_online_at      DATETIME     NULL,
  offline_at           DATETIME     NULL,
  custom_domain        VARCHAR(191) NULL,
  custom_domain_active TINYINT(1)   NOT NULL DEFAULT 0,
  view_count           INT UNSIGNED NOT NULL DEFAULT 0,
  founder_notes        TEXT         NULL,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_org_sites_org (org_id),
  UNIQUE KEY uq_org_sites_slug (slug),
  UNIQUE KEY uq_org_sites_domain (custom_domain),
  KEY idx_org_sites_prev (previous_slug),
  KEY idx_org_sites_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 3) Images des sites ----------
CREATE TABLE IF NOT EXISTS org_site_images (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id     INT UNSIGNED NOT NULL,
  site_id    INT UNSIGNED NOT NULL,
  path       VARCHAR(255) NOT NULL,
  width      INT NULL,
  height     INT NULL,
  bytes      INT NULL,
  mime       VARCHAR(20)  NULL,
  alt        VARCHAR(200) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_org_site_images_site (site_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 4) Journal ----------
CREATE TABLE IF NOT EXISTS org_site_log (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  site_id       INT UNSIGNED NULL,
  org_id        INT UNSIGNED NOT NULL,
  actor_user_id INT UNSIGNED NULL,
  action        VARCHAR(40) NOT NULL,
  details_json  TEXT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_org_site_log_org (org_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 5) Facturation de l'option ----------
-- commitment_end_at  = début de la première mensualité + 12 mois (date d'effet au plus tôt d'une résiliation).
-- current_period_end = fin EXCLUE de la période en cours (= début de la suivante), même sens que Stripe.
-- « Résiliation programmée » = status 'active' ET cancel_effective_on non NULL.
CREATE TABLE IF NOT EXISTS asso_site_subscriptions (
  id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id                  INT UNSIGNED NOT NULL,
  site_id                 INT UNSIGNED NULL,
  status                  VARCHAR(20) NOT NULL DEFAULT 'pending_payment',
  payment_mode            VARCHAR(20) NOT NULL DEFAULT 'manual',
  setup_fee_cents         INT NOT NULL,
  monthly_cents           INT NOT NULL,
  commitment_months       TINYINT UNSIGNED NOT NULL DEFAULT 12,
  vat_rate                DECIMAL(5,2) NULL,
  ordered_at              DATETIME NOT NULL,
  ordered_by_user_id      INT UNSIGNED NULL,
  terms_accepted_at       DATETIME NOT NULL,
  terms_version           VARCHAR(20) NOT NULL,
  terms_ip                VARCHAR(45) NULL,
  setup_paid_at           DATETIME NULL,
  started_at              DATETIME NULL,
  commitment_end_at       DATE NULL,
  current_period_end      DATE NULL,
  grace_period_end        DATE NULL,
  cancel_requested_at     DATETIME NULL,
  cancel_requested_by     INT UNSIGNED NULL,
  cancel_effective_on     DATE NULL,
  ended_at                DATETIME NULL,
  end_reason              VARCHAR(30) NULL,
  stripe_subscription_id  VARCHAR(191) NULL,
  stripe_price_id_monthly VARCHAR(191) NULL,
  stripe_price_id_setup   VARCHAR(191) NULL,
  stripe_livemode         TINYINT(1) NULL,
  notes                   TEXT NULL,
  created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at              DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_ass_org (org_id),
  KEY idx_ass_status (status),
  UNIQUE KEY uq_ass_stripe_sub (stripe_subscription_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 6) Factures : lien vers la commande du site ----------
-- Seulement si la table invoices existe (base neuve sans facturation : rien à faire).
SET @ak_sql = IF((SELECT COUNT(*) FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices') > 0,
  'ALTER TABLE invoices ADD COLUMN IF NOT EXISTS site_subscription_id INT UNSIGNED NULL', 'SELECT 1');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;

SET @ak_sql = IF((SELECT COUNT(*) FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices') > 0,
  'ALTER TABLE invoices ADD INDEX IF NOT EXISTS idx_invoices_site_sub (site_subscription_id)', 'SELECT 1');
PREPARE ak_stmt FROM @ak_sql;
EXECUTE ak_stmt;
DEALLOCATE PREPARE ak_stmt;
