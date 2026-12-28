<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';

use App\Controllers\ImportController;
use App\Controllers\PlaylistController;
use App\Repositories\OAuthStateRepository;
use App\Repositories\PlaylistRepository;
use App\Repositories\RateLimitRepository;
use App\Services\SpotifyImporter;
use App\Services\SpotifyOAuthClient;
use App\Services\WorkerDispatcher;
use App\Services\YouTubeImporter;
use App\Services\YouTubeOAuthClient;

$pdo = getDatabaseConnection();

$allowedOrigin = trim((string) ($_ENV['ALLOWED_ORIGIN'] ?? 'http://localhost:5173'));
header("Access-Control-Allow-Origin: {$allowedOrigin}");
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$playlistRepo = new PlaylistRepository($pdo);
$rateLimitRepo = new RateLimitRepository($pdo);

$playlistController = new PlaylistController(
    $playlistRepo,
    $rateLimitRepo,
    new WorkerDispatcher()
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

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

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
