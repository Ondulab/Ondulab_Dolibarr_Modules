-- Copyright (C) 2026 Sp3ctra — Module WebsiteNews
-- Index de la table llx_websitealbummedia

ALTER TABLE llx_websitealbummedia ADD INDEX idx_websitealbummedia_album (fk_album, position);
