<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respond(['error' => 'Method not allowed.'], 405);
}

function input(string $key, string $default = ''): string
{
    $value = $_GET[$key] ?? $default;
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 100) {
        respond(['error' => 'Invalid catalog filter.'], 400);
    }
    return trim($value);
}

$query = input('q');
$category = input('cat');
$page = filter_var(input('page', '1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
$price = match (input('price', 'all')) {
    'all' => '1 = 1',
    'low' => 'd.price < 2500',
    'mid' => 'd.price BETWEEN 2500 AND 4000',
    'high' => 'd.price > 4000',
    default => null,
};
$sort = match (input('sort', 'popular')) {
    'popular' => 'd.rating DESC',
    'price-asc' => 'd.price ASC',
    'price-desc' => 'd.price DESC',
    'time' => 'd.time ASC',
    default => null,
};
if ($page === false || $price === null || $sort === null) {
    respond(['error' => 'Invalid catalog filter.'], 400);
}

try {
    $db = database();
    $fold = static fn (string $value): string => mb_strtolower($value);
    if ($db instanceof Pdo\Sqlite) {
        $db->createFunction('fold', $fold, 1);
    } else {
        $db->sqliteCreateFunction('fold', $fold, 1);
    }
    // Показываем только категории, в которых сейчас есть блюда.
    $categories = $db->query('SELECT c.name FROM categories c WHERE EXISTS (SELECT 1 FROM dishes d WHERE d.category_id = c.id) ORDER BY c.id')->fetchAll(PDO::FETCH_COLUMN);
    // Условия цены и сортировки взяты из списков match выше. Поиск и категория передаются параметрами.
    $source = "FROM dishes d JOIN categories c ON c.id = d.category_id
        WHERE $price AND (:category = '' OR c.name = :category)
        AND instr(fold(d.name || ' ' || c.name || ' ' || d.description || ' ' || d.ingredients), :query) > 0";
    $params = ['category' => $category, 'query' => mb_strtolower($query)];
    // Сначала считаем все совпадения, затем LIMIT / OFFSET выбирают только текущую страницу.
    $count = $db->prepare("SELECT COUNT(*) $source");
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $pageSize = 8;
    $pages = max(1, (int) ceil($total / $pageSize));
    $page = min($page, $pages);

    $find = $db->prepare("SELECT d.id, d.name, c.name AS category, d.price, d.rating, d.time,
        d.image, d.description $source ORDER BY $sort, d.id LIMIT :limit OFFSET :offset");
    $find->bindValue(':category', $params['category']);
    $find->bindValue(':query', $params['query']);
    $find->bindValue(':limit', $pageSize, PDO::PARAM_INT);
    $find->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
    $find->execute();
    respond(['dishes' => $find->fetchAll(PDO::FETCH_ASSOC), 'categories' => $categories,
        'total' => $total, 'page' => $page, 'pages' => $pages]);
} catch (Throwable $error) {
    serverError($error);
}
