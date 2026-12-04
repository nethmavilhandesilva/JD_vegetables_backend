-- ---------------------------------------------------------------------------
-- Today's Bag Cost window: the workers sharing a day's bag cost and their salaries.
-- Creates `kuliya_workers`. Existing tables are not changed.
--
-- Run in phpMyAdmin -> database -> SQL tab. Safe to run more than once.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `kuliya_workers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `work_date` DATE NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `salary` DECIMAL(12,2) NOT NULL DEFAULT 0,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `kuliya_workers_work_date_index` (`work_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_04_000000_create_kuliya_workers_table',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_04_000000_create_kuliya_workers_table'
);
