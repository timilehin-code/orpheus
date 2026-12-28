<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

class PlaylistRepository
{
    public function __construct(private PDO $db) {}

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, slug, title, cover_url, source_platform, source_url, status,
                    error_message, track_count, processed_count, is_truncated, updated_at
             FROM playlists WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function findByUrlHash(string $hash): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, slug, status, track_count, processed_count, is_truncated, updated_at
             FROM playlists WHERE source_url_hash = :hash LIMIT 1'
        );
        $stmt->execute(['hash' => $hash]);
        return $stmt->fetch() ?: null;
    }

    public function findBySlug(string $slug): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, slug, title, cover_url, source_platform, source_url, status,
                    error_message, track_count, processed_count, is_truncated
             FROM playlists WHERE slug = :slug LIMIT 1'
        );
        $stmt->execute(['slug' => $slug]);
        return $stmt->fetch() ?: null;
    }

    public function create(string $slug, string $platform, string $cleanUrl, string $hash): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO playlists (slug, source_platform, source_url, source_url_hash, status)
             VALUES (:slug, :platform, :url, :hash, "queued")'
        );
        $stmt->execute([
            'slug'     => $slug,
            'platform' => $platform,
            'url'      => $cleanUrl,
            'hash'     => $hash,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function resetForRetry(int $id, int $staleAfterSeconds = 240): bool
    {
        $staleAfterSeconds = max(60, $staleAfterSeconds);

        $stmt = $this->db->prepare(
            "UPDATE playlists
             SET status = 'queued',
                 processed_count = 0,
                 track_count = 0,
                 is_truncated = 0,
                 error_message = NULL
             WHERE id = :id
               AND (
                 status = 'failed'
                 OR (status = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL {$staleAfterSeconds} SECOND))
               )"
        );
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }

    public function claimQueuedForDispatch(
        int $maxActiveWorkers,
        int $staleAfterSeconds = 240,
        ?int $preferredId = null
    ): ?int {
        $maxActiveWorkers = max(1, $maxActiveWorkers);
        $staleAfterSeconds = max(60, $staleAfterSeconds);

        $lockStmt = $this->db->query("SELECT GET_LOCK('orpheus_dispatch', 5)");
        if ((int) $lockStmt->fetchColumn() !== 1) {
            return null;
        }

        try {
            // Reclaim dead processing jobs so they stop occupying worker slots
            $this->db->exec(
                "UPDATE playlists
                 SET status = 'failed',
                     error_message = 'Worker timed out before finishing. Submit the link again to retry.'
                 WHERE status = 'processing'
                   AND updated_at < DATE_SUB(NOW(), INTERVAL {$staleAfterSeconds} SECOND)"
            );

            $activeStmt = $this->db->query(
                "SELECT COUNT(*) FROM playlists WHERE status = 'processing'"
            );
            if ((int) $activeStmt->fetchColumn() >= $maxActiveWorkers) {
                return null;
            }

            $candidateId = null;
            if ($preferredId !== null) {
                $check = $this->db->prepare(
                    "SELECT id FROM playlists WHERE id = :id AND status = 'queued' LIMIT 1"
                );
                $check->execute(['id' => $preferredId]);
                $row = $check->fetchColumn();
                if ($row !== false) {
                    $candidateId = (int) $row;
                }
            }

            if ($candidateId === null) {
                $next = $this->db->query(
                    "SELECT id FROM playlists WHERE status = 'queued' ORDER BY updated_at ASC, id ASC LIMIT 1"
                );
                $row = $next->fetchColumn();
                if ($row === false) {
                    return null;
                }
                $candidateId = (int) $row;
            }

            $claim = $this->db->prepare(
                "UPDATE playlists
                 SET status = 'processing',
                     processed_count = 0,
                     track_count = 0,
                     is_truncated = 0,
                     error_message = NULL
                 WHERE id = :id AND status = 'queued'"
            );
            $claim->execute(['id' => $candidateId]);

            return $claim->rowCount() === 1 ? $candidateId : null;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('orpheus_dispatch')");
        }
    }

    public function requeue(int $id): void
    {
        $stmt = $this->db->prepare(
            "UPDATE playlists SET status = 'queued' WHERE id = :id AND status = 'processing'"
        );
        $stmt->execute(['id' => $id]);
    }

    public function markProcessing(int $id): void
    {
        $stmt = $this->db->prepare(
            "UPDATE playlists
             SET status = 'processing',
                 processed_count = 0,
                 track_count = 0,
                 is_truncated = 0,
                 error_message = NULL
             WHERE id = :id"
        );
        $stmt->execute(['id' => $id]);
    }

    public function acquireJobLock(int $id): bool
    {
        $stmt = $this->db->prepare('SELECT GET_LOCK(:lock_name, 0)');
        $stmt->execute(['lock_name' => "orpheus_playlist_{$id}"]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public function releaseJobLock(int $id): void
    {
        $stmt = $this->db->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $stmt->execute(['lock_name' => "orpheus_playlist_{$id}"]);
    }

    public function setProgress(int $id, int $processedCount, int $trackCount, bool $isTruncated): void
    {
        $stmt = $this->db->prepare(
            'UPDATE playlists
             SET processed_count = :processed,
                 track_count = :total,
                 is_truncated = :truncated
             WHERE id = :id'
        );
        $stmt->execute([
            'id'        => $id,
            'processed' => max(0, $processedCount),
            'total'     => max(0, $trackCount),
            'truncated' => $isTruncated ? 1 : 0,
        ]);
    }

    public function updateProcessedCount(int $id, int $processedCount): void
    {
        $stmt = $this->db->prepare(
            'UPDATE playlists SET processed_count = :processed WHERE id = :id'
        );
        $stmt->execute([
            'id'        => $id,
            'processed' => max(0, $processedCount),
        ]);
    }

    public function attachTrack(int $playlistId, int $trackId, int $position): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO playlist_tracks (playlist_id, track_id, position)
             VALUES (:playlist_id, :track_id, :position)
             ON DUPLICATE KEY UPDATE track_id = VALUES(track_id)'
        );
        $stmt->execute([
            'playlist_id' => $playlistId,
            'track_id'    => $trackId,
            'position'    => $position,
        ]);
    }

    public function markCompleted(
        int $id,
        string $title,
        ?string $coverUrl,
        int $trackCount,
        bool $isTruncated
    ): void {
        $total = max(0, $trackCount);

        $stmt = $this->db->prepare(
            "UPDATE playlists
             SET title = :title,
                 cover_url = :cover_url,
                 status = 'completed',
                 track_count = :track_count,
                 processed_count = :processed_count,
                 is_truncated = :truncated,
                 error_message = NULL
             WHERE id = :id"
        );
        $stmt->execute([
            'id'              => $id,
            'title'           => $title,
            'cover_url'       => $coverUrl,
            'track_count'     => $total,
            'processed_count' => $total,
            'truncated'       => $isTruncated ? 1 : 0,
        ]);
    }

    public function markFailed(int $id, string $reason = 'Could not process this playlist.'): void
    {
        $stmt = $this->db->prepare(
            "UPDATE playlists SET status = 'failed', error_message = :reason WHERE id = :id"
        );
        $stmt->execute([
            'id'     => $id,
            'reason' => mb_substr($reason, 0, 250),
        ]);
    }

    public function getTracksForPlaylist(int $playlistId): array
    {
        $stmt = $this->db->prepare(
            'SELECT t.id, t.title, t.artist, t.cover_url, t.duration_ms,
                    t.spotify_id, t.apple_music_id, t.youtube_music_id
             FROM playlist_tracks pt
             INNER JOIN tracks t ON t.id = pt.track_id
             WHERE pt.playlist_id = :playlist_id
             ORDER BY pt.position ASC'
        );
        $stmt->execute(['playlist_id' => $playlistId]);
        return $stmt->fetchAll();
    }
    public function listCompleted(int $limit = 24): array
    {
        $limit = max(1, min(100, $limit));

        $stmt = $this->db->prepare(
            "SELECT
                p.slug,
                p.title,
                p.source_platform,
                p.source_url,
                p.cover_url,
                p.status,
                p.track_count,
                COUNT(pt.track_id) AS saved_track_count,
                SUM(CASE WHEN t.spotify_id IS NOT NULL AND t.spotify_id != '' THEN 1 ELSE 0 END) AS spotify_matched_count,
                SUM(CASE WHEN t.youtube_music_id IS NOT NULL AND t.youtube_music_id != '' THEN 1 ELSE 0 END) AS youtube_matched_count,
                SUM(CASE WHEN t.apple_music_id IS NOT NULL AND t.apple_music_id != '' THEN 1 ELSE 0 END) AS apple_matched_count
             FROM playlists p
             LEFT JOIN playlist_tracks pt ON pt.playlist_id = p.id
             LEFT JOIN tracks t ON t.id = pt.track_id
             WHERE p.status = 'completed'
             GROUP BY p.id, p.slug, p.title, p.source_platform, p.source_url, p.cover_url, p.status, p.track_count
             ORDER BY p.id DESC
             LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
