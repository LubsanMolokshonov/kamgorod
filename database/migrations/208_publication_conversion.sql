-- Связь реальных сессий с посещениями. Старые визиты не восстанавливаем по IP.
CREATE TABLE IF NOT EXISTS article_generation_links (
    generation_id INT UNSIGNED NOT NULL PRIMARY KEY,
    visit_id INT UNSIGNED NOT NULL,
    INDEX (visit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ограниченный повторный контакт. Блокируем повтор при неопределённом ответе транспорта.
CREATE TABLE IF NOT EXISTS publication_resume_outbox (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    campaign VARCHAR(48) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    recipient_hash BINARY(32) NOT NULL,
    publication_id INT UNSIGNED NOT NULL,
    status ENUM('queued','sending','sent','skipped','review') NOT NULL DEFAULT 'queued',
    available_at DATETIME NOT NULL,
    message_id CHAR(32) NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_author (campaign, user_id),
    UNIQUE KEY uniq_address (campaign, recipient_hash),
    KEY next_batch (campaign, status, available_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
