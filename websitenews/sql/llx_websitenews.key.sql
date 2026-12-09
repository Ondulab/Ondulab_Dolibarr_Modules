-- Copyright (C) 2026 Sp3ctra — Module WebsiteNews
-- Index de la table llx_websitenews

ALTER TABLE llx_websitenews ADD UNIQUE INDEX uk_websitenews_slug (slug, entity);
ALTER TABLE llx_websitenews ADD INDEX idx_websitenews_published (published, entity);
