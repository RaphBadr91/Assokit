SET NAMES utf8mb4;
-- Migration : modération des contenus des utilisateurs (règle 1.2 d'Apple, politique Google Play
-- « contenu généré par les utilisateurs »). Idempotente, relançable sans erreur (MariaDB 10.3+).
--
--   1. Discussions de projet : suppression douce (auteur, administrateur ou coordinateur).
--   2. « Masquer les messages de cette personne » : liste par compte, réversible
--      (canaux, messages privés et discussions de projet, sur le site et dans l'app).
--   3. Acceptation des Conditions générales (tolérance zéro) avant d'écrire.
--
-- Le code applique lui-même ces changements s'ils manquent (moderation-helpers.php,
-- ak_mod_schema) : cette migration peut donc passer avant ou après la mise en ligne.

-- 1. project_messages.deleted_at (+ qui a supprimé)
ALTER TABLE project_messages ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL DEFAULT NULL;
ALTER TABLE project_messages ADD COLUMN IF NOT EXISTS deleted_by_user_id BIGINT NULL DEFAULT NULL;

-- 2. Auteurs masqués, par compte
CREATE TABLE IF NOT EXISTS user_hidden_authors (
  user_id        BIGINT   NOT NULL,
  hidden_user_id BIGINT   NOT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, hidden_user_id),
  KEY idx_uha_hidden (hidden_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Acceptation des Conditions générales
ALTER TABLE users ADD COLUMN IF NOT EXISTS cgu_accepted_at DATETIME NULL DEFAULT NULL;

-- Créateurs d'une association par l'inscription (/signup) : ils ont coché « J'accepte les
-- conditions générales » (case obligatoire de signup.php), sans trace en base jusqu'ici.
UPDATE users u
  JOIN organizations o ON o.created_by_user_id = u.id
   SET u.cgu_accepted_at = COALESCE(o.created_at, u.created_at, NOW())
 WHERE u.cgu_accepted_at IS NULL;

-- Comptes de démonstration (DEMO F, compte de revue) : jamais bloqués par l'acceptation
UPDATE users SET cgu_accepted_at = NOW()
 WHERE cgu_accepted_at IS NULL
   AND (email LIKE '%@demo-f.assokit.fr' OR email = 'demo-review@assokit.fr');
