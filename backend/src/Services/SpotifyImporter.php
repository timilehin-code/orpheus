<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

class SpotifyImporter
{
    private const API_BASE = 'https://api.spotify.com/v1';
    private const MAX_ITEMS_PER_REQUEST = 100;

    public function import(
        array $tracks,
        string $playlistTitle,
        bool $isPublic,
        string $accessToken,
        string $description = 'Imported via Orpheus.'
    ): array {
        if ($accessToken === '') {
            throw new RuntimeException('Missing Spotify access token.');
        }

        $uris = [];
        $skippedCount = 0;

        foreach ($tracks as $track) {
            $spotifyId = (string) ($track['spotify_id'] ?? '');
            if ($spotifyId !== '' && preg_match('/^[a-zA-Z0-9]+$/', $spotifyId)) {
                $uris[] = "spotify:track:{$spotifyId}";
            } else {
                $skippedCount++;
            }
        }

        if (empty($uris)) {
            throw new RuntimeException('No tracks in this playlist have a Spotify match to import.');
        }

        $cleanTitle = mb_substr(trim($playlistTitle), 0, 100);
        if ($cleanTitle === '') {
            $cleanTitle = 'Orpheus Playlist';
        }
        $cleanDescription = mb_substr(trim($description), 0, 300);

        $created = $this->postJson(
            self::API_BASE . '/me/playlists',
            [
                'name'        => $cleanTitle,
                'description' => $cleanDescription,
                'public'      => $isPublic,
            ],
            $accessToken
        );

        $playlistId = (string) ($created['id'] ?? '');
        if ($playlistId === '' || !preg_match('/^[a-zA-Z0-9]+$/', $playlistId)) {
            throw new RuntimeException('Spotify created a playlist response without a valid ID.');
        }

        $playlistUrl = (string) ($created['external_urls']['spotify'] ?? "https://open.spotify.com/playlist/{$playlistId}");
        $addedCount = 0;
        $failedCount = 0;
        $lastError = null;

        foreach (array_chunk($uris, self::MAX_ITEMS_PER_REQUEST) as $batch) {
            try {
                $this->postJson(
                    self::API_BASE . "/playlists/{$playlistId}/items",
                    ['uris' => $batch],
                    $accessToken
                );
                $addedCount += count($batch);
            } catch (RuntimeException $e) {
                $failedCount += count($batch);
                $lastError = $e->getMessage();
            }
        }

        return [
            'playlist_id'   => $playlistId,
            'playlist_url'  => $playlistUrl,
            'added_count'   => $addedCount,
            'skipped_count' => $skippedCount,
            'failed_count'  => $failedCount,
            'error'         => $lastError,
        ];
    }

    private function postJson(string $url, array $body, string $accessToken): array
    {
        $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new RuntimeException('Could not encode Spotify request payload.');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $encoded,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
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
            throw new RuntimeException('Could not reach Spotify API: ' . ($curlError ?: 'network error'));
        }

        $data = json_decode((string) $raw, true);
        if ($status >= 200 && $status < 300) {
            return is_array($data) ? $data : [];
        }

        if ($status === 401) {
            throw new RuntimeException('Spotify authorization expired or was rejected.');
        }

        if ($status === 403) {
            throw new RuntimeException(
                'Spotify denied playlist creation. Confirm your account is allowlisted in User Management and approved the playlist permission.'
            );
        }

        if ($status === 429) {
            throw new RuntimeException('Spotify rate limit reached. Please wait a moment and try again.');
        }

        $apiMessage = is_array($data) ? trim((string) ($data['error']['message'] ?? '')) : '';
        $suffix = $apiMessage !== '' ? ": {$apiMessage}" : '.';
        throw new RuntimeException("Spotify API error (HTTP {$status}){$suffix}");
    }
}