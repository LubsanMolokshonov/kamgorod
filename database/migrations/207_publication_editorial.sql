-- Изолированная очередь редакции. Время в UTC. Запуск серии закрыт до приёмки пилота.
CREATE TABLE IF NOT EXISTS publication_editorial_settings (
    id TINYINT UNSIGNED PRIMARY KEY,
    mode VARCHAR(12) NOT NULL DEFAULT 'pilot',
    approved_pilot_hash CHAR(64) CHARACTER SET ascii DEFAULT NULL,
    activated_at DATETIME DEFAULT NULL,
    archive_fixed_at DATETIME DEFAULT NULL,
    used_percent TINYINT UNSIGNED DEFAULT NULL,
    reset_at BIGINT UNSIGNED DEFAULT NULL,
    checked_at DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO publication_editorial_settings (id) VALUES (1);

-- Только ID старых загрузок за пределами 50 и статей генератора, опубликованных до запуска.
CREATE TABLE IF NOT EXISTS publication_editorial_excluded (
    publication_id INT UNSIGNED PRIMARY KEY,
    FOREIGN KEY (publication_id) REFERENCES publications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- На публикацию всегда не более одного задания, ручной повтор меняет поколение.
CREATE TABLE IF NOT EXISTS publication_editorial_jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    publication_id INT UNSIGNED NOT NULL UNIQUE,
    user_id INT UNSIGNED NOT NULL,
    generation INT UNSIGNED NOT NULL DEFAULT 1,
    status VARCHAR(24) NOT NULL DEFAULT 'queued',
    is_pilot TINYINT UNSIGNED NOT NULL DEFAULT 0,
    filtered_input TINYINT UNSIGNED NOT NULL DEFAULT 0,
    input_hash CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
    package_hash CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    lease CHAR(32) CHARACTER SET ascii DEFAULT NULL,
    next_attempt DATETIME NOT NULL,
    error VARCHAR(300) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL,
    KEY publication_editorial_next (status, next_attempt),
    KEY publication_editorial_author (user_id, status),
    KEY publication_editorial_recent (updated_at, id),
    FOREIGN KEY (publication_id) REFERENCES publications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Закрытый комплект включает обе картинки. До подтверждения на сайте файлов нет.
CREATE TABLE IF NOT EXISTS publication_editorial_revisions (
    job_id BIGINT UNSIGNED NOT NULL,
    generation INT UNSIGNED NOT NULL,
    input_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    package_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    original LONGTEXT NOT NULL,
    package MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    approved_at DATETIME DEFAULT NULL,
    backup_json LONGTEXT DEFAULT NULL,
    output_hash CHAR(64) CHARACTER SET ascii DEFAULT NULL,
    applied_at DATETIME DEFAULT NULL,
    rolled_back_at DATETIME DEFAULT NULL,
    PRIMARY KEY (job_id, generation),
    FOREIGN KEY (job_id) REFERENCES publication_editorial_jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Поколение 0 соответствует форме при загрузке. Остальные привязаны к версии из кабинета.
CREATE TABLE IF NOT EXISTS publication_editorial_consents (
    publication_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    terms_version VARCHAR(40) CHARACTER SET ascii NOT NULL,
    generation INT UNSIGNED NOT NULL,
    input_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    package_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    accepted_at DATETIME NOT NULL,
    PRIMARY KEY (publication_id, user_id, terms_version, generation),
    FOREIGN KEY (publication_id) REFERENCES publications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
