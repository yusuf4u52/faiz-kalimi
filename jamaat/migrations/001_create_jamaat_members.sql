-- One row per ITS number (single source of truth for Shehrullah).
-- Identity, household, Sabeel number and base contacts come from JamaatOnline
-- (full HOF + FM roster); effective contact details on HOF rows are overlaid
-- from thalilist (read-only, up-to-date in FMB).
-- Local-only rows may be added with origin='local' (admin-created non-JamaatOnline
-- records); sync never updates or deactivates those rows.
CREATE TABLE IF NOT EXISTS `jamaat_members` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `its_no` VARCHAR(20) NOT NULL,
    `hof_its` VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'HOF ITS for this household; own ITS for HOF rows',
    `member_type` ENUM('HOF','FM') NOT NULL DEFAULT 'FM',
    `full_name` VARCHAR(255) NOT NULL DEFAULT '',
    `gender` VARCHAR(20) NULL,
    `date_of_birth` VARCHAR(30) NULL,
    `age` SMALLINT UNSIGNED NULL,
    `mohalla_name` VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'From JamaatOnline Sabeel dues report',
    `sabeel_no` VARCHAR(20) NOT NULL DEFAULT '',
    -- Effective contact: thalilist on matched HOF rows, member''s own JamaatOnline record otherwise
    `email` VARCHAR(190) NOT NULL DEFAULT '',
    `semail` VARCHAR(190) NOT NULL DEFAULT '' COMMENT 'Secondary email from thalilist.SEmail_ID',
    `mobile` VARCHAR(30) NOT NULL DEFAULT '',
    `whatsapp` VARCHAR(30) NOT NULL DEFAULT '',
    `address` VARCHAR(500) NOT NULL DEFAULT '',
    `wingflat` VARCHAR(120) NOT NULL DEFAULT '',
    `society` VARCHAR(120) NOT NULL DEFAULT '',
    -- ITS / Shehrullah-specific attributes not available from JamaatOnline
    `mohallah` VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'ITS classification: Kalimi / Other',
    `misaq` VARCHAR(20) NOT NULL DEFAULT '',
    `sector` VARCHAR(120) NOT NULL DEFAULT '',
    `subsector` VARCHAR(120) NOT NULL DEFAULT '',
    `shehrullah` ENUM('Y','N') NOT NULL DEFAULT 'N',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `origin` ENUM('jamaat','local') NOT NULL DEFAULT 'jamaat',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_jamaat_members_its_no` (`its_no`),
    KEY `idx_jamaat_members_hof_its` (`hof_its`),
    KEY `idx_jamaat_members_sabeel_no` (`sabeel_no`),
    KEY `idx_jamaat_members_member_type` (`member_type`),
    KEY `idx_jamaat_members_is_active` (`is_active`),
    KEY `idx_jamaat_members_origin` (`origin`),
    KEY `idx_jamaat_members_email` (`email`),
    KEY `idx_jamaat_members_semail` (`semail`),
    KEY `idx_jamaat_members_mobile` (`mobile`),
    KEY `idx_jamaat_members_whatsapp` (`whatsapp`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
