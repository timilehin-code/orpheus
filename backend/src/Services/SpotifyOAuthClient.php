<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

class SpotifyOAuthClient
{
    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;

    public function __construct(
        ?string $clientId = null,
        ?string $clientSecret = null,
        ?string $redirectUri = null
    ) {
        $this->clientId = trim($clientId ?? (string) ($_ENV['SPOTIFY_CLIENT_ID'] ?? ''));
        $this->clientSecret = trim($clientSecret ?? (string) ($_ENV['SPOTIFY_CLIENT_SECRET'] ?? ''));
        $this->redirectUri = trim($redirectUri ?? (string) ($_ENV['SPOTIFY_REDIRECT_URI'] ?? ''));
    }

    public function buildAuthorizationUrl(string $state, bool $isPublic): string
    {
        if ($this->clientId === '' || $this->redirectUri === '') {
            throw new RuntimeException('Spotify OAuth client ID or redirect URI is not configured.');
        }
        if ($state === '') {
            throw new RuntimeException('OAuth state token is required.');
        }

        $scope = $isPublic ? 'playlist-modify-public' : 'playlist-modify-private';
        $params = [
            'response_type' => 'code',
            'client_id'     => $this->clientId,
            'scope'         => $scope,
            'redirect_uri'  => $this->redirectUri,
            'state'         => $state,
        ];

        return 'https://accounts.spotify.com/authorize?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new RuntimeException('Missing Spotify authorization code.');
        }
        if ($this->clientId === '' || $this->clientSecret === '' || $this->redirectUri === '') {
            throw new RuntimeException('Spotify OAuth credentials are not fully configured.');
        }

        $payload = http_build_query([
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => $this->redirectUri,
        ], '', '&', PHP_QUERY_RFC3986);

        $ch = curl_init('https://accounts.spotify.com/api/token');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Basic ' . base64_encode("{$this->clientId}:{$this->clientSecret}"),
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('Could not reach Spotify token endpoint: ' . ($curlError ?: 'network error'));
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("Spotify token endpoint returned invalid JSON (HTTP {$status}).");
        }

        if ($status !== 200 || empty($data['access_token'])) {
            $detail = trim((string) ($data['error_description'] ?? $data['error'] ?? 'Token exchange failed.'));
            throw new RuntimeException("Spotify authorization failed (HTTP {$status}): {$detail}");
        }

        // Stateless one-shot flow: intentionally omit refresh_token so it is never kept or logged
        return [
            'access_token' => (string) $data['access_token'],
            'expires_in'   => (int) ($data['expires_in'] ?? 3600),
            'scope'        => (string) ($data['scope'] ?? ''),
        ];
    }
}