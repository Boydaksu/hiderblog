-- ST95 R01.05 (SEC-09): Expand users.totp_secret to hold SecretVault AEAD ciphertext envelopes
ALTER TABLE users MODIFY COLUMN totp_secret VARCHAR(512) NULL;
