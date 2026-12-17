-- Фиксируем цены старых заявок и меняем тариф вместе. Утилита update_all_prices.php выполняет оба запроса в своей транзакции.
BEGIN;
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

-- Базовая цена индивидуального участия. Сохраняем отдельные тарифы и историю заказов.
UPDATE competitions
SET price = 169.00
WHERE price = 149.00
  AND is_active = 1
  AND (redirect_to_slug IS NULL OR redirect_to_slug = '');
COMMIT;
