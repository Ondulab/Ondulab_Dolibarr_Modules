-- WiwitBankSync - Indexes for staging table

ALTER TABLE llx_wiwitbanksync_transactions ADD INDEX idx_ponto_account (ponto_account_id);
ALTER TABLE llx_wiwitbanksync_transactions ADD INDEX idx_fk_account (fk_account);
ALTER TABLE llx_wiwitbanksync_transactions ADD INDEX idx_status (status);
ALTER TABLE llx_wiwitbanksync_transactions ADD INDEX idx_dateo (dateo);

-- Indexes for rule matching (v1.1)
ALTER TABLE llx_wiwitbanksync_transactions ADD INDEX idx_rule_applied (fk_rule_applied);
ALTER TABLE llx_wiwitbanksync_transactions ADD INDEX idx_internal_transfer (fk_internal_transfer);
