<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

class YouTubeOAuthClient
{
    private const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const YOUTUBE_SCOPE = 'https://www.googleapis.com/auth/youtube';

    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;

    public function __construct(
        ?string $clientId = null,
        ?string $clientSecret = null,
        ?string $redirectUri = null
    ) {
        $this->clientId = trim($clientId ?? (string) ($_ENV['GOOGLE_CLIENT_ID'] ?? ''));
        $this->clientSecret = trim($clientSecret ?? (string) ($_ENV['GOOGLE_CLIENT_SECRET'] ?? ''));
        $this->redirectUri = trim($redirectUri ?? (string) ($_ENV['GOOGLE_REDIRECT_URI'] ?? ''));
    }

    public function buildAuthorizationUrl(string $state): string
    {
        if ($this->clientId === '' || $this->redirectUri === '') {
            throw new RuntimeException('Google OAuth client ID or redirect URI is not configured.');
        }
        if ($state === '') {
            throw new RuntimeException('OAuth state token is required.');
        }

        $params = [
            'client_id'              => $this->clientId,
            'redirect_uri'           => $this->redirectUri,
            'response_type'          => 'code',
            'scope'                  => self::YOUTUBE_SCOPE,
            'access_type'            => 'online',
            'include_granted_scopes' => 'false',
            'prompt'                 => 'select_account',
            'state'                  => $state,
        ];

        return self::AUTH_ENDPOINT . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function exchangeCode(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new RuntimeException('Missing Google authorization code.');
        }
        if ($this->clientId === '' || $this->clientSecret === '' || $this->redirectUri === '') {
            throw new RuntimeException('Google OAuth credentials are not fully configured.');
        }

        $payload = http_build_query([
            'code'          => $code,
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri'  => $this->redirectUri,
            'grant_type'    => 'authorization_code',
        ], '', '&', PHP_QUERY_RFC3986);

        $ch = curl_init(self::TOKEN_ENDPOINT);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('Could not reach Google token endpoint: ' . ($curlError ?: 'network error'));
        }

        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("Google token endpoint returned invalid JSON (HTTP {$status}).");
        }

        if ($status !== 200 || empty($data['access_token'])) {
            $detail = trim((string) ($data['error_description'] ?? $data['error'] ?? 'Token exchange failed.'));
            throw new RuntimeException("Google authorization failed (HTTP {$status}): {$detail}");
        }

        // Stateless one-shot flow: keep only the short-lived access token in memory
        return [
            'access_token' => (string) $data['access_token'],
            'expires_in'   => (int) ($data['expires_in'] ?? 3600),
            'scope'        => (string) ($data['scope'] ?? ''),
        ];
    }
}