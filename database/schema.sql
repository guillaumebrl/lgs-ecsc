CREATE TABLE IF NOT EXISTS settings (
  id TINYINT UNSIGNED PRIMARY KEY DEFAULT 1,
  school_name VARCHAR(150) NOT NULL DEFAULT 'Mon établissement',
  school_address VARCHAR(255) NULL,
  official_name VARCHAR(255) NULL,
  rne_uai VARCHAR(20) NULL,
  school_postal_code VARCHAR(20) NULL,
  school_city VARCHAR(120) NULL,
  school_phone VARCHAR(40) NULL,
  school_email VARCHAR(190) NULL,
  grading_mode ENUM('flexible','forced_20') NOT NULL DEFAULT 'flexible',
  decimals TINYINT UNSIGNED NOT NULL DEFAULT 2,
  comment_max_length SMALLINT UNSIGNED NOT NULL DEFAULT 500,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO settings(id) VALUES(1);

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  first_name VARCHAR(100) NOT NULL DEFAULT '',
  last_name VARCHAR(100) NOT NULL DEFAULT '',
  name VARCHAR(120) NOT NULL,
  login_identifier VARCHAR(190) NOT NULL UNIQUE,
  email VARCHAR(190) NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  role ENUM('admin','direction','principal','teacher') NOT NULL,
  can_teach BOOLEAN NOT NULL DEFAULT FALSE,
  can_be_principal BOOLEAN NOT NULL DEFAULT FALSE,
  can_direction BOOLEAN NOT NULL DEFAULT FALSE,
  can_school_life BOOLEAN NOT NULL DEFAULT FALSE,
  can_association BOOLEAN NOT NULL DEFAULT FALSE,
  can_exchange BOOLEAN NOT NULL DEFAULT FALSE,
  must_change_password BOOLEAN NOT NULL DEFAULT TRUE,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_years (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(30) NOT NULL UNIQUE,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  active BOOLEAN NOT NULL DEFAULT FALSE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS periods (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  school_year_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  entry_opens_on DATE NULL,
  entry_closes_on DATE NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'closed',
  sort_order TINYINT UNSIGNED NOT NULL DEFAULT 1,
  CONSTRAINT fk_period_year FOREIGN KEY(school_year_id) REFERENCES school_years(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS period_subperiods (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  period_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  sort_order TINYINT UNSIGNED NOT NULL DEFAULT 1,
  CONSTRAINT fk_subperiod_period FOREIGN KEY(period_id) REFERENCES periods(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS classes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  school_year_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  level VARCHAR(60) NULL,
  education_stage ENUM('preschool','primary','middle') NOT NULL DEFAULT 'primary',
  sort_order TINYINT UNSIGNED NOT NULL DEFAULT 1,
  principal_user_id BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_class_year_name(school_year_id,name),
  FOREIGN KEY(school_year_id) REFERENCES school_years(id) ON DELETE CASCADE,
  FOREIGN KEY(principal_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS class_principals (
  class_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY(class_id,user_id),
  FOREIGN KEY(class_id) REFERENCES classes(id) ON DELETE CASCADE,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS families (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  family_label VARCHAR(150) NOT NULL,
  family_situation ENUM('married','civil_union','cohabiting','separated','divorced','single_parent','widowed','other') NOT NULL DEFAULT 'married',
  addressee_mode ENUM('shared_couple','individual_names','custom') NOT NULL DEFAULT 'individual_names',
  custom_addressee VARCHAR(255) NULL,
  address_line1 VARCHAR(255) NULL,
  address_line2 VARCHAR(255) NULL,
  postal_code VARCHAR(20) NULL,
  city VARCHAR(120) NULL,
  legacy_annuaire_household_key BIGINT UNSIGNED NULL UNIQUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS guardians (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL UNIQUE,
  title VARCHAR(50) NOT NULL DEFAULT 'M.',
  first_name VARCHAR(100) NOT NULL,
  other_first_names VARCHAR(255) NULL,
  last_name VARCHAR(100) NOT NULL,
  birth_name VARCHAR(100) NULL,
  birth_date DATE NULL,
  birth_place VARCHAR(150) NULL,
  email VARCHAR(190) NULL,
  phone VARCHAR(40) NULL,
  address_line1 VARCHAR(255) NULL,
  address_line2 VARCHAR(255) NULL,
  postal_code VARCHAR(20) NULL,
  city VARCHAR(120) NULL,
  country VARCHAR(100) NULL DEFAULT 'France',
  notes TEXT NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  legacy_annuaire_person_id BIGINT UNSIGNED NULL UNIQUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_guardian_name(last_name,first_name),
  INDEX idx_guardian_email(email),
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
  UNIQUE KEY uq_family_guardian(family_id,guardian_id),
  KEY idx_family_guardian_guardian(guardian_id),
  FOREIGN KEY(family_id) REFERENCES families(id) ON DELETE CASCADE,
  FOREIGN KEY(guardian_id) REFERENCES guardians(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS students (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_number VARCHAR(50) NULL UNIQUE,
  last_name VARCHAR(100) NOT NULL,
  birth_name VARCHAR(100) NULL,
  first_name VARCHAR(100) NOT NULL,
  other_first_names VARCHAR(255) NULL,
  gender VARCHAR(10) NULL,
  birth_date DATE NULL,
  birth_place VARCHAR(150) NULL,
  address_line1 VARCHAR(255) NULL,
  address_line2 VARCHAR(255) NULL,
  postal_code VARCHAR(20) NULL,
  city VARCHAR(120) NULL,
  country VARCHAR(100) NULL,
  family_id BIGINT UNSIGNED NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  legacy_annuaire_person_id BIGINT UNSIGNED NULL UNIQUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_student_identity(last_name,first_name,birth_date),
  FOREIGN KEY(family_id) REFERENCES families(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enrollments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  class_id BIGINT UNSIGNED NOT NULL,
  entered_on DATE NULL,
  left_on DATE NULL,
  previous_school VARCHAR(255) NULL,
  next_school VARCHAR(255) NULL,
  UNIQUE KEY uq_enrollment(student_id,class_id),
  FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE,
  FOREIGN KEY(class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS class_groups (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  class_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  UNIQUE KEY uq_class_group(class_id,name),
  FOREIGN KEY(class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_students (
  group_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY(group_id,student_id),
  FOREIGN KEY(group_id) REFERENCES class_groups(id) ON DELETE CASCADE,
  FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subjects (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  coefficient DECIMAL(6,2) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS courses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  class_id BIGINT UNSIGNED NOT NULL,
  subject_id BIGINT UNSIGNED NOT NULL,
  group_name VARCHAR(80) NULL,
  class_group_id BIGINT UNSIGNED NULL,
  assignment_coefficient DECIMAL(6,2) NOT NULL DEFAULT 1,
  display_order SMALLINT UNSIGNED NOT NULL DEFAULT 100,
  UNIQUE KEY uq_course(class_id,subject_id,group_name),
  FOREIGN KEY(class_id) REFERENCES classes(id) ON DELETE CASCADE,
  FOREIGN KEY(subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
  FOREIGN KEY(class_group_id) REFERENCES class_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_teachers (
  course_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  assignment_role ENUM('lead','co_teacher','substitute','contributor') NOT NULL DEFAULT 'lead',
  can_edit_shared BOOLEAN NOT NULL DEFAULT FALSE,
  starts_on DATE NULL,
  ends_on DATE NULL,
  PRIMARY KEY(course_id,user_id),
  FOREIGN KEY(course_id) REFERENCES courses(id) ON DELETE CASCADE,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assessments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  course_id BIGINT UNSIGNED NOT NULL,
  period_id BIGINT UNSIGNED NOT NULL,
  author_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(150) NOT NULL,
  assessment_date DATE NOT NULL,
  scale DECIMAL(7,2) NOT NULL DEFAULT 20,
  normalize_to ENUM('none','10','20') NOT NULL DEFAULT '20',
  coefficient DECIMAL(6,2) NOT NULL DEFAULT 1,
  status ENUM('draft','published','closed','cancelled') NOT NULL DEFAULT 'published',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(course_id) REFERENCES courses(id) ON DELETE CASCADE,
  FOREIGN KEY(period_id) REFERENCES periods(id) ON DELETE CASCADE,
  FOREIGN KEY(author_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS grades (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assessment_id BIGINT UNSIGNED NOT NULL,
  student_id BIGINT UNSIGNED NOT NULL,
  score DECIMAL(7,2) NULL,
  special_status ENUM('absent','excused','missing','not_graded') NULL,
  comment VARCHAR(255) NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_grade(assessment_id,student_id),
  FOREIGN KEY(assessment_id) REFERENCES assessments(id) ON DELETE CASCADE,
  FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE,
  FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subject_comments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  course_id BIGINT UNSIGNED NOT NULL,
  period_id BIGINT UNSIGNED NOT NULL,
  author_id BIGINT UNSIGNED NOT NULL,
  comment TEXT NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_subject_comment(student_id,course_id,period_id),
  FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE,
  FOREIGN KEY(course_id) REFERENCES courses(id) ON DELETE CASCADE,
  FOREIGN KEY(period_id) REFERENCES periods(id) ON DELETE CASCADE,
  FOREIGN KEY(author_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS councils (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  class_id BIGINT UNSIGNED NOT NULL,
  period_id BIGINT UNSIGNED NOT NULL,
  general_comment TEXT NULL,
  mention VARCHAR(100) NULL,
  decision_text VARCHAR(255) NULL,
  validated_at DATETIME NULL,
  validated_by BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_council(student_id,class_id,period_id),
  FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE,
  FOREIGN KEY(class_id) REFERENCES classes(id) ON DELETE CASCADE,
  FOREIGN KEY(period_id) REFERENCES periods(id) ON DELETE CASCADE,
  FOREIGN KEY(validated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  period_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('absence','late') NOT NULL,
  occurred_at DATETIME NOT NULL,
  duration_minutes INT UNSIGNED NULL,
  justified BOOLEAN NOT NULL DEFAULT FALSE,
  reason VARCHAR(255) NULL,
  author_id BIGINT UNSIGNED NOT NULL,
  FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE CASCADE,
  FOREIGN KEY(period_id) REFERENCES periods(id) ON DELETE CASCADE,
  FOREIGN KEY(author_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bulletin_snapshots (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  student_id BIGINT UNSIGNED NOT NULL,
  class_id BIGINT UNSIGNED NOT NULL,
  period_id BIGINT UNSIGNED NOT NULL,
  version INT UNSIGNED NOT NULL,
  payload_json LONGTEXT NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bulletin_version(student_id,class_id,period_id,version),
  FOREIGN KEY(student_id) REFERENCES students(id),
  FOREIGN KEY(class_id) REFERENCES classes(id),
  FOREIGN KEY(period_id) REFERENCES periods(id),
  FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(80) NOT NULL,
  entity_type VARCHAR(80) NOT NULL,
  entity_id BIGINT UNSIGNED NULL,
  before_json LONGTEXT NULL,
  after_json LONGTEXT NULL,
  ip_address VARCHAR(45) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_created(created_at),
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
  INDEX idx_assoc_role_period(association_role_id,starts_on,ends_on),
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
  status VARCHAR(30) NOT NULL DEFAULT 'uploaded',
  filenames_json LONGTEXT NOT NULL,
  file_checksums_json LONGTEXT NOT NULL,
  stored_files_json LONGTEXT NULL,
  options_json LONGTEXT NULL,
  plan_json LONGTEXT NULL,
  plan_fingerprint CHAR(64) NULL,
  statistics_json LONGTEXT NULL,
  failure_message TEXT NULL,
  analyzed_at DATETIME NULL,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_exchange_status(status,connector_code),
  FOREIGN KEY(school_year_id) REFERENCES school_years(id) ON DELETE RESTRICT,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(20) PRIMARY KEY,
  applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations(version) VALUES('013'),('014');
-- Groupes de matières par niveau et appréciations de bulletin du primaire.
CREATE TABLE IF NOT EXISTS bulletin_subject_groups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    class_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_bulletin_group_name (class_id, name),
    UNIQUE KEY uq_bulletin_group_class (id, class_id),
    CONSTRAINT fk_bulletin_group_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bulletin_subject_group_members (
    class_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (class_id, subject_id),
    KEY idx_bulletin_member_group (group_id, class_id),
    CONSTRAINT fk_bulletin_member_group FOREIGN KEY (group_id, class_id) REFERENCES bulletin_subject_groups(id, class_id) ON DELETE CASCADE,
    CONSTRAINT fk_bulletin_member_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bulletin_subject_group_comments (
    group_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    period_id BIGINT UNSIGNED NOT NULL,
    comment VARCHAR(300) NOT NULL,
    PRIMARY KEY (group_id, student_id, period_id),
    CONSTRAINT fk_bulletin_comment_group FOREIGN KEY (group_id) REFERENCES bulletin_subject_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_bulletin_comment_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    CONSTRAINT fk_bulletin_comment_period FOREIGN KEY (period_id) REFERENCES periods(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Positions des groupes et enseignements sur un bulletin du primaire.
CREATE TABLE IF NOT EXISTS bulletin_layout_positions (
    class_id BIGINT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    position SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (class_id, item_key),
    CONSTRAINT fk_bulletin_layout_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
