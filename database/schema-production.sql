-- phpMyAdmin SQL Dump
-- version 5.2.2
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1:3306
-- Generation Time: Dec 05, 2026 at 01:20 PM
-- Server version: 11.8.9-MariaDB-log
-- PHP Version: 7.2.34

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `u738017606_LGSECSC_V4`
--

-- --------------------------------------------------------

--
-- Table structure for table `assessments`
--

CREATE TABLE `assessments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `course_id` bigint(20) UNSIGNED NOT NULL,
  `period_id` bigint(20) UNSIGNED NOT NULL,
  `author_id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(150) NOT NULL,
  `assessment_date` date NOT NULL,
  `scale` decimal(7,2) NOT NULL DEFAULT 20.00,
  `normalize_to` enum('none','10','20') NOT NULL DEFAULT '20',
  `coefficient` decimal(6,2) NOT NULL DEFAULT 1.00,
  `status` enum('draft','published','closed','cancelled') NOT NULL DEFAULT 'published',
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `association_positions`
--

CREATE TABLE `association_positions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `code` varchar(60) NOT NULL,
  `name` varchar(150) NOT NULL,
  `required_role_id` bigint(20) UNSIGNED DEFAULT NULL,
  `cardinality` enum('single','multiple') NOT NULL DEFAULT 'single',
  `grants_statutory_member` tinyint(1) NOT NULL DEFAULT 0,
  `grants_executive_board_member` tinyint(1) NOT NULL DEFAULT 0,
  `grants_board_member` tinyint(1) NOT NULL DEFAULT 0,
  `required_title` varchar(50) DEFAULT NULL,
  `sort_order` smallint(5) UNSIGNED NOT NULL DEFAULT 100,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `association_position_assignments`
--

CREATE TABLE `association_position_assignments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `guardian_id` bigint(20) UNSIGNED NOT NULL,
  `association_position_id` bigint(20) UNSIGNED NOT NULL,
  `starts_on` date NOT NULL,
  `ends_on` date DEFAULT NULL,
  `elected_on` date DEFAULT NULL,
  `decision_reference` varchar(150) DEFAULT NULL,
  `end_reason` varchar(150) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` bigint(20) UNSIGNED DEFAULT NULL,
  `updated_by` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `association_roles`
--

CREATE TABLE `association_roles` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `code` varchar(50) NOT NULL,
  `name` varchar(100) NOT NULL,
  `assignment_mode` enum('manual','derived','both') NOT NULL DEFAULT 'manual',
  `grants_membership` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` smallint(5) UNSIGNED NOT NULL DEFAULT 100,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `association_role_assignments`
--

CREATE TABLE `association_role_assignments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `guardian_id` bigint(20) UNSIGNED NOT NULL,
  `association_role_id` bigint(20) UNSIGNED NOT NULL,
  `starts_on` date NOT NULL,
  `ends_on` date DEFAULT NULL,
  `source` enum('manual','import','migration') NOT NULL DEFAULT 'manual',
  `decision_reference` varchar(150) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` bigint(20) UNSIGNED DEFAULT NULL,
  `updated_by` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `attendance`
--

CREATE TABLE `attendance` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `period_id` bigint(20) UNSIGNED NOT NULL,
  `kind` enum('absence','late') NOT NULL,
  `occurred_at` datetime NOT NULL,
  `duration_minutes` int(10) UNSIGNED DEFAULT NULL,
  `justified` tinyint(1) NOT NULL DEFAULT 0,
  `reason` varchar(255) DEFAULT NULL,
  `author_id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `action` varchar(80) NOT NULL,
  `entity_type` varchar(80) NOT NULL,
  `entity_id` bigint(20) UNSIGNED DEFAULT NULL,
  `before_json` longtext DEFAULT NULL,
  `after_json` longtext DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `bulletin_snapshots`
--

CREATE TABLE `bulletin_snapshots` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `period_id` bigint(20) UNSIGNED NOT NULL,
  `version` int(10) UNSIGNED NOT NULL,
  `payload_json` longtext NOT NULL,
  `created_by` bigint(20) UNSIGNED NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `classes`
--

CREATE TABLE `classes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `school_year_id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(60) NOT NULL,
  `level` varchar(60) DEFAULT NULL,
  `education_stage` enum('preschool','primary','middle') NOT NULL DEFAULT 'primary',
  `sort_order` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `principal_user_id` bigint(20) UNSIGNED DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `class_groups`
--

CREATE TABLE `class_groups` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(80) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `class_principals`
--

CREATE TABLE `class_principals` (
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `councils`
--

CREATE TABLE `councils` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `period_id` bigint(20) UNSIGNED NOT NULL,
  `general_comment` text DEFAULT NULL,
  `mention` varchar(100) DEFAULT NULL,
  `decision_text` varchar(255) DEFAULT NULL,
  `validated_at` datetime DEFAULT NULL,
  `validated_by` bigint(20) UNSIGNED DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `courses`
--

CREATE TABLE `courses` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `subject_id` bigint(20) UNSIGNED NOT NULL,
  `group_name` varchar(80) DEFAULT NULL,
  `class_group_id` bigint(20) UNSIGNED DEFAULT NULL,
  `assignment_coefficient` decimal(6,2) NOT NULL DEFAULT 1.00,
  `display_order` smallint(5) UNSIGNED NOT NULL DEFAULT 100
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `course_teachers`
--

CREATE TABLE `course_teachers` (
  `course_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `assignment_role` enum('lead','co_teacher','substitute','contributor') NOT NULL DEFAULT 'lead',
  `can_edit_shared` tinyint(1) NOT NULL DEFAULT 0,
  `starts_on` date DEFAULT NULL,
  `ends_on` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `data_exchange_identities`
--

CREATE TABLE `data_exchange_identities` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `connector_code` varchar(60) NOT NULL,
  `entity_type` varchar(20) NOT NULL,
  `external_id` varchar(100) NOT NULL,
  `entity_id` bigint(20) UNSIGNED NOT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `data_exchange_mapping_templates`
--

CREATE TABLE `data_exchange_mapping_templates` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(150) NOT NULL,
  `mapping_json` longtext NOT NULL,
  `options_json` longtext DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `data_exchange_resolutions`
--

CREATE TABLE `data_exchange_resolutions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `run_id` bigint(20) UNSIGNED NOT NULL,
  `source_key` varchar(190) NOT NULL,
  `decision_json` longtext NOT NULL,
  `resolved_by` bigint(20) UNSIGNED DEFAULT NULL,
  `resolved_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `data_exchange_runs`
--

CREATE TABLE `data_exchange_runs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `connector_code` varchar(60) NOT NULL,
  `direction` enum('inbound','outbound') NOT NULL,
  `school_year_id` bigint(20) UNSIGNED DEFAULT NULL,
  `reference_date` date DEFAULT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'uploaded',
  `filenames_json` longtext NOT NULL,
  `file_checksums_json` longtext NOT NULL,
  `stored_files_json` longtext DEFAULT NULL,
  `options_json` longtext DEFAULT NULL,
  `plan_json` longtext DEFAULT NULL,
  `plan_fingerprint` char(64) DEFAULT NULL,
  `statistics_json` longtext DEFAULT NULL,
  `failure_message` text DEFAULT NULL,
  `analyzed_at` datetime DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `enrollments`
--

CREATE TABLE `enrollments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `entered_on` date DEFAULT NULL,
  `left_on` date DEFAULT NULL,
  `previous_school` varchar(255) DEFAULT NULL,
  `next_school` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `families`
--

CREATE TABLE `families` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `family_label` varchar(150) NOT NULL,
  `family_situation` enum('married','civil_union','cohabiting','separated','divorced','single_parent','widowed','other') NOT NULL DEFAULT 'married',
  `addressee_mode` enum('shared_couple','individual_names','custom') NOT NULL DEFAULT 'individual_names',
  `custom_addressee` varchar(255) DEFAULT NULL,
  `address_line1` varchar(255) DEFAULT NULL,
  `address_line2` varchar(255) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `legacy_annuaire_household_key` bigint(20) UNSIGNED DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `family_guardians`
--

CREATE TABLE `family_guardians` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `family_id` bigint(20) UNSIGNED NOT NULL,
  `guardian_id` bigint(20) UNSIGNED NOT NULL,
  `relationship_label` varchar(80) NOT NULL DEFAULT 'Parent',
  `legal_guardian` tinyint(1) NOT NULL DEFAULT 1,
  `receives_bulletin` tinyint(1) NOT NULL DEFAULT 1,
  `display_order` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `starts_on` date DEFAULT NULL,
  `ends_on` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `grades`
--

CREATE TABLE `grades` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `assessment_id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `score` decimal(7,2) DEFAULT NULL,
  `special_status` enum('absent','excused','missing','not_graded') DEFAULT NULL,
  `comment` varchar(255) DEFAULT NULL,
  `updated_by` bigint(20) UNSIGNED NOT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `group_students`
--

CREATE TABLE `group_students` (
  `group_id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `guardians`
--

CREATE TABLE `guardians` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `family_id` bigint(20) UNSIGNED DEFAULT NULL,
  `title` varchar(50) NOT NULL DEFAULT 'M.',
  `first_name` varchar(100) NOT NULL,
  `other_first_names` varchar(255) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `birth_name` varchar(100) DEFAULT NULL,
  `birth_date` date DEFAULT NULL,
  `birth_place` varchar(150) DEFAULT NULL,
  `relationship` varchar(80) NOT NULL DEFAULT 'Parent',
  `email` varchar(190) DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `address_line1` varchar(255) DEFAULT NULL,
  `address_line2` varchar(255) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `country` varchar(100) DEFAULT 'France',
  `notes` text DEFAULT NULL,
  `legal_guardian` tinyint(1) NOT NULL DEFAULT 1,
  `receives_bulletin` tinyint(1) NOT NULL DEFAULT 1,
  `display_order` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `legacy_annuaire_person_id` bigint(20) UNSIGNED DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `official_contacts`
--

CREATE TABLE `official_contacts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `organization_id` bigint(20) UNSIGNED NOT NULL,
  `title` varchar(50) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `first_name` varchar(100) DEFAULT NULL,
  `position` varchar(255) DEFAULT NULL,
  `service` varchar(255) DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `email` varchar(190) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `official_dispatches`
--

CREATE TABLE `official_dispatches` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `school_year_id` bigint(20) UNSIGNED NOT NULL,
  `reporting_month` date NOT NULL,
  `template_id` bigint(20) UNSIGNED NOT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'draft',
  `prepared_by` bigint(20) UNSIGNED DEFAULT NULL,
  `prepared_at` datetime DEFAULT NULL,
  `sent_by` bigint(20) UNSIGNED DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `snapshot_checksum` char(64) DEFAULT NULL,
  `warnings_json` longtext DEFAULT NULL,
  `blockers_json` longtext DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `official_dispatch_recipients`
--

CREATE TABLE `official_dispatch_recipients` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `dispatch_id` bigint(20) UNSIGNED NOT NULL,
  `organization_id` bigint(20) UNSIGNED NOT NULL,
  `recipient_emails_json` text NOT NULL,
  `student_count` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `snapshot_json` longtext NOT NULL,
  `attachment_path` varchar(255) NOT NULL,
  `attachment_checksum` char(64) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'pending',
  `sent_at` datetime DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  `sent_copy_status` varchar(20) DEFAULT NULL,
  `sent_copy_at` datetime DEFAULT NULL,
  `sent_copy_error` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `official_document_templates`
--

CREATE TABLE `official_document_templates` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `school_year_id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(255) NOT NULL,
  `version_label` varchar(50) DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `original_filename` varchar(255) DEFAULT NULL,
  `file_checksum` char(64) DEFAULT NULL,
  `subject_template` varchar(255) DEFAULT NULL,
  `body_template` text DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `uploaded_by` bigint(20) UNSIGNED DEFAULT NULL,
  `uploaded_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `official_organizations`
--

CREATE TABLE `official_organizations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `type` varchar(30) NOT NULL,
  `name` varchar(255) NOT NULL,
  `default_service` varchar(255) DEFAULT NULL,
  `municipality_city` varchar(120) DEFAULT NULL,
  `municipality_postal_code` varchar(20) DEFAULT NULL,
  `municipality_insee_code` varchar(10) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `periods`
--

CREATE TABLE `periods` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `school_year_id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(60) NOT NULL,
  `starts_on` date NOT NULL,
  `ends_on` date NOT NULL,
  `entry_opens_on` date DEFAULT NULL,
  `entry_closes_on` date DEFAULT NULL,
  `status` enum('open','closed') NOT NULL DEFAULT 'closed',
  `sort_order` tinyint(3) UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `period_subperiods`
--

CREATE TABLE `period_subperiods` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `period_id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(100) NOT NULL,
  `starts_on` date NOT NULL,
  `ends_on` date NOT NULL,
  `sort_order` tinyint(3) UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `schema_migrations`
--

CREATE TABLE `schema_migrations` (
  `version` varchar(20) NOT NULL,
  `applied_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `school_years`
--

CREATE TABLE `school_years` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(30) NOT NULL,
  `starts_on` date NOT NULL,
  `ends_on` date NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `settings`
--

CREATE TABLE `settings` (
  `id` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `school_name` varchar(150) NOT NULL DEFAULT 'Mon établissement',
  `school_address` varchar(255) DEFAULT NULL,
  `official_name` varchar(255) DEFAULT NULL,
  `rne_uai` varchar(20) DEFAULT NULL,
  `school_postal_code` varchar(20) DEFAULT NULL,
  `school_city` varchar(120) DEFAULT NULL,
  `school_phone` varchar(40) DEFAULT NULL,
  `school_email` varchar(190) DEFAULT NULL,
  `grading_mode` enum('flexible','forced_20') NOT NULL DEFAULT 'flexible',
  `decimals` tinyint(3) UNSIGNED NOT NULL DEFAULT 2,
  `comment_max_length` smallint(5) UNSIGNED NOT NULL DEFAULT 500,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `students`
--

CREATE TABLE `students` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `registration_number` varchar(50) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `birth_name` varchar(100) DEFAULT NULL,
  `first_name` varchar(100) NOT NULL,
  `other_first_names` varchar(255) DEFAULT NULL,
  `gender` varchar(10) DEFAULT NULL,
  `birth_date` date DEFAULT NULL,
  `birth_place` varchar(150) DEFAULT NULL,
  `address_line1` varchar(255) DEFAULT NULL,
  `address_line2` varchar(255) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `country` varchar(100) DEFAULT NULL,
  `family_id` bigint(20) UNSIGNED DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `legacy_annuaire_person_id` bigint(20) UNSIGNED DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `subjects`
--

CREATE TABLE `subjects` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `name` varchar(100) NOT NULL,
  `coefficient` decimal(6,2) NOT NULL DEFAULT 1.00
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `subject_comments`
--

CREATE TABLE `subject_comments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `student_id` bigint(20) UNSIGNED NOT NULL,
  `course_id` bigint(20) UNSIGNED NOT NULL,
  `period_id` bigint(20) UNSIGNED NOT NULL,
  `author_id` bigint(20) UNSIGNED NOT NULL,
  `comment` text NOT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `tria_matieres`
--

CREATE TABLE `tria_matieres` (
  `code_mat` int(11) NOT NULL,
  `libelle` varchar(250) DEFAULT NULL,
  `sous_matiere` varchar(50) DEFAULT NULL,
  `offline` tinyint(4) NOT NULL DEFAULT 0,
  `couleur` varchar(7) NOT NULL,
  `libelle_long` varchar(250) NOT NULL,
  `code_matiere` varchar(20) NOT NULL,
  `libelle_en` varchar(250) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_swedish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `tria_personnel`
--

CREATE TABLE `tria_personnel` (
  `pers_id` int(11) NOT NULL,
  `nom` varchar(40) NOT NULL,
  `prenom` varchar(40) NOT NULL,
  `prenom2` varchar(40) DEFAULT NULL,
  `mdp` varchar(100) NOT NULL,
  `type_pers` varchar(3) NOT NULL,
  `civ` smallint(6) DEFAULT NULL,
  `photo` varchar(40) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `valid_forward_mail` tinyint(1) DEFAULT NULL,
  `adr` varchar(100) DEFAULT NULL,
  `code_post` varchar(15) DEFAULT NULL,
  `commune` varchar(40) DEFAULT NULL,
  `tel` varchar(18) DEFAULT NULL,
  `tel_port` varchar(20) DEFAULT NULL,
  `identifiant` varchar(40) DEFAULT NULL,
  `lieudenseigement` varchar(60) DEFAULT NULL,
  `offline` tinyint(4) NOT NULL DEFAULT 0,
  `id_societe_tuteur` int(11) NOT NULL DEFAULT 0,
  `pays` varchar(50) DEFAULT NULL,
  `indice_salaire` int(11) DEFAULT NULL,
  `qualite` varchar(100) NOT NULL DEFAULT ' ',
  `mailing_pers` tinyint(1) NOT NULL DEFAULT 0,
  `keytriadepers` varchar(150) NOT NULL,
  `googleAuthen` tinyint(4) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_swedish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `first_name` varchar(100) NOT NULL DEFAULT '',
  `last_name` varchar(100) NOT NULL DEFAULT '',
  `name` varchar(120) NOT NULL,
  `login_identifier` varchar(190) NOT NULL,
  `email` varchar(190) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','direction','principal','teacher') NOT NULL,
  `can_teach` tinyint(1) NOT NULL DEFAULT 0,
  `can_be_principal` tinyint(1) NOT NULL DEFAULT 0,
  `can_direction` tinyint(1) NOT NULL DEFAULT 0,
  `can_school_life` tinyint(1) NOT NULL DEFAULT 0,
  `can_association` tinyint(1) NOT NULL DEFAULT 0,
  `can_exchange` tinyint(1) NOT NULL DEFAULT 0,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 1,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `assessments`
--
ALTER TABLE `assessments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `course_id` (`course_id`),
  ADD KEY `period_id` (`period_id`),
  ADD KEY `author_id` (`author_id`);

--
-- Indexes for table `association_positions`
--
ALTER TABLE `association_positions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `code` (`code`),
  ADD KEY `required_role_id` (`required_role_id`);

--
-- Indexes for table `association_position_assignments`
--
ALTER TABLE `association_position_assignments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_assoc_position_period` (`association_position_id`,`starts_on`,`ends_on`),
  ADD KEY `idx_assoc_position_person` (`guardian_id`,`starts_on`,`ends_on`),
  ADD KEY `created_by` (`created_by`),
  ADD KEY `updated_by` (`updated_by`);

--
-- Indexes for table `association_roles`
--
ALTER TABLE `association_roles`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `code` (`code`);

--
-- Indexes for table `association_role_assignments`
--
ALTER TABLE `association_role_assignments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_assoc_role_person_period` (`guardian_id`,`association_role_id`,`starts_on`,`ends_on`),
  ADD KEY `created_by` (`created_by`),
  ADD KEY `updated_by` (`updated_by`),
  ADD KEY `idx_assoc_role_period` (`association_role_id`,`starts_on`,`ends_on`);

--
-- Indexes for table `attendance`
--
ALTER TABLE `attendance`
  ADD PRIMARY KEY (`id`),
  ADD KEY `student_id` (`student_id`),
  ADD KEY `period_id` (`period_id`),
  ADD KEY `author_id` (`author_id`);

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_audit_created` (`created_at`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `bulletin_snapshots`
--
ALTER TABLE `bulletin_snapshots`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_bulletin_version` (`student_id`,`class_id`,`period_id`,`version`),
  ADD KEY `class_id` (`class_id`),
  ADD KEY `period_id` (`period_id`),
  ADD KEY `created_by` (`created_by`);

--
-- Indexes for table `classes`
--
ALTER TABLE `classes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_class_year_name` (`school_year_id`,`name`),
  ADD KEY `principal_user_id` (`principal_user_id`);

--
-- Indexes for table `class_groups`
--
ALTER TABLE `class_groups`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_class_group` (`class_id`,`name`);

--
-- Indexes for table `class_principals`
--
ALTER TABLE `class_principals`
  ADD PRIMARY KEY (`class_id`,`user_id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `councils`
--
ALTER TABLE `councils`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_council` (`student_id`,`class_id`,`period_id`),
  ADD KEY `class_id` (`class_id`),
  ADD KEY `period_id` (`period_id`),
  ADD KEY `validated_by` (`validated_by`);

--
-- Indexes for table `courses`
--
ALTER TABLE `courses`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_course` (`class_id`,`subject_id`,`group_name`),
  ADD KEY `subject_id` (`subject_id`),
  ADD KEY `fk_course_group` (`class_group_id`);

--
-- Indexes for table `course_teachers`
--
ALTER TABLE `course_teachers`
  ADD PRIMARY KEY (`course_id`,`user_id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `data_exchange_identities`
--
ALTER TABLE `data_exchange_identities`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_exchange_identity` (`connector_code`,`entity_type`,`external_id`),
  ADD KEY `idx_exchange_identity_entity` (`entity_type`,`entity_id`);

--
-- Indexes for table `data_exchange_mapping_templates`
--
ALTER TABLE `data_exchange_mapping_templates`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_exchange_template` (`user_id`,`name`);

--
-- Indexes for table `data_exchange_resolutions`
--
ALTER TABLE `data_exchange_resolutions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_exchange_resolution` (`run_id`,`source_key`),
  ADD KEY `fk_exchange_resolution_user` (`resolved_by`);

--
-- Indexes for table `data_exchange_runs`
--
ALTER TABLE `data_exchange_runs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_exchange_status` (`status`,`connector_code`),
  ADD KEY `school_year_id` (`school_year_id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `enrollments`
--
ALTER TABLE `enrollments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_enrollment` (`student_id`,`class_id`),
  ADD KEY `class_id` (`class_id`);

--
-- Indexes for table `families`
--
ALTER TABLE `families`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_family_annuaire_household` (`legacy_annuaire_household_key`);

--
-- Indexes for table `family_guardians`
--
ALTER TABLE `family_guardians`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_family_guardian` (`family_id`,`guardian_id`),
  ADD KEY `idx_family_guardian_guardian` (`guardian_id`);

--
-- Indexes for table `grades`
--
ALTER TABLE `grades`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_grade` (`assessment_id`,`student_id`),
  ADD KEY `student_id` (`student_id`),
  ADD KEY `updated_by` (`updated_by`);

--
-- Indexes for table `group_students`
--
ALTER TABLE `group_students`
  ADD PRIMARY KEY (`group_id`,`student_id`),
  ADD KEY `student_id` (`student_id`);

--
-- Indexes for table `guardians`
--
ALTER TABLE `guardians`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_guardian_annuaire_person` (`legacy_annuaire_person_id`),
  ADD UNIQUE KEY `uq_guardian_user` (`user_id`),
  ADD KEY `family_id` (`family_id`),
  ADD KEY `idx_guardian_name` (`last_name`,`first_name`),
  ADD KEY `idx_guardian_email` (`email`);

--
-- Indexes for table `official_contacts`
--
ALTER TABLE `official_contacts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_official_contact_org` (`organization_id`);

--
-- Indexes for table `official_dispatches`
--
ALTER TABLE `official_dispatches`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_official_dispatch_period` (`school_year_id`,`reporting_month`),
  ADD KEY `fk_official_dispatch_template` (`template_id`),
  ADD KEY `fk_official_dispatch_preparer` (`prepared_by`),
  ADD KEY `fk_official_dispatch_sender` (`sent_by`);

--
-- Indexes for table `official_dispatch_recipients`
--
ALTER TABLE `official_dispatch_recipients`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_dispatch_destination` (`dispatch_id`,`organization_id`),
  ADD KEY `fk_dispatch_recipient_org` (`organization_id`);

--
-- Indexes for table `official_document_templates`
--
ALTER TABLE `official_document_templates`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_official_template_year` (`school_year_id`),
  ADD KEY `fk_official_template_user` (`uploaded_by`);

--
-- Indexes for table `official_organizations`
--
ALTER TABLE `official_organizations`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_official_org_type` (`type`,`active`);

--
-- Indexes for table `periods`
--
ALTER TABLE `periods`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_period_year` (`school_year_id`);

--
-- Indexes for table `period_subperiods`
--
ALTER TABLE `period_subperiods`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_subperiod_period` (`period_id`);

--
-- Indexes for table `schema_migrations`
--
ALTER TABLE `schema_migrations`
  ADD PRIMARY KEY (`version`);

--
-- Indexes for table `school_years`
--
ALTER TABLE `school_years`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `name` (`name`);

--
-- Indexes for table `settings`
--
ALTER TABLE `settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `students`
--
ALTER TABLE `students`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `registration_number` (`registration_number`),
  ADD UNIQUE KEY `uq_student_annuaire_person` (`legacy_annuaire_person_id`),
  ADD KEY `fk_student_family` (`family_id`),
  ADD KEY `idx_student_identity` (`last_name`,`first_name`,`birth_date`);

--
-- Indexes for table `subjects`
--
ALTER TABLE `subjects`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `name` (`name`);

--
-- Indexes for table `subject_comments`
--
ALTER TABLE `subject_comments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_subject_comment` (`student_id`,`course_id`,`period_id`),
  ADD KEY `course_id` (`course_id`),
  ADD KEY `period_id` (`period_id`),
  ADD KEY `author_id` (`author_id`);

--
-- Indexes for table `tria_matieres`
--
ALTER TABLE `tria_matieres`
  ADD PRIMARY KEY (`code_mat`),
  ADD UNIQUE KEY `libelle` (`libelle`,`sous_matiere`);

--
-- Indexes for table `tria_personnel`
--
ALTER TABLE `tria_personnel`
  ADD PRIMARY KEY (`pers_id`),
  ADD UNIQUE KEY `nom` (`nom`,`prenom`,`type_pers`),
  ADD KEY `pers_id` (`pers_id`,`mdp`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_users_login_identifier` (`login_identifier`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `assessments`
--
ALTER TABLE `assessments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `association_positions`
--
ALTER TABLE `association_positions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `association_position_assignments`
--
ALTER TABLE `association_position_assignments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `association_roles`
--
ALTER TABLE `association_roles`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `association_role_assignments`
--
ALTER TABLE `association_role_assignments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `attendance`
--
ALTER TABLE `attendance`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `bulletin_snapshots`
--
ALTER TABLE `bulletin_snapshots`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `classes`
--
ALTER TABLE `classes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `class_groups`
--
ALTER TABLE `class_groups`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `councils`
--
ALTER TABLE `councils`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `courses`
--
ALTER TABLE `courses`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `data_exchange_identities`
--
ALTER TABLE `data_exchange_identities`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `data_exchange_mapping_templates`
--
ALTER TABLE `data_exchange_mapping_templates`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `data_exchange_resolutions`
--
ALTER TABLE `data_exchange_resolutions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `data_exchange_runs`
--
ALTER TABLE `data_exchange_runs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `enrollments`
--
ALTER TABLE `enrollments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `families`
--
ALTER TABLE `families`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `family_guardians`
--
ALTER TABLE `family_guardians`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `grades`
--
ALTER TABLE `grades`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `guardians`
--
ALTER TABLE `guardians`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `official_contacts`
--
ALTER TABLE `official_contacts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `official_dispatches`
--
ALTER TABLE `official_dispatches`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `official_dispatch_recipients`
--
ALTER TABLE `official_dispatch_recipients`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `official_document_templates`
--
ALTER TABLE `official_document_templates`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `official_organizations`
--
ALTER TABLE `official_organizations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `periods`
--
ALTER TABLE `periods`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `period_subperiods`
--
ALTER TABLE `period_subperiods`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `school_years`
--
ALTER TABLE `school_years`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `students`
--
ALTER TABLE `students`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `subjects`
--
ALTER TABLE `subjects`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `subject_comments`
--
ALTER TABLE `subject_comments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `tria_matieres`
--
ALTER TABLE `tria_matieres`
  MODIFY `code_mat` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `tria_personnel`
--
ALTER TABLE `tria_personnel`
  MODIFY `pers_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `assessments`
--
ALTER TABLE `assessments`
  ADD CONSTRAINT `assessments_ibfk_1` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `assessments_ibfk_2` FOREIGN KEY (`period_id`) REFERENCES `periods` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `assessments_ibfk_3` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`);

--
-- Constraints for table `association_positions`
--
ALTER TABLE `association_positions`
  ADD CONSTRAINT `association_positions_ibfk_1` FOREIGN KEY (`required_role_id`) REFERENCES `association_roles` (`id`);

--
-- Constraints for table `association_position_assignments`
--
ALTER TABLE `association_position_assignments`
  ADD CONSTRAINT `association_position_assignments_ibfk_1` FOREIGN KEY (`guardian_id`) REFERENCES `guardians` (`id`),
  ADD CONSTRAINT `association_position_assignments_ibfk_2` FOREIGN KEY (`association_position_id`) REFERENCES `association_positions` (`id`),
  ADD CONSTRAINT `association_position_assignments_ibfk_3` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `association_position_assignments_ibfk_4` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `association_role_assignments`
--
ALTER TABLE `association_role_assignments`
  ADD CONSTRAINT `association_role_assignments_ibfk_1` FOREIGN KEY (`guardian_id`) REFERENCES `guardians` (`id`),
  ADD CONSTRAINT `association_role_assignments_ibfk_2` FOREIGN KEY (`association_role_id`) REFERENCES `association_roles` (`id`),
  ADD CONSTRAINT `association_role_assignments_ibfk_3` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `association_role_assignments_ibfk_4` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `attendance`
--
ALTER TABLE `attendance`
  ADD CONSTRAINT `attendance_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `attendance_ibfk_2` FOREIGN KEY (`period_id`) REFERENCES `periods` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `attendance_ibfk_3` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`);

--
-- Constraints for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `bulletin_snapshots`
--
ALTER TABLE `bulletin_snapshots`
  ADD CONSTRAINT `bulletin_snapshots_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`),
  ADD CONSTRAINT `bulletin_snapshots_ibfk_2` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`),
  ADD CONSTRAINT `bulletin_snapshots_ibfk_3` FOREIGN KEY (`period_id`) REFERENCES `periods` (`id`),
  ADD CONSTRAINT `bulletin_snapshots_ibfk_4` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `classes`
--
ALTER TABLE `classes`
  ADD CONSTRAINT `classes_ibfk_1` FOREIGN KEY (`school_year_id`) REFERENCES `school_years` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `classes_ibfk_2` FOREIGN KEY (`principal_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `class_groups`
--
ALTER TABLE `class_groups`
  ADD CONSTRAINT `class_groups_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `class_principals`
--
ALTER TABLE `class_principals`
  ADD CONSTRAINT `class_principals_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `class_principals_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `councils`
--
ALTER TABLE `councils`
  ADD CONSTRAINT `councils_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `councils_ibfk_2` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `councils_ibfk_3` FOREIGN KEY (`period_id`) REFERENCES `periods` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `councils_ibfk_4` FOREIGN KEY (`validated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `courses`
--
ALTER TABLE `courses`
  ADD CONSTRAINT `courses_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `courses_ibfk_2` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_course_group` FOREIGN KEY (`class_group_id`) REFERENCES `class_groups` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `course_teachers`
--
ALTER TABLE `course_teachers`
  ADD CONSTRAINT `course_teachers_ibfk_1` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `course_teachers_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `data_exchange_mapping_templates`
--
ALTER TABLE `data_exchange_mapping_templates`
  ADD CONSTRAINT `fk_exchange_template_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `data_exchange_resolutions`
--
ALTER TABLE `data_exchange_resolutions`
  ADD CONSTRAINT `fk_exchange_resolution_run` FOREIGN KEY (`run_id`) REFERENCES `data_exchange_runs` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_exchange_resolution_user` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `data_exchange_runs`
--
ALTER TABLE `data_exchange_runs`
  ADD CONSTRAINT `data_exchange_runs_ibfk_1` FOREIGN KEY (`school_year_id`) REFERENCES `school_years` (`id`),
  ADD CONSTRAINT `data_exchange_runs_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `enrollments`
--
ALTER TABLE `enrollments`
  ADD CONSTRAINT `enrollments_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `enrollments_ibfk_2` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `family_guardians`
--
ALTER TABLE `family_guardians`
  ADD CONSTRAINT `fk_family_guardian_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_family_guardian_guardian` FOREIGN KEY (`guardian_id`) REFERENCES `guardians` (`id`);

--
-- Constraints for table `grades`
--
ALTER TABLE `grades`
  ADD CONSTRAINT `grades_ibfk_1` FOREIGN KEY (`assessment_id`) REFERENCES `assessments` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `grades_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `grades_ibfk_3` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);

--
-- Constraints for table `group_students`
--
ALTER TABLE `group_students`
  ADD CONSTRAINT `group_students_ibfk_1` FOREIGN KEY (`group_id`) REFERENCES `class_groups` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `group_students_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `guardians`
--
ALTER TABLE `guardians`
  ADD CONSTRAINT `fk_guardian_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `official_contacts`
--
ALTER TABLE `official_contacts`
  ADD CONSTRAINT `fk_official_contact_org` FOREIGN KEY (`organization_id`) REFERENCES `official_organizations` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `official_dispatches`
--
ALTER TABLE `official_dispatches`
  ADD CONSTRAINT `fk_official_dispatch_preparer` FOREIGN KEY (`prepared_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_official_dispatch_sender` FOREIGN KEY (`sent_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_official_dispatch_template` FOREIGN KEY (`template_id`) REFERENCES `official_document_templates` (`id`),
  ADD CONSTRAINT `fk_official_dispatch_year` FOREIGN KEY (`school_year_id`) REFERENCES `school_years` (`id`);

--
-- Constraints for table `official_dispatch_recipients`
--
ALTER TABLE `official_dispatch_recipients`
  ADD CONSTRAINT `fk_dispatch_recipient_dispatch` FOREIGN KEY (`dispatch_id`) REFERENCES `official_dispatches` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_dispatch_recipient_org` FOREIGN KEY (`organization_id`) REFERENCES `official_organizations` (`id`);

--
-- Constraints for table `official_document_templates`
--
ALTER TABLE `official_document_templates`
  ADD CONSTRAINT `fk_official_template_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_official_template_year` FOREIGN KEY (`school_year_id`) REFERENCES `school_years` (`id`);

--
-- Constraints for table `periods`
--
ALTER TABLE `periods`
  ADD CONSTRAINT `fk_period_year` FOREIGN KEY (`school_year_id`) REFERENCES `school_years` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `period_subperiods`
--
ALTER TABLE `period_subperiods`
  ADD CONSTRAINT `fk_subperiod_period` FOREIGN KEY (`period_id`) REFERENCES `periods` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `students`
--
ALTER TABLE `students`
  ADD CONSTRAINT `fk_student_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `subject_comments`
--
ALTER TABLE `subject_comments`
  ADD CONSTRAINT `subject_comments_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `subject_comments_ibfk_2` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `subject_comments_ibfk_3` FOREIGN KEY (`period_id`) REFERENCES `periods` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `subject_comments_ibfk_4` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
