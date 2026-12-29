-- ---------------------------------------------------------------------------
-- Stock Balances page (bottom bar): where the remaining stock is sold.
-- Adds 3 columns to stock_balances (typed on the page):
--   shop_name, bill_received_name, supplier_gave
--
-- Run in phpMyAdmin -> database -> SQL tab. Safe to run more than once.
-- (The backend deploy also adds them automatically through `php artisan migrate`.)
-- Needs stock_balances (database/sql/2026_12_06_stock_balances.sql) first.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

SET @sql := IF((SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_balances' AND COLUMN_NAME = 'shop_name'),
  'ALTER TABLE `stock_balances` ADD COLUMN `shop_name` VARCHAR(150) NULL DEFAULT NULL',
  'SELECT ''stock_balances.shop_name already exists''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_balances' AND COLUMN_NAME = 'bill_received_name'),
  'ALTER TABLE `stock_balances` ADD COLUMN `bill_received_name` VARCHAR(150) NULL DEFAULT NULL',
  'SELECT ''stock_balances.bill_received_name already exists''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_balances' AND COLUMN_NAME = 'supplier_gave'),
  'ALTER TABLE `stock_balances` ADD COLUMN `supplier_gave` VARCHAR(150) NULL DEFAULT NULL',
  'SELECT ''stock_balances.supplier_gave already exists''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_29_100000_add_shop_columns_to_stock_balances',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_29_100000_add_shop_columns_to_stock_balances'
);

-- Check
SHOW COLUMNS FROM `stock_balances` WHERE Field IN ('shop_name', 'bill_received_name', 'supplier_gave');
