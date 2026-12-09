-- Copyright (C) 2024-2026 Ondulab

ALTER TABLE llx_ocrainvoice_log ADD INDEX idx_ocrainvoice_log_date (date_import);
ALTER TABLE llx_ocrainvoice_log ADD INDEX idx_ocrainvoice_log_fk_user (fk_user);
ALTER TABLE llx_ocrainvoice_log ADD INDEX idx_ocrainvoice_log_fk_invoice (fk_invoice);
ALTER TABLE llx_ocrainvoice_log ADD INDEX idx_ocrainvoice_log_entity (entity);
