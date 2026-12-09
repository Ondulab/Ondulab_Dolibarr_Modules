-- Copyright (C) 2026 Sp3ctra — Module Roadmap
-- Table principale des roadmaps (multi-produit, multi-instance)

CREATE TABLE IF NOT EXISTS llx_roadmap (
    rowid           INTEGER      NOT NULL AUTO_INCREMENT,
    ref             VARCHAR(30)  NOT NULL,          -- ex: RM-0001
    entity          INTEGER      NOT NULL DEFAULT 1,
    label           VARCHAR(255) NOT NULL,
    fk_product      INTEGER      DEFAULT NULL,       -- lien vers llx_product
    timeline_start  VARCHAR(7)   DEFAULT NULL,       -- YYYY-MM  ex: 2026-01
    timeline_end    VARCHAR(7)   DEFAULT NULL,       -- YYYY-MM  ex: 2027-01
    description     TEXT,
    note_public     TEXT,
    note_private    TEXT,
    status          SMALLINT     NOT NULL DEFAULT 1, -- 0=brouillon 1=actif 9=archivé
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat   INTEGER      NOT NULL,
    fk_user_modif   INTEGER      DEFAULT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
