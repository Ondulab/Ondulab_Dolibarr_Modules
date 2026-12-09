-- Copyright (C) 2026 Sp3ctra — Module Roadmap
-- Table PRD (Product Requirements Document) — 1 PRD par roadmap
-- Le contenu structuré (sections, fields, specs, personas, user stories,
-- checklists, hors-scope) est stocké en JSON pour rester souple et
-- compatible avec le format de l'intranet d'origine.

CREATE TABLE IF NOT EXISTS llx_roadmap_prd (
    rowid           INTEGER      NOT NULL AUTO_INCREMENT,
    fk_roadmap      INTEGER      NOT NULL,            -- relation 1↔1 avec llx_roadmap
    entity          INTEGER      NOT NULL DEFAULT 1,
    title           VARCHAR(255) DEFAULT NULL,        -- titre libre du PRD
    version         VARCHAR(20)  DEFAULT '2.0',
    last_updated    DATE         DEFAULT NULL,        -- dernière modif fonctionnelle
    content_json    LONGTEXT     NOT NULL,            -- JSON complet (sections, fields, etc.)
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat   INTEGER      NOT NULL,
    fk_user_modif   INTEGER      DEFAULT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
