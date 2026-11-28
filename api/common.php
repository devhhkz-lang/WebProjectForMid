<?php
declare(strict_types=1);

/** Shared infrastructure. Both storefront and admin use the same database. */
date_default_timezone_set('Asia/Almaty');
ini_set('display_errors', '0');

const STATUSES = ['Pending', 'Preparing', 'Delivering', 'Delivered', 'Cancelled'];
const DELIVERY_FEE = 590;
const FREE_DELIVERY_FROM = 8000;

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $status = 400): never
{
    respond(['error' => $message], $status);
}

/** Place the database outside the web root so it cannot be downloaded. */
function database(): PDO
{
    $file = getenv('FOODLY_DB');
    if (!$file) {
        $folder = sys_get_temp_dir() . '/foodly-' . substr(hash('sha256', __DIR__), 0, 16);
        if (!is_dir($folder) && !@mkdir($folder, 0700) && !is_dir($folder)) {
            throw new RuntimeException('Cannot create the database directory');
        }
        $file = $folder . '/foodly.sqlite';
    }
    $dsn = 'sqlite:' . $file;
    $db = class_exists(Pdo\Sqlite::class) ? new Pdo\Sqlite($dsn) : new PDO($dsn);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA foreign_keys = ON');

    // user_version marks a complete migration. A write lock prevents two first requests from seeding twice.
    if (!(int) $db->query('PRAGMA user_version')->fetchColumn()) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            if (!(int) $db->query('PRAGMA user_version')->fetchColumn()) {
                $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
                seed($db);
                $db->exec('PRAGMA user_version = 1');
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    return $db;
}

/** Bind values separately from SQL. User input never becomes part of an SQL command. */
function sql(PDO $db, string $statement, array $params = []): PDOStatement
{
    $query = $db->prepare($statement);
    $query->execute($params);
    return $query;
}

function seed(PDO $db): void
{
    $db->exec("INSERT INTO roles VALUES (1, 'user'), (2, 'admin')");
    $db->exec("INSERT INTO promos VALUES ('WELCOME10', 10)");
    foreach (STATUSES as $status) {
        sql($db, 'INSERT INTO statuses VALUES (?)', [$status]);
    }
    // The public demo credentials are created only when explicitly enabled at first setup.
    $demo = getenv('FOODLY_DEMO') === '1';
    $adminPassword = $demo ? 'Admin123' : getenv('FOODLY_ADMIN_PASSWORD');
    if (!is_string($adminPassword) || strlen($adminPassword) < ($demo ? 8 : 12)) {
        throw new RuntimeException('Set FOODLY_ADMIN_PASSWORD (12+ characters) or enable local demo mode.');
    }
    sql($db, 'INSERT INTO users (id, role_id, firstName, lastName, email, password) VALUES (1, 2, ?, ?, ?, ?)',
        ['Admin', 'Foodly', 'admin@foodly.kz', password_hash($adminPassword, PASSWORD_DEFAULT)]);
    if ($demo) {
        sql($db, 'INSERT INTO users (id, role_id, firstName, lastName, email, phone, password) VALUES (2, 1, ?, ?, ?, ?, ?)',
            ['Demo', 'User', 'demo@foodly.kz', '+7 777 000 00 02', password_hash('Demo1234', PASSWORD_DEFAULT)]);
    }
    foreach (json_decode(file_get_contents(__DIR__ . '/catalog.json'), true, flags: JSON_THROW_ON_ERROR) as $dish) {
        sql($db, 'INSERT OR IGNORE INTO categories (name) VALUES (?)', [$dish['category']]);
        sql($db, 'INSERT INTO dishes VALUES (?, (SELECT id FROM categories WHERE name = ?), ?, ?, ?, ?, ?, ?, ?)', [
            $dish['id'], $dish['category'], $dish['name'], $dish['price'], $dish['rating'], $dish['time'],
            $dish['image'], $dish['description'], json_encode($dish['ingredients'], JSON_THROW_ON_ERROR),
        ]);
    }
    if ($demo) {
        // Preserve demo order history and ensure reports have realistic figures on first launch.
        $examples = [
            [10450, 4, 1, 'Delivered', '-6 days'], [10451, 1, 2, 'Preparing', 'now'],
            [10452, 4, 2, 'Delivered', '-2 days'], [10453, 7, 1, 'Cancelled', '-1 day'],
        ];
        foreach ($examples as [$id, $dishId, $qty, $status, $day]) {
            $dish = sql($db, 'SELECT * FROM dishes WHERE id = ?', [$dishId])->fetch();
            $subtotal = $dish['price'] * $qty;
            $fee = $subtotal >= FREE_DELIVERY_FROM ? 0 : DELIVERY_FEE;
            $date = new DateTimeImmutable($day);
            sql($db, 'INSERT INTO orders (id, userId, userName, status, subtotal, delivery, discount, total,
                address, phone, deliveryDate, deliveryTime, payment, createdAt)
                VALUES (?, 2, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)', [
                $id, 'Demo User', $status, $subtotal, $fee, $subtotal + $fee, 'Abay Ave 150, Almaty',
                '+7 777 000 00 02', $date->format('Y-m-d'), 'ASAP', 'cash', $date->format(DATE_ATOM),
            ]);
            sql($db, 'INSERT INTO order_items VALUES (?, 1, ?, ?, ?, ?, ?)',
                [$id, $dishId, $dish['name'], $dish['price'], $qty, $dish['image']]);
        }
        sql($db, 'INSERT INTO messages (user_id, name, email, message) VALUES (2, ?, ?, ?)',
            ['Demo User', 'demo@foodly.kz', 'Could you add more vegetarian dishes?']);
    }
}

function serverError(Throwable $error): never
{
    error_log('Foodly: ' . $error->getMessage());
    fail('Foodly is temporarily unavailable.', 500);
}
