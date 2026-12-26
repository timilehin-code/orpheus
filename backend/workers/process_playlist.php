<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';

use App\Repositories\PlaylistRepository;
use App\Repositories\TrackRepository;
use App\Services\AppleMusicExtractor;
use App\Services\SpotifyExtractor;
use App\Services\TrackMatcher;
use App\Services\YouTubeExtractor;

const MAX_TRACKS_PER_PLAYLIST = 100;
const MAX_JOBS_PER_WORKER_RUN = 5;
const STALE_AFTER_SECONDS = 240;

$arg = $argv[1] ?? '--queue';
$queueMode = ($arg === '--queue' || $arg === '');
$initialId = $queueMode ? null : (int) $arg;

$context = $queueMode ? 'queue' : ($initialId > 0 ? "playlist#{$initialId}" : 'playlist#unknown');

$log = static function (string $level, string $message) use (&$context): void {
    $timestamp = date('Y-m-d H:i:s');
    $stream = $level === 'INFO' ? STDOUT : STDERR;
    fwrite($stream, "[{$timestamp}] [{$level}] [{$context}] {$message}" . PHP_EOL);
};

set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($log): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }

    $level = match ($severity) {
        E_WARNING, E_USER_WARNING       => 'WARN',
        E_NOTICE, E_USER_NOTICE         => 'NOTICE',
        E_DEPRECATED, E_USER_DEPRECATED => 'DEPRECATED',
        default                         => 'ERROR',
    };

    $log($level, "{$message} (" . basename($file) . ":{$line})");
    return true;
});

if (!$queueMode && ($initialId === null || $initialId <= 0)) {
    $log('ERROR', 'Missing or invalid playlist ID argument. Pass an integer ID or --queue.');
    exit(1);
}

$pdo = getDatabaseConnection();
$playlists = new PlaylistRepository($pdo);
$tracksRepo = new TrackRepository($pdo);
$matcher = new TrackMatcher();
$maxWorkers = max(1, (int) ($_ENV['MAX_CONCURRENT_WORKERS'] ?? 3));

$activePlaylistId = null;
$jobFinished = true;

register_shutdown_function(static function () use (&$activePlaylistId, &$jobFinished, $playlists, $log): void {
    if ($activePlaylistId === null || $jobFinished) {
        return;
    }

    $fatal = error_get_last();
    $reason = $fatal !== null
        ? "{$fatal['message']} (" . basename($fatal['file']) . ":{$fatal['line']})"
        : 'Worker terminated unexpectedly while processing tracks.';

    $log('ERROR', "Fatal shutdown: {$reason}");
    $playlists->markFailed($activePlaylistId, $reason);
    $playlists->releaseJobLock($activePlaylistId);
});

$jobsRun = 0;
$exitCode = 0;

while ($jobsRun < MAX_JOBS_PER_WORKER_RUN) {
    $playlistId = ($jobsRun === 0 && $initialId !== null)
        ? $initialId
        : $playlists->claimQueuedForDispatch($maxWorkers, STALE_AFTER_SECONDS);

    if ($playlistId === null) {
        break;
    }

    $context = "playlist#{$playlistId}";
    if (!$playlists->acquireJobLock($playlistId)) {
        $log('INFO', 'Skipped: already locked by another worker.');
        if ($jobsRun === 0 && $initialId !== null) {
            break;
        }
        continue;
    }

    $activePlaylistId = $playlistId;
    $jobFinished = false;
    $startedAt = microtime(true);
    set_time_limit(300);

    try {
        $playlist = $playlists->findById($playlistId);
        if ($playlist === null) {
            $log('ERROR', 'Playlist record not found in database.');
            if ($jobsRun === 0 && $initialId !== null) {
                $exitCode = 1;
            }
            continue;
        }

        if ($playlist['status'] !== 'processing') {
            $playlists->markProcessing($playlistId);
        }

        $context = "playlist#{$playlistId} slug={$playlist['slug']} platform={$playlist['source_platform']}";
        $log('INFO', "Started processing {$playlist['source_url']}");

        $extractor = match ($playlist['source_platform']) {
            'spotify'       => new SpotifyExtractor(),
            'apple_music'   => new AppleMusicExtractor(),
            'youtube_music' => new YouTubeExtractor(),
            default         => throw new RuntimeException("Unsupported platform: {$playlist['source_platform']}"),
        };

        $extracted = $extractor->extract($playlist['source_url']);
        $rawCount = count($extracted['tracks']);

        // Spotify's public embed endpoint silently caps playlists at 100 tracks
        $isTruncated = !empty($extracted['is_truncated'])
            || $rawCount > MAX_TRACKS_PER_PLAYLIST
            || ($playlist['source_platform'] === 'spotify' && $rawCount >= MAX_TRACKS_PER_PLAYLIST);

        $items = array_slice($extracted['tracks'], 0, MAX_TRACKS_PER_PLAYLIST);
        $total = count($items);

        $playlists->setProgress($playlistId, 0, $total, $isTruncated);

        $cacheHits = 0;
        $newlyMatched = 0;

        foreach ($items as $index => $item) {
            $key = $tracksRepo->buildNormalizedKey($item['artist'], $item['title']);
            $cached = $tracksRepo->findByNormalizedKey($key);

            if ($cached !== null) {
                $trackId = (int) $cached['id'];
                $cacheHits++;
            } else {
                $matched = $matcher->matchTrack($item, $playlist['source_platform']);
                $trackId = $tracksRepo->create([
                    'title'            => $item['title'],
                    'artist'           => $item['artist'],
                    'cover_url'        => $matched['cover_url'],
                    'normalized_key'   => $key,
                    'duration_ms'      => $item['duration_ms'],
                    'spotify_id'       => $matched['spotify_id'],
                    'apple_music_id'   => $matched['apple_music_id'],
                    'youtube_music_id' => $matched['youtube_music_id'],
                ]);
                $newlyMatched++;
            }

            $playlists->attachTrack($playlistId, $trackId, $index + 1);

            $processed = $index + 1;
            if ($processed === 1 || $processed % 5 === 0 || $processed === $total) {
                $playlists->updateProcessedCount($playlistId, $processed);
            }
        }

        $playlists->markCompleted($playlistId, $extracted['title'], $extracted['cover_url'], $total, $isTruncated);

        $elapsed = round(microtime(true) - $startedAt, 2);
        $truncLabel = $isTruncated ? ', truncated' : '';
        $log('INFO', "Completed \"{$extracted['title']}\" — {$total} tracks ({$cacheHits} cached, {$newlyMatched} matched{$truncLabel}) in {$elapsed}s");
    } catch (Throwable $e) {
        $elapsed = round(microtime(true) - $startedAt, 2);
        $playlists->markFailed($playlistId, $e->getMessage());
        $log('ERROR', "Failed after {$elapsed}s: {$e->getMessage()}");
        if ($jobsRun === 0 && $initialId !== null) {
            $exitCode = 1;
        }
    } finally {
        $jobFinished = true;
        $playlists->releaseJobLock($playlistId);
        $activePlaylistId = null;
        $jobsRun++;
    }
}

exit($exitCode);