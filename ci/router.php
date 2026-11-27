<?php
/**
 * Router for PHP's built-in server: php -S 127.0.0.1:8080 -t wordpress ci/router.php
 *
 * Without it the built-in server answers 404 for /.well-known/content-provenance:
 * it only falls back to index.php for paths that do not look like a file, and
 * the dot in ".well-known" counts as an extension. Existing static files are
 * served directly; everything else goes to WordPress.
 */

$wordpress = dirname(__DIR__) . '/wordpress';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path !== '/' && !str_ends_with($path, '.php') && is_file($wordpress . $path)) {
    return false;
}

chdir($wordpress);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $wordpress . '/index.php';
require $wordpress . '/index.php';
