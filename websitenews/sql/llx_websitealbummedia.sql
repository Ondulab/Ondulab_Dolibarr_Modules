-- Copyright (C) 2026 Sp3ctra — Module WebsiteNews
-- Médias (photos / vidéos) des albums de la galerie

CREATE TABLE IF NOT EXISTS llx_websitealbummedia (
    rowid            INTEGER      NOT NULL AUTO_INCREMENT,
    fk_album         INTEGER      NOT NULL,
    media_type       VARCHAR(10)  NOT NULL DEFAULT 'image', -- image | video
    image_path       VARCHAR(255) DEFAULT NULL,       -- type image : chemin relatif à la racine du site
    video_url        VARCHAR(500) DEFAULT NULL,       -- type video : URL YouTube ou Vimeo
    caption_fr       VARCHAR(255) DEFAULT NULL,       -- légende (facultative)
    caption_en       VARCHAR(255) DEFAULT NULL,
    position         INTEGER      NOT NULL DEFAULT 0, -- ordre dans l'album (croissant)
    date_creation    DATETIME     NOT NULL,
    fk_user_creat    INTEGER      NOT NULL,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
