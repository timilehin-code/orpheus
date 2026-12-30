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
        int $ttlSeconds = 600,
        bool $skipDuplicates = true,
        ?array $selectedPositions = null
    ): string {
        $ttlSeconds = max(60, min(1800,$ttlSeconds));

        // Occasional cleanup so expired abandoned attempts and replay caches do not pile up
        if (random_int(1, 20) === 1) {
            $this->db->exec('DELETE FROM oauth_states WHERE expires_at < NOW()');
        }

        $rawState = bin2hex(random_bytes(32));
        $stateHash = hash('sha256',$rawState);
        $cleanTitle = mb_substr(trim($playlistTitle), 0, 150);
        if ($cleanTitle === '') {$cleanTitle = 'Orpheus Playlist';
        }

        $positionsJson = null;
        if ($selectedPositions !== null) {
            $normalizedPositions = array_values(array_map('intval',$selectedPositions));
            $positionsJson = json_encode($normalizedPositions, JSON_THROW_ON_ERROR);
        }

        $stmt =$this->db->prepare(
            "INSERT INTO oauth_states
                (state_hash, playlist_id, slug, target_platform, playlist_title, is_public,
                 skip_duplicates, selected_positions_json, status, result_json, expires_at)
             VALUES
                (:state_hash, :playlist_id, :slug, :target_platform, :playlist_title, :is_public,
                 :skip_duplicates, :selected_positions_json, 'pending', NULL, DATE_ADD(NOW(), INTERVAL {$ttlSeconds} SECOND))"
        );
        $stmt->execute([
            'state_hash'              => $stateHash,
            'playlist_id'             => $playlistId,
            'slug'                    => $slug,
            'target_platform'         => $targetPlatform,
            'playlist_title'          => $cleanTitle,
            'is_public'               => $isPublic ? 1 : 0,
            'skip_duplicates'         => $skipDuplicates ? 1 : 0,
            'selected_positions_json' => $positionsJson,
        ]);

        return $rawState;
    }

    public function claimOrInspectState(string $rawState, string$targetPlatform): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/',$rawState)) {
            return ['action' => 'invalid'];
        }

        $stateHash = hash('sha256', $rawState);$this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare( 'SELECT id, playlist_id, slug, target_platform, playlist_title, is_public, skip_duplicates, selected_positions_json, status, result_json, (expires_at < NOW()) AS is_expired FROM oauth_states WHERE state_hash = :state_hash AND target_platform = :target_platform LIMIT 1 FOR UPDATE' );$stmt->execute([
                'state_hash'      => $stateHash,
                'target_platform' => $targetPlatform,
            ]);
            $row =$stmt->fetch();

            if (!$row) {$this->db->commit();
                return ['action' => 'invalid'];
            }

            $id = (int)$row['id'];
            $slug = (string)$row['slug'];

            if ((int) $row['is_expired'] === 1) {$delete = $this->db->prepare('DELETE FROM oauth_states WHERE id = :id');$delete->execute(['id' => $id]);$this->db->commit();
                return ['action' => 'invalid'];
            }

            $status = (string)$row['status'];

            if ($status === 'pending') {
                // Keep the row locked to processing long enough for sequential YouTube inserts
                $claim =$this->db->prepare(
                    "UPDATE oauth_states
                     SET status = 'processing',
                         expires_at = DATE_ADD(NOW(), INTERVAL 300 SECOND)
                     WHERE id = :id"
                );
                $claim->execute(['id' => $id]);$this->db->commit();

                return [
                    'action'                  => 'claimed',
                    'id'                      => $id,
                    'playlist_id'             => (int) $row['playlist_id'],
                    'slug'                    => $slug,
                    'target_platform'         => (string) $row['target_platform'],
                    'playlist_title'          => (string) $row['playlist_title'],
                    'is_public'               => (bool) $row['is_public'],
                    'skip_duplicates'         => isset($row['skip_duplicates']) ? (bool)$row['skip_duplicates'] : true,
                    'selected_positions_json' => $row['selected_positions_json'] !== null
                        ? (string) $row['selected_positions_json']
                        : null,
                ];
            }

            if ($status === 'processing') {$this->db->commit();
                return [
                    'action'          => 'processing',
                    'slug'            => $slug,
                    'target_platform' => (string) $row['target_platform'],
                ];
            }

            if ($status === 'done' || $status === 'failed') {$decoded = json_decode((string) ($row['result_json'] ?? ''), true);$this->db->commit();

                if (is_array($decoded) && !empty($decoded)) {
                    return [
                        'action' => 'replay',
                        'slug'   => $slug,
                        'params' => $decoded,
                    ];
                }

                return ['action' => 'invalid'];
            }

            $this->db->commit();
            return ['action' => 'invalid'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {$this->db->rollBack();
            }
            throw $e;
        }
    }

    public function completeState(
        int $id,
        string $status,
        array $redirectParams,
        int $ttlSeconds = 180 ): void {$dbStatus = in_array($status, ['done', 'failed'], true) ?$status : 'done';
        $ttlSeconds = max(30, min(600,$ttlSeconds));
        $encoded = json_encode($redirectParams, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $stmt =$this->db->prepare(
            "UPDATE oauth_states
             SET status = :status,
                 result_json = :result_json,
                 expires_at = DATE_ADD(NOW(), INTERVAL {$ttlSeconds} SECOND)
             WHERE id = :id"
        );
        $stmt->execute([
            'status'      => $dbStatus,
            'result_json' => $encoded !== false ? $encoded : null,
            'id'          => $id,
        ]);
    }
}