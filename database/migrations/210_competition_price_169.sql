-- Базовая цена индивидуального участия. Сохраняем отдельные тарифы и историю заказов.
UPDATE competitions
SET price = 169.00
WHERE price = 149.00
  AND is_active = 1
  AND (redirect_to_slug IS NULL OR redirect_to_slug = '');
