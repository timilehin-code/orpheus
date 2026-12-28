<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;
use Throwable;

class GenreRepository
{
    public const MIN_PER_PLAYLIST = 1;
    public const MAX_PER_PLAYLIST = 3;

    public function __construct(private PDO $db) {}

    public function listAll(): array
    {
        $stmt = $this->db->query(
            "SELECT slug, name FROM genres ORDER BY (slug = 'other') ASC, name ASC"
        );

        return array_map(static fn(array $row): array => [
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
        ], $stmt->fetchAll());
    }

    /**
     * Validates 1-3 genre slugs against the database.
     * Returns ['ids' => int[], 'error' => ?string].
     */
    public function resolveRequiredIds(mixed $rawSlugs): array
    {
        if (!is_array($rawSlugs)) {
            return ['ids' => [], 'error' => 'Select at least 1 genre for this playlist.'];
        }

        $clean = [];
        foreach ($rawSlugs as $item) {
            if (!is_string($item)) {
                continue;
            }
            $slug = strtolower(trim($item));
            if ($slug !== '' && preg_match('/^[a-z0-9-]{1,40}$/', $slug)) {
                $clean[$slug] = true;
            }
        }

        $slugs = array_keys($clean);
        $count = count($slugs);

        if ($count < self::MIN_PER_PLAYLIST) {
            return ['ids' => [], 'error' => 'Select at least 1 genre for this playlist.'];
        }

        if ($count > self::MAX_PER_PLAYLIST) {
            return [
                'ids'   => [],
                'error' => 'Choose at most ' . self::MAX_PER_PLAYLIST . ' genres per playlist.',
            ];
        }

        $placeholders = implode(', ', array_fill(0, $count, '?'));
        $stmt = $this->db->prepare("SELECT id, slug FROM genres WHERE slug IN ({$placeholders})");
        $stmt->execute($slugs);
        $rows = $stmt->fetchAll();

        if (count($rows) !== $count) {
            return ['ids' => [], 'error' => 'One or more selected genres are invalid.'];
        }

        return [
            'ids'   => array_map(static fn(array $row): int => (int) $row['id'], $rows),
            'error' => null,
        ];
    }

    public function replaceForPlaylist(int $playlistId, array $genreIds): void
    {
        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $delete = $this->db->prepare('DELETE FROM playlist_genres WHERE playlist_id = :playlist_id');
            $delete->execute(['playlist_id' => $playlistId]);

            $insert = $this->db->prepare(
                'INSERT INTO playlist_genres (playlist_id, genre_id) VALUES (:playlist_id, :genre_id)'
            );
            foreach ($genreIds as $genreId) {
                $insert->execute([
                    'playlist_id' => $playlistId,
                    'genre_id'    => (int) $genreId,
                ]);
            }

            if ($startedTx) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Returns [playlist_id => [['slug' => ..., 'name' => ...], ...]]
     */
    public function getByPlaylistIds(array $playlistIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $playlistIds),
            static fn(int $id): bool => $id > 0
        )));

        if (empty($ids)) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT pg.playlist_id, g.slug, g.name
             FROM playlist_genres pg
             JOIN genres g ON g.id = pg.genre_id
             WHERE pg.playlist_id IN ({$placeholders})
             ORDER BY g.name ASC"
        );
        $stmt->execute($ids);

        $grouped = [];
        foreach ($stmt->fetchAll() as $row) {
            $pid = (int) $row['playlist_id'];
            $grouped[$pid][] = [
                'slug' => (string) $row['slug'],
                'name' => (string) $row['name'],
            ];
        }

        return $grouped;
    }
}