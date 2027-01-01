-- Optional migration for existing databases where account.account_number is still numeric
-- (local.dev/database/schema.sql already defines account_number as VARCHAR(255)).
-- Preserves leading zeros (e.g. "0123") and allows multiple comma-separated card numbers (e.g. "0123, 4567").
ALTER TABLE account
    MODIFY COLUMN account_number VARCHAR(255) NOT NULL DEFAULT '';
