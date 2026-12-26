<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;
use Throwable;

class OAuthStateRepository
{
    public function __construct(private PDO $db) {}

    public function createState(
        int $playlistId,
        string $slug,
        string $targetPlatform,
        string $playlistTitle,
        bool $isPublic,
        int $ttlSeconds = 600
    ): string {
        $ttlSeconds = max(60, min(1800, $ttlSeconds));

        // Occasional cleanup so expired abandoned attempts do not pile up
        if (random_int(1, 20) === 1) {
            $this->db->exec('DELETE FROM oauth_states WHERE expires_at < NOW()');
        }

        $rawState = bin2hex(random_bytes(32));
        $stateHash = hash('sha256', $rawState);
        $cleanTitle = mb_substr(trim($playlistTitle), 0, 150);
        if ($cleanTitle === '') {
            $cleanTitle = 'Orpheus Playlist';
        }

        $stmt = $this->db->prepare(
            "INSERT INTO oauth_states
                (state_hash, playlist_id, slug, target_platform, playlist_title, is_public, expires_at)
             VALUES
                (:state_hash, :playlist_id, :slug, :target_platform, :playlist_title, :is_public, DATE_ADD(NOW(), INTERVAL {$ttlSeconds} SECOND))"
        );
        $stmt->execute([
            'state_hash'      => $stateHash,
            'playlist_id'     => $playlistId,
            'slug'            => $slug,
            'target_platform' => $targetPlatform,
            'playlist_title'  => $cleanTitle,
            'is_public'       => $isPublic ? 1 : 0,
        ]);

        return $rawState;
    }

    public function consumeState(string $rawState, string $targetPlatform): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $rawState)) {
            return null;
        }

        $stateHash = hash('sha256', $rawState);
        $this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare(
                'SELECT id, playlist_id, slug, target_platform, playlist_title, is_public,
                        (expires_at < NOW()) AS is_expired
                 FROM oauth_states
                 WHERE state_hash = :state_hash
                   AND target_platform = :target_platform
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute([
                'state_hash'      => $stateHash,
                'target_platform' => $targetPlatform,
            ]);
            $row = $stmt->fetch();

            if (!$row) {
                $this->db->commit();
                return null;
            }

            // Delete immediately regardless of expiry so every token is strictly single-use
            $delete = $this->db->prepare('DELETE FROM oauth_states WHERE id = :id');
            $delete->execute(['id' => (int) $row['id']]);
            $this->db->commit();

            if ((int) $row['is_expired'] === 1) {
                return null;
            }

            return [
                'playlist_id'     => (int) $row['playlist_id'],
                'slug'            => (string) $row['slug'],
                'target_platform' => (string) $row['target_platform'],
                'playlist_title'  => (string) $row['playlist_title'],
                'is_public'       => (bool) $row['is_public'],
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}