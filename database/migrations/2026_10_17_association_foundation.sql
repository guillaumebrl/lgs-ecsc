-- Socle de gestion associative pour une base lgs-ecsc existante.
-- Les créations sont idempotentes et ne modifient aucune donnée scolaire.

ALTER TABLE guardians
  MODIFY family_id BIGINT UNSIGNED NULL,
  MODIFY title VARCHAR(50) NOT NULL DEFAULT 'M.',
  ADD COLUMN IF NOT EXISTS birth_name VARCHAR(100) NULL AFTER last_name,
  ADD COLUMN IF NOT EXISTS birth_date DATE NULL AFTER birth_name,
  ADD COLUMN IF NOT EXISTS address_line1 VARCHAR(255) NULL AFTER phone,
  ADD COLUMN IF NOT EXISTS address_line2 VARCHAR(255) NULL AFTER address_line1,
  ADD COLUMN IF NOT EXISTS postal_code VARCHAR(20) NULL AFTER address_line2,
  ADD COLUMN IF NOT EXISTS city VARCHAR(120) NULL AFTER postal_code,
  ADD COLUMN IF NOT EXISTS country VARCHAR(100) NULL DEFAULT 'France' AFTER city,
  ADD COLUMN IF NOT EXISTS notes TEXT NULL AFTER country,
  ADD COLUMN IF NOT EXISTS active BOOLEAN NOT NULL DEFAULT TRUE AFTER display_order,
  ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP AFTER active,
  ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at;

CREATE TABLE IF NOT EXISTS association_roles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  assignment_mode ENUM('manual','derived','both') NOT NULL DEFAULT 'manual',
  grants_membership BOOLEAN NOT NULL DEFAULT FALSE,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 100,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS association_positions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  required_role_id BIGINT UNSIGNED NULL,
  cardinality ENUM('single','multiple') NOT NULL DEFAULT 'single',
  grants_statutory_member BOOLEAN NOT NULL DEFAULT FALSE,
  grants_executive_board_member BOOLEAN NOT NULL DEFAULT FALSE,
  grants_board_member BOOLEAN NOT NULL DEFAULT FALSE,
  required_title VARCHAR(50) NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 100,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY(required_role_id) REFERENCES association_roles(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS association_role_assignments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guardian_id BIGINT UNSIGNED NOT NULL,
  association_role_id BIGINT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  source ENUM('manual','import','migration') NOT NULL DEFAULT 'manual',
  decision_reference VARCHAR(150) NULL,
  notes TEXT NULL,
  created_by BIGINT UNSIGNED NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_assoc_role_person_period(guardian_id,association_role_id,starts_on,ends_on),
  FOREIGN KEY(guardian_id) REFERENCES guardians(id) ON DELETE RESTRICT,
  FOREIGN KEY(association_role_id) REFERENCES association_roles(id) ON DELETE RESTRICT,
  FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS association_position_assignments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guardian_id BIGINT UNSIGNED NOT NULL,
  association_position_id BIGINT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  elected_on DATE NULL,
  decision_reference VARCHAR(150) NULL,
  end_reason VARCHAR(150) NULL,
  notes TEXT NULL,
  created_by BIGINT UNSIGNED NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_assoc_position_period(association_position_id,starts_on,ends_on),
  INDEX idx_assoc_position_person(guardian_id,starts_on,ends_on),
  FOREIGN KEY(guardian_id) REFERENCES guardians(id) ON DELETE RESTRICT,
  FOREIGN KEY(association_position_id) REFERENCES association_positions(id) ON DELETE RESTRICT,
  FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO association_roles(code,name,assignment_mode,grants_membership,sort_order) VALUES
('legal_representative','Représentant légal','derived',TRUE,10),
('teacher','Enseignant','manual',TRUE,20),
('intervenant','Intervenant','manual',FALSE,25),
('active_member','Membre actif','manual',TRUE,30),
('statutory_member','Membre de droit','derived',TRUE,40),
('executive_board_member','Membre du bureau','derived',FALSE,50),
('board_member','Membre du CA','derived',FALSE,60)
ON DUPLICATE KEY UPDATE name=VALUES(name),assignment_mode=VALUES(assignment_mode),grants_membership=VALUES(grants_membership),sort_order=VALUES(sort_order);

INSERT INTO association_positions(code,name,required_role_id,cardinality,grants_statutory_member,grants_executive_board_member,grants_board_member,required_title,sort_order) VALUES
('president','Président',(SELECT id FROM association_roles WHERE code='active_member'),'single',FALSE,TRUE,TRUE,NULL,10),
('vice_president','Vice-président',(SELECT id FROM association_roles WHERE code='active_member'),'single',FALSE,TRUE,TRUE,NULL,20),
('finance_director','Directeur / Directrice financier(ère)',(SELECT id FROM association_roles WHERE code='active_member'),'single',FALSE,TRUE,TRUE,NULL,30),
('communications_director','Directeur / Directrice de la communication',(SELECT id FROM association_roles WHERE code='active_member'),'single',FALSE,TRUE,TRUE,NULL,40),
('intendant','Intendant(e)',(SELECT id FROM association_roles WHERE code='active_member'),'single',FALSE,TRUE,TRUE,NULL,50),
('parent_representative','Représentant(e) des parents',(SELECT id FROM association_roles WHERE code='legal_representative'),'multiple',FALSE,FALSE,TRUE,NULL,60),
('teacher_representative','Représentant(e) des enseignants',(SELECT id FROM association_roles WHERE code='teacher'),'multiple',FALSE,FALSE,TRUE,NULL,70),
('parish_priest','Curé',NULL,'single',TRUE,FALSE,TRUE,'Abbé',80),
('bishop','Évêque',NULL,'single',TRUE,FALSE,TRUE,'Monseigneur',90),
('parish_priest_representative','Représentant du curé',NULL,'single',FALSE,FALSE,FALSE,NULL,100),
('bishop_representative','Représentant de l’évêque',NULL,'single',FALSE,FALSE,FALSE,NULL,110)
ON DUPLICATE KEY UPDATE name=VALUES(name),required_role_id=VALUES(required_role_id),cardinality=VALUES(cardinality),grants_statutory_member=VALUES(grants_statutory_member),grants_executive_board_member=VALUES(grants_executive_board_member),grants_board_member=VALUES(grants_board_member),required_title=VALUES(required_title),sort_order=VALUES(sort_order);

CREATE TABLE IF NOT EXISTS data_exchange_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  connector_code VARCHAR(60) NOT NULL,
  direction ENUM('inbound','outbound') NOT NULL,
  school_year_id BIGINT UNSIGNED NULL,
  reference_date DATE NULL,
  user_id BIGINT UNSIGNED NULL,
  status ENUM('uploaded','analyzed','ready','running','completed','failed') NOT NULL,
  filenames_json LONGTEXT NOT NULL,
  file_checksums_json LONGTEXT NOT NULL,
  plan_json LONGTEXT NULL,
  statistics_json LONGTEXT NULL,
  failure_message TEXT NULL,
  started_at DATETIME NOT NULL,
  completed_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_exchange_status(status,connector_code),
  FOREIGN KEY(school_year_id) REFERENCES school_years(id) ON DELETE RESTRICT,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
