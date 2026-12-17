-- Цены ранее поданных заявок для корзины и напоминаний. Заказы не меняются.
CREATE TABLE IF NOT EXISTS competition_registration_prices (
    registration_id INT UNSIGNED NOT NULL PRIMARY KEY,
    competition_id INT UNSIGNED NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (registration_id) REFERENCES registrations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
