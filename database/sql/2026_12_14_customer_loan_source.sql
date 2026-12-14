-- ---------------------------------------------------------------------------
-- Old Customer Loans page: shows only the loans typed in on that page.
--  * source : 'page' (Old Customer Loans page), 'accounts' (Accounts > Customers),
--             NULL = saved before this change and not known
--
-- Run AFTER 2026_12_13_customer_loan_worker_name.sql (phpMyAdmin -> database -> SQL tab).
-- The deploy does the same by itself. Safe to run more than once.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

SET @is_new := (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_manual_loans' AND COLUMN_NAME = 'source');
SET @sql := IF(@is_new,
  'ALTER TABLE `customer_manual_loans` ADD COLUMN `source` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT ''source already exists''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Only the page saves money received together with the loan
UPDATE `customer_manual_loans` l
SET l.`source` = 'page'
WHERE @is_new AND l.`source` IS NULL AND EXISTS (
  SELECT 1 FROM `customer_bill_settlements` s
  WHERE s.`bill_key` = CONCAT('loan|', l.`id`) AND ABS(TIMESTAMPDIFF(SECOND, s.`created_at`, l.`created_at`)) <= 1);

-- Made before the page existed, or saved with a ref no / worker name (the page has no such boxes)
UPDATE `customer_manual_loans`
SET `source` = 'accounts'
WHERE @is_new AND `source` IS NULL AND (`created_at` < '2026-11-30 06:20:00'
  OR (`created_at` = `updated_at` AND (`ref_no` IS NOT NULL OR `worker_name` IS NOT NULL)));

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_100000_add_source_to_customer_manual_loans',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_14_100000_add_source_to_customer_manual_loans'
);
