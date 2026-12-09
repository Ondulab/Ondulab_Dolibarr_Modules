-- Copyright (C) 2026 Sp3ctra — Module Roadmap
-- Table des tâches (tasks) au sein d'un work item

CREATE TABLE IF NOT EXISTS llx_roadmap_task (
    rowid           INTEGER      NOT NULL AUTO_INCREMENT,
    fk_workitem     INTEGER      NOT NULL,            -- lien vers llx_roadmap_workitem
    label           VARCHAR(255) NOT NULL,
    task_type       VARCHAR(20)  NOT NULL DEFAULT 'task',    -- task|bug|spike|improvement
    progress        SMALLINT     NOT NULL DEFAULT 0,  -- 0-100
    status          VARCHAR(20)  NOT NULL DEFAULT 'todo',    -- todo|in_progress|done|blocked
    notes           TEXT,
    show_notes      TINYINT      NOT NULL DEFAULT 0,
    position        INTEGER      NOT NULL DEFAULT 0,  -- ordre au sein du work item
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat   INTEGER      NOT NULL,
    fk_user_modif   INTEGER      DEFAULT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE llx_roadmap_task ADD INDEX idx_roadmap_task_fk_workitem (fk_workitem);
ALTER TABLE llx_roadmap_task ADD INDEX idx_roadmap_task_status (status);
