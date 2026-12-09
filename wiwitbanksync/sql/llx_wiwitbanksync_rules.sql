-- WiwitBankSync - Automatic reconciliation rules table
-- Rules can be used to automatically process transactions based on conditions

CREATE TABLE IF NOT EXISTS llx_wiwitbanksync_rules (
    rowid               INTEGER AUTO_INCREMENT PRIMARY KEY,
    entity              INTEGER DEFAULT 1 NOT NULL,
    ref                 VARCHAR(128) NOT NULL,
    label               VARCHAR(255),
    description         TEXT,
    active              TINYINT DEFAULT 1,
    priority            INTEGER DEFAULT 100,

    -- Conditions (all non-null conditions must match)
    condition_iban      VARCHAR(255),                   -- IBAN pattern to match (% wildcards allowed)
    condition_name      VARCHAR(255),                   -- Counterpart name pattern (% wildcards allowed)
    condition_label     VARCHAR(255),                   -- Label/remittance pattern (% wildcards allowed)
    condition_amount_min DOUBLE(24,8),                  -- Minimum amount (NULL = no min)
    condition_amount_max DOUBLE(24,8),                  -- Maximum amount (NULL = no max)
    condition_direction VARCHAR(10),                    -- 'credit', 'debit' or NULL (both)

    -- Actions
    action_type         VARCHAR(50) NOT NULL,           -- 'various', 'customer_invoice', 'supplier_invoice', 'ignore', 'internal_transfer'
    action_accounting_code VARCHAR(32),                 -- Accounting code for various payments
    action_fk_soc       INTEGER,                        -- Default third party for invoice creation
    action_label        VARCHAR(255),                   -- Label to use for created objects
    action_vat_rate     DOUBLE(6,3) DEFAULT 0,          -- VAT rate for invoice creation
    action_auto_execute TINYINT DEFAULT 0,              -- 1 = auto-execute, 0 = suggest only

    -- Metadata
    date_creation       DATETIME NOT NULL,
    tms                 TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    fk_user_creat       INTEGER,
    fk_user_modif       INTEGER,

    -- Constraints
    UNIQUE KEY uk_rule_ref (ref, entity)
) ENGINE=InnoDB;
