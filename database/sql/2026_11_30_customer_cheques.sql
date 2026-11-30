-- ---------------------------------------------------------------------------
-- Accounts > Cheques: cheques received from customers.
-- Creates `customer_cheques`. Existing tables are not changed.
--
-- Run in phpMyAdmin -> database -> SQL tab. Safe to run more than once.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `customer_cheques` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_code` VARCHAR(50) NOT NULL,
  `received_date` DATE NOT NULL,
  `cheque_date` DATE NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_option` VARCHAR(10) NOT NULL COMMENT 'cash = get cash, bank = deposit in bank',
  `given_to` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `customer_cheques_customer_code_index` (`customer_code`),
  KEY `customer_cheques_cheque_date_index` (`cheque_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_11_30_000100_create_customer_cheques_table',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_11_30_000100_create_customer_cheques_table'
);
