-- WiwitBankSync - Staging table for Ponto transactions
-- Transactions are stored here before reconciliation
-- Once reconciled, they are deleted and proper Dolibarr objects are created

CREATE TABLE IF NOT EXISTS llx_wiwitbanksync_transactions (
    rowid           INTEGER AUTO_INCREMENT PRIMARY KEY,
    entity          INTEGER DEFAULT 1 NOT NULL,

    -- Ponto data
    ponto_id        VARCHAR(255) NOT NULL,           -- Ponto transaction ID (unique)
    ponto_account_id VARCHAR(255) NOT NULL,          -- Ponto account ID

    -- Bank account link
    fk_account      INTEGER NOT NULL,                -- Dolibarr bank account ID

    -- Transaction data
    dateo           DATE NOT NULL,                   -- Operation date
    datev           DATE,                            -- Value date
    amount          DOUBLE(24,8) NOT NULL,           -- Amount (positive=credit, negative=debit)
    label           VARCHAR(255),                    -- Transaction label/description

    -- Counterpart info from Ponto
    counterpart_name VARCHAR(255),                   -- Counterpart name
    counterpart_iban VARCHAR(34),                    -- Counterpart IBAN

    -- Remittance info
    remittance_info  TEXT,                           -- Full remittance information
    remittance_type  VARCHAR(50),                    -- 'structured' or 'unstructured'

    -- Status
    status          VARCHAR(20) DEFAULT 'pending',   -- pending, reconciled, ignored

    -- Reconciliation info (filled when reconciled)
    reconcile_type  VARCHAR(20),                     -- customer, supplier, various, ignored
    fk_reconcile_id INTEGER,                         -- ID of created object (payment, payment_various, etc.)

    -- Timestamps
    date_import     DATETIME NOT NULL,               -- When imported from Ponto
    date_reconcile  DATETIME,                        -- When reconciled

    -- User tracking
    fk_user_import  INTEGER,                         -- User who triggered import
    fk_user_reconcile INTEGER,                       -- User who reconciled

    -- Rule matching (new in v1.1)
    fk_rule_applied INTEGER,                         -- ID of rule that was applied
    suggested_match_type VARCHAR(50),                -- Type of suggested match (customer_invoice, supplier_invoice)
    suggested_match_id INTEGER,                      -- ID of suggested object to match
    suggested_match_info VARCHAR(50),                -- Match method: ogm, ref, iban_amount, amount
    fk_internal_transfer INTEGER,                    -- Link to paired internal transfer transaction

    -- Unique constraint on Ponto transaction ID
    UNIQUE KEY uk_ponto_transaction (ponto_id, entity)
) ENGINE=InnoDB;
