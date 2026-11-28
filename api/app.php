<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
require __DIR__ . '/reports.php';

// Session data lives on the server. The browser receives an HttpOnly session cookie.
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'httponly' => true, 'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

function field(array $data, string $key, int $min = 0, int $max = 100): string
{
    $value = $data[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        fail("Invalid $key.", 422);
    }
    $value = trim($value);
    if (mb_strlen($value) < $min || mb_strlen($value) > $max) {
        fail("Invalid $key.", 422);
    }
    return $value;
}

function number(array $data, string $key, int $min, int $max): int
{
    $value = filter_var($data[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($value === false) {
        fail("Invalid $key.", 422);
    }
    return $value;
}

function email(array $data): string
{
    $value = mb_strtolower(field($data, 'email', 3, 254));
    if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
        fail('Enter a valid email address.', 422);
    }
    return $value;
}

function password(array $data, bool $new = false): string
{
    $value = $data['password'] ?? '';
    if (!is_string($value) || str_contains($value, "\0") || strlen($value) < ($new ? 8 : 1) || strlen($value) > 72 ||
        ($new && (!preg_match('/[A-Za-z]/', $value) || !preg_match('/[0-9]/', $value)))) {
        fail($new ? 'Use at least eight characters, including a letter and a number.' : 'Invalid email or password.', 422);
    }
    return $value;
}

function imageField(array $data, string $key, string $fallback = ''): string
{
    $value = field($data, $key, 0, 500000) ?: $fallback;
    $allowed = $value === '' || preg_match('~^images/dishes/[a-z0-9-]+\.(jpeg|svg)$~D', $value) ||
        preg_match('~^data:image/jpeg;base64,[a-zA-Z0-9+/]+=*$~D', $value);
    if (!$allowed) {
        fail('Invalid image.', 422);
    }
    return $value;
}

function profileFields(array $data, string $photo = ''): array
{
    $dob = field($data, 'dob', 0, 10);
    if ($dob !== '' && (!validDate($dob) || $dob > date('Y-m-d'))) {
        fail('Invalid date of birth.', 422);
    }
    return [field($data, 'firstName', 2, 60), field($data, 'lastName', 2, 60),
        phone($data, false), $dob, imageField($data, 'photo', $photo)];
}

function validDate(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date;
}

function phone(array $data, bool $required = true): string
{
    $phone = field($data, 'phone', $required ? 7 : 0, 30);
    if ($phone !== '' && (!preg_match('/^[+0-9 ()-]+$/D', $phone) || strlen(preg_replace('/\D/', '', $phone)) < 7)) {
        fail('Enter a valid phone number.', 422);
    }
    return $phone;
}

const PUBLIC_USER = 'SELECT u.id, u.firstName, u.lastName, u.email, u.phone, u.dob, u.photo, u.createdAt,
    r.name AS role FROM users u JOIN roles r ON r.id = u.role_id';
const PUBLIC_DISH = 'SELECT d.id, d.name, c.name AS category, d.price, d.rating, d.time, d.image, d.description, d.ingredients
    FROM dishes d JOIN categories c ON c.id = d.category_id';

function currentUser(PDO $db): ?array
{
    if (!isset($_SESSION['user'])) {
        return null;
    }
    return sql($db, PUBLIC_USER . ' WHERE u.id = ?', [$_SESSION['user']])->fetch() ?: null;
}

function mustLogin(?array $user): array
{
    return $user ?? fail('Please sign in first.', 401);
}

function mustBeAdmin(?array $user): void
{
    if (mustLogin($user)['role'] !== 'admin') {
        fail('Administrator access is required.', 403);
    }
}

function signIn(int $id): void
{
    // Generate a new session identifier whenever authentication changes.
    session_regenerate_id(true);
    $_SESSION['user'] = $id;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function cart(): array
{
    return $_SESSION['cart'] ?? [];
}

/** Build the browser's read model. Customer sessions receive only their own orders. */
function state(PDO $db, string $page): array
{
    $user = currentUser($db);
    // Сам параметр page не даёт права администратора. Роль берётся из текущей сессии и базы.
    $admin = $page === 'admin' && ($user['role'] ?? '') === 'admin';
    $dishes = sql($db, PUBLIC_DISH . ' ORDER BY d.id')->fetchAll();
    foreach ($dishes as &$dish) {
        $dish['ingredients'] = json_decode($dish['ingredients'], true, flags: JSON_THROW_ON_ERROR);
    }
    unset($dish);

    $orders = $admin ? sql($db, 'SELECT * FROM orders ORDER BY id DESC')->fetchAll() :
        ($user ? sql($db, 'SELECT * FROM orders WHERE userId = ? ORDER BY id DESC', [$user['id']])->fetchAll() : []);
    $items = $admin
        ? sql($db, 'SELECT * FROM order_items ORDER BY position')->fetchAll()
        : ($user ? sql($db, 'SELECT i.* FROM order_items i JOIN orders o ON o.id = i.order_id
            WHERE o.userId = ? ORDER BY i.position', [$user['id']])->fetchAll() : []);
    $byOrder = [];
    foreach ($items as $line) {
        $byOrder[$line['order_id']][] = $line;
    }
    foreach ($orders as &$order) {
        $order['items'] = $byOrder[$order['id']] ?? [];
    }
    unset($order);

    $cartItems = [];
    foreach (cart() as $id => $qty) {
        $cartItems[] = ['dishId' => $id, 'qty' => $qty];
    }
    return ['csrf' => $_SESSION['csrf'], 'user' => $user, 'dishes' => $dishes, 'orders' => $orders,
        'cart' => $cartItems, 'promo' => $_SESSION['promo'] ?? '', 'demo' => getenv('FOODLY_DEMO') === '1',
        'statuses' => STATUSES, 'deliveryFee' => DELIVERY_FEE, 'freeDeliveryFrom' => FREE_DELIVERY_FROM,
        'promos' => sql($db, 'SELECT code, percentage FROM promos')->fetchAll(PDO::FETCH_KEY_PAIR),
        'users' => $admin ? sql($db, PUBLIC_USER . ' ORDER BY u.id')->fetchAll() : ($user ? [$user] : []),
        'reports' => $admin ? reports($db) : [],
    ];
}

function saveDish(PDO $db, array $data): int
{
    $id = isset($data['id']) ? number($data, 'id', 1, PHP_INT_MAX) : null;
    $old = $id ? sql($db, 'SELECT image FROM dishes WHERE id = ?', [$id])->fetch() : null;
    if ($id && !$old) {
        fail('Dish not found.', 404);
    }
    $rating = filter_var($data['rating'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($rating === false || $rating < 0 || $rating > 5) {
        fail('Rating must be between zero and five.', 422);
    }
    $ingredients = $data['ingredients'] ?? [];
    if (!is_array($ingredients) || count($ingredients) < 1 || count($ingredients) > 30) {
        fail('Enter between one and thirty ingredients.', 422);
    }
    $ingredients = array_map(static fn ($value) => field(['ingredient' => $value], 'ingredient', 1, 80), $ingredients);
    $category = field($data, 'category', 3, 60);
    $values = [field($data, 'name', 2, 60), number($data, 'price', 1, 1000000), $rating,
        number($data, 'time', 1, 180), imageField($data, 'image', $old['image'] ?? 'images/dishes/default.svg'),
        field($data, 'description', 10, 1000), json_encode($ingredients, JSON_THROW_ON_ERROR)];
    $db->beginTransaction();
    sql($db, 'INSERT OR IGNORE INTO categories (name) VALUES (?)', [$category]);
    $categoryId = sql($db, 'SELECT id FROM categories WHERE name = ?', [$category])->fetchColumn();
    if ($id) {
        sql($db, 'UPDATE dishes SET category_id=?, name=?, price=?, rating=?, time=?, image=?, description=?, ingredients=? WHERE id=?',
            [$categoryId, ...$values, $id]);
    } else {
        sql($db, 'INSERT INTO dishes (category_id,name,price,rating,time,image,description,ingredients) VALUES (?,?,?,?,?,?,?,?)',
            [$categoryId, ...$values]);
        $id = (int) $db->lastInsertId();
    }
    $db->commit();
    return $id;
}

function createOrder(PDO $db, array $user, array $data): int
{
    $date = field($data, 'deliveryDate', 10, 10);
    $time = field($data, 'deliveryTime', 4, 5);
    $today = date('Y-m-d');
    if (!validDate($date) || $date < $today ||
        ($time === 'ASAP' ? $date !== $today :
            (!preg_match('/^(?:(?:1[0-9]|2[01]):(?:00|30)|22:00)$/D', $time) ||
             new DateTimeImmutable("$date $time") < new DateTimeImmutable('+20 minutes')))) {
        fail('Choose an available delivery slot.', 422);
    }
    $payment = field($data, 'payment', 4, 10);
    if (!in_array($payment, ['cash', 'card'], true)) {
        fail('Choose a payment option.', 422);
    }
    $customer = field($data, 'name', 2, 120);
    $address = field($data, 'address', 8, 300);
    $phone = phone($data);
    $comment = field($data, 'comment', 0, 300);

    // The server looks up the cart and current prices. It ignores browser-supplied totals.
    // The order and all its items are written atomically in one transaction.
    $db->beginTransaction();
    $lines = [];
    $subtotal = 0;
    foreach (cart() as $id => $qty) {
        $dish = sql($db, 'SELECT id, name, price, image FROM dishes WHERE id = ?', [$id])->fetch();
        if ($dish) {
            $subtotal += $dish['price'] * $qty;
            $lines[] = [$dish['id'], $dish['name'], $dish['price'], $qty, $dish['image']];
        }
    }
    if (!$lines) {
        $db->rollBack();
        fail('Your cart has no available dishes.', 422);
    }
    $code = $_SESSION['promo'] ?? '';
    $percentage = sql($db, 'SELECT percentage FROM promos WHERE code = ?', [$code])->fetchColumn();
    $discount = (int) round($subtotal * (int) $percentage / 100);
    $delivery = $subtotal >= FREE_DELIVERY_FROM ? 0 : DELIVERY_FEE;
    sql($db, 'INSERT INTO orders (userId,userName,promoCode,status,subtotal,delivery,discount,total,address,phone,
        deliveryDate,deliveryTime,payment,comment,createdAt) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$user['id'], $customer, $percentage ? $code : null, 'Pending', $subtotal, $delivery, $discount,
            $subtotal + $delivery - $discount, $address, $phone, $date, $time, $payment, $comment, date(DATE_ATOM)]);
    $id = (int) $db->lastInsertId();
    foreach ($lines as $position => $line) {
        sql($db, 'INSERT INTO order_items VALUES (?,?,?,?,?,?,?)', [$id, $position + 1, ...$line]);
    }
    // Чистим корзину после COMMIT, чтобы при сбое покупатель не потерял выбранные блюда.
    $db->commit();
    unset($_SESSION['cart'], $_SESSION['promo']);
    return $id;
}

/** An explicit action list makes it easy to find each route during the defense. */
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $page = ($_GET['page'] ?? null) === 'admin' ? 'admin' : '';
    if ($method === 'GET') {
        respond(state(database(), $page));
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        fail('Method not allowed.', 405);
    }
    // Токен связывает запрос на изменение с браузерной сессией.
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        fail('Session expired. Reload the page and try again.', 403);
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 550000) {
        fail('Request is too large.', 413);
    }
    try {
        $data = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fail('Invalid JSON.');
    }
    if (!is_array($data)) {
        fail('Invalid request.');
    }
    $db = database();
    $user = currentUser($db);
    $result = [];

    switch ($data['action'] ?? '') {
        case 'register':
            // Роль 1 задаёт сервер. Поля role и userId из запроса игнорируются.
            $email = email($data);
            $hash = password_hash(password($data, true), PASSWORD_DEFAULT);
            $profile = profileFields($data);
            $query = sql($db, 'INSERT INTO users (role_id,firstName,lastName,phone,dob,photo,email,password,createdAt)
                VALUES (1,?,?,?,?,?,?,?,?) ON CONFLICT(email) DO NOTHING', [...$profile, $email, $hash, date(DATE_ATOM)]);
            if (!$query->rowCount()) {
                fail('An account with that email already exists.', 409);
            }
            signIn((int) $db->lastInsertId());
            break;
        case 'login':
            $account = sql($db, 'SELECT id, password FROM users WHERE email = ?', [email($data)])->fetch();
            $candidate = password($data);
            if (!$account || !password_verify($candidate, $account['password'])) {
                fail('Invalid email or password.', 401);
            }
            if (isset($_SESSION['user']) && $_SESSION['user'] !== $account['id']) {
                unset($_SESSION['cart'], $_SESSION['promo']);
            }
            signIn($account['id']);
            break;
        case 'logout':
            $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
            session_regenerate_id(true);
            break;
        case 'profile':
            // Изменяем профиль по идентификатору из сессии, а не из JSON.
            $user = mustLogin($user);
            $values = profileFields($data, $user['photo']);
            $hash = isset($data['password']) ? password_hash(password($data, true), PASSWORD_DEFAULT) : null;
            sql($db, 'UPDATE users SET firstName=?,lastName=?,phone=?,dob=?,photo=?,password=COALESCE(?,password) WHERE id=?',
                [...$values, $hash, $user['id']]);
            break;
        case 'cart':
            $mode = field($data, 'mode', 1, 10);
            if ($mode === 'clear') {
                unset($_SESSION['cart']);
                break;
            }
            if (!in_array($mode, ['add', 'set'], true)) {
                fail('Invalid cart action.');
            }
            $id = number($data, 'id', 1, PHP_INT_MAX);
            $qty = number($data, 'qty', $mode === 'add' ? 1 : 0, 99);
            if ($qty && !sql($db, 'SELECT id FROM dishes WHERE id = ?', [$id])->fetchColumn()) {
                fail('Dish is unavailable.', 404);
            }
            $items = cart();
            if (!$qty) {
                unset($items[$id]);
            } else {
                $items[$id] = $mode === 'add' ? min(99, ($items[$id] ?? 0) + $qty) : $qty;
            }
            $_SESSION['cart'] = $items;
            break;
        case 'promo':
            $code = strtoupper(field($data, 'code', 0, 30));
            if ($code !== '' && !sql($db, 'SELECT code FROM promos WHERE code = ?', [$code])->fetchColumn()) {
                fail('Invalid promo code.', 422);
            }
            $_SESSION['promo'] = $code;
            break;
        case 'order':
            $result['id'] = createOrder($db, mustLogin($user), $data);
            break;
        case 'status':
            $user = mustLogin($user);
            $id = number($data, 'id', 1, PHP_INT_MAX);
            $status = field($data, 'status', 1, 20);
            if (!in_array($status, STATUSES, true)) {
                fail('Invalid order status.', 422);
            }
            if ($user['role'] === 'admin') {
                $changed = sql($db, 'UPDATE orders SET status = ? WHERE id = ?', [$status, $id]);
            } elseif ($status === 'Cancelled') {
                // Ownership and allowed previous status are checked inside the update itself.
                $changed = sql($db, "UPDATE orders SET status = ? WHERE id = ? AND userId = ? AND status = 'Pending'",
                    [$status, $id, $user['id']]);
            } else {
                fail('This status change is forbidden.', 403);
            }
            if (!$changed->rowCount()) {
                fail('Order unavailable or status cannot be changed.', 404);
            }
            break;
        case 'dish-save':
            mustBeAdmin($user);
            $result['id'] = saveDish($db, $data);
            break;
        case 'dish-delete':
            mustBeAdmin($user);
            sql($db, 'DELETE FROM dishes WHERE id = ?', [number($data, 'id', 1, PHP_INT_MAX)]);
            break;
        case 'user-delete':
            mustBeAdmin($user);
            $id = number($data, 'id', 1, PHP_INT_MAX);
            if ($id === $user['id']) {
                fail('You cannot delete your own account.', 422);
            }
            sql($db, 'DELETE FROM users WHERE id = ?', [$id]);
            break;
        case 'message':
            sql($db, 'INSERT INTO messages (user_id,name,email,message) VALUES (?,?,?,?)',
                [$user['id'] ?? null, field($data, 'name', 2, 120), email($data), field($data, 'message', 10, 2000)]);
            break;
        default:
            fail('Unknown action.', 404);
    }
    respond(['result' => $result, 'state' => state($db, $page)]);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    serverError($error);
}
