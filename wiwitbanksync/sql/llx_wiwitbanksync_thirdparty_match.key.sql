ALTER TABLE llx_wiwitbanksync_thirdparty_match ADD INDEX idx_match_type_value (match_type, match_value);
ALTER TABLE llx_wiwitbanksync_thirdparty_match ADD INDEX idx_fk_soc (fk_soc);
ALTER TABLE llx_wiwitbanksync_thirdparty_match ADD CONSTRAINT fk_match_soc FOREIGN KEY (fk_soc) REFERENCES llx_societe(rowid);
