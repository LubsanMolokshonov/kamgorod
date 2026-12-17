-- Строка 1 служит мьютексом для проверки лимитов и регистрации вызова.
-- Остальные строки содержат только отметку времени и непрозрачные HMAC.
CREATE TABLE IF NOT EXISTS fgos_ai_usage (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reserved_at BIGINT UNSIGNED NOT NULL,
    actor_hash BINARY(32) NOT NULL,
    network_hash BINARY(32) NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO fgos_ai_usage (id, reserved_at, actor_hash, network_hash)
VALUES (1, 0, '', '')
ON DUPLICATE KEY UPDATE reserved_at = 0;
