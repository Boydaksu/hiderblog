-- ST95 R01.07 (DATA-09): Add correlation_id column and index to audit_logs for cross-request traceability.
ALTER TABLE audit_logs ADD COLUMN correlation_id VARCHAR(64) NULL;
CREATE INDEX idx_audit_correlation ON audit_logs (correlation_id);
