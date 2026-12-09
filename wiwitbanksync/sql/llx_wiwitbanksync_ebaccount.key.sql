ALTER TABLE llx_wiwitbanksync_ebaccount ADD UNIQUE INDEX uk_wiwitbanksync_ebaccount_iban (iban, entity);
