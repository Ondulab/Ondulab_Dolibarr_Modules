-- Copyright (C) 2026 Sp3ctra — Module WebsiteNews
-- Index de la table llx_websitealbum

ALTER TABLE llx_websitealbum ADD UNIQUE INDEX uk_websitealbum_slug (slug, entity);
ALTER TABLE llx_websitealbum ADD INDEX idx_websitealbum_published (published, entity);
