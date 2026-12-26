<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\OAuthStateRepository;
use App\Repositories\PlaylistRepository;
use App\Repositories\RateLimitRepository;
use App\Services\SpotifyImporter;
use App\Services\SpotifyOAuthClient;
use Throwable;

class ImportController
{
    public function __construct(
        private PlaylistRepository $playlists,
        private OAuthStateRepository $states,
        private RateLimitRepository $rateLimits,
        private SpotifyOAuthClient $oauth,
        private SpotifyImporter $importer
    ) {}

    public function startSpotify(): void
    {
        $maxRequests = (int) ($_ENV['IMPORT_RATE_LIMIT_MAX'] ?? $_ENV['RATE_LIMIT_MAX'] ?? 10);
        $windowSeconds = (int) ($_ENV['RATE_LIMIT_WINDOW'] ?? 600);
        $limit = $this->rateLimits->consume(
            $this->resolveClientIp(),
            'import_spotify',
            $maxRequests,
            $windowSeconds
        );

        if (!$limit['allowed']) {
            header('Retry-After: ' . $limit['retry_after']);
            $this->json([
                'error'       => 'Too many import requests. Please wait before trying again.',
                'retry_after' => $limit['retry_after'],
            ], 429);
            return;
        }

        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        $slug = trim((string) ($input['slug'] ?? ''));
        if (!preg_match('/^[a-f0-9]{8}$/', $slug)) {
            $this->json(['error' => 'Playlist not found.'], 404);
            return;
        }

        $playlist = $this->playlists->findBySlug($slug);
        if ($playlist === null) {
            $this->json(['error' => 'Playlist not found.'], 404);
            return;
        }

        if ($playlist['status'] !== 'completed') {
            $this->json(['error' => 'Wait until this playlist finishes processing before importing it.'], 409);
            return;
        }

        $tracks = $this->playlists->getTracksForPlaylist((int) $playlist['id']);
        $matchedCount = 0;
        $skippedCount = 0;

        foreach ($tracks as $track) {
            $spotifyId = (string) ($track['spotify_id'] ?? '');
            if ($spotifyId !== '' && preg_match('/^[a-zA-Z0-9]+$/', $spotifyId)) {
                $matchedCount++;
            } else {
                $skippedCount++;
            }
        }

        if ($matchedCount === 0) {
            $this->json(['error' => 'No tracks in this playlist have a Spotify match to import.'], 422);
            return;
        }

        $requestedTitle = trim((string) ($input['title'] ?? ''));
        $fallbackTitle = trim((string) ($playlist['title'] ?? 'Orpheus Playlist'));
        $playlistTitle = mb_substr($requestedTitle !== '' ? $requestedTitle : $fallbackTitle, 0, 100);
        if ($playlistTitle === '') {
            $playlistTitle = 'Orpheus Playlist';
        }

        // Strict boolean check so string "false" is never treated as public
        $isPublic = ($input['is_public'] ?? false) === true;

        try {
            $state = $this->states->createState(
                (int) $playlist['id'],
                $slug,
                'spotify',
                $playlistTitle,
                $isPublic,
                600
            );
            $authUrl = $this->oauth->buildAuthorizationUrl($state, $isPublic);
        } catch (Throwable) {
            $this->json(['error' => 'Spotify import is not configured on the server right now.'], 500);
            return;
        }

        $this->json([
            'auth_url'      => $authUrl,
            'matched_count' => $matchedCount,
            'skipped_count' => $skippedCount,
            'is_public'     => $isPublic,
        ]);
    }

    public function spotifyCallback(): void
    {
        $rawState = trim((string) ($_GET['state'] ?? ''));
        $code = trim((string) ($_GET['code'] ?? ''));
        $error = trim((string) ($_GET['error'] ?? ''));

        // Always validate and delete state first—even when Spotify sends an error parameter
        $consumed = $this->states->consumeState($rawState, 'spotify');
        if ($consumed === null) {
            $this->redirectToFrontend(null, [
                'import_status'   => 'error',
                'import_platform' => 'spotify',
                'import_message'  => 'That Spotify import session expired or was invalid. Please try again.',
            ]);
            return;
        }

        $slug = $consumed['slug'];

        if ($error !== '') {
            if ($error === 'access_denied') {
                $this->redirectToFrontend($slug, [
                    'import_status'   => 'cancelled',
                    'import_platform' => 'spotify',
                    'import_message'  => 'Spotify import was cancelled. Nothing was added to your account.',
                ]);
                return;
            }

            $safeCode = preg_match('/^[a-z0-9_]{1,40}$/i', $error) ? $error : 'unknown_error';
            $this->redirectToFrontend($slug, [
                'import_status'   => 'error',
                'import_platform' => 'spotify',
                'import_message'  => "Spotify returned an error ({$safeCode}). Please try again.",
            ]);
            return;
        }

        if ($code === '') {
            $this->redirectToFrontend($slug, [
                'import_status'   => 'error',
                'import_platform' => 'spotify',
                'import_message'  => 'Missing authorization code from Spotify. Please try again.',
            ]);
            return;
        }

        $accessToken = null;

        try {
            $tracks = $this->playlists->getTracksForPlaylist($consumed['playlist_id']);
            $token = $this->oauth->exchangeCode($code);
            $accessToken = $token['access_token'];
            unset($token);

            $result = $this->importer->import(
                $tracks,
                $consumed['playlist_title'],
                $consumed['is_public'],
                $accessToken
            );

            $safePlaylistUrl = $this->sanitizeSpotifyPlaylistUrl((string) ($result['playlist_url'] ?? ''));
            $hasTrackFailures = (int) $result['failed_count'] > 0;

            $params = [
                'import_status'   => $hasTrackFailures ? 'partial' : 'success',
                'import_platform' => 'spotify',
                'import_added'    => (int) $result['added_count'],
                'import_skipped'  => (int) $result['skipped_count'],
                'import_failed'   => (int) $result['failed_count'],
            ];

            if ($safePlaylistUrl !== null) {
                $params['import_url'] = $safePlaylistUrl;
            }
            if (!empty($result['error'])) {
                $params['import_message'] = $this->cleanMessage((string) $result['error']);
            }

            $this->redirectToFrontend($slug, $params);
        } catch (Throwable $e) {
            $this->redirectToFrontend($slug, [
                'import_status'   => 'error',
                'import_platform' => 'spotify',
                'import_message'  => $this->cleanMessage($e->getMessage()),
            ]);
        } finally {
            unset($accessToken);
        }
    }

    private function redirectToFrontend(?string $slug, array $queryParams): void
    {
        $base = $this->resolveFrontendUrl();
        $path = ($slug !== null && preg_match('/^[a-f0-9]{8}$/', $slug)) ? "/p/{$slug}" : '/';
        $query = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);

        header_remove('Content-Type');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Referrer-Policy: no-referrer');
        header("Location: {$base}{$path}?{$query}", true, 302);
        exit;
    }

    private function resolveFrontendUrl(): string
    {
        $raw = rtrim(trim((string) ($_ENV['FRONTEND_URL'] ?? 'http://localhost:5173')), '/');
        $parts = parse_url($raw);
        if (
            is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && !empty($parts['host'])
        ) {
            return $raw;
        }

        return 'http://localhost:5173';
    }

    private function sanitizeSpotifyPlaylistUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== 'open.spotify.com'
        ) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');
        return preg_match('#^/playlist/[a-zA-Z0-9]+$#', $path)
            ? "https://open.spotify.com{$path}"
            : null;
    }

    private function cleanMessage(string $message): string
    {
        $singleLine = trim((string) preg_replace('/\s+/', ' ', $message));
        return mb_substr($singleLine !== '' ? $singleLine : 'Spotify import failed. Please try again.', 0, 200);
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

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}