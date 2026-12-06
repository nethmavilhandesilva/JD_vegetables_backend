-- ---------------------------------------------------------------------------
-- Stock Management page: goods bought from a supplier per item for a date range
-- (typed by hand) and a note on what is done with the remaining balance.
-- Creates `stock_balances`. Existing tables are not changed.
--
-- Run in phpMyAdmin -> database -> SQL tab. Safe to run more than once.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `stock_balances` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `period_from` DATE NOT NULL,
  `period_to` DATE NOT NULL,
  `supplier_code` VARCHAR(50) NOT NULL,
  `item_code` VARCHAR(50) NOT NULL,
  `bought_weight` DECIMAL(12,2) NULL DEFAULT NULL,
  `bought_packs` DECIMAL(12,2) NULL DEFAULT NULL,
  `description` TEXT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `stock_balances_period_supplier_item_unique` (`period_from`, `period_to`, `supplier_code`, `item_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_06_000000_create_stock_balances_table',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_06_000000_create_stock_balances_table'
);
