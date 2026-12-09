-- Copyright (C) 2026 Ondulab <contact@sp3ctra.io>
-- Table de log des transactions PayPal synchronisées

CREATE TABLE llx_paypalsync_log (
    rowid               integer AUTO_INCREMENT PRIMARY KEY,
    paypal_transaction_id varchar(30) NOT NULL,
    paypal_date         varchar(30),
    paypal_amount       double(24,8) DEFAULT 0,
    paypal_currency     varchar(3) DEFAULT 'EUR',
    paypal_fee          double(24,8) DEFAULT 0,
    paypal_status       varchar(20),
    paypal_type         varchar(100),
    paypal_payer_name   varchar(255),
    paypal_payer_email  varchar(255),
    paypal_description  varchar(500),
    fk_account          integer NOT NULL,
    fk_bank_line        integer,
    date_sync           datetime,
    fk_user             integer,
    entity              integer DEFAULT 1
) ENGINE=innodb;
