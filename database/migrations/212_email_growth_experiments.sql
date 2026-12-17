-- Одна группа на весь аккаунт. entity_id сохраняет объект первого входа.
CREATE TABLE IF NOT EXISTS email_growth_assignments (
    hypothesis TINYINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    variant ENUM('A','B') NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    assigned_at DATETIME NOT NULL COMMENT 'UTC',
    PRIMARY KEY (hypothesis, user_id),
    KEY idx_growth_cohort (hypothesis, assigned_at, variant),
    KEY idx_growth_user (user_id),
    CONSTRAINT fk_growth_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Только первый факт каждого действия по объекту. Для событий без объекта entity_id = 0.
CREATE TABLE IF NOT EXISTS email_growth_events (
    hypothesis TINYINT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    event_name VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    occurred_at DATETIME NOT NULL COMMENT 'UTC',
    PRIMARY KEY (hypothesis, user_id, event_name, entity_id),
    KEY idx_growth_event (hypothesis, event_name, occurred_at),
    CONSTRAINT fk_growth_assignment FOREIGN KEY (hypothesis, user_id)
        REFERENCES email_growth_assignments (hypothesis, user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
