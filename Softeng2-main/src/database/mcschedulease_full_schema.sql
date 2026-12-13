-- =====================================================================
-- McSchedulEase - complete database schema
-- =====================================================================
-- One file that creates every table the PHP system and the crew app use.
-- It replaces running crud.sql + admin_schedule_schema.sql +
-- McSchedule_AI_Updated_Database.sql one after another, and also adds the
-- tables that only existed on the original developer's computer
-- (crew_api_tokens, crew_availability, crew_notifications, scheduling_rules,
-- ai_schedule_runs, shift_templates).
--
-- Works on MySQL 8, MariaDB 10.4+ (XAMPP) and TiDB Cloud.
-- Safe to run more than once: it only creates what is missing.
-- Import it into an empty database (for XAMPP: create `crud` first).
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Manager / admin accounts
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `Name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `Contact` varchar(13) NOT NULL DEFAULT '',
  `Password` varchar(255) NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'admin',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admin_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- Crew members and their mobile-app login tokens
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `crew_members` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `contact` varchar(20) DEFAULT NULL,
  `position` varchar(50) NOT NULL DEFAULT 'Crew Member',
  `employment_type` varchar(30) NOT NULL DEFAULT 'Regular',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `work_status` varchar(30) NOT NULL DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crew_members_email` (`email`),
  KEY `idx_crew_members_status` (`is_active`, `work_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `crew_api_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crew_id` int(11) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crew_api_tokens_hash` (`token_hash`),
  KEY `idx_crew_api_tokens_crew` (`crew_id`),
  CONSTRAINT `fk_crew_api_tokens_crew`
    FOREIGN KEY (`crew_id`) REFERENCES `crew_members` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- Stations
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `stations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `station_code` varchar(30) NOT NULL,
  `station_name` varchar(100) NOT NULL,
  `department` enum('Kitchen','Service','Other') NOT NULL DEFAULT 'Other',
  `description` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stations_code` (`station_code`),
  UNIQUE KEY `uq_stations_name_department` (`station_name`, `department`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `stations` (`station_code`, `station_name`, `department`) VALUES
('PREPPING', 'Prepping', 'Kitchen'),
('LINEAR', 'Linear', 'Kitchen'),
('ASSEMBLER', 'Assembler', 'Kitchen'),
('EXPERT', 'Expert', 'Kitchen'),
('GRILL', 'Grill', 'Kitchen'),
('DT_OT', 'DT OT', 'Service'),
('DT_RUNNER', 'DT Runner', 'Service'),
('DT_PRESENTER', 'DT Presenter', 'Service'),
('FC_OT', 'FC OT', 'Service'),
('FT_RUNNER', 'FT Runner', 'Service'),
('MDC', 'MDC', 'Service'),
('MDR', 'MDR', 'Service'),
('LOBBY', 'Lobby', 'Service'),
('MAINTENANCE', 'Maintenance', 'Other');

CREATE TABLE IF NOT EXISTS `crew_stations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crew_id` int(11) NOT NULL,
  `station_id` int(11) NOT NULL,
  `is_trained` tinyint(1) NOT NULL DEFAULT 1,
  `trained_at` date DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crew_station` (`crew_id`, `station_id`),
  KEY `idx_crew_stations_station` (`station_id`),
  CONSTRAINT `fk_crew_stations_crew`
    FOREIGN KEY (`crew_id`) REFERENCES `crew_members` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_crew_stations_station`
    FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- Schedules
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `schedules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crew_id` int(11) NOT NULL,
  `station_id` int(11) DEFAULT NULL,
  `shift_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `break_minutes` smallint unsigned NOT NULL DEFAULT 20,
  `shift_type` varchar(30) NOT NULL DEFAULT 'Morning',
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `schedule_source` varchar(20) NOT NULL DEFAULT 'manual',
  `published_at` datetime DEFAULT NULL,
  `schedule_notes` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_schedules_crew_date` (`crew_id`, `shift_date`),
  KEY `idx_schedules_station_date` (`station_id`, `shift_date`),
  KEY `idx_schedules_status_date` (`status`, `shift_date`),
  CONSTRAINT `fk_schedules_crew`
    FOREIGN KEY (`crew_id`) REFERENCES `crew_members` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_schedules_station`
    FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `schedule_audit_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `actor_admin_id` int(11) DEFAULT NULL,
  `action` varchar(50) NOT NULL,
  `details` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Standard shift times used by AI scheduling (edit to match the store).
CREATE TABLE IF NOT EXISTS `shift_templates` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `shift_type` enum('GY','Morning','Mid','Closing') NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shift_templates` (`shift_type`, `start_time`, `end_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `shift_templates` (`shift_type`, `start_time`, `end_time`) VALUES
('GY', '22:00:00', '06:00:00'),
('Morning', '06:00:00', '14:00:00'),
('Mid', '11:00:00', '19:00:00'),
('Closing', '16:00:00', '00:00:00');

CREATE TABLE IF NOT EXISTS `scheduling_rules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `rule_name` varchar(100) NOT NULL,
  `rule_type` varchar(30) NOT NULL DEFAULT 'number',
  `rule_value` varchar(100) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_scheduling_rules_name` (`rule_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `scheduling_rules` (`rule_name`, `rule_type`, `rule_value`, `description`, `is_active`)
SELECT 'maximum_shift_hours', 'hours', '8', 'Maximum scheduled duty duration in hours.', 1
WHERE NOT EXISTS (SELECT 1 FROM `scheduling_rules` WHERE `rule_name` = 'maximum_shift_hours');

INSERT INTO `scheduling_rules` (`rule_name`, `rule_type`, `rule_value`, `description`, `is_active`)
SELECT 'maximum_weekly_hours', 'hours', '40', 'Maximum scheduled hours per crew member per week.', 1
WHERE NOT EXISTS (SELECT 1 FROM `scheduling_rules` WHERE `rule_name` = 'maximum_weekly_hours');

INSERT INTO `scheduling_rules` (`rule_name`, `rule_type`, `rule_value`, `description`, `is_active`)
SELECT 'minimum_rest_hours', 'hours', '10', 'Minimum rest between two shifts.', 1
WHERE NOT EXISTS (SELECT 1 FROM `scheduling_rules` WHERE `rule_name` = 'minimum_rest_hours');

INSERT INTO `scheduling_rules` (`rule_name`, `rule_type`, `rule_value`, `description`, `is_active`)
SELECT 'minimum_days_off_per_week', 'days', '1', 'Minimum one day off per week.', 1
WHERE NOT EXISTS (SELECT 1 FROM `scheduling_rules` WHERE `rule_name` = 'minimum_days_off_per_week');

INSERT INTO `scheduling_rules` (`rule_name`, `rule_type`, `rule_value`, `description`, `is_active`)
SELECT 'standard_break_minutes', 'minutes', '20', 'Usual break duration; confirm store policy.', 1
WHERE NOT EXISTS (SELECT 1 FROM `scheduling_rules` WHERE `rule_name` = 'standard_break_minutes');

CREATE TABLE IF NOT EXISTS `staffing_requirements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `day_group` enum('Monday-Thursday','Friday-Sunday','All Days') NOT NULL DEFAULT 'All Days',
  `shift_type` enum('GY','Morning','Mid','Closing','Any') NOT NULL DEFAULT 'Any',
  `department` enum('Kitchen','Service','Other','Total') NOT NULL,
  `required_min` smallint unsigned NOT NULL DEFAULT 0,
  `required_max` smallint unsigned DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_staffing_requirement` (`day_group`, `shift_type`, `department`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `staffing_requirements`
  (`day_group`, `shift_type`, `department`, `required_min`, `required_max`, `notes`)
VALUES
  ('Monday-Thursday', 'Any', 'Kitchen', 4, 4, 'Reported regular staffing requirement.'),
  ('Monday-Thursday', 'Any', 'Service', 7, 7, 'Reported service total includes one Lobby crew member.'),
  ('Monday-Thursday', 'Any', 'Total', 11, 11, 'Reported regular total.'),
  ('Friday-Sunday', 'Any', 'Kitchen', 5, 5, 'Reported regular staffing requirement.'),
  ('Friday-Sunday', 'Any', 'Service', 7, 8, 'Reported 6-7 Service plus one Lobby.'),
  ('Friday-Sunday', 'Any', 'Total', 12, 13, 'Reported regular total.');

CREATE TABLE IF NOT EXISTS `ai_schedule_runs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `week_start` date NOT NULL,
  `created_by` int(11) DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'draft',
  `assignments_created` int(11) NOT NULL DEFAULT 0,
  `summary` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ai_schedule_runs_week` (`week_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- Crew availability, requests and notifications
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `crew_availability` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crew_id` int(11) NOT NULL,
  `station_id` int(11) DEFAULT NULL,
  `available_date` date NOT NULL,
  `is_available` tinyint(1) NOT NULL DEFAULT 1,
  `preferred_shift` enum('GY','Morning','Mid','Closing','Any') NOT NULL DEFAULT 'Any',
  `available_start_time` time DEFAULT NULL,
  `available_end_time` time DEFAULT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crew_availability_day` (`crew_id`, `available_date`),
  KEY `idx_crew_availability_date` (`available_date`),
  CONSTRAINT `fk_crew_availability_crew`
    FOREIGN KEY (`crew_id`) REFERENCES `crew_members` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_crew_availability_station`
    FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `schedule_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crew_id` int(11) NOT NULL,
  `request_type` enum('Leave','Day Off','Schedule Change','Availability Change','Other') NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `requested_start_time` time DEFAULT NULL,
  `requested_end_time` time DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `manager_notes` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_schedule_requests_crew_dates` (`crew_id`, `start_date`, `end_date`),
  KEY `idx_schedule_requests_status` (`status`),
  CONSTRAINT `fk_schedule_requests_crew`
    FOREIGN KEY (`crew_id`) REFERENCES `crew_members` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `crew_notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crew_id` int(11) NOT NULL,
  `schedule_id` int(11) DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `notification_type` varchar(50) NOT NULL DEFAULT 'general',
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_crew_notifications_crew` (`crew_id`, `is_read`),
  CONSTRAINT `fk_crew_notifications_crew`
    FOREIGN KEY (`crew_id`) REFERENCES `crew_members` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- Inquiries (customers and crew)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `inquiry` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crew_id` int(11) DEFAULT NULL,
  `FNAME` varchar(50) NOT NULL DEFAULT '',
  `LNAME` varchar(50) NOT NULL DEFAULT '',
  `PNUM` varchar(20) NOT NULL DEFAULT '',
  `EMAIL` varchar(255) NOT NULL DEFAULT '',
  `INQUIRY` text NOT NULL,
  `Date` date NOT NULL DEFAULT (CURRENT_DATE()),
  `status` varchar(20) NOT NULL DEFAULT 'Pending',
  `admin_reply` text DEFAULT NULL,
  `responded_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_inquiry_crew` (`crew_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- Customer bookings (cleaning-services website)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `paystat` (
  `t_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `contact` varchar(50) NOT NULL,
  `pay_stat` varchar(20) NOT NULL,
  `amount_due` int(11) NOT NULL,
  PRIMARY KEY (`t_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `pending` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `services` varchar(100) NOT NULL,
  `cusname` varchar(100) NOT NULL,
  `cusemail` varchar(100) NOT NULL,
  `cusnum` varchar(13) NOT NULL,
  `cusdate` date NOT NULL,
  `cusadd` varchar(200) NOT NULL,
  `cuscity` varchar(100) NOT NULL,
  `cusprov` varchar(100) NOT NULL,
  `Inquiry` varchar(255) NOT NULL,
  `Date` date NOT NULL DEFAULT (CURRENT_DATE()),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `pending_scheduled` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `services` varchar(255) NOT NULL,
  `cusname` varchar(255) NOT NULL,
  `cusemail` varchar(255) NOT NULL,
  `cusnum` varchar(13) NOT NULL,
  `cusdate` date NOT NULL,
  `cusadd` varchar(255) NOT NULL,
  `cuscity` varchar(50) NOT NULL,
  `cusprov` varchar(50) NOT NULL,
  `Inquiry` varchar(255) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------
-- PHP login sessions (used when hosted on Vercel)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `php_sessions` (
  `id` varchar(128) NOT NULL,
  `data` mediumblob NOT NULL,
  `updated_at` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_php_sessions_updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
