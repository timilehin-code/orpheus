<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\GenreRepository;
use App\Repositories\PlaylistRepository;
use App\Repositories\RateLimitRepository;
use App\Services\WorkerDispatcher;
use PDOException;

class PlaylistController
{
   private const STALE_AFTER_SECONDS = 240;
    private const ALLOWED_SORTS = ['newest', 'tracks', 'match_rate'];
    private const ALLOWED_PLATFORMS = ['spotify', 'apple_music', 'youtube_music'];
    private const DEFAULT_PAGE_LIMIT = 12;
    private const MAX_PAGE_LIMIT = 48;
    private const MAX_OFFSET = 10000;

    public function __construct(
        private PlaylistRepository $playlists,
        private RateLimitRepository $rateLimits,
        private WorkerDispatcher $dispatcher,
        private GenreRepository $genres
    ) {}

    public function store(): void
    {
        $maxRequests = max(1, (int) ($_ENV['RATE_LIMIT_MAX'] ?? 10));
        $windowSeconds = max(1, (int) ($_ENV['RATE_LIMIT_WINDOW'] ?? 600));
        $limit = $this->rateLimits->consume($this->resolveClientIp(), 'create_playlist', $maxRequests, $windowSeconds);

        if (!$limit['allowed']) {
            header('Retry-After: ' . $limit['retry_after']);
            $this->json([
                'error'       => 'Too many requests. Please wait before submitting another playlist.',
                'retry_after' => $limit['retry_after'],
            ], 429);
            return;
        }

        $rawBody = (string) file_get_contents('php://input');
        $input = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($input)) {
            $this->json(['error' => 'Invalid JSON request body.'], 400);
            return;
        }

        $rawUrl = trim((string) ($input['url'] ?? ''));
        $parsed = $this->parsePlaylistUrl($rawUrl);
        if ($parsed === null) {
            $this->json([
                'error' => 'Paste a valid public HTTPS Spotify, Apple Music, or YouTube Music playlist link (personal auto-mixes are not supported).',
            ], 422);
            return;
        }

        [$platform, $cleanUrl] = $parsed;
        $hash = hash('sha256', $cleanUrl);

        $existing = $this->playlists->findByUrlHash($hash);
        if ($existing !== null) {
            $playlistId = (int) $existing['id'];
            $existingGenres = $this->genres->getByPlaylistIds([$playlistId])[$playlistId] ?? [];

            // Require genres only if a legacy playlist has none yet; never let anonymous POSTs overwrite existing tags
            if (empty($existingGenres)) {
                $genreCheck = $this->genres->resolveRequiredIds($input['genres'] ?? null);
                if ($genreCheck['error'] !== null) {
                    $this->json(['error' => $genreCheck['error']], 422);
                    return;
                }
                $this->genres->replaceForPlaylist($playlistId, $genreCheck['ids']);
                $existingGenres = $this->genres->getByPlaylistIds([$playlistId])[$playlistId] ?? [];
            }

            if ($existing['status'] === 'failed' || $existing['status'] === 'processing') {
                if ($this->playlists->resetForRetry($playlistId, self::STALE_AFTER_SECONDS)) {
                    $this->attemptDispatch($playlistId);
                }
            } elseif ($existing['status'] === 'queued') {
                $this->attemptDispatch($playlistId);
            }

            $fresh = $this->playlists->findById($playlistId) ?? $existing;
            $this->json($this->formatJobResponse($fresh, $existingGenres), 200);
            return;
        }

        $genreCheck = $this->genres->resolveRequiredIds($input['genres'] ?? null);
        if ($genreCheck['error'] !== null) {
            $this->json(['error' => $genreCheck['error']], 422);
            return;
        }

        $slug = bin2hex(random_bytes(4));

        try {
            $playlistId = $this->playlists->createWithGenres(
                $slug,
                $platform,
                $cleanUrl,
                $hash,
                $genreCheck['ids']
            );
        } catch (PDOException $e) {
            // Two concurrent requests pasted the exact same URL at the same instant
            if ((string) $e->getCode() === '23000') {
                $winner = $this->playlists->findByUrlHash($hash);
                if ($winner !== null) {
                    $winnerId = (int) $winner['id'];
                    $winnerGenres = $this->genres->getByPlaylistIds([$winnerId])[$winnerId] ?? [];
                    $this->json($this->formatJobResponse($winner, $winnerGenres), 200);
                    return;
                }
            }
            throw $e;
        }

        $this->attemptDispatch($playlistId);
        $fresh = $this->playlists->findById($playlistId);
        $savedGenres = $this->genres->getByPlaylistIds([$playlistId])[$playlistId] ?? [];

        $this->json(
            $fresh !== null
                ? $this->formatJobResponse($fresh, $savedGenres)
                : [
                    'slug'            => $slug,
                    'status'          => 'queued',
                    'track_count'     => 0,
                    'processed_count' => 0,
                    'is_truncated'    => false,
                    'genres'          => $savedGenres,
                ],
            201
        );
    }

    public function index(): void
    {
        $rawQuery = is_string($_GET['q'] ?? null) ? $_GET['q'] : '';
        if (!mb_check_encoding($rawQuery, 'UTF-8')) {
            $rawQuery = '';
        }
        $cleanQuery = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $rawQuery));
        $search = $cleanQuery !== '' ? mb_substr($cleanQuery, 0, 100) : null;

        $rawSort = is_string($_GET['sort'] ?? null) ? strtolower(trim($_GET['sort'])) : 'newest';
        $sort = in_array($rawSort, self::ALLOWED_SORTS, true) ? $rawSort : 'newest';

        $rawGenre = is_string($_GET['genre'] ?? null) ? strtolower(trim($_GET['genre'])) : '';
        $genreSlug = (
            $rawGenre !== ''
            && $rawGenre !== 'all'
            && preg_match('/^[a-z0-9-]{1,40}$/', $rawGenre) === 1
        )
            ? $rawGenre
            : null;

        $rawPlatform = is_string($_GET['platform'] ?? null) ? strtolower(trim($_GET['platform'])) : '';
        $sourcePlatform = in_array($rawPlatform, self::ALLOWED_PLATFORMS, true) ? $rawPlatform : null;

        $rawLimit = $_GET['limit'] ?? null;
        $parsedLimit = is_scalar($rawLimit) ? filter_var($rawLimit, FILTER_VALIDATE_INT) : false;
        $limit = ($parsedLimit !== false)
            ? max(1, min(self::MAX_PAGE_LIMIT, $parsedLimit))
            : self::DEFAULT_PAGE_LIMIT;

        $rawOffset = $_GET['offset'] ?? null;
        $parsedOffset = is_scalar($rawOffset) ? filter_var($rawOffset, FILTER_VALIDATE_INT) : false;
        $offset = ($parsedOffset !== false)
            ? max(0, min(self::MAX_OFFSET, $parsedOffset))
            : 0;

        $total = $this->playlists->countCompleted($search, $genreSlug, $sourcePlatform);
        $rows = $this->playlists->listCompleted(
            $limit + 1,
            $search,
            $sort,
            $genreSlug,
            $sourcePlatform,
            $offset
        );

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $returnedCount = count($rows);
        $reachedMaxOffset = ($offset + $returnedCount) >= self::MAX_OFFSET;
        if ($reachedMaxOffset) {
            $hasMore = false;
        }
        $nextOffset = $hasMore ? $offset + $returnedCount : null;

        $playlistIds = array_map(static fn(array $r): int => (int) ($r['id'] ?? 0), $rows);
        $genresByPlaylist = $this->genres->getByPlaylistIds($playlistIds);

        $items = array_map(function (array $row) use ($genresByPlaylist): array {
            $pid = (int) ($row['id'] ?? 0);
            $savedCount = (int) ($row['saved_track_count'] ?? 0);
            $trackCount = $savedCount > 0 ? $savedCount : (int) ($row['track_count'] ?? 0);
            $spotifyCount = (int) ($row['spotify_matched_count'] ?? 0);
            $youtubeCount = (int) ($row['youtube_matched_count'] ?? 0);
            $appleCount = (int) ($row['apple_matched_count'] ?? 0);

            return [
                'slug'                  => (string) $row['slug'],
                'title'                 => (string) ($row['title'] ?? 'Untitled Playlist'),
                'source_platform'       => (string) ($row['source_platform'] ?? ''),
                'source_url'            => (string) ($row['source_url'] ?? ''),
                'cover_url'             => $this->safeCoverUrl($row['cover_url'] ?? null),
                'status'                => (string) $row['status'],
                'track_count'           => $trackCount,
                'spotify_matched_count' => $spotifyCount,
                'youtube_matched_count' => $youtubeCount,
                'apple_matched_count'   => $appleCount,
                'match_rate'            => $this->computeMatchRate(
                    $savedCount,
                    $spotifyCount,
                    $youtubeCount,
                    $appleCount
                ),
                'genres'                => $genresByPlaylist[$pid] ?? [],
            ];
        }, $rows);

        $this->json([
            'playlists'  => $items,
            'pagination' => [
                'total'       => $total,
                'limit'       => $limit,
                'offset'      => $offset,
                'has_more'    => $hasMore,
                'next_offset' => $nextOffset,
            ],
        ], 200);
    }

    private function computeMatchRate(
        int $trackCount,
        int $spotifyMatched,
        int $youtubeMatched,
        int $appleMatched
    ): int {
        if ($trackCount <= 0) {
            return 0;
        }

        $totalSlots = $trackCount * 3;
        $matchedSlots = min(
            $totalSlots,
            max(0, $spotifyMatched) + max(0, $youtubeMatched) + max(0, $appleMatched)
        );

        return (int) round(($matchedSlots / $totalSlots) * 100);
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

        $playlistId = (int) $playlist['id'];
        $genres = $this->genres->getByPlaylistIds([$playlistId])[$playlistId] ?? [];

        $storefront = $this->extractAppleStorefront(
            (string) $playlist['source_platform'],
            (string) $playlist['source_url']
        );

        $tracks = [];
        if ($playlist['status'] === 'completed') {
            foreach ($this->playlists->getTracksForPlaylist($playlistId) as $track) {
                $track['position'] = (int) $track['position'];
                $track['id'] = (int) $track['id'];
                $track['duration_ms'] = $track['duration_ms'] !== null ? (int) $track['duration_ms'] : null;
                $track['cover_url'] = $this->safeCoverUrl($track['cover_url'] ?? null);
                $track['links'] = $this->buildTrackLinks($track, $storefront);
                $tracks[] = $track;
            }
        }

        unset($playlist['id']);
        $playlist['cover_url'] = $this->safeCoverUrl($playlist['cover_url'] ?? null);
        $playlist['track_count'] = (int) $playlist['track_count'];
        $playlist['processed_count'] = (int) $playlist['processed_count'];
        $playlist['is_truncated'] = (bool) $playlist['is_truncated'];
        $playlist['genres'] = $genres;
        $playlist['tracks'] = $tracks;

        $this->json($playlist, 200);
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

        $rawSpotify = (string) ($track['spotify_id'] ?? '');
        $spotifyId = preg_match('/^[a-zA-Z0-9]+$/', $rawSpotify) === 1 ? $rawSpotify : null;

        $rawApple = (string) ($track['apple_music_id'] ?? '');
        $appleId = preg_match('/^[a-zA-Z0-9]+$/', $rawApple) === 1 ? $rawApple : null;

        $rawYouTube = (string) ($track['youtube_music_id'] ?? '');
        $youtubeId = preg_match('/^[a-zA-Z0-9_-]+$/', $rawYouTube) === 1 ? $rawYouTube : null;

        return [
            'spotify' => [
                'url'     => $spotifyId !== null
                    ? "https://open.spotify.com/track/{$spotifyId}"
                    : "https://open.spotify.com/search/{$query}",
                'matched' => $spotifyId !== null,
            ],
            'apple_music' => [
                'url'     => $appleId !== null
                    ? "https://music.apple.com/{$appleStorefront}/song/{$appleId}"
                    : "https://music.apple.com/{$appleStorefront}/search?term={$query}",
                'matched' => $appleId !== null,
            ],
            'youtube_music' => [
                'url'     => $youtubeId !== null
                    ? "https://music.youtube.com/watch?v={$youtubeId}"
                    : "https://music.youtube.com/search?q={$query}",
                'matched' => $youtubeId !== null,
            ],
        ];
    }

    private function extractAppleStorefront(string $sourcePlatform, string $sourceUrl): string
    {
        if (
            $sourcePlatform === 'apple_music'
            && preg_match('#^https://music\.apple\.com/([a-z]{2})/playlist/#i', $sourceUrl, $m)
        ) {
            return strtolower($m[1]);
        }

        $configured = strtolower(trim((string) ($_ENV['APPLE_MUSIC_STOREFRONT'] ?? 'us')));
        return preg_match('/^[a-z]{2}$/', $configured) ? $configured : 'us';
    }

    private function parsePlaylistUrl(string $url): ?array
    {
        if ($url === '' || strlen($url) > 2048) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        // Spotify (supports regional /intl-xx/ prefix)
        if (
            $host === 'open.spotify.com'
            && preg_match('#^/(?:intl-[a-z-]+/)?playlist/([a-zA-Z0-9]{1,64})(?:/|$)#i', $path, $m)
        ) {
            return ['spotify', "https://open.spotify.com/playlist/{$m[1]}"];
        }

        // Apple Music (supports /playlist/name/pl.xxx and /playlist/pl.xxx)
        if (
            $host === 'music.apple.com'
            && preg_match('#^/([a-z]{2})/playlist/(?:[^/]+/)?(pl\.[a-zA-Z0-9-]{1,64})(?:/|$)#i', $path, $m)
        ) {
            return ['apple_music', 'https://music.apple.com/' . strtolower($m[1]) . "/playlist/{$m[2]}"];
        }

        // YouTube & YouTube Music (strict query-param parsing; blocks personal RD auto-mixes)
        if (
            in_array($host, ['youtube.com', 'www.youtube.com', 'music.youtube.com', 'm.youtube.com'], true)
            && in_array($path, ['/playlist', '/watch'], true)
        ) {
            parse_str((string) ($parts['query'] ?? ''), $queryParams);
            $listId = $queryParams['list'] ?? null;

            if (
                !is_string($listId)
                || preg_match('/^[a-zA-Z0-9_-]{2,128}$/', $listId) !== 1
                || str_starts_with($listId, 'RD')
            ) {
                return null;
            }

            return ['youtube_music', "https://music.youtube.com/playlist?list={$listId}"];
        }

        return null;
    }

    private function safeCoverUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }

        $trimmed = trim($url);
        if ($trimmed === '' || strlen($trimmed) > 2048) {
            return null;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        return ($scheme === 'https' || $scheme === 'http') ? $trimmed : null;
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

    private function formatJobResponse(array $row, array $genres = []): array
    {
        return [
            'slug'            => (string) $row['slug'],
            'status'          => (string) $row['status'],
            'track_count'     => (int) ($row['track_count'] ?? 0),
            'processed_count' => (int) ($row['processed_count'] ?? 0),
            'is_truncated'    => (bool) ($row['is_truncated'] ?? false),
            'genres'          => $genres,
        ];
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
