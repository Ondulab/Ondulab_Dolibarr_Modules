-- Copyright (C) 2026 Ondulab — Module BoxtalShip
-- Index de la table llx_boxtalship_order

ALTER TABLE llx_boxtalship_order ADD INDEX idx_boxtalship_order_expedition (fk_expedition, entity);
ALTER TABLE llx_boxtalship_order ADD UNIQUE INDEX uk_boxtalship_order_boxtal (boxtal_order_id, entity);
ALTER TABLE llx_boxtalship_order ADD INDEX idx_boxtalship_order_status (status, tracking_final);
