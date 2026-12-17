-- Сверка действующих цен. Для изменения только базового тарифа используется
-- database/migrations/210_competition_price_169.sql или php database/update_all_prices.php --apply.
SELECT price, COUNT(*) AS competition_count
FROM competitions
WHERE is_active = 1 AND (redirect_to_slug IS NULL OR redirect_to_slug = '')
GROUP BY price
ORDER BY price;
