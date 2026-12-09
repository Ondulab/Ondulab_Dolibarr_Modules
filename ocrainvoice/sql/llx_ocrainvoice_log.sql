-- Copyright (C) 2024-2026 Ondulab
--
-- Table de log des imports OCR AI Invoice

CREATE TABLE llx_ocrainvoice_log (
    rowid           integer AUTO_INCREMENT PRIMARY KEY,
    date_import     datetime NOT NULL,
    fk_user         integer NOT NULL,
    filename        varchar(255),
    supplier_name   varchar(255),
    invoice_ref     varchar(128),
    amount_total    double(24,8) DEFAULT 0,
    fk_supplier     integer DEFAULT NULL,
    fk_invoice      integer DEFAULT NULL,
    status          integer DEFAULT 0,
    message         varchar(255),
    entity          integer DEFAULT 1
) ENGINE=innodb;
