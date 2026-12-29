<?php
declare(strict_types=1);

// Router for the built-in PHP server: php -S 127.0.0.1:8081 -t php/public php/public/router.php
// The page shell reuses the documentation styles and fonts, so /assets/ and /fonts/ are served from docs/.
// Only these two folders are exposed, and only files with a known type.
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
if ($path === '/') {
    $path = '/index.html';
}
if (preg_match('#^/(assets|fonts)/([A-Za-z0-9._-]+)$#', $path, $m) === 1 && !str_starts_with($m[2], '.')) {
    $types = ['css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'woff2' => 'font/woff2'];
    $file = __DIR__ . '/../../docs/' . $m[1] . '/' . $m[2];
    $ext = strtolower(pathinfo($m[2], PATHINFO_EXTENSION));
    if (isset($types[$ext]) && is_file($file)) {
        header('Content-Type: ' . $types[$ext]);
        readfile($file);
        return true;
    }
    http_response_code(404);
    return true;
}
if (in_array($path, ['/index.html', '/app.js', '/app.css', '/lang/en.json', '/lang/id.json'], true)) {
    $types = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json'];
    header('Content-Type: ' . $types[pathinfo($path, PATHINFO_EXTENSION)]);
    readfile(__DIR__ . $path);
    return true;
}
if ($path === '/api.php' || $path === '/write.php' || $path === '/sync.php') {
    return false; // let the server run the script
}
http_response_code(404);
echo 'not found';
return true;
