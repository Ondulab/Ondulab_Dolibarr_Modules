-- Copyright (C) 2026 Sp3ctra — Module Roadmap
-- Table des Work Items (groupement de tâches au sein d'une phase)

CREATE TABLE IF NOT EXISTS llx_roadmap_workitem (
    rowid           INTEGER      NOT NULL AUTO_INCREMENT,
    fk_phase        INTEGER      NOT NULL,            -- lien vers llx_roadmap_phase
    label           VARCHAR(255) NOT NULL,
    color           VARCHAR(7)   NOT NULL DEFAULT '#579DFF',
    position        INTEGER      NOT NULL DEFAULT 0,  -- ordre au sein de la phase
    open            TINYINT      NOT NULL DEFAULT 1,  -- 1=déplié, 0=replié
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat   INTEGER      NOT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE llx_roadmap_workitem ADD INDEX idx_roadmap_wi_fk_phase (fk_phase);
