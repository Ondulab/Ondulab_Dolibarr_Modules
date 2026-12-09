-- Copyright (C) 2026 Ondulab — Module BoxtalShip
-- Commandes de transport Boxtal liées aux expéditions Dolibarr

CREATE TABLE IF NOT EXISTS llx_boxtalship_order (
    rowid              INTEGER       NOT NULL AUTO_INCREMENT,
    entity             INTEGER       NOT NULL DEFAULT 1,
    fk_expedition      INTEGER       NOT NULL,            -- llx_expedition.rowid
    expedition_ref     VARCHAR(30)   DEFAULT NULL,
    boxtal_order_id    VARCHAR(64)   NOT NULL,            -- id de la commande de transport Boxtal
    shipment_id        VARCHAR(64)   DEFAULT NULL,
    offer_code         VARCHAR(64)   NOT NULL,            -- ex. POFR-ColissimoAccess
    carrier_code       VARCHAR(16)   DEFAULT NULL,        -- ex. POFR
    carrier_name       VARCHAR(64)   DEFAULT NULL,
    service_name       VARCHAR(128)  DEFAULT NULL,
    delivery_type      VARCHAR(32)   DEFAULT NULL,        -- HOME | PICKUP_POINT
    price_ht           DOUBLE(24,8)  DEFAULT NULL,        -- prix Boxtal HT (réponse de commande)
    price_ttc          DOUBLE(24,8)  DEFAULT NULL,        -- prix TTC annoncé par la cotation
    currency           VARCHAR(3)    DEFAULT 'EUR',
    status             VARCHAR(16)   NOT NULL DEFAULT 'PENDING', -- PENDING | REQUESTED | CONFIRMED | CANCELLED
    label_type         VARCHAR(16)   DEFAULT 'PDF_A4',
    label_file         VARCHAR(255)  DEFAULT NULL,        -- nom du fichier PDF dans documents/expedition/sending/<ref>/
    tracking_number    VARCHAR(64)   DEFAULT NULL,
    tracking_url       VARCHAR(500)  DEFAULT NULL,
    tracking_status    VARCHAR(40)   DEFAULT NULL,        -- ANNOUNCED | SHIPPED | IN_TRANSIT | ... | DELIVERED
    tracking_message   VARCHAR(255)  DEFAULT NULL,
    tracking_final     TINYINT       NOT NULL DEFAULT 0,
    tracking_date      DATETIME      DEFAULT NULL,
    pickup_point_code  VARCHAR(32)   DEFAULT NULL,
    pickup_point_label VARCHAR(255)  DEFAULT NULL,
    insured            TINYINT       NOT NULL DEFAULT 0,  -- assurance Boxtal (ad valorem) souscrite
    insurance_price_ht DOUBLE(24,8)  DEFAULT NULL,        -- prix HT de l'assurance (réponse de commande)
    customs_reason     VARCHAR(16)   DEFAULT NULL,        -- motif douanier (SALE, GIFT…) : envoi hors UE
    customs_articles   TEXT,                              -- JSON des articles déclarés en douane
    documents          TEXT,                              -- JSON [{type, file}] : étiquette, pro forma, CN23, bon de dépôt
    sandbox            TINYINT       NOT NULL DEFAULT 0,
    date_creation      DATETIME      NOT NULL,
    date_cancel        DATETIME      DEFAULT NULL,
    tms                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat      INTEGER       NOT NULL,
    note               TEXT,
    PRIMARY KEY (rowid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
