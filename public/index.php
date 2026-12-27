<?php

declare(strict_types=1);

use SongGrab\Config;
use SongGrab\Database;
use SongGrab\HttpApp;
use SongGrab\JobStore;
use SongGrab\Response;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$publicDir = __DIR__;

// PHP's built-in server (the container's web server) serves the plain static
// assets itself; the app shell, manifest, service worker and API go through
// HttpApp. Anything outside public/ is never served directly.
if (PHP_SAPI === 'cli-server') {
    $file = realpath($publicDir.$path);
    $servedByApp = in_array($path, ['/', '/index.php', '/manifest.webmanifest', '/sw.js'], true);
    if (! $servedByApp
        && $file !== false
        && str_starts_with($file, $publicDir.DIRECTORY_SEPARATOR)
        && is_file($file)) {
        return false;
    }
}

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $config = Config::fromEnv();
    $config->ensureDirectories();
    $database = new Database($config->databasePath());
    $app = new HttpApp(new JobStore($database), $publicDir);
    $response = $app->handle(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        $path,
        $_POST,
        (string) file_get_contents('php://input'),
        $_GET,
    );
} catch (Throwable $e) {
    error_log('songgrab: '.$e->getMessage());
    $response = Response::json(['error' => 'Internal server error.'], 500);
}

$response->send();
