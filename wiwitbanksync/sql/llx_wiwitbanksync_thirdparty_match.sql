CREATE TABLE llx_wiwitbanksync_thirdparty_match (
    rowid INTEGER AUTO_INCREMENT PRIMARY KEY,
    entity INTEGER DEFAULT 1 NOT NULL,
    fk_soc INTEGER NOT NULL,
    match_type VARCHAR(20) NOT NULL COMMENT 'iban, name, creditor_id',
    match_value VARCHAR(255) NOT NULL,
    active TINYINT DEFAULT 0 COMMENT '0=inactive, 1=used for matching',
    auto_reconcile TINYINT DEFAULT 0 COMMENT '0=suggest only, 1=auto-reconcile when amount matches',
    auto_learned TINYINT DEFAULT 0 COMMENT '1 if learned from reconciliation',
    date_creation DATETIME NOT NULL,
    tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat INTEGER,
    UNIQUE KEY uk_match (fk_soc, match_type, match_value, entity)
) ENGINE=InnoDB;
