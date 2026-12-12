-- ---------------------------------------------------------------------------
-- Accounts > Customers: worker name of a loan typed in by hand.
--  * worker_name : typed in the + New loan row
--
-- Run AFTER 2026_11_27_customer_manual_loans.sql (phpMyAdmin -> database -> SQL tab).
-- Safe to run more than once.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

SET @sql := IF((SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_manual_loans' AND COLUMN_NAME = 'worker_name'),
  'ALTER TABLE `customer_manual_loans` ADD COLUMN `worker_name` VARCHAR(100) NULL DEFAULT NULL',
  'SELECT ''worker_name already exists''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_13_000000_add_worker_name_to_customer_manual_loans',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_13_000000_add_worker_name_to_customer_manual_loans'
);
