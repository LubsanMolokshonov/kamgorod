-- До повышения цены в миграции 211 фиксируем базовую стоимость ранее поданных
-- неоплаченных заявок. Скидки считаются при оформлении, суммы заказов не меняются.
CREATE TABLE IF NOT EXISTS competition_registration_prices (
    registration_id INT UNSIGNED NOT NULL PRIMARY KEY,
    competition_id INT UNSIGNED NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (registration_id) REFERENCES registrations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO competition_registration_prices (registration_id, competition_id, price)
SELECT r.id, c.id, c.price
FROM registrations r
JOIN competitions c ON c.id = r.competition_id
LEFT JOIN competition_registration_prices p ON p.registration_id = r.id
WHERE r.status = 'pending'
  AND c.price = 149.00
  AND c.is_active = 1
  AND (c.redirect_to_slug IS NULL OR c.redirect_to_slug = '')
  AND p.registration_id IS NULL;
