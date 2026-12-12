-- ---------------------------------------------------------------------------
-- Accounts > Suppliers: money paid for the supplier bills.
-- Creates `supplier_bill_settlements`. Existing tables are not changed.
--
-- Run in phpMyAdmin -> database -> SQL tab. Safe to run more than once.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `supplier_bill_settlements` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `supplier_code` VARCHAR(50) NOT NULL,
  `bill_no` VARCHAR(50) NULL DEFAULT NULL,
  `bill_date` DATE NULL DEFAULT NULL,
  `amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `adjustment` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `paid_date` DATE NOT NULL,
  `note` VARCHAR(255) NULL DEFAULT NULL,
  `from_credit` TINYINT(1) NOT NULL DEFAULT 0,
  `closes_bill` TINYINT(1) NOT NULL DEFAULT 0,
  `batch` VARCHAR(36) NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `supplier_bill_settlements_supplier_code_index` (`supplier_code`),
  KEY `supplier_bill_settlements_bill_no_index` (`bill_no`),
  KEY `supplier_bill_settlements_batch_index` (`batch`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_14_000000_create_supplier_bill_settlements_table',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_14_000000_create_supplier_bill_settlements_table'
);
