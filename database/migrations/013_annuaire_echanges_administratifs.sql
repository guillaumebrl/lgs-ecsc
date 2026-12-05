-- Mise à jour 013 — Annuaire adulte unique, échanges administratifs et envois officiels.
--
-- Base visée : lgs-ecsc V4 (MariaDB 10.5+) après les migrations du 17/10/2026
-- (2026_10_17_association_foundation.sql et 2026_10_17_annuaire_data.sql).
--
-- À exécuter UNE fois dans phpMyAdmin (onglet Importer), après une sauvegarde
-- complète, avant de déployer le nouveau code. Le script est idempotent :
-- un second passage ne modifie rien. Aucune donnée existante n'est supprimée.
--
-- Principales évolutions :
--   1. guardians devient l'annuaire unique des adultes, le rattachement aux
--      familles passe par family_guardians (un adulte peut appartenir à
--      plusieurs foyers). Les anciennes colonnes de guardians sont conservées
--      jusqu'à la migration 014 (nettoyage différé, après recette).
--   2. Champs d'état civil et de résidence des élèves, registre des entrées
--      et sorties sur les inscriptions.
--   3. Échanges administratifs : historique enrichi, résolutions persistées,
--      modèles de correspondance, identifiants des logiciels sources.
--   4. Envois officiels : organismes, contacts, trames XLSX, envois mensuels.
--   5. Droits dédiés : gestion de l'association, échanges administratifs.

CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(20) PRIMARY KEY,
  applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1. Droits complémentaires des comptes ---------------------------------------

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS can_association BOOLEAN NOT NULL DEFAULT FALSE AFTER can_school_life,
  ADD COLUMN IF NOT EXISTS can_exchange BOOLEAN NOT NULL DEFAULT FALSE AFTER can_association;

-- 2. Coordonnées officielles de l'établissement -------------------------------

ALTER TABLE settings
  ADD COLUMN IF NOT EXISTS official_name VARCHAR(255) NULL AFTER school_address,
  ADD COLUMN IF NOT EXISTS rne_uai VARCHAR(20) NULL AFTER official_name,
  ADD COLUMN IF NOT EXISTS school_postal_code VARCHAR(20) NULL AFTER rne_uai,
  ADD COLUMN IF NOT EXISTS school_city VARCHAR(120) NULL AFTER school_postal_code,
  ADD COLUMN IF NOT EXISTS school_phone VARCHAR(40) NULL AFTER school_city,
  ADD COLUMN IF NOT EXISTS school_email VARCHAR(190) NULL AFTER school_phone;

-- 3. Annuaire adulte ----------------------------------------------------------

ALTER TABLE guardians
  ADD COLUMN IF NOT EXISTS user_id BIGINT UNSIGNED NULL AFTER id,
  ADD COLUMN IF NOT EXISTS other_first_names VARCHAR(255) NULL AFTER first_name,
  ADD COLUMN IF NOT EXISTS birth_place VARCHAR(150) NULL AFTER birth_date,
  ADD UNIQUE INDEX IF NOT EXISTS uq_guardian_user (user_id),
  ADD INDEX IF NOT EXISTS idx_guardian_name (last_name, first_name),
  ADD INDEX IF NOT EXISTS idx_guardian_email (email);

ALTER TABLE guardians
  ADD CONSTRAINT fk_guardian_user FOREIGN KEY IF NOT EXISTS (user_id) REFERENCES users(id) ON DELETE SET NULL;

-- La suppression d'une famille ne doit plus supprimer les adultes (historique associatif).
ALTER TABLE guardians DROP FOREIGN KEY IF EXISTS guardians_ibfk_1;
ALTER TABLE guardians MODIFY family_id BIGINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS family_guardians (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  family_id BIGINT UNSIGNED NOT NULL,
  guardian_id BIGINT UNSIGNED NOT NULL,
  relationship_label VARCHAR(80) NOT NULL DEFAULT 'Parent',
  legal_guardian BOOLEAN NOT NULL DEFAULT TRUE,
  receives_bulletin BOOLEAN NOT NULL DEFAULT TRUE,
  display_order TINYINT UNSIGNED NOT NULL DEFAULT 1,
  starts_on DATE NULL,
  ends_on DATE NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_family_guardian (family_id, guardian_id),
  KEY idx_family_guardian_guardian (guardian_id),
  CONSTRAINT fk_family_guardian_family FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
  CONSTRAINT fk_family_guardian_guardian FOREIGN KEY (guardian_id) REFERENCES guardians(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO family_guardians (family_id, guardian_id, relationship_label, legal_guardian, receives_bulletin, display_order)
SELECT g.family_id, g.id, COALESCE(NULLIF(g.relationship, ''), 'Parent'), g.legal_guardian, g.receives_bulletin, g.display_order
FROM guardians g
JOIN families f ON f.id = g.family_id
WHERE NOT EXISTS (
  SELECT 1 FROM family_guardians fg WHERE fg.family_id = g.family_id AND fg.guardian_id = g.id
);

-- Les responsables reprennent l'adresse de leur famille lorsqu'ils n'en ont pas.
UPDATE guardians g
JOIN families f ON f.id = g.family_id
SET g.address_line1 = f.address_line1,
    g.address_line2 = COALESCE(g.address_line2, f.address_line2),
    g.postal_code = COALESCE(g.postal_code, f.postal_code),
    g.city = COALESCE(g.city, f.city)
WHERE (g.address_line1 IS NULL OR g.address_line1 = '') AND f.address_line1 IS NOT NULL;

-- 4. Élèves : état civil, résidence et registre des entrées/sorties ------------

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS birth_name VARCHAR(100) NULL AFTER last_name,
  ADD COLUMN IF NOT EXISTS other_first_names VARCHAR(255) NULL AFTER first_name,
  ADD COLUMN IF NOT EXISTS gender VARCHAR(10) NULL AFTER other_first_names,
  ADD COLUMN IF NOT EXISTS birth_place VARCHAR(150) NULL AFTER birth_date,
  ADD COLUMN IF NOT EXISTS address_line1 VARCHAR(255) NULL AFTER birth_place,
  ADD COLUMN IF NOT EXISTS address_line2 VARCHAR(255) NULL AFTER address_line1,
  ADD COLUMN IF NOT EXISTS postal_code VARCHAR(20) NULL AFTER address_line2,
  ADD COLUMN IF NOT EXISTS city VARCHAR(120) NULL AFTER postal_code,
  ADD COLUMN IF NOT EXISTS country VARCHAR(100) NULL AFTER city,
  ADD INDEX IF NOT EXISTS idx_student_identity (last_name, first_name, birth_date);

ALTER TABLE enrollments
  ADD COLUMN IF NOT EXISTS entered_on DATE NULL,
  ADD COLUMN IF NOT EXISTS left_on DATE NULL,
  ADD COLUMN IF NOT EXISTS previous_school VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS next_school VARCHAR(255) NULL;

-- 5. Association : index complémentaire ---------------------------------------

ALTER TABLE association_role_assignments
  ADD INDEX IF NOT EXISTS idx_assoc_role_period (association_role_id, starts_on, ends_on);

-- 6. Échanges administratifs --------------------------------------------------

ALTER TABLE data_exchange_runs
  MODIFY status VARCHAR(30) NOT NULL DEFAULT 'uploaded',
  MODIFY started_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS stored_files_json LONGTEXT NULL AFTER file_checksums_json,
  ADD COLUMN IF NOT EXISTS options_json LONGTEXT NULL AFTER stored_files_json,
  ADD COLUMN IF NOT EXISTS plan_fingerprint CHAR(64) NULL AFTER plan_json,
  ADD COLUMN IF NOT EXISTS analyzed_at DATETIME NULL AFTER failure_message;

CREATE TABLE IF NOT EXISTS data_exchange_resolutions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  run_id BIGINT UNSIGNED NOT NULL,
  source_key VARCHAR(190) NOT NULL,
  decision_json LONGTEXT NOT NULL,
  resolved_by BIGINT UNSIGNED NULL,
  resolved_at DATETIME NOT NULL,
  UNIQUE KEY uq_exchange_resolution (run_id, source_key),
  CONSTRAINT fk_exchange_resolution_run FOREIGN KEY (run_id) REFERENCES data_exchange_runs(id) ON DELETE CASCADE,
  CONSTRAINT fk_exchange_resolution_user FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS data_exchange_mapping_templates (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  mapping_json LONGTEXT NOT NULL,
  options_json LONGTEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_exchange_template (user_id, name),
  CONSTRAINT fk_exchange_template_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Identifiants des logiciels sources (ELEVE_ID, PERSONNE_ID…) déjà rapprochés.
CREATE TABLE IF NOT EXISTS data_exchange_identities (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  connector_code VARCHAR(60) NOT NULL,
  entity_type VARCHAR(20) NOT NULL,
  external_id VARCHAR(100) NOT NULL,
  entity_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_exchange_identity (connector_code, entity_type, external_id),
  KEY idx_exchange_identity_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Envois officiels (registre mensuel des effectifs) ------------------------

CREATE TABLE IF NOT EXISTS official_organizations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type VARCHAR(30) NOT NULL,
  name VARCHAR(255) NOT NULL,
  default_service VARCHAR(255) NULL,
  municipality_city VARCHAR(120) NULL,
  municipality_postal_code VARCHAR(20) NULL,
  municipality_insee_code VARCHAR(10) NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_official_org_type (type, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS official_contacts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(50) NULL,
  last_name VARCHAR(100) NOT NULL,
  first_name VARCHAR(100) NULL,
  position VARCHAR(255) NULL,
  service VARCHAR(255) NULL,
  phone VARCHAR(40) NULL,
  email VARCHAR(190) NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  notes TEXT NULL,
  CONSTRAINT fk_official_contact_org FOREIGN KEY (organization_id) REFERENCES official_organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS official_document_templates (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  school_year_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(255) NOT NULL,
  version_label VARCHAR(50) NULL,
  file_path VARCHAR(255) NULL,
  original_filename VARCHAR(255) NULL,
  file_checksum CHAR(64) NULL,
  subject_template VARCHAR(255) NULL,
  body_template TEXT NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  uploaded_by BIGINT UNSIGNED NULL,
  uploaded_at DATETIME NULL,
  CONSTRAINT fk_official_template_year FOREIGN KEY (school_year_id) REFERENCES school_years(id) ON DELETE RESTRICT,
  CONSTRAINT fk_official_template_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS official_dispatches (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  school_year_id BIGINT UNSIGNED NOT NULL,
  reporting_month DATE NOT NULL,
  template_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'draft',
  prepared_by BIGINT UNSIGNED NULL,
  prepared_at DATETIME NULL,
  sent_by BIGINT UNSIGNED NULL,
  sent_at DATETIME NULL,
  snapshot_checksum CHAR(64) NULL,
  warnings_json LONGTEXT NULL,
  blockers_json LONGTEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_official_dispatch_period (school_year_id, reporting_month),
  CONSTRAINT fk_official_dispatch_year FOREIGN KEY (school_year_id) REFERENCES school_years(id) ON DELETE RESTRICT,
  CONSTRAINT fk_official_dispatch_template FOREIGN KEY (template_id) REFERENCES official_document_templates(id) ON DELETE RESTRICT,
  CONSTRAINT fk_official_dispatch_preparer FOREIGN KEY (prepared_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_official_dispatch_sender FOREIGN KEY (sent_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS official_dispatch_recipients (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dispatch_id BIGINT UNSIGNED NOT NULL,
  organization_id BIGINT UNSIGNED NOT NULL,
  recipient_emails_json TEXT NOT NULL,
  student_count INT UNSIGNED NOT NULL DEFAULT 0,
  snapshot_json LONGTEXT NOT NULL,
  attachment_path VARCHAR(255) NOT NULL,
  attachment_checksum CHAR(64) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'pending',
  sent_at DATETIME NULL,
  error_message TEXT NULL,
  sent_copy_status VARCHAR(20) NULL,
  sent_copy_at DATETIME NULL,
  sent_copy_error TEXT NULL,
  UNIQUE KEY uq_dispatch_destination (dispatch_id, organization_id),
  CONSTRAINT fk_dispatch_recipient_dispatch FOREIGN KEY (dispatch_id) REFERENCES official_dispatches(id) ON DELETE CASCADE,
  CONSTRAINT fk_dispatch_recipient_org FOREIGN KEY (organization_id) REFERENCES official_organizations(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (version) VALUES ('013')
ON DUPLICATE KEY UPDATE applied_at = applied_at;
