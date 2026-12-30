-- ---------------------------------------------------------------------------
-- Stock Balances page: "Bill Received" = date + amount, "Status" = Pending / Paid (per shop line).
-- Adds bill_received_date, bill_received_amount, status to `stock_balance_allocations`.
--
-- Run in phpMyAdmin -> database -> SQL tab. Safe to run more than once.
-- (The backend deploy also does this automatically through `php artisan migrate`.)
-- Needs database/sql/2026_12_29_stock_balance_allocations.sql first.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_balance_allocations' AND COLUMN_NAME = 'bill_received_date') = 0,
  'ALTER TABLE `stock_balance_allocations` ADD COLUMN `bill_received_date` DATE NULL DEFAULT NULL',
  'SELECT ''bill_received_date already there''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_balance_allocations' AND COLUMN_NAME = 'bill_received_amount') = 0,
  'ALTER TABLE `stock_balance_allocations` ADD COLUMN `bill_received_amount` DECIMAL(12,2) NULL DEFAULT NULL',
  'SELECT ''bill_received_amount already there''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_balance_allocations' AND COLUMN_NAME = 'status') = 0,
  'ALTER TABLE `stock_balance_allocations` ADD COLUMN `status` VARCHAR(20) NULL DEFAULT NULL',
  'SELECT ''status already there''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_30_000000_add_bill_received_and_status_to_stock_balance_allocations',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_30_000000_add_bill_received_and_status_to_stock_balance_allocations'
);

-- Check
SHOW COLUMNS FROM `stock_balance_allocations`;
