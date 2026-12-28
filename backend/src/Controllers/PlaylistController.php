<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\PlaylistRepository;
use App\Repositories\RateLimitRepository;
use App\Services\WorkerDispatcher;
use PDOException;

class PlaylistController
{
    private const STALE_AFTER_SECONDS = 240;

    public function __construct(
        private PlaylistRepository $playlists,
        private RateLimitRepository $rateLimits,
        private WorkerDispatcher $dispatcher
    ) {}

    public function store(): void
    {
        $maxRequests = (int) ($_ENV['RATE_LIMIT_MAX'] ?? 10);
        $windowSeconds = (int) ($_ENV['RATE_LIMIT_WINDOW'] ?? 600);
        $limit = $this->rateLimits->consume($this->resolveClientIp(), 'create_playlist', $maxRequests, $windowSeconds);

        if (!$limit['allowed']) {
            header('Retry-After: ' . $limit['retry_after']);
            $this->json([
                'error'       => 'Too many requests. Please wait before submitting another playlist.',
                'retry_after' => $limit['retry_after'],
            ], 429);
            return;
        }

        $input = json_decode((string) file_get_contents('php://input'), true) ?? [];
        $rawUrl = trim((string) ($input['url'] ?? ''));

        $parsed = $this->parsePlaylistUrl($rawUrl);
        if ($parsed === null) {
            $this->json([
                'error' => 'Paste a valid public Spotify, Apple Music, or YouTube Music playlist link (personal auto-mixes are not supported).',
            ], 422);
            return;
        }

        [$platform, $cleanUrl] = $parsed;
        $hash = hash('sha256', $cleanUrl);

        $existing = $this->playlists->findByUrlHash($hash);
        if ($existing !== null) {
            $playlistId = (int) $existing['id'];

            if ($existing['status'] === 'failed' || $existing['status'] === 'processing') {
                if ($this->playlists->resetForRetry($playlistId, self::STALE_AFTER_SECONDS)) {
                    $this->attemptDispatch($playlistId);
                }
            } elseif ($existing['status'] === 'queued') {
                $this->attemptDispatch($playlistId);
            }

            $fresh = $this->playlists->findById($playlistId) ?? $existing;
            $this->json($this->formatJobResponse($fresh), 200);
            return;
        }

        $slug = bin2hex(random_bytes(4));

        try {
            $playlistId = $this->playlists->create($slug, $platform, $cleanUrl, $hash);
        } catch (PDOException $e) {
            // Two concurrent requests pasted the exact same URL at the same instant
            if ((string) $e->getCode() === '23000') {
                $winner = $this->playlists->findByUrlHash($hash);
                if ($winner !== null) {
                    $this->json($this->formatJobResponse($winner), 200);
                    return;
                }
            }
            throw $e;
        }

        $this->attemptDispatch($playlistId);
        $fresh = $this->playlists->findById($playlistId);

        $this->json(
            $fresh !== null
                ? $this->formatJobResponse($fresh)
                : [
                    'slug'            => $slug,
                    'status'          => 'queued',
                    'track_count'     => 0,
                    'processed_count' => 0,
                    'is_truncated'    => false,
                ],
            201
        );
    }

    public function show(string $slug): void
    {
        if (!preg_match('/^[a-f0-9]{8}$/', $slug)) {
            $this->json(['error' => 'Playlist not found.'], 404);
            return;
        }

        $playlist = $this->playlists->findBySlug($slug);
        if ($playlist === null) {
            $this->json(['error' => 'Playlist not found.'], 404);
            return;
        }

        $storefront = $this->extractAppleStorefront(
            (string) $playlist['source_platform'],
            (string) $playlist['source_url']
        );

        $tracks = [];
        if ($playlist['status'] === 'completed') {
            foreach ($this->playlists->getTracksForPlaylist((int) $playlist['id']) as $track) {
                $track['id'] = (int) $track['id'];
                $track['duration_ms'] = $track['duration_ms'] !== null ? (int) $track['duration_ms'] : null;
                $track['links'] = $this->buildTrackLinks($track, $storefront);
                $tracks[] = $track;
            }
        }

        unset($playlist['id']);
        $playlist['track_count'] = (int) $playlist['track_count'];
        $playlist['processed_count'] = (int) $playlist['processed_count'];
        $playlist['is_truncated'] = (bool) $playlist['is_truncated'];
        $playlist['tracks'] = $tracks;

        $this->json($playlist);
    }

    private function attemptDispatch(int $playlistId): void
    {
        if (!$this->dispatcher->canDispatch()) {
            return;
        }

        $maxWorkers = max(1, (int) ($_ENV['MAX_CONCURRENT_WORKERS'] ?? 3));
        $claimedId = $this->playlists->claimQueuedForDispatch($maxWorkers, self::STALE_AFTER_SECONDS, $playlistId);

        if ($claimedId !== null && !$this->dispatcher->dispatch($claimedId)) {
            $this->playlists->requeue($claimedId);
        }
    }

    private function buildTrackLinks(array $track, string $appleStorefront): array
    {
        $query = rawurlencode(trim("{$track['artist']} {$track['title']}"));

        $spotifyId = $track['spotify_id'] ?? null;
        $appleId = $track['apple_music_id'] ?? null;
        $youtubeId = $track['youtube_music_id'] ?? null;

        return [
            'spotify' => [
                'url'     => !empty($spotifyId)
                    ? "https://open.spotify.com/track/{$spotifyId}"
                    : "https://open.spotify.com/search/{$query}",
                'matched' => !empty($spotifyId),
            ],
            'apple_music' => [
                'url'     => !empty($appleId)
                    ? "https://music.apple.com/{$appleStorefront}/song/{$appleId}"
                    : "https://music.apple.com/{$appleStorefront}/search?term={$query}",
                'matched' => !empty($appleId),
            ],
            'youtube_music' => [
                'url'     => !empty($youtubeId)
                    ? "https://music.youtube.com/watch?v={$youtubeId}"
                    : "https://music.youtube.com/search?q={$query}",
                'matched' => !empty($youtubeId),
            ],
        ];
    }

    private function extractAppleStorefront(string $sourcePlatform, string $sourceUrl): string
    {
        if (
            $sourcePlatform === 'apple_music'
            && preg_match('#music\.apple\.com/([a-z]{2})/playlist/#i', $sourceUrl, $m)
        ) {
            return strtolower($m[1]);
        }

        $configured = strtolower(trim((string) ($_ENV['APPLE_MUSIC_STOREFRONT'] ?? 'us')));
        return preg_match('/^[a-z]{2}$/', $configured) ? $configured : 'us';
    }

    private function parsePlaylistUrl(string $url): ?array
    {
        // Regional prefixes supported: open.spotify.com/intl-en/playlist/...
        if (preg_match('#open\.spotify\.com/(?:intl-[a-z-]+/)?playlist/([a-zA-Z0-9]+)#i', $url, $m)) {
            return ['spotify', "https://open.spotify.com/playlist/{$m[1]}"];
        }

        // Supports both /playlist/name/pl.xxx and /playlist/pl.xxx
        if (preg_match('~music\.apple\.com/([a-z]{2})/playlist/(?:[^/?#]+/)?(pl\.[a-zA-Z0-9-]+)~i', $url, $m)) {
            return ['apple_music', 'https://music.apple.com/' . strtolower($m[1]) . "/playlist/{$m[2]}"];
        }

        // Supports /playlist?list=..., /watch?v=...&list=..., and m.youtube.com (blocks personal RD auto-mixes)
        if (preg_match('#(?:music\.|m\.)?youtube\.com/(?:playlist|watch)\?.*list=([a-zA-Z0-9_-]+)#i', $url, $m)) {
            $listId = $m[1];
            if (str_starts_with($listId, 'RD')) {
                return null;
            }
            return ['youtube_music', "https://music.youtube.com/playlist?list={$listId}"];
        }

        return null;
    }

    private function resolveClientIp(): string
    {
        $trustProxy = strtolower(trim((string) ($_ENV['TRUST_PROXY'] ?? 'false'))) === 'true';
        if ($trustProxy && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $firstIp = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
            if (filter_var($firstIp, FILTER_VALIDATE_IP) !== false) {
                return $firstIp;
            }
        }

        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
    }

    private function formatJobResponse(array $row): array
    {
        return [
            'slug'            => $row['slug'],
            'status'          => $row['status'],
            'track_count'     => (int) ($row['track_count'] ?? 0),
            'processed_count' => (int) ($row['processed_count'] ?? 0),
            'is_truncated'    => (bool) ($row['is_truncated'] ?? false),
        ];
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_SLASHES);
    }

    public function index(): void
    {
        $rows = $this->playlists->listCompleted(24);
        $items = array_map(static function (array $row): array {
            $savedCount = (int) ($row['saved_track_count'] ?? 0);
            $trackCount = $savedCount > 0 ? $savedCount : (int) ($row['track_count'] ?? 0);

            return [
                'slug'                  => (string) $row['slug'],
                'title'                 => (string) ($row['title'] ?? 'Untitled Playlist'),
                'source_platform'       => (string) ($row['source_platform'] ?? ''),
                'source_url'            => (string) ($row['source_url'] ?? ''),
                'cover_url'             => $row['cover_url'] !== null ? (string) $row['cover_url'] : null,
                'status'                => (string) $row['status'],
                'track_count'           => $trackCount,
                'spotify_matched_count' => (int) ($row['spotify_matched_count'] ?? 0),
                'youtube_matched_count' => (int) ($row['youtube_matched_count'] ?? 0),
                'apple_matched_count'   => (int) ($row['apple_matched_count'] ?? 0),
            ];
        }, $rows);

        http_response_code(200);
        echo json_encode(['playlists' => $items], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
