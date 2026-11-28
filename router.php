<?php
declare(strict_types=1);

// PHP's local server serves assets directly. This allowlist keeps source, tests and Git metadata private.
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if ($path === '/' || in_array($path, ['/api/app.php', '/api/catalog.php'], true)
    || preg_match('~^/[a-z]+\.html$~D', $path)
    || preg_match('~^/(css|js|images)/[a-zA-Z0-9/_-]+\.(css|js|svg|jpeg|jpg|png|webp)$~D', $path)) {
    return false;
}
http_response_code(404);
echo 'Not found';
