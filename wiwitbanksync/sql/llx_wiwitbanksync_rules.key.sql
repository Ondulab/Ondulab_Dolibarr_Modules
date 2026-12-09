-- WiwitBankSync - Indexes for rules table

ALTER TABLE llx_wiwitbanksync_rules ADD INDEX idx_rules_entity (entity);
ALTER TABLE llx_wiwitbanksync_rules ADD INDEX idx_rules_active (active);
ALTER TABLE llx_wiwitbanksync_rules ADD INDEX idx_rules_priority (priority);
