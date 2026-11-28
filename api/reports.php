<?php
declare(strict_types=1);

/** Each query drives one report on the admin dashboard. Read the JOINs from left to right. */
function reports(PDO $db): array
{
    $queries = [
        'Summary' => "SELECT (SELECT COUNT(*) FROM users) AS Customers,
            (SELECT COUNT(*) FROM dishes) AS Dishes, COUNT(*) AS Orders,
            COALESCE(SUM(CASE WHEN status = 'Delivered' THEN total END), 0) AS Revenue
            FROM orders",
        // LEFT JOIN оставляет даже те статусы, для которых ещё нет заказов.
        'Orders by status' => 'SELECT s.name AS Status, COUNT(o.id) AS Orders
            FROM statuses s LEFT JOIN orders o ON o.status = s.name GROUP BY s.name ORDER BY Orders DESC, Status',
        // WHERE исключает отменённые заказы до группировки. HAVING проверяет сумму после неё.
        'Most ordered dishes' => "SELECT COALESCE(d.name, i.name) AS Dish, SUM(i.qty) AS Sold
            FROM order_items i JOIN orders o ON o.id = i.order_id LEFT JOIN dishes d ON d.id = i.dishId
            WHERE o.status <> 'Cancelled' GROUP BY COALESCE(d.name, i.name)
            HAVING SUM(i.qty) >= 2 ORDER BY Sold DESC, Dish LIMIT 10",
        'Catalog by category' => 'SELECT c.name AS Category, COUNT(d.id) AS Dishes,
            ROUND(AVG(d.price)) AS AvgPrice, MAX(d.rating) AS MaxRating
            FROM categories c LEFT JOIN dishes d ON d.category_id = c.id
            GROUP BY c.id ORDER BY Dishes DESC, Category',
        'Delivered orders by day' => "SELECT substr(createdAt, 1, 10) AS Day, COUNT(*) AS Orders, SUM(total) AS Revenue
            FROM orders WHERE status = 'Delivered' AND date(substr(createdAt, 1, 10)) >= date('now', '-30 days')
            GROUP BY Day ORDER BY Day DESC",
        'Repeat customers' => "SELECT u.email AS Customer, COUNT(o.id) AS Orders, SUM(o.total) AS Total
            FROM users u JOIN orders o ON o.userId = u.id WHERE o.status <> 'Cancelled'
            GROUP BY u.id HAVING COUNT(o.id) > 1 ORDER BY Total DESC, Customer LIMIT 10",
        'Sold items by category' => "SELECT c.name AS Category, SUM(i.qty) AS Units, SUM(i.qty * i.price) AS Subtotal
            FROM categories c JOIN dishes d ON d.category_id = c.id JOIN order_items i ON i.dishId = d.id
            JOIN orders o ON o.id = i.order_id WHERE o.status = 'Delivered'
            GROUP BY c.id ORDER BY Subtotal DESC, Category",
        // NOT EXISTS возвращает промокоды, у которых пока нет ни одного связанного заказа.
        'Unused promo codes' => 'SELECT p.code AS Code, p.percentage AS DiscountPercent FROM promos p
            WHERE NOT EXISTS (SELECT 1 FROM orders o WHERE o.promoCode = p.code) ORDER BY Code',
    ];
    $result = [];
    foreach ($queries as $title => $query) {
        $result[$title] = sql($db, $query)->fetchAll();
    }
    return $result;
}
