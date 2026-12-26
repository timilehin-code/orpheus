<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

class RateLimitRepository
{
    public function __construct(private PDO $db) {}

    public function consume(
        string $ip,
        string $action,
        int $maxRequests = 10,
        int $windowSeconds = 600
    ): array {
        $maxRequests = max(1, $maxRequests);
        $windowSeconds = max(1, $windowSeconds);

        $salt = (string) ($_ENV['RATE_LIMIT_SALT'] ?? 'orpheus');
        $ipHash = hash('sha256', "{$ip}|{$salt}");

        // Occasional cleanup so the table stays small without a separate job
        if (random_int(1, 50) === 1) {
            $retention = max(3600, $windowSeconds);
            $this->db->exec(
                "DELETE FROM rate_limits WHERE created_at < DATE_SUB(NOW(), INTERVAL {$retention} SECOND)"
            );
        }

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS hits,
                    GREATEST(1, {$windowSeconds} - TIMESTAMPDIFF(SECOND, MIN(created_at), NOW())) AS retry_after
             FROM rate_limits
             WHERE ip_hash = :ip_hash
               AND action = :action
               AND created_at >= DATE_SUB(NOW(), INTERVAL {$windowSeconds} SECOND)"
        );
        $stmt->execute([
            'ip_hash' => $ipHash,
            'action'  => $action,
        ]);
        $row = $stmt->fetch() ?: ['hits' => 0, 'retry_after' => $windowSeconds];

        if ((int) $row['hits'] >= $maxRequests) {
            return [
                'allowed'     => false,
                'retry_after' => max(1, (int) ($row['retry_after'] ?? $windowSeconds)),
            ];
        }

        $insert = $this->db->prepare(
            'INSERT INTO rate_limits (ip_hash, action) VALUES (:ip_hash, :action)'
        );
        $insert->execute([
            'ip_hash' => $ipHash,
            'action'  => $action,
        ]);

        return [
            'allowed'     => true,
            'retry_after' => 0,
        ];
    }
}
