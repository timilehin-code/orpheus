<?php

declare(strict_types=1);

namespace App\Services;

class TrackSelectionFilter
{
    private const MAX_SELECTED_POSITIONS = 200;

    /**
     * Validates optional `selected_positions` array from JSON body.
     * Returns ['positions' => ?int[], 'error' => ?string].
     * A null `positions` value means "all matched tracks" (backward compatible).
     */
    public static function validateSelectedPositions(mixed $raw): array
    {
        if ($raw === null) {
            return ['positions' => null, 'error' => null];
        }

        if (!is_array($raw)) {
            return ['positions' => null, 'error' => 'Invalid track selection format.'];
        }

        if (count($raw) > self::MAX_SELECTED_POSITIONS) {
            return ['positions' => null, 'error' => 'Too many tracks selected in one import request.'];
        }

        $clean = [];
        foreach ($raw as $item) {
            if (!is_int($item) || $item < 0 || $item > 100000) {
                return ['positions' => null, 'error' => 'Track selection contains an invalid position.'];
            }
            $clean[$item] = true;
        }

        $positions = array_keys($clean);
        sort($positions, SORT_NUMERIC);

        return ['positions' => $positions, 'error' => null];
    }

    /**
     * Filters DB playlist tracks for a specific target platform (`spotify` or `youtube_music`).
     * Deduplication keeps the first checked occurrence in playlist order.
     */
    public static function filterForImport(
        array $tracks,
        string $platform,
        ?array $selectedPositions,
        bool $skipDuplicates
    ): array {
        $allowedSet = $selectedPositions !== null
            ? array_fill_keys($selectedPositions, true)
            : null;

        $seenIds = [];
        $seenMeta = [];

        $included = [];
        $skippedUnmatched = 0;
        $skippedUnchecked = 0;
        $skippedDuplicates = 0;

        foreach ($tracks as $index => $track) {
            $position = isset($track['position']) ? (int) $track['position'] : (int) $index;
            $platformId = self::extractValidPlatformId($track, $platform);

            if ($platformId === null) {
                $skippedUnmatched++;
                continue;
            }

            if ($allowedSet !== null && !isset($allowedSet[$position])) {
                $skippedUnchecked++;
                continue;
            }

            $idKey = "id:{$platformId}";
            $metaKey = self::buildMetaKey(
                (string) ($track['artist'] ?? ''),
                (string) ($track['title'] ?? '')
            );

            $isDuplicate = isset($seenIds[$idKey]) || ($metaKey !== null && isset($seenMeta[$metaKey]));
            if ($isDuplicate && $skipDuplicates) {
                $skippedDuplicates++;
                continue;
            }

            $seenIds[$idKey] = true;
            if ($metaKey !== null) {
                $seenMeta[$metaKey] = true;
            }

            $included[] = $track;
        }

        return [
            'tracks'             => $included,
            'skipped_unmatched'  => $skippedUnmatched,
            'skipped_unchecked'  => $skippedUnchecked,
            'skipped_duplicates' => $skippedDuplicates,
        ];
    }

    private static function extractValidPlatformId(array $track, string $platform): ?string
    {
        if ($platform === 'spotify') {
            $raw = (string) ($track['spotify_id'] ?? '');
            return preg_match('/^[a-zA-Z0-9]+$/', $raw) === 1 ? $raw : null;
        }

        if ($platform === 'youtube_music') {
            $raw = (string) ($track['youtube_music_id'] ?? '');
            return preg_match('/^[a-zA-Z0-9_-]+$/', $raw) === 1 ? $raw : null;
        }

        return null;
    }

    private static function buildMetaKey(string $artist, string $title): ?string
    {
        $normArtist = self::normalizeText($artist);
        $normTitle = self::normalizeText($title);

        if ($normTitle === '') {
            return null;
        }

        return "meta:{$normArtist}::{$normTitle}";
    }

    private static function normalizeText(string $value): string
    {
        if (class_exists('\Normalizer')) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $value = $normalized;
            }
        }

        $lower = mb_strtolower($value, 'UTF-8');
        $collapsed = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $lower);
        return trim($collapsed);
    }
}