-- Copyright (C) 2026 Sp3ctra — Module Roadmap
-- Index et clés de la table llx_roadmap_prd

ALTER TABLE llx_roadmap_prd ADD UNIQUE INDEX uk_roadmap_prd_fk (fk_roadmap, entity);
ALTER TABLE llx_roadmap_prd ADD INDEX idx_roadmap_prd_fk_roadmap (fk_roadmap);
