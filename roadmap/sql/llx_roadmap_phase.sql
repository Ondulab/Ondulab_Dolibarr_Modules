-- Copyright (C) 2026 Sp3ctra — Module Roadmap
-- Table des phases / streams d'une roadmap

CREATE TABLE IF NOT EXISTS llx_roadmap_phase (
    rowid           INTEGER      NOT NULL AUTO_INCREMENT,
    fk_roadmap      INTEGER      NOT NULL,           -- lien vers llx_roadmap
    label           VARCHAR(255) NOT NULL,
    description     TEXT,
    color           VARCHAR(7)   NOT NULL DEFAULT '#579DFF',
    position        INTEGER      NOT NULL DEFAULT 0,  -- ordre d'affichage
    date_start      VARCHAR(7)   DEFAULT NULL,        -- YYYY-MM
    date_end        VARCHAR(7)   DEFAULT NULL,        -- YYYY-MM
    open            TINYINT      NOT NULL DEFAULT 1,  -- 1=déplié, 0=replié
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat   INTEGER      NOT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE llx_roadmap_phase ADD INDEX idx_roadmap_phase_fk_roadmap (fk_roadmap);
