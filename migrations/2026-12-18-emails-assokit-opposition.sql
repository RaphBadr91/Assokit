-- E-mails d'Assokit aux associations clientes : opposition (« Me désinscrire ») et journal des envois commerciaux.
-- Voir marketing-helpers.php (ak_marketing_mail_allowed, ak_marketing_send) et la page /desinscription-assokit.
--
-- 1) marketing_optouts : une ligne par adresse qui ne veut plus recevoir une catégorie d'e-mails d'Assokit.
--    Catégorie « offres » = offres et récapitulatifs (rappels d'essai, récapitulatif du mois, formules…).
--    Les e-mails liés au compte (factures, sécurité, préavis contractuel) ne sont pas concernés.
--    Clé : l'adresse (en minuscules), quelle que soit l'association : une personne qui administre deux
--    associations n'a pas à se désinscrire deux fois. org_id = association d'où venait le lien (trace).
--    La page de désinscription crée aussi la table si elle manque : aucune demande n'est perdue.
--
-- 2) marketing_envois : une ligne par e-mail commercial parti (destinataire, type, calendrier, mois).
--    Sert à compter les envois (« au plus un e-mail commercial par mois et par association hors calendrier
--    d'essai », réservé dans cron_envois, job « marketing », clé « mois:AAAA-MM ») et au suivi.
--
-- Idempotente : relançable sans effet.
--   /usr/local/bin/php migrations/run.php 2026-12-18-emails-assokit-opposition.sql

CREATE TABLE IF NOT EXISTS marketing_optouts (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  email       VARCHAR(190) NOT NULL,
  categorie   VARCHAR(20)  NOT NULL DEFAULT 'offres',
  org_id      INT UNSIGNED NULL DEFAULT NULL,
  source      VARCHAR(40)  NULL DEFAULT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mkt_optout (email, categorie),
  KEY idx_mkt_optout_org (org_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS marketing_envois (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  org_id      INT UNSIGNED NOT NULL,
  email       VARCHAR(190) NOT NULL,
  kind        VARCHAR(40)  NOT NULL,
  calendrier  VARCHAR(16)  NOT NULL DEFAULT 'mensuel',
  mois        CHAR(7)      NOT NULL,
  resend_id   VARCHAR(100) NULL DEFAULT NULL,
  sent_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_mkt_envoi_org (org_id, sent_at),
  KEY idx_mkt_envoi_mois (mois, calendrier),
  KEY idx_mkt_envoi_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tables d'une première version partielle : colonnes ajoutées si elles manquent
ALTER TABLE marketing_optouts ADD COLUMN IF NOT EXISTS categorie VARCHAR(20) NOT NULL DEFAULT 'offres';
ALTER TABLE marketing_optouts ADD COLUMN IF NOT EXISTS org_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE marketing_optouts ADD COLUMN IF NOT EXISTS source VARCHAR(40) NULL DEFAULT NULL;
ALTER TABLE marketing_envois ADD COLUMN IF NOT EXISTS calendrier VARCHAR(16) NOT NULL DEFAULT 'mensuel';
ALTER TABLE marketing_envois ADD COLUMN IF NOT EXISTS resend_id VARCHAR(100) NULL DEFAULT NULL;
