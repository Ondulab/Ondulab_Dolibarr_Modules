-- Copyright (C) 2026 Ondulab <contact@sp3ctra.io>
-- Index pour la table paypalsync_log

ALTER TABLE llx_paypalsync_log ADD UNIQUE INDEX uk_paypalsync_txid (paypal_transaction_id);
ALTER TABLE llx_paypalsync_log ADD INDEX idx_paypalsync_date (paypal_date);
ALTER TABLE llx_paypalsync_log ADD INDEX idx_paypalsync_account (fk_account);
ALTER TABLE llx_paypalsync_log ADD INDEX idx_paypalsync_entity (entity);
