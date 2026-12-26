<?php

declare(strict_types=1);

namespace App\Services;

use DateInterval;
use RuntimeException;
use Throwable;

class YouTubeExtractor implements PlaylistExtractorInterface
{
    private const MAX_TRACKS = 100;
    private const MAX_API_PAGES = 4;

    public function extract(string $playlistUrl): array
    {
        if (!preg_match('#(?:music\.|m\.)?youtube\.com/(?:playlist|watch)\?.*list=([a-zA-Z0-9_-]+)#i', $playlistUrl, $matches)) {
            throw new RuntimeException('Invalid YouTube or YouTube Music playlist URL.');
        }

        $listId = $matches[1];
        $apiKey = trim((string) ($_ENV['YOUTUBE_API_KEY'] ?? ''));

        return $apiKey !== ''
            ? $this->extractViaApi($listId, $apiKey)
            : $this->extractViaPage($listId);
    }

    private function extractViaApi(string $listId, string $apiKey): array
    {
        $encodedListId = urlencode($listId);
        $encodedKey = urlencode($apiKey);

        $meta = $this->httpGetJson(
            "https://www.googleapis.com/youtube/v3/playlists?part=snippet&id={$encodedListId}&key={$encodedKey}"
        );
        $snippet = $meta['items'][0]['snippet'] ?? null;
        if (!$snippet) {
            throw new RuntimeException('YouTube playlist not found or private.');
        }

        $rawItems = [];
        $pageToken = '';
        $pagesFetched = 0;
        $isTruncated = false;

        while ($pagesFetched < self::MAX_API_PAGES) {
            $pageParam = $pageToken !== '' ? '&pageToken=' . urlencode($pageToken) : '';
            $itemsRes = $this->httpGetJson(
                "https://www.googleapis.com/youtube/v3/playlistItems?part=snippet,contentDetails&maxResults=50&playlistId={$encodedListId}{$pageParam}&key={$encodedKey}"
            );
            $pagesFetched++;

            $pageItems = $itemsRes['items'] ?? [];
            $nextPageToken = (string) ($itemsRes['nextPageToken'] ?? '');

            foreach ($pageItems as $item) {
                $videoId = trim((string) ($item['contentDetails']['videoId'] ?? ''));
                $itemSnippet = $item['snippet'] ?? [];
                $rawTitle = trim((string) ($itemSnippet['title'] ?? ''));

                if ($videoId === '' || $rawTitle === '' || $rawTitle === 'Private video' || $rawTitle === 'Deleted video') {
                    continue;
                }

                if (count($rawItems) >= self::MAX_TRACKS) {
                    $isTruncated = true;
                    break 2;
                }

                $rawItems[] = $item;
            }

            if (empty($pageItems) || $nextPageToken === '') {
                break;
            }

            if (count($rawItems) >= self::MAX_TRACKS || $pagesFetched >= self::MAX_API_PAGES) {
                $isTruncated = true;
                break;
            }

            $pageToken = $nextPageToken;
        }

        $videoIds = array_values(array_map(
            static fn(array $item): string => (string) $item['contentDetails']['videoId'],
            $rawItems
        ));

        $durations = $this->fetchVideoDurations($videoIds, $encodedKey);
        $tracks = [];

        foreach ($rawItems as $item) {
            $videoId = (string) $item['contentDetails']['videoId'];
            $itemSnippet = $item['snippet'] ?? [];
            $rawTitle = trim((string) ($itemSnippet['title'] ?? ''));
            $channel = (string) ($itemSnippet['videoOwnerChannelTitle'] ?? 'Unknown Artist');
            [$artist, $title] = $this->parseArtistAndTitle($rawTitle, $channel);

            $tracks[] = [
                'title'       => $title,
                'artist'      => $artist,
                'duration_ms' => $durations[$videoId] ?? null,
                'platform_id' => $videoId,
                'cover_url'   => $itemSnippet['thumbnails']['high']['url']
                    ?? $itemSnippet['thumbnails']['medium']['url']
                    ?? $itemSnippet['thumbnails']['default']['url']
                    ?? "https://i.ytimg.com/vi/{$videoId}/hqdefault.jpg",
            ];
        }

        if (empty($tracks)) {
            throw new RuntimeException('YouTube playlist is empty or private.');
        }

        return [
            'title'        => trim((string) ($snippet['title'] ?? 'YouTube Playlist')),
            'cover_url'    => $snippet['thumbnails']['high']['url']
                ?? $snippet['thumbnails']['medium']['url']
                ?? $snippet['thumbnails']['default']['url']
                ?? ($tracks[0]['cover_url'] ?? null),
            'tracks'       => $tracks,
            'is_truncated' => $isTruncated,
        ];
    }

    private function fetchVideoDurations(array $videoIds, string $encodedKey): array
    {
        if (empty($videoIds)) {
            return [];
        }

        $map = [];
        foreach (array_chunk($videoIds, 50) as $chunk) {
            $ids = implode(',', array_map('urlencode', $chunk));
            $res = $this->httpGetJson(
                "https://www.googleapis.com/youtube/v3/videos?part=contentDetails&id={$ids}&key={$encodedKey}"
            );

            foreach ($res['items'] ?? [] as $video) {
                $iso = (string) ($video['contentDetails']['duration'] ?? '');
                if ($iso === '') {
                    continue;
                }

                try {
                    $interval = new DateInterval($iso);
                    $seconds = ($interval->d * 86400) + ($interval->h * 3600) + ($interval->i * 60) + $interval->s;
                    if ($seconds > 0) {
                        $map[$video['id']] = $seconds * 1000;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return $map;
    }

    private function extractViaPage(string $listId): array
    {
        $html = $this->httpGet('https://www.youtube.com/playlist?list=' . urlencode($listId));

        if (!preg_match('/var ytInitialData = (\{.*?\});<\/script>/s', $html, $match)) {
            throw new RuntimeException('Could not parse YouTube playlist page.');
        }

        $data = json_decode($match[1], true);
        $playlistTitle = $data['metadata']['playlistMetadataRenderer']['title'] ?? 'YouTube Playlist';

        $contents = $data['contents']['twoColumnBrowseResultsRenderer']['tabs'][0]['tabRenderer']['content']
            ['sectionListRenderer']['contents'][0]['itemSectionRenderer']['contents'][0]
            ['playlistVideoListRenderer']['contents'] ?? [];

        if (empty($contents)) {
            throw new RuntimeException('YouTube playlist is empty or private.');
        }

        $validVideos = [];
        $hasContinuation = false;

        foreach ($contents as $entry) {
            if (isset($entry['continuationItemRenderer'])) {
                $hasContinuation = true;
                continue;
            }

            $video = $entry['playlistVideoRenderer'] ?? null;
            if (!$video || empty($video['videoId'])) {
                continue;
            }

            $rawTitle = trim((string) ($video['title']['runs'][0]['text'] ?? ''));
            if ($rawTitle === '' || $rawTitle === 'Private video' || $rawTitle === 'Deleted video') {
                continue;
            }

            $validVideos[] = $video;
        }

        $isTruncated = count($validVideos) > self::MAX_TRACKS || $hasContinuation;
        $tracks = [];

        foreach (array_slice($validVideos, 0, self::MAX_TRACKS) as $video) {
            $videoId = (string) $video['videoId'];
            $rawTitle = trim((string) ($video['title']['runs'][0]['text'] ?? 'Unknown Title'));
            $channel = (string) ($video['shortBylineText']['runs'][0]['text'] ?? 'Unknown Artist');
            [$artist, $title] = $this->parseArtistAndTitle($rawTitle, $channel);
            $seconds = isset($video['lengthSeconds']) && is_numeric($video['lengthSeconds'])
                ? (int) $video['lengthSeconds']
                : 0;

            $tracks[] = [
                'title'       => $title,
                'artist'      => $artist,
                'duration_ms' => $seconds > 0 ? $seconds * 1000 : null,
                'platform_id' => $videoId,
                'cover_url'   => "https://i.ytimg.com/vi/{$videoId}/hqdefault.jpg",
            ];
        }

        if (empty($tracks)) {
            throw new RuntimeException('YouTube playlist is empty or private.');
        }

        return [
            'title'        => trim((string) $playlistTitle),
            'cover_url'    => $tracks[0]['cover_url'] ?? null,
            'tracks'       => $tracks,
            'is_truncated' => $isTruncated,
        ];
    }

    private function parseArtistAndTitle(string $rawTitle, string $rawChannel): array
    {
        $isTopicChannel = (bool) preg_match('/\s*-\s*Topic$/i', $rawChannel);
        $cleanChannel = trim((string) preg_replace('/\s*-\s*Topic$/i', '', $rawChannel));

        // If uploaded by a third-party channel and formatted as "Artist - Song Title"
        if (!$isTopicChannel && preg_match('/^(.+?)\s+[-–—]\s+(.+)$/u', $rawTitle, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        return [$cleanChannel ?: 'Unknown Artist', $rawTitle];
    }

    private function httpGetJson(string $url): array
    {
        return json_decode($this->httpGet($url), true) ?? [];
    }

    private function httpGet(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => ['Accept-Language: en-US,en;q=0.9'],
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        ]);

        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $status !== 200) {
            throw new RuntimeException("YouTube request failed with HTTP {$status}.");
        }

        return (string) $response;
    }
}