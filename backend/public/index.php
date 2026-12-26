<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';

use App\Controllers\PlaylistController;
use App\Repositories\PlaylistRepository;
use App\Repositories\RateLimitRepository;
use App\Services\WorkerDispatcher;

$pdo = getDatabaseConnection();

$allowedOrigin = trim((string) ($_ENV['ALLOWED_ORIGIN'] ?? 'http://localhost:5173'));
header("Access-Control-Allow-Origin: {$allowedOrigin}");
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$controller = new PlaylistController(
    new PlaylistRepository($pdo),
    new RateLimitRepository($pdo),
    new WorkerDispatcher()
);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($method === 'POST' && preg_match('#/api/playlists/?$#', $path)) {
    $controller->store();
    exit;
}

if ($method === 'GET' && preg_match('#/api/playlists/([a-f0-9]{8})/?$#', $path, $matches)) {
    $controller->show($matches[1]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Endpoint not found.'], JSON_UNESCAPED_SLASHES);