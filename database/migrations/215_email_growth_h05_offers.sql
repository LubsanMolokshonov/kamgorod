-- Одна зафиксированная программа на аккаунт. Получателя и текст работы не копируем.
CREATE TABLE IF NOT EXISTS email_growth_h05_offers (
    user_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    course_id INT UNSIGNED NOT NULL,
    match_key VARCHAR(64) CHARACTER SET ascii NOT NULL,
    shown_at DATETIME NULL COMMENT 'UTC',
    request_hash CHAR(64) CHARACTER SET ascii NULL COMMENT 'SHA256 запроса на одно письмо по конкретной программе и адресу',
    mail_status ENUM('pending','sending','sent','suppressed','failed') NOT NULL DEFAULT 'pending',
    attempted_at DATETIME NULL COMMENT 'UTC, резервирование перед отправкой',
    PRIMARY KEY (user_id),
    CONSTRAINT fk_h05_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
