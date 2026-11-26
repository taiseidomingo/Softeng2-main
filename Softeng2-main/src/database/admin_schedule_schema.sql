-- Run this once against the existing `crud` database.
-- It creates the tables required by the manager crew and schedule pages.

USE `crud`;

CREATE TABLE IF NOT EXISTS `crew_members` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `contact` varchar(20) DEFAULT NULL,
  `position` varchar(50) NOT NULL DEFAULT 'Crew Member',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `work_status` varchar(30) NOT NULL DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crew_members_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `stations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `station_code` varchar(30) NOT NULL,
  `station_name` varchar(100) NOT NULL,
  `department` varchar(30) NOT NULL DEFAULT 'Other',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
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
  `published_at` datetime DEFAULT NULL,
  `schedule_notes` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_schedules_crew_date` (`crew_id`, `shift_date`),
  KEY `idx_schedules_station_date` (`station_id`, `shift_date`),
  CONSTRAINT `fk_schedules_crew`
    FOREIGN KEY (`crew_id`) REFERENCES `crew_members` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_schedules_station`
    FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `crew_stations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `crew_id` int(11) NOT NULL,
  `station_id` int(11) NOT NULL,
  `is_trained` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crew_station` (`crew_id`, `station_id`),
  CONSTRAINT `fk_crew_stations_crew`
    FOREIGN KEY (`crew_id`) REFERENCES `crew_members` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_crew_stations_station`
    FOREIGN KEY (`station_id`) REFERENCES `stations` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `schedule_audit_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `actor_admin_id` int(11) DEFAULT NULL,
  `action` varchar(50) NOT NULL,
  `details` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
