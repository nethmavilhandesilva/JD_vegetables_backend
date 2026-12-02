-- ---------------------------------------------------------------------------
-- Accounts > Cheques: "Cash or Bank" (payment_option) and "Given To" (given_to)
-- are filled in later from the table, so they may be empty. Existing values are kept.
--
-- Run in phpMyAdmin -> database -> SQL tab, after 2026_11_30_customer_cheques.sql.
-- Safe to run more than once.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE `customer_cheques`
  MODIFY `payment_option` VARCHAR(10) NULL DEFAULT NULL COMMENT 'cash = get cash, bank = deposit in bank',
  MODIFY `given_to` VARCHAR(255) NULL DEFAULT NULL;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_02_000000_make_cheque_option_and_given_to_optional',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_02_000000_make_cheque_option_and_given_to_optional'
);
