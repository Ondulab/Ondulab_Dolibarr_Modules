-- Copyright (C) 2026 Sp3ctra — Module WebsiteNews
-- Albums de la galerie du site ondulab.com (page galerie.html)

CREATE TABLE IF NOT EXISTS llx_websitealbum (
    rowid            INTEGER      NOT NULL AUTO_INCREMENT,
    entity           INTEGER      NOT NULL DEFAULT 1,
    slug             VARCHAR(64)  NOT NULL,           -- identifiant URL, ex: marciac-2026
    published        TINYINT      NOT NULL DEFAULT 0, -- 0=brouillon 1=en ligne
    listed           TINYINT      NOT NULL DEFAULT 1, -- 0=non répertorié (accès direct seulement)
    title_fr         VARCHAR(255) NOT NULL,
    title_en         VARCHAR(255) DEFAULT NULL,
    descr_fr         TEXT,                            -- description courte de l'album
    descr_en         TEXT,
    cover_path       VARCHAR(255) DEFAULT NULL,       -- couverture (sinon 1re image de l'album)
    position         INTEGER      NOT NULL DEFAULT 0, -- ordre manuel (croissant)
    date_creation    DATETIME     NOT NULL,
    tms              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat    INTEGER      NOT NULL,
    fk_user_modif    INTEGER      DEFAULT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
