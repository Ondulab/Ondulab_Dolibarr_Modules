-- WiwitBankSync - Comptes bancaires autorisés via Enable Banking
-- Un compte est identifié par son IBAN : l'identifiant Enable Banking (account_uid)
-- change à chaque renouvellement du consentement, l'IBAN reste.

CREATE TABLE IF NOT EXISTS llx_wiwitbanksync_ebaccount (
    rowid           INTEGER AUTO_INCREMENT PRIMARY KEY,
    entity          INTEGER DEFAULT 1 NOT NULL,
    iban            VARCHAR(34) NOT NULL,
    account_uid     VARCHAR(64) NOT NULL,            -- Identifiant Enable Banking (session courante)
    session_id      VARCHAR(64),
    name            VARCHAR(255),                    -- Titulaire / intitulé fourni par la banque
    aspsp           VARCHAR(128),                    -- Banque
    currency        VARCHAR(3) DEFAULT 'EUR',
    valid_until     DATETIME,                        -- Fin du consentement
    balance         DOUBLE(24,8),                    -- Dernier solde lu à la synchronisation
    balance_date    DATETIME,
    ponto_until     DATE,                            -- Dernière date couverte par Ponto (reprise sans doublon)
    date_creation   DATETIME NOT NULL
) ENGINE=InnoDB;
