<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';

use App\Controllers\ImportController;
use App\Controllers\PlaylistController;
use App\Repositories\GenreRepository;
use App\Repositories\OAuthStateRepository;
use App\Repositories\PlaylistRepository;
use App\Repositories\RateLimitRepository;
use App\Services\SpotifyImporter;
use App\Services\SpotifyOAuthClient;
use App\Services\WorkerDispatcher;
use App\Services\YouTubeImporter;
use App\Services\YouTubeOAuthClient;

$debug = strtolower(trim((string) ($_ENV['APP_DEBUG'] ?? 'false'))) === 'true';
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$isOAuthCallback = (bool) preg_match('#/api/imports/(spotify|youtube)/callback/?$#', $path);

// Global security headers
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

set_exception_handler(static function (Throwable $e) use ($debug, $isOAuthCallback): void {
    error_log('[Orpheus] Uncaught exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

    if ($isOAuthCallback) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'An unexpected error occurred during import. Please return to Orpheus and try again.';
        exit;
    }

    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'error' => $debug ? $e->getMessage() : 'Internal server error.',
    ], JSON_UNESCAPED_SLASHES);
    exit;
});

// Strict comma-separated CORS allowlist
$rawOrigins = dbEnv('ALLOWED_ORIGIN', 'http://localhost:5173');
$allowedOrigins = array_values(array_filter(array_map(
    static fn(string $o): string => rtrim(trim($o), '/'),
    explode(',', $rawOrigins)
)));

$requestOrigin = rtrim(trim((string) ($_SERVER['HTTP_ORIGIN'] ?? '')), '/');
if ($requestOrigin !== '' && in_array($requestOrigin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$requestOrigin}");
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!$isOAuthCallback) {
    header('Content-Type: application/json; charset=utf-8');
    if ($method === 'POST') {
        header('Cache-Control: no-store');
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > 32768) {
            http_response_code(413);
            echo json_encode(['error' => 'Request body is too large.'], JSON_UNESCAPED_SLASHES);
            exit;
        }
    }
}

if ($method === 'GET' && ($path === '/' || preg_match('#/api/health/?$#', $path))) {
    echo json_encode([
        'status'           => 'ok',
        'service'          => 'orpheus-api',
        'env_frontend_url' => function_exists('dbEnv') ? dbEnv('FRONTEND_URL', 'MISSING') : 'NO_DBENV',
        'getenv_frontend'  => getenv('FRONTEND_URL') ?: 'MISSING',
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

$pdo = getDatabaseConnection();
$playlistRepo = new PlaylistRepository($pdo);
$genreRepo = new GenreRepository($pdo);
$rateLimitRepo = new RateLimitRepository($pdo);

$playlistController = new PlaylistController(
    $playlistRepo,
    $rateLimitRepo,
    new WorkerDispatcher(),
    $genreRepo
);

$importController = new ImportController(
    $playlistRepo,
    new OAuthStateRepository($pdo),
    $rateLimitRepo,
    new SpotifyOAuthClient(),
    new SpotifyImporter(),
    new YouTubeOAuthClient(),
    new YouTubeImporter()
);

if ($method === 'GET' && preg_match('#/api/genres/?$#', $path)) {
    header('Cache-Control: public, max-age=300');
    echo json_encode(['genres' => $genreRepo->listAll()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST' && preg_match('#/api/playlists/?$#', $path)) {
    $playlistController->store();
    exit;
}

if ($method === 'GET' && preg_match('#/api/playlists/?$#', $path)) {
    $playlistController->index();
    exit;
}

if ($method === 'GET' && preg_match('#/api/playlists/([a-f0-9]{8})/?$#', $path, $matches)) {
    $playlistController->show($matches[1]);
    exit;
}

if ($method === 'POST' && preg_match('#/api/imports/spotify/start/?$#', $path)) {
    $importController->startSpotify();
    exit;
}

if ($method === 'GET' && preg_match('#/api/imports/spotify/callback/?$#', $path)) {
    $importController->spotifyCallback();
    exit;
}

if ($method === 'POST' && preg_match('#/api/imports/youtube/start/?$#', $path)) {
    $importController->startYouTube();
    exit;
}

if ($method === 'GET' && preg_match('#/api/imports/youtube/callback/?$#', $path)) {
    $importController->youtubeCallback();
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Endpoint not found.'], JSON_UNESCAPED_SLASHES);
