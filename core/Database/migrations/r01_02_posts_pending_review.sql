-- HiderBlog Database Migration: R01.02 Posts Status pending_review
-- Target Engine: MySQL / MariaDB (SQLite uses TEXT column with schema level checks)

ALTER TABLE `posts`
    MODIFY COLUMN `status` ENUM('draft', 'pending_review', 'published', 'scheduled', 'trash') NOT NULL DEFAULT 'draft';
