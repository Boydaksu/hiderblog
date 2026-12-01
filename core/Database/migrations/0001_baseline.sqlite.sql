-- HiderBlog baseline schema (SQLite 3). Keep in sync with 0001_baseline.mysql.sql.
-- Changes after this point go into new numbered migrations, never into this file.

CREATE TABLE "users" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username VARCHAR(60) NOT NULL UNIQUE,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    role TEXT NOT NULL DEFAULT 'author',
    bio TEXT NULL,
    avatar_url VARCHAR(255) NULL,
    social_links JSON NULL,
    totp_secret VARCHAR(512) NULL,
    totp_enabled INTEGER NOT NULL DEFAULT 0,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE "series" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug VARCHAR(190) NOT NULL UNIQUE,
    title VARCHAR(255) NOT NULL,
    description TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE "posts" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    author_id INTEGER NOT NULL,
    series_id INTEGER NULL,
    series_order INTEGER DEFAULT 0,
    type TEXT NOT NULL DEFAULT 'post',
    status TEXT NOT NULL DEFAULT 'draft',
    lang VARCHAR(10) NOT NULL DEFAULT 'tr',
    translation_group_id INTEGER NULL,
    slug VARCHAR(190) NOT NULL,
    title VARCHAR(255) NOT NULL,
    excerpt TEXT NULL,
    content TEXT NOT NULL,
    content_format TEXT NOT NULL DEFAULT 'markdown',
    featured_image_id INTEGER NULL,
    seo_title VARCHAR(255) NULL,
    seo_description VARCHAR(320) NULL,
    canonical_url VARCHAR(255) NULL,
    schema_type TEXT NOT NULL DEFAULT 'Article',
    schema_data JSON NULL,
    tldr_summary TEXT NULL,
    is_locked INTEGER NOT NULL DEFAULT 0,
    lock_type TEXT NOT NULL DEFAULT 'none',
    published_at DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (lang, slug),
    CONSTRAINT fk_posts_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE INDEX "posts_idx_status_pub" ON "posts" (status, published_at);

CREATE INDEX "posts_idx_translation_group" ON "posts" (translation_group_id);

CREATE TABLE "post_revisions" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    post_id INTEGER NOT NULL,
    author_id INTEGER NOT NULL,
    title VARCHAR(255) NOT NULL,
    content TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_rev_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
);

CREATE INDEX "post_revisions_idx_post_rev" ON "post_revisions" (post_id, created_at);

CREATE TABLE "taxonomies" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL,
    lang VARCHAR(10) NOT NULL DEFAULT 'tr',
    slug VARCHAR(190) NOT NULL,
    name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    parent_id INTEGER NULL,
    UNIQUE (type, lang, slug)
);

CREATE TABLE "post_taxonomies" (
    post_id INTEGER NOT NULL,
    taxonomy_id INTEGER NOT NULL,
    PRIMARY KEY (post_id, taxonomy_id),
    CONSTRAINT fk_pt_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_pt_tax FOREIGN KEY (taxonomy_id) REFERENCES taxonomies(id) ON DELETE CASCADE
);

CREATE TABLE "media" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    filename VARCHAR(255) NOT NULL,
    path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size INTEGER NOT NULL,
    width INTEGER NULL,
    height INTEGER NULL,
    alt_text VARCHAR(255) NULL,
    storage_driver TEXT NOT NULL DEFAULT 'local',
    variants JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE "redirects" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_path VARCHAR(255) NOT NULL UNIQUE,
    target_url VARCHAR(255) NULL,
    status_code INTEGER NOT NULL DEFAULT 301,
    hits INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE "error_404_logs" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    path VARCHAR(255) NOT NULL UNIQUE,
    referrer VARCHAR(255) NULL,
    hits INTEGER NOT NULL DEFAULT 1,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE "comments" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    post_id INTEGER NOT NULL,
    parent_id INTEGER NULL,
    author_name VARCHAR(100) NOT NULL,
    author_email VARCHAR(190) NOT NULL,
    content TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    ip_hash VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_comments_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
);

CREATE INDEX "comments_idx_post_status" ON "comments" (post_id, status);

CREATE TABLE "analytics_daily" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    post_id INTEGER NULL,
    path VARCHAR(255) NOT NULL,
    stat_date DATE NOT NULL,
    views INTEGER NOT NULL DEFAULT 0,
    unique_visitors INTEGER NOT NULL DEFAULT 0,
    avg_read_seconds INTEGER NOT NULL DEFAULT 0,
    UNIQUE (path, stat_date)
);

CREATE TABLE "ad_slots" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name VARCHAR(100) NOT NULL,
    position TEXT NOT NULL,
    paragraph_index INTEGER NULL,
    device TEXT NOT NULL DEFAULT 'all',
    html_code TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE "affiliate_links" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug VARCHAR(120) NOT NULL UNIQUE,
    target_url VARCHAR(500) NOT NULL,
    clicks INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE "newsletter_subscribers" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email VARCHAR(190) NOT NULL UNIQUE,
    status TEXT NOT NULL DEFAULT 'pending',
    token VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE "mail_queue" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    to_email VARCHAR(190) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    scheduled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL
);

CREATE INDEX "mail_queue_idx_queue_status" ON "mail_queue" (status, scheduled_at);

CREATE TABLE "audit_logs" (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(50) NULL,
    entity_id INTEGER NULL,
    correlation_id VARCHAR(64) NULL,
    details JSON NULL,
    ip_address VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX "audit_logs_idx_audit_date" ON "audit_logs" (created_at);

CREATE INDEX "audit_logs_idx_audit_correlation" ON "audit_logs" (correlation_id);

CREATE TABLE "settings" (
    setting_key VARCHAR(120) PRIMARY KEY,
    setting_value TEXT NULL,
    autoload INTEGER NOT NULL DEFAULT 1
);

