-- Copyright (C) 2026 Sp3ctra — Module Roadmap
-- Index et clés de la table llx_roadmap

ALTER TABLE llx_roadmap ADD UNIQUE INDEX uk_roadmap_ref (ref, entity);
ALTER TABLE llx_roadmap ADD INDEX idx_roadmap_fk_product (fk_product);
ALTER TABLE llx_roadmap ADD INDEX idx_roadmap_status (status);
