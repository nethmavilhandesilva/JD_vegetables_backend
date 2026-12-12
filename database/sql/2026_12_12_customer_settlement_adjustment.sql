-- ---------------------------------------------------------------------------
-- Accounts > Customers: bill balance changed by hand.
--  * adjustment : taken off the bill balance (negative = added); not money received
--
-- Run AFTER 2026_11_26_customer_bill_settlements_flags.sql (phpMyAdmin -> database -> SQL tab).
-- Safe to run more than once.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

SET @sql := IF((SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_bill_settlements' AND COLUMN_NAME = 'adjustment'),
  'ALTER TABLE `customer_bill_settlements` ADD COLUMN `adjustment` DECIMAL(14,2) NOT NULL DEFAULT 0',
  'SELECT ''adjustment already exists''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_12_000000_add_adjustment_to_customer_bill_settlements',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_12_000000_add_adjustment_to_customer_bill_settlements'
);
