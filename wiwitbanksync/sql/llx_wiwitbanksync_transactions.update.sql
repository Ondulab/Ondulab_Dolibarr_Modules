-- WiwitBankSync - Updates to transactions table for new features
-- Run this manually if upgrading from a previous version

-- Add columns for rule matching and suggestions (skip if already exist)
ALTER TABLE llx_wiwitbanksync_transactions
    ADD COLUMN IF NOT EXISTS fk_rule_applied INTEGER AFTER fk_user_reconcile,
    ADD COLUMN IF NOT EXISTS suggested_match_type VARCHAR(50) AFTER fk_rule_applied,
    ADD COLUMN IF NOT EXISTS suggested_match_id INTEGER AFTER suggested_match_type,
    ADD COLUMN IF NOT EXISTS suggested_match_info VARCHAR(50) AFTER suggested_match_id;

-- Add columns for internal transfer detection
ALTER TABLE llx_wiwitbanksync_transactions
    ADD COLUMN IF NOT EXISTS fk_internal_transfer INTEGER AFTER suggested_match_id;

-- Add index for rule tracking (use CREATE INDEX IF NOT EXISTS syntax not available in MySQL, use ALTER TABLE IGNORE)
ALTER TABLE llx_wiwitbanksync_transactions ADD INDEX IF NOT EXISTS idx_rule_applied (fk_rule_applied);
ALTER TABLE llx_wiwitbanksync_transactions ADD INDEX IF NOT EXISTS idx_internal_transfer (fk_internal_transfer);
