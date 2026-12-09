-- Copyright (C) 2026 Sp3ctra — Module WebsiteNews
-- Actualités publiées sur le site ondulab.com (page actualites.html)

CREATE TABLE IF NOT EXISTS llx_websitenews (
    rowid            INTEGER      NOT NULL AUTO_INCREMENT,
    entity           INTEGER      NOT NULL DEFAULT 1,
    slug             VARCHAR(64)  NOT NULL,           -- identifiant URL/fichier, ex: marciac-2026
    published        TINYINT      NOT NULL DEFAULT 0, -- 0=brouillon 1=en ligne
    featured         TINYINT      NOT NULL DEFAULT 0, -- 1=à la une (une seule à la fois)
    news_status      VARCHAR(10)  NOT NULL DEFAULT 'upcoming', -- upcoming | ongoing | past
    category         VARCHAR(20)  NOT NULL DEFAULT 'event',    -- residency|exhibition|event|award|workshop|performance|other
    category_fr      VARCHAR(100) DEFAULT NULL,       -- libellé perso si category=other
    category_en      VARCHAR(100) DEFAULT NULL,
    badge_fr         VARCHAR(50)  DEFAULT NULL,       -- badge perso (sinon dérivé du statut), ex: Programmation
    badge_en         VARCHAR(50)  DEFAULT NULL,
    title_fr         VARCHAR(255) NOT NULL,
    title_en         VARCHAR(255) DEFAULT NULL,
    body_fr          TEXT,                            -- description de la tuile
    body_en          TEXT,
    date_event       DATE         DEFAULT NULL,       -- date de début (tri + attribut datetime)
    date_event_end   DATE         DEFAULT NULL,       -- date de fin (optionnelle)
    date_display_fr  VARCHAR(100) DEFAULT NULL,       -- affichage libre, ex: "Septembre 2025 – Juillet 2026"
    date_display_en  VARCHAR(100) DEFAULT NULL,
    image_path       VARCHAR(255) DEFAULT NULL,       -- relatif à la racine du site, ex: assets/images/news/uploads/x.jpg
    image_alt_fr     VARCHAR(255) DEFAULT NULL,
    image_alt_en     VARCHAR(255) DEFAULT NULL,
    link_url         VARCHAR(500) DEFAULT NULL,
    link_label_fr    VARCHAR(100) DEFAULT NULL,       -- défaut : "En savoir plus →"
    link_label_en    VARCHAR(100) DEFAULT NULL,
    position         INTEGER      NOT NULL DEFAULT 0, -- ordre manuel (croissant), 0 = en premier
    date_creation    DATETIME     NOT NULL,
    tms              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat    INTEGER      NOT NULL,
    fk_user_modif    INTEGER      DEFAULT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
