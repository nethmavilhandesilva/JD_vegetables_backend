-- ---------------------------------------------------------------------------
-- Loan Management Board: settle a farmer loan on the same record (full or part).
-- Adds 1 column to income_expenses:
--   settled_amount  how much of the loan is settled so far (NULL = nothing yet).
--
-- Run in phpMyAdmin -> database -> SQL tab. Safe to run more than once.
-- (The backend deploy also adds it automatically through `php artisan migrate`.)
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

SET @sql := IF((SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'income_expenses' AND COLUMN_NAME = 'settled_amount'),
  'ALTER TABLE `income_expenses` ADD COLUMN `settled_amount` DECIMAL(15,2) NULL DEFAULT NULL COMMENT ''farmer loan: amount settled so far''',
  'SELECT ''income_expenses.settled_amount already exists''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Tell Laravel this change is done, so the deploy's migrate step skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_29_000000_add_settled_amount_to_income_expenses',
       COALESCE((SELECT MAX(m.`batch`) FROM `migrations` m), 0) + 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_29_000000_add_settled_amount_to_income_expenses'
);

-- Check
SHOW COLUMNS FROM `income_expenses` LIKE 'settled_amount';
