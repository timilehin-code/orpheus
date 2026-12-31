<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\OAuthStateRepository;
use App\Repositories\PlaylistRepository;
use App\Repositories\RateLimitRepository;
use App\Services\SpotifyImporter;
use App\Services\SpotifyOAuthClient;
use App\Services\TrackSelectionFilter;
use App\Services\YouTubeImporter;
use App\Services\YouTubeOAuthClient;
use Throwable;

class ImportController
{
    public function __construct(
        private PlaylistRepository $playlists,
        private OAuthStateRepository $states,
        private RateLimitRepository $rateLimits,
        private SpotifyOAuthClient $spotifyOauth,
        private SpotifyImporter $spotifyImporter,
        private YouTubeOAuthClient $youtubeOauth,
        private YouTubeImporter $youtubeImporter
    ) {}

    public function startSpotify(): void
    {
        if (!$this->checkRateLimit('import_spotify')) {
            return;
        }

        $input = $this->readJsonBody();
        if ($input === null) {
            return;
        }

        $resolved = $this->resolveCompletedPlaylist(trim((string) ($input['slug'] ?? '')));
        if ($resolved === null) {
            return;
        }

        $options = $this->readImportOptions($input);
        if ($options === null) {
            return;
        }

        ['slug' => $slug, 'playlist' => $playlist, 'tracks' => $tracks] = $resolved;
        ['skip_duplicates' => $skipDuplicates, 'selected_positions' => $selectedPositions] = $options;

        $filtered = TrackSelectionFilter::filterForImport(
            $tracks,
            'spotify',
            $selectedPositions,
            $skipDuplicates
        );

        $readyCount = count($filtered['tracks']);
        if ($readyCount === 0) {
            $error = ($selectedPositions !== null)
                ? 'Select at least 1 matched song to import.'
                : 'No tracks in this playlist have a Spotify match to import.';
            $this->json(['error' => $error], 422);
            return;
        }

        $playlistTitle = $this->resolvePlaylistTitle($input, $playlist, 100);
        // Strict boolean check so string "false" is never treated as public
        $isPublic = ($input['is_public'] ?? false) === true;

        try {
            $state = $this->states->createState(
                (int) $playlist['id'],
                $slug,
                'spotify',
                $playlistTitle,
                $isPublic,
                600,
                $skipDuplicates,
                $selectedPositions
            );
            $authUrl = $this->spotifyOauth->buildAuthorizationUrl($state, $isPublic);
        } catch (Throwable $e) {
            error_log('[Orpheus] startSpotify failed: ' . $e->getMessage());
            $this->json(['error' => 'Spotify import is not configured on the server right now.'], 500);
            return;
        }

        $this->json([
            'auth_url'           => $authUrl,
            'matched_count'      => $readyCount,
            'skipped_count'      => $filtered['skipped_unmatched'],
            'skipped_duplicates' => $filtered['skipped_duplicates'],
            'skipped_unchecked'  => $filtered['skipped_unchecked'],
            'skip_duplicates'    => $skipDuplicates,
            'is_public'          => $isPublic,
        ]);
    }

    public function spotifyCallback(): void
    {
        $rawState = trim((string) ($_GET['state'] ?? ''));
        $code = trim((string) ($_GET['code'] ?? ''));
        $error = trim((string) ($_GET['error'] ?? ''));

        $claim = $this->states->claimOrInspectState($rawState, 'spotify');

        if ($claim['action'] === 'replay') {
            $this->redirectToFrontend($claim['slug'], $claim['params']);
            return;
        }

        if ($claim['action'] === 'processing') {
            $this->redirectToFrontend($claim['slug'], [
                'import_status'   => 'processing',
                'import_platform' => 'spotify',
                'import_message'  => 'This Spotify import is already running. Wait a moment, then check your Spotify library.',
            ]);
            return;
        }

        if ($claim['action'] !== 'claimed') {
            $this->redirectToFrontend(null, [
                'import_status'   => 'error',
                'import_platform' => 'spotify',
                'import_message'  => 'That Spotify import session expired or was invalid. Please try again.',
            ]);
            return;
        }

        $stateId = $claim['id'];
        $slug = $claim['slug'];

        if ($error !== '') {
            if ($error === 'access_denied') {
                $this->finishAndRedirect($stateId, 'failed', $slug, [
                    'import_status'   => 'cancelled',
                    'import_platform' => 'spotify',
                    'import_message'  => 'Spotify import was cancelled. Nothing was added to your account.',
                ]);
                return;
            }

            $safeCode = preg_match('/^[a-z0-9_]{1,40}$/i', $error) ? $error : 'unknown_error';
            $this->finishAndRedirect($stateId, 'failed', $slug, [
                'import_status'   => 'error',
                'import_platform' => 'spotify',
                'import_message'  => "Spotify returned an error ({$safeCode}). Please try again.",
            ]);
            return;
        }

        if ($code === '') {
            $this->finishAndRedirect($stateId, 'failed', $slug, [
                'import_status'   => 'error',
                'import_platform' => 'spotify',
                'import_message'  => 'Missing authorization code from Spotify. Please try again.',
            ]);
            return;
        }

        $accessToken = null;

        try {
            $storedPositions = $this->decodeStoredPositions($claim['selected_positions_json'] ?? null);
            if (!$storedPositions['valid']) {
                $this->finishAndRedirect($stateId, 'failed', $slug, [
                    'import_status'   => 'error',
                    'import_platform' => 'spotify',
                    'import_message'  => 'Stored track selection was invalid. Please start the import again.',
                ]);
                return;
            }

            $skipDuplicates = isset($claim['skip_duplicates']) ? (bool) $claim['skip_duplicates'] : true;
            $allTracks = $this->playlists->getTracksForPlaylist($claim['playlist_id']);
            $filtered = TrackSelectionFilter::filterForImport(
                $allTracks,
                'spotify',
                $storedPositions['positions'],
                $skipDuplicates
            );

            if (empty($filtered['tracks'])) {
                $this->finishAndRedirect($stateId, 'failed', $slug, [
                    'import_status'   => 'error',
                    'import_platform' => 'spotify',
                    'import_message'  => 'No selected Spotify tracks are available to import.',
                ]);
                return;
            }

            $token = $this->spotifyOauth->exchangeCode($code);
            $accessToken = $token['access_token'];
            unset($token);

            $result = $this->spotifyImporter->import(
                $filtered['tracks'],
                $claim['playlist_title'],
                $claim['is_public'],
                $accessToken
            );

            $safePlaylistUrl = $this->sanitizeSpotifyPlaylistUrl((string) ($result['playlist_url'] ?? ''));
            $hasTrackFailures = (int) $result['failed_count'] > 0;
            $totalSkipped = (int) $result['skipped_count']
                + $filtered['skipped_unmatched']
                + $filtered['skipped_duplicates'];

            $params = [
                'import_status'   => $hasTrackFailures ? 'partial' : 'success',
                'import_platform' => 'spotify',
                'import_added'    => (int) $result['added_count'],
                'import_skipped'  => $totalSkipped,
                'import_failed'   => (int) $result['failed_count'],
            ];

            if ($safePlaylistUrl !== null) {
                $params['import_url'] = $safePlaylistUrl;
            }
            if (!empty($result['error'])) {
                $params['import_message'] = $this->cleanMessage(
                    (string) $result['error'],
                    'Spotify import failed. Please try again.'
                );
            }

            unset($accessToken);
            $this->finishAndRedirect($stateId, 'done', $slug, $params);
        } catch (Throwable $e) {
            unset($accessToken);
            $this->finishAndRedirect($stateId, 'failed', $slug, [
                'import_status'   => 'error',
                'import_platform' => 'spotify',
                'import_message'  => $this->cleanMessage(
                    $e->getMessage(),
                    'Spotify import failed. Please try again.'
                ),
            ]);
        } finally {
            unset($accessToken);
        }
    }

    public function startYouTube(): void
    {
        if (!$this->checkRateLimit('import_youtube')) {
            return;
        }

        $input = $this->readJsonBody();
        if ($input === null) {
            return;
        }

        $resolved = $this->resolveCompletedPlaylist(trim((string) ($input['slug'] ?? '')));
        if ($resolved === null) {
            return;
        }

        $options = $this->readImportOptions($input);
        if ($options === null) {
            return;
        }

        ['slug' => $slug, 'playlist' => $playlist, 'tracks' => $tracks] = $resolved;
        ['skip_duplicates' => $skipDuplicates, 'selected_positions' => $selectedPositions] = $options;

        $filtered = TrackSelectionFilter::filterForImport(
            $tracks,
            'youtube_music',
            $selectedPositions,
            $skipDuplicates
        );

        $readyCount = count($filtered['tracks']);
        if ($readyCount === 0) {
            $error = ($selectedPositions !== null)
                ? 'Select at least 1 matched song to import.'
                : 'No tracks in this playlist have a YouTube match to import.';
            $this->json(['error' => $error], 422);
            return;
        }

        $maxTracks = $this->resolveYouTubeMaxTracks();
        $willImportCount = min($readyCount, $maxTracks);
        $cappedCount = $readyCount - $willImportCount;

        $playlistTitle = $this->resolvePlaylistTitle($input, $playlist, 150, true);
        $isPublic = ($input['is_public'] ?? false) === true;

        try {
            $state = $this->states->createState(
                (int) $playlist['id'],
                $slug,
                'youtube_music',
                $playlistTitle,
                $isPublic,
                600,
                $skipDuplicates,
                $selectedPositions
            );
            $authUrl = $this->youtubeOauth->buildAuthorizationUrl($state);
        } catch (Throwable $e) {
            error_log('[Orpheus] startYouTube failed: ' . $e->getMessage());
            $this->json(['error' => 'YouTube import is not configured on the server right now.'], 500);
            return;
        }

        $this->json([
            'auth_url'           => $authUrl,
            'matched_count'      => $readyCount,
            'will_import_count'  => $willImportCount,
            'capped_count'       => $cappedCount,
            'skipped_count'      => $filtered['skipped_unmatched'],
            'skipped_duplicates' => $filtered['skipped_duplicates'],
            'skipped_unchecked'  => $filtered['skipped_unchecked'],
            'skip_duplicates'    => $skipDuplicates,
            'max_tracks'         => $maxTracks,
            'is_public'          => $isPublic,
        ]);
    }

    public function youtubeCallback(): void
    {
        $rawState = trim((string) ($_GET['state'] ?? ''));
        $code = trim((string) ($_GET['code'] ?? ''));
        $error = trim((string) ($_GET['error'] ?? ''));

        $claim = $this->states->claimOrInspectState($rawState, 'youtube_music');

        if ($claim['action'] === 'replay') {
            $this->redirectToFrontend($claim['slug'], $claim['params']);
            return;
        }

        if ($claim['action'] === 'processing') {
            $this->redirectToFrontend($claim['slug'], [
                'import_status'   => 'processing',
                'import_platform' => 'youtube_music',
                'import_message'  => 'This YouTube import is already running. Wait a moment, then check YouTube Music.',
            ]);
            return;
        }

        if ($claim['action'] !== 'claimed') {
            $this->redirectToFrontend(null, [
                'import_status'   => 'error',
                'import_platform' => 'youtube_music',
                'import_message'  => 'That YouTube import session expired or was invalid. Please try again.',
            ]);
            return;
        }

        $stateId = $claim['id'];
        $slug = $claim['slug'];

        if ($error !== '') {
            if ($error === 'access_denied') {
                $this->finishAndRedirect($stateId, 'failed', $slug, [
                    'import_status'   => 'cancelled',
                    'import_platform' => 'youtube_music',
                    'import_message'  => 'YouTube import was cancelled. Nothing was added to your account.',
                ]);
                return;
            }

            $safeCode = preg_match('/^[a-z0-9_]{1,40}$/i', $error) ? $error : 'unknown_error';
            $this->finishAndRedirect($stateId, 'failed', $slug, [
                'import_status'   => 'error',
                'import_platform' => 'youtube_music',
                'import_message'  => "Google returned an error ({$safeCode}). Please try again.",
            ]);
            return;
        }

        if ($code === '') {
            $this->finishAndRedirect($stateId, 'failed', $slug, [
                'import_status'   => 'error',
                'import_platform' => 'youtube_music',
                'import_message'  => 'Missing authorization code from Google. Please try again.',
            ]);
            return;
        }

        $accessToken = null;
        $maxTracks = $this->resolveYouTubeMaxTracks();
        $budgetSeconds = $this->resolveYouTubeTimeoutSeconds();

        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit($budgetSeconds + 30);
        }

        try {
            $storedPositions = $this->decodeStoredPositions($claim['selected_positions_json'] ?? null);
            if (!$storedPositions['valid']) {
                $this->finishAndRedirect($stateId, 'failed', $slug, [
                    'import_status'   => 'error',
                    'import_platform' => 'youtube_music',
                    'import_message'  => 'Stored track selection was invalid. Please start the import again.',
                ]);
                return;
            }

            $skipDuplicates = isset($claim['skip_duplicates']) ? (bool) $claim['skip_duplicates'] : true;
            $allTracks = $this->playlists->getTracksForPlaylist($claim['playlist_id']);
            $filtered = TrackSelectionFilter::filterForImport(
                $allTracks,
                'youtube_music',
                $storedPositions['positions'],
                $skipDuplicates
            );

            if (empty($filtered['tracks'])) {
                $this->finishAndRedirect($stateId, 'failed', $slug, [
                    'import_status'   => 'error',
                    'import_platform' => 'youtube_music',
                    'import_message'  => 'No selected YouTube tracks are available to import.',
                ]);
                return;
            }

            $token = $this->youtubeOauth->exchangeCode($code);
            $accessToken = $token['access_token'];
            unset($token);

            $result = $this->youtubeImporter->import(
                $filtered['tracks'],
                $claim['playlist_title'],
                $claim['is_public'],
                $accessToken,
                'Imported via Orpheus.',
                $maxTracks,
                $budgetSeconds
            );

            $added = (int) $result['added_count'];
            $skipped = (int) $result['skipped_count']
                + $filtered['skipped_unmatched']
                + $filtered['skipped_duplicates'];
            $failed = (int) $result['failed_count'];
            $remaining = (int) $result['remaining_count'];
            $capped = (int) $result['capped_count'];

            $hasIssues = $failed > 0
                || $remaining > 0
                || !empty($result['timed_out'])
                || !empty($result['aborted_early']);

            $status = $hasIssues ? ($added > 0 ? 'partial' : 'error') : 'success';
            $stateStatus = $status === 'error' ? 'failed' : 'done';

            $params = [
                'import_status'    => $status,
                'import_platform'  => 'youtube_music',
                'import_added'     => $added,
                'import_skipped'   => $skipped,
                'import_failed'    => $failed,
                'import_remaining' => $remaining,
                'import_capped'    => $capped,
            ];

            if ($added > 0) {
                $safeYouTubeUrl = $this->sanitizeYouTubePlaylistUrl(
                    (string) ($result['playlist_url'] ?? ''),
                    'www.youtube.com'
                );
                $safeMusicUrl = $this->sanitizeYouTubePlaylistUrl(
                    (string) ($result['music_url'] ?? ''),
                    'music.youtube.com'
                );

                if ($safeYouTubeUrl !== null) {
                    $params['import_url'] = $safeYouTubeUrl;
                }
                if ($safeMusicUrl !== null) {
                    $params['import_music_url'] = $safeMusicUrl;
                }
            }

            if (!empty($result['error'])) {
                $params['import_message'] = $this->cleanMessage(
                    (string) $result['error'],
                    'YouTube import failed. Please try again.'
                );
            }

            unset($accessToken);
            $this->finishAndRedirect($stateId, $stateStatus, $slug, $params);
        } catch (Throwable $e) {
            unset($accessToken);
            $this->finishAndRedirect($stateId, 'failed', $slug, [
                'import_status'   => 'error',
                'import_platform' => 'youtube_music',
                'import_message'  => $this->cleanMessage(
                    $e->getMessage(),
                    'YouTube import failed. Please try again.'
                ),
            ]);
        } finally {
            unset($accessToken);
        }
    }

    private function readImportOptions(array $input): ?array
    {
        $skipDuplicates = true;
        if (array_key_exists('skip_duplicates', $input)) {
            if (!is_bool($input['skip_duplicates'])) {
                $this->json(['error' => 'skip_duplicates must be a boolean.'], 422);
                return null;
            }
            $skipDuplicates = $input['skip_duplicates'];
        }

        $selection = TrackSelectionFilter::validateSelectedPositions($input['selected_positions'] ?? null);
        if ($selection['error'] !== null) {
            $this->json(['error' => $selection['error']], 422);
            return null;
        }

        return [
            'skip_duplicates'    => $skipDuplicates,
            'selected_positions' => $selection['positions'],
        ];
    }

    private function decodeStoredPositions(?string $rawJson): array
    {
        if ($rawJson === null) {
            return ['positions' => null, 'valid' => true];
        }

        $decoded = json_decode($rawJson, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return ['positions' => null, 'valid' => false];
        }

        $check = TrackSelectionFilter::validateSelectedPositions($decoded);
        if ($check['error'] !== null) {
            return ['positions' => null, 'valid' => false];
        }

        return ['positions' => $check['positions'], 'valid' => true];
    }

    private function finishAndRedirect(
        int $stateId,
        string $stateStatus,
        string $slug,
        array $queryParams
    ): void {
        try {
            $this->states->completeState($stateId, $stateStatus, $queryParams, 180);
        } catch (Throwable) {
            // Never block the user redirect if storing the replay summary fails
        }

        $this->redirectToFrontend($slug, $queryParams);
    }

    private function checkRateLimit(string $bucket): bool
    {
        $maxRequests = max(1, (int) ($_ENV['IMPORT_RATE_LIMIT_MAX'] ?? $_ENV['RATE_LIMIT_MAX'] ?? 10));
        $windowSeconds = max(1, (int) ($_ENV['RATE_LIMIT_WINDOW'] ?? 600));
        $limit = $this->rateLimits->consume(
            $this->resolveClientIp(),
            $bucket,
            $maxRequests,
            $windowSeconds
        );

        if (!$limit['allowed']) {
            header('Retry-After: ' . $limit['retry_after']);
            $this->json([
                'error'       => 'Too many import requests. Please wait before trying again.',
                'retry_after' => $limit['retry_after'],
            ], 429);
            return false;
        }

        return true;
    }

    private function readJsonBody(): ?array
    {
        $rawBody = (string) file_get_contents('php://input');
        $input = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($input)) {
            $this->json(['error' => 'Invalid JSON request body.'], 400);
            return null;
        }

        return $input;
    }

    private function resolveCompletedPlaylist(string $slug): ?array
    {
        if (!preg_match('/^[a-f0-9]{8}$/', $slug)) {
            $this->json(['error' => 'Playlist not found.'], 404);
            return null;
        }

        $playlist = $this->playlists->findBySlug($slug);
        if ($playlist === null) {
            $this->json(['error' => 'Playlist not found.'], 404);
            return null;
        }

        if ($playlist['status'] !== 'completed') {
            $this->json(['error' => 'Wait until this playlist finishes processing before importing it.'], 409);
            return null;
        }

        return [
            'slug'     => $slug,
            'playlist' => $playlist,
            'tracks'   => $this->playlists->getTracksForPlaylist((int) $playlist['id']),
        ];
    }

    private function resolvePlaylistTitle(
        array $input,
        array $playlist,
        int $maxLength,
        bool $stripAngleBrackets = false
    ): string {
        $requestedTitle = trim((string) ($input['title'] ?? ''));
        $fallbackTitle = trim((string) ($playlist['title'] ?? 'Orpheus Playlist'));
        $raw = $requestedTitle !== '' ? $requestedTitle : $fallbackTitle;

        if ($stripAngleBrackets) {
            $raw = str_replace(['<', '>'], '', $raw);
        }

        $cleaned = mb_substr(trim($raw), 0, $maxLength);
        return $cleaned !== '' ? $cleaned : 'Orpheus Playlist';
    }

    private function resolveYouTubeMaxTracks(): int
    {
        $envLimit = (int) ($_ENV['YOUTUBE_MAX_IMPORT_TRACKS'] ?? 0);
        return max(1, min(100, $envLimit > 0 ? $envLimit : 50));
    }

    private function resolveYouTubeTimeoutSeconds(): int
    {
        $envSeconds = (int) ($_ENV['YOUTUBE_IMPORT_TIMEOUT_SECONDS'] ?? 0);
        return max(10, min(120, $envSeconds > 0 ? $envSeconds : 45));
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
        $raw = rtrim(trim((string) (getenv('FRONTEND_URL') ?: ($_ENV['FRONTEND_URL'] ?? 'http://localhost:5173'))), '/');   
        $parts = parse_url($raw);
        if (
            is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && !empty($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass'])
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
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
        ) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');
        return preg_match('#^/playlist/[a-zA-Z0-9]+$#', $path) === 1
            ? "https://open.spotify.com{$path}"
            : null;
    }

    private function sanitizeYouTubePlaylistUrl(string $url, string $allowedHost): ?string
    {
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== $allowedHost
            || ($parts['path'] ?? '') !== '/playlist'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
        ) {
            return null;
        }

        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        $listId = (string) ($query['list'] ?? '');

        return ($listId !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $listId) === 1)
            ? "https://{$allowedHost}/playlist?list={$listId}"
            : null;
    }

    private function cleanMessage(string $message, string $fallback): string
    {
        $singleLine = trim((string) preg_replace('/\s+/', ' ', $message));
        return mb_substr($singleLine !== '' ? $singleLine : $fallback, 0, 200);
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