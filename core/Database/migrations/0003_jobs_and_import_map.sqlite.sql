-- Durable background job queue + WordPress import id map (SQLite).

CREATE TABLE IF NOT EXISTS jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type VARCHAR(64) NOT NULL,
    payload TEXT NOT NULL DEFAULT '{}',
    status VARCHAR(16) NOT NULL DEFAULT 'queued',
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 5,
    available_at DATETIME NOT NULL,
    locked_until DATETIME NULL,
    locked_by VARCHAR(64) NULL,
    idempotency_key VARCHAR(191) NULL UNIQUE,
    last_error TEXT NULL,
    progress TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    finished_at DATETIME NULL
);

CREATE INDEX IF NOT EXISTS jobs_idx_claim ON jobs (status, available_at, id);
CREATE INDEX IF NOT EXISTS jobs_idx_type_status ON jobs (type, status);

CREATE TABLE IF NOT EXISTS import_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source VARCHAR(190) NOT NULL,
    source_id INTEGER NOT NULL,
    local_id INTEGER NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE (source, source_id)
);
