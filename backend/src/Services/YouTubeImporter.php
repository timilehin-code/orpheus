<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

class YouTubeImporter
{
    private const API_BASE = 'https://www.googleapis.com/youtube/v3';
    private const DEFAULT_MAX_TRACKS = 50;
    private const DEFAULT_MAX_SECONDS = 45;
    private const RETRYABLE_STATUSES = [409, 500, 502, 503, 504];

    private const FATAL_REASONS = [
        'quotaExceeded',
        'dailyLimitExceeded',
        'dailyLimitExceededUnreg',
        'userRateLimitExceeded',
        'rateLimitExceeded',
        'insufficientPermissions',
        'accessNotConfigured',
        'forbidden',
        'channelClosed',
        'accountSuspended',
        'youtubeSignupRequired',
        'playlistNotFound',
        'playlistItemsNotAccessible',
    ];

    public function import(
        array $tracks,
        string $playlistTitle,
        bool $isPublic,
        string $accessToken,
        string $description = 'Imported via Orpheus.',
        ?int $maxTracks = null,
        ?int $maxSeconds = null
    ): array {
        if ($accessToken === '') {
            throw new RuntimeException('Missing Google access token.');
        }

        $matchedIds = [];
        $skippedCount = 0;

        foreach ($tracks as $track) {
            $videoId = (string) ($track['youtube_music_id'] ?? '');
            if ($videoId !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $videoId)) {
                $matchedIds[] = $videoId;
            } else {
                $skippedCount++;
            }
        }

        if (empty($matchedIds)) {
            throw new RuntimeException('No tracks in this playlist have a YouTube match to import.');
        }

        $envLimit = (int) ($_ENV['YOUTUBE_MAX_IMPORT_TRACKS'] ?? 0);
        $limit = $maxTracks ?? ($envLimit > 0 ? $envLimit : self::DEFAULT_MAX_TRACKS);
        $limit = max(1, min(100, $limit));

        $envSeconds = (int) ($_ENV['YOUTUBE_IMPORT_TIMEOUT_SECONDS'] ?? 0);
        $budgetSeconds = $maxSeconds ?? ($envSeconds > 0 ? $envSeconds : self::DEFAULT_MAX_SECONDS);
        $budgetSeconds = max(10, min(120, $budgetSeconds));
        $deadline = microtime(true) + $budgetSeconds;

        $toProcess = array_slice($matchedIds, 0, $limit);
        $cappedCount = count($matchedIds) - count($toProcess);

        $cleanTitle = $this->sanitizeText($playlistTitle, 150, 'Orpheus Playlist');
        $cleanDescription = $this->sanitizeText($description, 5000, 'Imported via Orpheus.');

        $created = $this->createPlaylist($cleanTitle, $cleanDescription, $isPublic, $accessToken);
        $playlistId = (string) ($created['id'] ?? '');

        if ($playlistId === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $playlistId)) {
            throw new RuntimeException('YouTube created a playlist response without a valid ID.');
        }

        $addedCount = 0;
        $failedCount = 0;
        $remainingCount = 0;
        $timedOut = false;
        $abortedEarly = false;
        $lastError = null;

        foreach ($toProcess as $index => $videoId) {
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                $remainingCount = count($toProcess) - $index;
                $lastError = 'Stopped early before server timeout. Already-added songs were kept in your playlist.';
                break;
            }

            $result = $this->insertPlaylistItem($playlistId, $videoId, $accessToken, $deadline);

            if ($result['outcome'] === 'added') {
                $addedCount++;
                continue;
            }

            if ($result['outcome'] === 'abort') {
                $abortedEarly = true;
                $remainingCount = count($toProcess) - $index;
                $lastError = $result['message'];
                break;
            }

            $failedCount++;
            if ($result['message'] !== null) {
                $lastError = $result['message'];
            }
        }

        return [
            'playlist_id'     => $playlistId,
            'playlist_url'    => "https://www.youtube.com/playlist?list={$playlistId}",
            'music_url'       => "https://music.youtube.com/playlist?list={$playlistId}",
            'added_count'     => $addedCount,
            'skipped_count'   => $skippedCount,
            'failed_count'    => $failedCount,
            'remaining_count' => $remainingCount,
            'capped_count'    => $cappedCount,
            'max_tracks'      => $limit,
            'timed_out'       => $timedOut,
            'aborted_early'   => $abortedEarly,
            'error'           => $lastError,
        ];
    }

    private function createPlaylist(
        string $title,
        string $description,
        bool $isPublic,
        string $accessToken
    ): array {
        $res = $this->executePost(
            self::API_BASE . '/playlists?part=snippet,status',
            [
                'snippet' => [
                    'title'       => $title,
                    'description' => $description,
                ],
                'status' => [
                    'privacyStatus' => $isPublic ? 'public' : 'private',
                ],
            ],
            $accessToken,
            8,
            15
        );

        if ($res['curl_error'] !== null) {
            throw new RuntimeException('Could not reach YouTube API: ' . $res['curl_error']);
        }

        if ($res['status'] >= 200 && $res['status'] < 300) {
            return $res['data'] ?? [];
        }

        [$reason, $apiMessage] = $this->extractErrorDetails($res['data']);
        throw new RuntimeException($this->formatApiError($res['status'], $reason, $apiMessage, 'create'));
    }

    private function insertPlaylistItem(
        string $playlistId,
        string $videoId,
        string $accessToken,
        float $deadline
    ): array {
        $body = [
            'snippet' => [
                'playlistId' => $playlistId,
                'resourceId' => [
                    'kind'    => 'youtube#video',
                    'videoId' => $videoId,
                ],
            ],
        ];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $res = $this->executePost(
                self::API_BASE . '/playlistItems?part=snippet',
                $body,
                $accessToken,
                8,
                12
            );

            if ($res['status'] >= 200 && $res['status'] < 300) {
                return ['outcome' => 'added', 'message' => null];
            }

            // Do not retry on cURL timeout/network error so we don't duplicate an accepted insert
            if ($res['curl_error'] !== null) {
                return [
                    'outcome' => 'skip',
                    'message' => 'A network hiccup interrupted adding one or more tracks.',
                ];
            }

            $status = $res['status'];
            [$reason, $apiMessage] = $this->extractErrorDetails($res['data']);

            if (
                $attempt === 0
                && in_array($status, self::RETRYABLE_STATUSES, true)
                && (microtime(true) + 1.0) < $deadline
            ) {
                usleep(350000);
                continue;
            }

            if ($status === 401 || in_array($reason, self::FATAL_REASONS, true)) {
                return [
                    'outcome' => 'abort',
                    'message' => $this->formatApiError($status, $reason, $apiMessage, 'item'),
                ];
            }

            if ($status === 403 && !in_array($reason, ['videoForbidden', 'videoDeleted'], true)) {
                return [
                    'outcome' => 'abort',
                    'message' => $this->formatApiError($status, $reason, $apiMessage, 'item'),
                ];
            }

            return [
                'outcome' => 'skip',
                'message' => $this->formatApiError($status, $reason, $apiMessage, 'item'),
            ];
        }

        return ['outcome' => 'skip', 'message' => 'Could not add one or more tracks to YouTube.'];
    }

    private function executePost(
        string $url,
        array $body,
        string $accessToken,
        int $connectTimeout,
        int $timeout
    ): array {
        $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new RuntimeException('Could not encode YouTube request payload.');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $encoded,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => [
                "Authorization: Bearer {$accessToken}",
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return [
                'status'     => 0,
                'data'       => null,
                'curl_error' => $curlError !== '' ? $curlError : 'network error',
            ];
        }

        $decoded = json_decode((string) $raw, true);

        return [
            'status'     => $status,
            'data'       => is_array($decoded) ? $decoded : null,
            'curl_error' => null,
        ];
    }

    private function extractErrorDetails(?array $data): array
    {
        $reason = (string) ($data['error']['errors'][0]['reason'] ?? '');
        $rawMessage = (string) ($data['error']['message'] ?? '');
        $cleanMessage = mb_substr(trim((string) preg_replace('/\s+/', ' ', $rawMessage)), 0, 160);

        return [$reason, $cleanMessage];
    }

    private function formatApiError(
        int $status,
        string $reason,
        string $apiMessage,
        string $context
    ): string {
        if ($status === 401) {
            return 'YouTube authorization expired or was rejected.';
        }

        return match ($reason) {
            'quotaExceeded', 'dailyLimitExceeded', 'dailyLimitExceededUnreg' => $context === 'create'
                ? 'YouTube daily API quota reached. Try again after the quota resets.'
                : 'YouTube daily API quota reached. Already-added songs were kept in your playlist.',
            'youtubeSignupRequired' => 'This Google account does not have a YouTube channel yet. Open YouTube once to create a channel, then retry.',
            'insufficientPermissions' => 'YouTube permission was missing. Re-run the import and approve YouTube access.',
            'accessNotConfigured' => 'YouTube Data API v3 is not enabled for this Google Cloud project.',
            'userRateLimitExceeded', 'rateLimitExceeded' => 'YouTube rate limit reached. Already-added songs were kept in your playlist.',
            'channelClosed', 'accountSuspended' => 'This YouTube channel is unavailable or suspended.',
            'playlistNotFound' => 'The target YouTube playlist could not be found.',
            'playlistItemsNotAccessible' => 'YouTube blocked adding tracks to this playlist.',
            'videoNotFound' => 'One or more videos are no longer available on YouTube.',
            'videoForbidden', 'videoDeleted' => 'One or more videos cannot be added due to YouTube restrictions.',
            default => "YouTube API error (HTTP {$status})" . ($apiMessage !== '' ? ": {$apiMessage}" : '.'),
        };
    }

    private function sanitizeText(string $text, int $maxLength, string $fallback): string
    {
        // YouTube rejects '<' and '>' in playlist titles and descriptions
        $cleaned = str_replace(['<', '>'], '', $text);
        $cleaned = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $cleaned);
        $cleaned = mb_substr(trim($cleaned), 0, $maxLength);

        return $cleaned !== '' ? $cleaned : $fallback;
    }
}