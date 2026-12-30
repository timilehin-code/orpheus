<?php

declare(strict_types=1);

namespace App\Services;

use DateInterval;
use RuntimeException;
use Throwable;

class AppleMusicExtractor implements PlaylistExtractorInterface
{
    public function extract(string $playlistUrl): array
    {
        if (!preg_match('#music\.apple\.com/([a-z]{2})/playlist/(?:[^/]+/)?(pl\.[a-zA-Z0-9-]+)#i', $playlistUrl, $matches)) {
            throw new RuntimeException('Invalid Apple Music playlist URL.');
        }

        $storefront = strtolower($matches[1]);
        $playlistId = $matches[2];
        $url = "https://music.apple.com/{$storefront}/playlist/{$playlistId}";

        $html = $this->fetchHtml($url);

        $playlistTitle = $this->extractMetaContent($html, 'og:title') ?? 'Apple Music Playlist';
        $playlistTitle = preg_replace('/\s+-\s+Playlist\s+-\s+Apple Music$/i', '', $playlistTitle);
        $playlistCover = $this->extractMetaContent($html, 'og:image');

        $tracks = [];
        $seenIds = [];

        // 1. Parse serialized-server-data
        if (preg_match('#<script[^>]+id="serialized-server-data"[^>]*>(.*?)</script>#s', $html, $jsonMatch)) {
            $serverData = json_decode($jsonMatch[1], true);
            if (is_array($serverData)) {
                $this->collectTracks($serverData, $tracks, $seenIds);
            }
        }

        // 2. Fallback: Parse schema.org MusicPlaylist JSON-LD
        if (empty($tracks)) {
            $tracks = $this->extractFromJsonLd($html, $playlistCover);
        }

        if (empty($tracks)) {
            throw new RuntimeException('Apple Music playlist is private or empty.');
        }

        return [
            'title'     => trim((string) $playlistTitle),
            'cover_url' => $playlistCover ?? ($tracks[0]['cover_url'] ?? null),
            'tracks'    => $tracks,
        ];
    }

    private function collectTracks(mixed $node, array &$tracks, array &$seenIds): void
    {
        if (!is_array($node)) {
            return;
        }

        $kind = $node['contentDescriptor']['kind']
            ?? $node['playParams']['kind']
            ?? $node['itemKind']
            ?? null;

        $rawId = $node['contentDescriptor']['identifiers']['storeAdamID']
            ?? $node['playParams']['catalogId']
            ?? $node['playParams']['id']
            ?? $node['id']
            ?? '';

        $trackId = is_scalar($rawId) ? (string) $rawId : '';

        $title = $node['title'] ?? $node['name'] ?? null;

        $artist = $node['artistName'] ?? null;
        if (!is_string($artist) && !empty($node['subtitleLinks']) && is_array($node['subtitleLinks'])) {
            $names = array_filter(array_map(
                fn($link) => is_array($link) && is_string($link['title'] ?? null) ? $link['title'] : null,
                $node['subtitleLinks']
            ));
            if (!empty($names)) {
                $artist = implode(', ', $names);
            }
        }

        if ($kind === 'song' && $trackId !== '' && ctype_digit($trackId) && is_string($title) && is_string($artist)) {
            if (!isset($seenIds[$trackId])) {
                $seenIds[$trackId] = true;

                $rawArt = $node['artwork']['dictionary']['url']
                    ?? $node['artwork']['url']
                    ?? null;

                $coverUrl = is_string($rawArt)
                    ? str_replace(['{w}', '{h}', '{f}'], ['300', '300', 'jpg'], $rawArt)
                    : null;

                $duration = $node['durationInMillis'] ?? $node['duration'] ?? null;

                $tracks[] = [
                    'title'       => trim($title),
                    'artist'      => trim($artist),
                    'duration_ms' => is_numeric($duration) ? (int) $duration : null,
                    'platform_id' => $trackId,
                    'cover_url'   => $coverUrl,
                ];
            }
            return;
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                $this->collectTracks($child, $tracks, $seenIds);
            }
        }
    }

    private function extractFromJsonLd(string $html, ?string $defaultCover): array
    {
        if (!preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#s', $html, $matches)) {
            return [];
        }

        $tracks = [];
        foreach ($matches[1] as $rawJson) {
            $data = json_decode(trim($rawJson), true);
            if (!is_array($data) || ($data['@type'] ?? '') !== 'MusicPlaylist') {
                continue;
            }

            foreach ($data['track'] ?? [] as $item) {
                $songUrl = (string) ($item['url'] ?? '');
                if (!preg_match('#[?&]i=(\d+)#', $songUrl, $idMatch) && !preg_match('#/(\d+)(?:\?.*)?$#', $songUrl, $idMatch)) {
                    continue;
                }

                $artists = $item['byArtist'] ?? [];
                if (isset($artists['name'])) {
                    $artistName = $artists['name'];
                } elseif (is_array($artists)) {
                    $artistName = implode(', ', array_filter(array_column($artists, 'name')));
                } else {
                    $artistName = 'Unknown Artist';
                }

                $durationMs = null;
                if (!empty($item['duration']) && is_string($item['duration'])) {
                    try {
                        $iv = new DateInterval($item['duration']);
                        $durationMs = (($iv->h * 3600) + ($iv->i * 60) + $iv->s) * 1000;
                    } catch (Throwable) {
                        $durationMs = null;
                    }
                }

                $tracks[] = [
                    'title'       => trim((string) ($item['name'] ?? 'Unknown Title')),
                    'artist'      => trim($artistName ?: 'Unknown Artist'),
                    'duration_ms' => $durationMs,
                    'platform_id' => $idMatch[1],
                    'cover_url'   => $defaultCover,
                ];
            }
        }

        return $tracks;
    }

    private function extractMetaContent(string $html, string $property): ?string
    {
        $pattern = '#<meta[^>]+property=["\']' . preg_quote($property, '#') . '["\'][^>]+content=["\']([^"\']+)["\']#i';
        if (preg_match($pattern, $html, $match)) {
            return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return null;
    }

    private function fetchHtml(string $url): string
    {
        $retryableErrno = [
            CURLE_OPERATION_TIMEDOUT, // 28
            CURLE_PARTIAL_FILE,       // 18
            CURLE_GOT_NOTHING,        // 52
            CURLE_RECV_ERROR,         // 56
        ];

        $maxAttempts = 2;
        $lastError = 'Apple Music request failed.';

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new \RuntimeException('Failed to initialize cURL for Apple Music.');
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER   => true,
                CURLOPT_FOLLOWLOCATION   => true,
                CURLOPT_MAXREDIRS        => 5,
                CURLOPT_PROTOCOLS        => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS  => CURLPROTO_HTTPS,
                CURLOPT_ENCODING         => '',              // Request gzip/deflate and auto-decode
                CURLOPT_CONNECTTIMEOUT   => 10,
                CURLOPT_TIMEOUT          => 45,
                CURLOPT_LOW_SPEED_LIMIT  => 1024,            // Abort if slower than 1 KB/s...
                CURLOPT_LOW_SPEED_TIME   => 15,              // ...for 15 consecutive seconds
                CURLOPT_USERAGENT        => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                CURLOPT_HTTPHEADER       => [
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language: en-US,en;q=0.9',
                ],
                // Uncomment only if step 1 shows HTTP/2 stalling while --http1.1 finishes cleanly:
                // CURLOPT_HTTP_VERSION  => CURL_HTTP_VERSION_1_1,
            ]);

            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $totalTime = (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME);
            $bytes = (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
            curl_close($ch);

            if ($body === false || $errno !== 0) {
                $lastError = sprintf(
                    'Apple Music cURL error #%d (%s) after %.2fs (HTTP %d, %d bytes).',
                    $errno,
                    $error !== '' ? $error : 'unknown error',
                    $totalTime,
                    $httpCode,
                    $bytes
                );

                if ($attempt < $maxAttempts && in_array($errno, $retryableErrno, true)) {
                    usleep(500_000); // 0.5s backoff before retry
                    continue;
                }

                throw new \RuntimeException($lastError);
            }

            if ($httpCode < 200 || $httpCode >= 300) {
                throw new \RuntimeException("Apple Music request returned HTTP {$httpCode}.");
            }

            if (trim($body) === '') {
                throw new \RuntimeException("Apple Music returned an empty response body (HTTP {$httpCode}).");
            }

            return $body;
        }

        throw new \RuntimeException($lastError);
    }
}
