-- Copyright (C) 2026 Sp3ctra — Module Roadmap
-- Table du registre des risques (liés à une roadmap)

CREATE TABLE IF NOT EXISTS llx_roadmap_risk (
    rowid           INTEGER      NOT NULL AUTO_INCREMENT,
    fk_roadmap      INTEGER      NOT NULL,            -- lien vers llx_roadmap
    label           VARCHAR(255) NOT NULL,
    probability     VARCHAR(10)  NOT NULL DEFAULT 'medium',  -- low|medium|high
    impact          VARCHAR(10)  NOT NULL DEFAULT 'medium',  -- low|medium|high
    status          VARCHAR(10)  NOT NULL DEFAULT 'open',    -- open|closed
    mitigation      TEXT,
    position        INTEGER      NOT NULL DEFAULT 0,
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat   INTEGER      NOT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE llx_roadmap_risk ADD INDEX idx_roadmap_risk_fk_roadmap (fk_roadmap);
