<?php

declare(strict_types=1);

namespace App\Services;

use CurlHandle;

class TrackMatcher
{
    private const CONNECT_TIMEOUT = 5;
    private const REQUEST_TIMEOUT = 8;
    private const APPLE_MIN_INTERVAL_SECONDS = 0.20;
    private const MAX_INLINE_RETRY_AFTER = 3;
    private const DEFAULT_429_COOLDOWN_SECONDS = 15.0;
    private const MAX_429_COOLDOWN_SECONDS = 30.0;
    private const SPOTIFY_TOKEN_RETRY_COOLDOWN = 60;
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36';

    private ?string $spotifyToken = null;
    private int $spotifyTokenExpiresAt = 0;
    private int $spotifyTokenFailedUntil = 0;

    private float $lastAppleRequestAt = 0.0;

    /** @var array<string, float> */
    private array $hostCooldownUntil = [];

    /** @var array<string, CurlHandle> */
    private array $handles = [];

    public static function buildCacheKey(string $artist, string $title): string
    {
        $normArtist = strtolower(self::cleanArtist($artist));
        $normTitle = strtolower(self::cleanText($title));
        return hash('sha256', "{$normArtist}|{$normTitle}");
    }

    public static function cleanText(string $text): string
    {
        $text = preg_replace('/[\(\[].*?(feat|ft|official|video|audio|lyrics|visualizer|from|remaster).*?[\)\]]/i', '', $text);
        return trim((string) preg_replace('/\s+/', ' ', (string) $text));
    }

    public static function cleanArtist(string $artist): string
    {
        $artist = preg_replace('/\s*-\s*Topic$/i', '', $artist);
        // Split only on commas or featured credits so bands like "King Gizzard & The Lizard Wizard" stay intact
        $parts = preg_split('/,|(?:\s+(?:feat\.|ft\.|with)\s+)/i', (string) $artist);
        return trim((string) ($parts[0] ?? $artist));
    }

    public function matchTrack(array $track, string $sourcePlatform): array
    {
        $ids = [
            'spotify_id'       => $sourcePlatform === 'spotify' ? $track['platform_id'] : null,
            'apple_music_id'   => $sourcePlatform === 'apple_music' ? $track['platform_id'] : null,
            'youtube_music_id' => $sourcePlatform === 'youtube_music' ? $track['platform_id'] : null,
            'cover_url'        => $track['cover_url'] ?? null,
        ];

        $cleanTitle = self::cleanText((string) $track['title']);
        $cleanArtist = self::cleanArtist((string) $track['artist']);
        $durationMs = isset($track['duration_ms']) ? (int) $track['duration_ms'] : null;

        $requests = [];

        if ($ids['apple_music_id'] === null && !$this->isHostCoolingDown('apple_music')) {
            $query = urlencode(trim("{$cleanArtist} {$cleanTitle}"));
            $requests['apple_music'] = [
                'url'     => "https://itunes.apple.com/search?term={$query}&media=music&entity=song&limit=5",
                'headers' => [],
            ];
        }

        if ($ids['youtube_music_id'] === null && !$this->isHostCoolingDown('youtube_music')) {
            $query = urlencode(trim("{$cleanArtist} {$cleanTitle} audio"));
            $requests['youtube_music'] = [
                'url'     => "https://www.youtube.com/results?search_query={$query}",
                'headers' => [],
            ];
        }

        if ($ids['spotify_id'] === null && !$this->isHostCoolingDown('spotify')) {
            $token = $this->getSpotifyToken();
            if ($token !== null) {
                $query = urlencode(trim("track:{$cleanTitle} artist:{$cleanArtist}"));
                $requests['spotify'] = [
                    'url'     => "https://api.spotify.com/v1/search?q={$query}&type=track&limit=5",
                    'headers' => ["Authorization: Bearer {$token}"],
                ];
            }
        }

        if (empty($requests)) {
            return $ids;
        }

        if (isset($requests['apple_music'])) {
            $this->paceAppleRequest();
        }

        $responses = $this->httpGetMulti($requests);

        $retryRequests = [];
        $maxRetryWait = 0;

        foreach ($responses as $key => $resp) {
            if ($resp['status'] === 429) {
                $retryAfter = $resp['retry_after'];
                if ($retryAfter !== null && $retryAfter > self::MAX_INLINE_RETRY_AFTER) {
                    $this->setHostCooldown($key, (float) $retryAfter);
                    continue;
                }

                $wait = $retryAfter !== null ? max(1, $retryAfter) : 1;
                $maxRetryWait = max($maxRetryWait, $wait);
                $retryRequests[$key] = $requests[$key];
            } elseif ($key === 'spotify' && $resp['status'] === 401 && $this->spotifyToken !== null) {
                // Token expired mid-run; clear and refresh once
                $this->spotifyToken = null;
                $this->spotifyTokenExpiresAt = 0;
                $newToken = $this->getSpotifyToken();
                if ($newToken !== null) {
                    $retryRequests['spotify'] = [
                        'url'     => $requests['spotify']['url'],
                        'headers' => ["Authorization: Bearer {$newToken}"],
                    ];
                }
            }
        }

        if (!empty($retryRequests)) {
            if ($maxRetryWait > 0) {
                usleep($maxRetryWait * 1_000_000);
            }
            if (isset($retryRequests['apple_music'])) {
                $this->lastAppleRequestAt = microtime(true);
            }

            $retryResponses = $this->httpGetMulti($retryRequests);
            foreach ($retryResponses as $key => $resp) {
                $responses[$key] = $resp;
                if ($resp['status'] === 429) {
                    $cooldown = ($resp['retry_after'] !== null && $resp['retry_after'] > 0)
                        ? (float) $resp['retry_after']
                        : self::DEFAULT_429_COOLDOWN_SECONDS;
                    $this->setHostCooldown($key, $cooldown);
                }
            }
        }

        // Keep original cover_url precedence: source -> Apple Music -> Spotify
        if (isset($responses['apple_music']) && $this->isUsableResponse($responses['apple_music'])) {
            $appleMatch = $this->parseAppleMusicResults(
                $responses['apple_music']['body'],
                $cleanTitle,
                $cleanArtist,
                $durationMs
            );
            if ($appleMatch !== null) {
                $ids['apple_music_id'] = $appleMatch['id'];
                $ids['cover_url'] ??= $appleMatch['cover_url'];
            }
        }

        if (isset($responses['youtube_music']) && $this->isUsableResponse($responses['youtube_music'])) {
            $ids['youtube_music_id'] = $this->parseYouTubeResults(
                $responses['youtube_music']['body'],
                $cleanTitle,
                $cleanArtist,
                $durationMs
            );
        }

        if (isset($responses['spotify']) && $this->isUsableResponse($responses['spotify'])) {
            $spotifyMatch = $this->parseSpotifyResults(
                $responses['spotify']['body'],
                $cleanTitle,
                $cleanArtist,
                $durationMs
            );
            if ($spotifyMatch !== null) {
                $ids['spotify_id'] = $spotifyMatch['id'];
                $ids['cover_url'] ??= $spotifyMatch['cover_url'];
            }
        }

        return $ids;
    }

    private function parseAppleMusicResults(string $json, string $title, string $artist, ?int $durationMs): ?array
    {
        $data = json_decode($json, true);

        $best = null;
        $bestScore = 0.0;

        foreach ($data['results'] ?? [] as $item) {
            $candTitle = self::cleanText((string) ($item['trackName'] ?? ''));
            $candArtist = self::cleanArtist((string) ($item['artistName'] ?? ''));
            $candDuration = isset($item['trackTimeMillis']) ? (int) $item['trackTimeMillis'] : null;

            $score = $this->scoreCandidate($title, $artist, $durationMs, $candTitle, $candArtist, $candDuration);
            if ($score > $bestScore && $score >= 65.0) {
                $bestScore = $score;
                $art = (string) ($item['artworkUrl100'] ?? '');
                $best = [
                    'id'        => (string) $item['trackId'],
                    'cover_url' => $art !== '' ? str_replace('100x100bb', '300x300bb', $art) : null,
                ];
            }
        }

        return $best;
    }

    private function parseYouTubeResults(string $html, string $title, string $artist, ?int $durationMs): ?string
    {
        if (!preg_match('/var ytInitialData = (\{.*?\});<\/script>/s', $html, $match)) {
            return null;
        }

        $data = json_decode($match[1], true);
        $videos = [];
        $this->collectYouTubeVideos($data, $videos);

        $bestId = null;
        $bestScore = 0.0;

        foreach (array_slice($videos, 0, 6) as $video) {
            $candTitle = self::cleanText($video['title']);
            $candArtist = self::cleanArtist($video['channel']);
            $score = $this->scoreCandidate($title, $artist, $durationMs, $candTitle, $candArtist, $video['duration_ms']);

            if ($score > $bestScore && $score >= 60.0) {
                $bestScore = $score;
                $bestId = $video['id'];
            }
        }

        return $bestId;
    }

    private function parseSpotifyResults(string $json, string $title, string $artist, ?int $durationMs): ?array
    {
        $data = json_decode($json, true);

        $best = null;
        $bestScore = 0.0;

        foreach ($data['tracks']['items'] ?? [] as $item) {
            $candTitle = self::cleanText((string) ($item['name'] ?? ''));
            $candArtist = self::cleanArtist((string) ($item['artists'][0]['name'] ?? ''));
            $candDuration = isset($item['duration_ms']) ? (int) $item['duration_ms'] : null;

            $score = $this->scoreCandidate($title, $artist, $durationMs, $candTitle, $candArtist, $candDuration);
            if ($score > $bestScore && $score >= 65.0) {
                $bestScore = $score;
                $best = [
                    'id'        => (string) $item['id'],
                    'cover_url' => $item['album']['images'][0]['url'] ?? null,
                ];
            }
        }

        return $best;
    }

    private function getSpotifyToken(): ?string
    {
        $now = time();
        if ($this->spotifyToken !== null && $now < $this->spotifyTokenExpiresAt) {
            return $this->spotifyToken;
        }

        if ($now < $this->spotifyTokenFailedUntil) {
            return null;
        }

        $clientId = trim((string) ($_ENV['SPOTIFY_CLIENT_ID'] ?? ''));
        $clientSecret = trim((string) ($_ENV['SPOTIFY_CLIENT_SECRET'] ?? ''));
        if ($clientId === '' || $clientSecret === '') {
            $this->spotifyTokenFailedUntil = PHP_INT_MAX;
            return null;
        }

        $ch = curl_init('https://accounts.spotify.com/api/token');
        if ($ch === false) {
            $this->spotifyTokenFailedUntil = $now + self::SPOTIFY_TOKEN_RETRY_COOLDOWN;
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_POST            => true,
            CURLOPT_POSTFIELDS      => 'grant_type=client_credentials',
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_ENCODING        => '',
            CURLOPT_CONNECTTIMEOUT  => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT         => self::REQUEST_TIMEOUT,
            CURLOPT_HTTPHEADER      => [
                'Authorization: Basic ' . base64_encode("{$clientId}:{$clientSecret}"),
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($raw) || $status !== 200) {
            $this->spotifyTokenFailedUntil = $now + self::SPOTIFY_TOKEN_RETRY_COOLDOWN;
            return null;
        }

        $res = json_decode($raw, true);
        $token = is_array($res) ? ($res['access_token'] ?? null) : null;
        if (!is_string($token) || $token === '') {
            $this->spotifyTokenFailedUntil = $now + self::SPOTIFY_TOKEN_RETRY_COOLDOWN;
            return null;
        }

        $expiresIn = isset($res['expires_in']) ? (int) $res['expires_in'] : 3600;
        $this->spotifyToken = $token;
        $this->spotifyTokenExpiresAt = $now + max(60, $expiresIn - 60);
        $this->spotifyTokenFailedUntil = 0;

        return $this->spotifyToken;
    }

    private function scoreCandidate(
        string $title,
        string $artist,
        ?int $durationMs,
        string $candTitle,
        string $candArtist,
        ?int $candDuration
    ): float {
        similar_text(strtolower("{$artist} {$title}"), strtolower("{$candArtist} {$candTitle}"), $percent);

        if ($durationMs !== null && $candDuration !== null) {
            $diff = abs($durationMs - $candDuration);
            if ($diff > 6000) {
                $percent -= 25.0;
            } elseif ($diff <= 3000) {
                $percent += 10.0;
            }
        }

        return $percent;
    }

    private function collectYouTubeVideos(mixed $node, array &$videos): void
    {
        if (!is_array($node) || count($videos) >= 6) {
            return;
        }

        if (isset($node['videoRenderer']['videoId'])) {
            $v = $node['videoRenderer'];
            $lengthStr = (string) ($v['lengthText']['simpleText'] ?? '');
            $videos[] = [
                'id'          => (string) $v['videoId'],
                'title'       => (string) ($v['title']['runs'][0]['text'] ?? ''),
                'channel'     => (string) ($v['ownerText']['runs'][0]['text'] ?? ''),
                'duration_ms' => $this->parseDurationText($lengthStr),
            ];
            return;
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                $this->collectYouTubeVideos($child, $videos);
            }
        }
    }

    private function parseDurationText(string $text): ?int
    {
        if ($text === '' || !str_contains($text, ':')) {
            return null;
        }
        $parts = array_map('intval', explode(':', $text));
        if (count($parts) === 2) {
            return (($parts[0] * 60) + $parts[1]) * 1000;
        }
        if (count($parts) === 3) {
            return (($parts[0] * 3600) + ($parts[1] * 60) + $parts[2]) * 1000;
        }
        return null;
    }

    private function paceAppleRequest(): void
    {
        if ($this->lastAppleRequestAt > 0.0) {
            $elapsed = microtime(true) - $this->lastAppleRequestAt;
            if ($elapsed < self::APPLE_MIN_INTERVAL_SECONDS) {
                usleep((int) ((self::APPLE_MIN_INTERVAL_SECONDS - $elapsed) * 1_000_000));
            }
        }
        $this->lastAppleRequestAt = microtime(true);
    }

    private function isHostCoolingDown(string $key): bool
    {
        return isset($this->hostCooldownUntil[$key]) && microtime(true) < $this->hostCooldownUntil[$key];
    }

    private function setHostCooldown(string $key, float $seconds): void
    {
        $bounded = max(1.0, min(self::MAX_429_COOLDOWN_SECONDS, $seconds));
        $this->hostCooldownUntil[$key] = microtime(true) + $bounded;
    }

    private function isUsableResponse(array $resp): bool
    {
        return $resp['errno'] === CURLE_OK
            && $resp['status'] >= 200
            && $resp['status'] < 400
            && $resp['body'] !== '';
    }

    private function getHandle(string $key): ?CurlHandle
    {
        if (isset($this->handles[$key]) && $this->handles[$key] instanceof CurlHandle) {
            return $this->handles[$key];
        }

        $ch = curl_init();
        if ($ch === false) {
            return null;
        }

        $this->handles[$key] = $ch;
        return $ch;
    }

    /**
     * Executes per-host GET requests concurrently while reusing persistent CurlHandles.
     *
     * @param array<string, array{url: string, headers?: string[]}> $requests
     * @return array<string, array{body: string, status: int, errno: int, retry_after: ?int}>
     */
    private function httpGetMulti(array $requests): array
    {
        if (empty($requests)) {
            return [];
        }

        $mh = curl_multi_init();
        if ($mh === false) {
            return [];
        }

        $activeHandles = [];
        $handleToKey = [];
        $retryAfterByKey = [];
        $results = [];

        try {
            foreach ($requests as $key => $req) {
                $ch = $this->getHandle($key);
                if ($ch === null) {
                    continue;
                }

                $retryAfterByKey[$key] = null;
                $headers = array_merge(['Accept-Language: en-US,en;q=0.9'], $req['headers'] ?? []);

                curl_setopt_array($ch, [
                    CURLOPT_URL             => $req['url'],
                    CURLOPT_RETURNTRANSFER  => true,
                    CURLOPT_FOLLOWLOCATION  => true,
                    CURLOPT_MAXREDIRS       => 3,
                    CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
                    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_ENCODING        => '',
                    CURLOPT_CONNECTTIMEOUT  => self::CONNECT_TIMEOUT,
                    CURLOPT_TIMEOUT         => self::REQUEST_TIMEOUT,
                    CURLOPT_LOW_SPEED_LIMIT => 1024,
                    CURLOPT_LOW_SPEED_TIME  => 6,
                    CURLOPT_HTTPHEADER      => $headers,
                    CURLOPT_USERAGENT       => self::USER_AGENT,
                    CURLOPT_HEADERFUNCTION  => static function ($curl, string $header) use (&$retryAfterByKey, $key): int {
                        if (stripos($header, 'HTTP/') === 0) {
                            $retryAfterByKey[$key] = null;
                        } elseif (stripos($header, 'Retry-After:') === 0) {
                            $val = trim(substr($header, 12));
                            if (is_numeric($val)) {
                                $retryAfterByKey[$key] = max(0, (int) $val);
                            }
                        }
                        return strlen($header);
                    },
                ]);

                $activeHandles[$key] = $ch;
                $handleToKey[spl_object_id($ch)] = $key;
                curl_multi_add_handle($mh, $ch);
            }

            if (empty($activeHandles)) {
                return [];
            }

            $errnoByKey = [];
            $running = 0;

            do {
                $mrc = curl_multi_exec($mh, $running);
                while (($info = curl_multi_info_read($mh)) !== false) {
                    if ($info['msg'] === CURLMSG_DONE && isset($info['handle']) && $info['handle'] instanceof CurlHandle) {
                        $doneKey = $handleToKey[spl_object_id($info['handle'])] ?? null;
                        if ($doneKey !== null) {
                            $errnoByKey[$doneKey] = (int) $info['result'];
                        }
                    }
                }

                if ($running > 0) {
                    $selected = curl_multi_select($mh, 0.2);
                    if ($selected === -1) {
                        usleep(10_000);
                    }
                }
            } while ($running > 0 && $mrc === CURLM_OK);

            while (($info = curl_multi_info_read($mh)) !== false) {
                if ($info['msg'] === CURLMSG_DONE && isset($info['handle']) && $info['handle'] instanceof CurlHandle) {
                    $doneKey = $handleToKey[spl_object_id($info['handle'])] ?? null;
                    if ($doneKey !== null) {
                        $errnoByKey[$doneKey] = (int) $info['result'];
                    }
                }
            }

            foreach ($activeHandles as $key => $ch) {
                $body = curl_multi_getcontent($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $errno = $errnoByKey[$key] ?? ($mrc !== CURLM_OK ? CURLE_RECV_ERROR : curl_errno($ch));

                $results[$key] = [
                    'body'        => ($errno === CURLE_OK && is_string($body)) ? $body : '',
                    'status'      => $status,
                    'errno'       => $errno,
                    'retry_after' => $retryAfterByKey[$key],
                ];
            }
        } finally {
            foreach ($activeHandles as $ch) {
                // Release the per-request closure reference before reusing the handle
                curl_setopt($ch, CURLOPT_HEADERFUNCTION, static fn($curl, string $header): int => strlen($header));
                curl_multi_remove_handle($mh, $ch);
            }
            curl_multi_close($mh);
        }

        return $results;
    }
}