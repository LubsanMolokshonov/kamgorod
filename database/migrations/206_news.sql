-- Самостоятельная очередь новостей. Временные отметки хранятся в UTC.
CREATE TABLE IF NOT EXISTS news_settings (
    id TINYINT UNSIGNED PRIMARY KEY,
    enabled TINYINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO news_settings (id,enabled) VALUES (1,0);

CREATE TABLE IF NOT EXISTS news_sources (
    source_name VARCHAR(180) PRIMARY KEY,
    state VARCHAR(16) NOT NULL,
    detail VARCHAR(512) NOT NULL DEFAULT '',
    checked_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS news_queue (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_name VARCHAR(180) NOT NULL,
    source_url VARCHAR(2048) NOT NULL,
    source_date DATETIME NOT NULL,
    source_title VARCHAR(1024) NOT NULL,
    source_text MEDIUMTEXT NOT NULL,
    source_links JSON NOT NULL,
    url_hash CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
    text_hash CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
    status ENUM('pending','processing','skipped','failed','published') NOT NULL DEFAULT 'pending',
    reason VARCHAR(512) NOT NULL DEFAULT '',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    lease CHAR(32) CHARACTER SET ascii DEFAULT NULL,
    next_attempt DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY news_next (status, next_attempt, source_date),
    KEY news_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS news_articles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    queue_id BIGINT UNSIGNED NOT NULL UNIQUE,
    event_hash CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
    slug VARCHAR(135) CHARACTER SET ascii NOT NULL UNIQUE,
    category VARCHAR(32) CHARACTER SET ascii NOT NULL,
    title VARCHAR(120) NOT NULL,
    `lead` TEXT NOT NULL,
    body TEXT NOT NULL,
    source_name VARCHAR(180) NOT NULL,
    source_url VARCHAR(2048) NOT NULL,
    document_url VARCHAR(2048) NOT NULL DEFAULT '',
    source_date DATETIME NOT NULL,
    published_at DATETIME NOT NULL,
    modified_at DATETIME NOT NULL,
    cover_url VARCHAR(190) NOT NULL,
    status ENUM('published','withdrawn') NOT NULL DEFAULT 'published',
    KEY news_latest (status, published_at, id),
    KEY news_by_topic (status, category, published_at, id),
    KEY news_daily (published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
