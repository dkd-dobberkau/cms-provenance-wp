<?php
/**
 * Router for PHP's built-in server: php -S 127.0.0.1:8080 -t wordpress ci/router.php
 *
 * Without it the built-in server answers 404 for /.well-known/content-provenance:
 * it only falls back to index.php for paths that do not look like a file, and
 * the dot in ".well-known" counts as an extension. Existing static files are
 * served directly; everything else goes to WordPress.
 */

// Only for PHP's built-in server; never run it through another web server.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$wordpress = dirname(__DIR__) . '/wordpress';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// The plugin directory is a link to the repository, which holds .git and the
// development keys in .keys: no hidden file is served. /.well-known/ is no file
// and goes to WordPress below.
if (preg_match('#/\.(?!well-known/)#', rawurldecode($path)) === 1) {
    http_response_code(404);

    return true;
}

// .php is compared case-insensitively: on macOS and Windows file systems
// /x.PHP is the file x.php, and the built-in server would run it directly
// instead of passing the request to WordPress.
if ($path !== '/' && !str_ends_with(strtolower($path), '.php') && is_file($wordpress . $path)) {
    return false;
}

chdir($wordpress);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $wordpress . '/index.php';
require $wordpress . '/index.php';
