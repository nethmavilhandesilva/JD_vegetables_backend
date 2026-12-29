-- ---------------------------------------------------------------------------
-- Stock Balances page: a balance can be split between shops (e.g. 2 to one shop, 2 to another).
-- Creates `stock_balance_allocations` (one row per part: quantity, shop, bill received, supplier gave).
-- Anything typed before in stock_balances.shop_name / bill_received_name / supplier_gave is copied
-- in as one part (fill in its quantity on the page).
--
-- Run in phpMyAdmin -> database -> SQL tab. Safe to run more than once.
-- (The backend deploy also does this automatically through `php artisan migrate`.)
-- Needs stock_balances (database/sql/2026_12_06_stock_balances.sql) first.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `stock_balance_allocations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `period_from` DATE NOT NULL,
  `period_to` DATE NOT NULL,
  `supplier_code` VARCHAR(50) NOT NULL,
  `item_code` VARCHAR(50) NOT NULL,
  `quantity` DECIMAL(12,2) NULL DEFAULT NULL,
  `shop_name` VARCHAR(150) NULL DEFAULT NULL,
  `bill_received_name` VARCHAR(150) NULL DEFAULT NULL,
  `supplier_gave` VARCHAR(150) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sba_period_supplier_item` (`period_from`, `period_to`, `supplier_code`, `item_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Copy what was typed before (only if those columns exist and nothing was copied yet)
SET @sql := IF((SELECT COUNT(*) = 3 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_balances'
      AND COLUMN_NAME IN ('shop_name', 'bill_received_name', 'supplier_gave'))
  AND (SELECT COUNT(*) = 0 FROM `stock_balance_allocations`),
  'INSERT INTO `stock_balance_allocations` (period_from, period_to, supplier_code, item_code, quantity, shop_name, bill_received_name, supplier_gave, created_at, updated_at)
   SELECT period_from, period_to, supplier_code, item_code, NULL, shop_name, bill_received_name, supplier_gave, NOW(), NOW()
   FROM `stock_balances`
   WHERE shop_name IS NOT NULL OR bill_received_name IS NOT NULL OR supplier_gave IS NOT NULL',
  'SELECT ''nothing to copy''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_29_200000_create_stock_balance_allocations_table',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_29_200000_create_stock_balance_allocations_table'
);

-- Check
SELECT COUNT(*) AS parts FROM `stock_balance_allocations`;
