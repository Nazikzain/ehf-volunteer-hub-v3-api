<?php

declare(strict_types=1);

namespace Ehf\Api\Repositories;

use Ehf\Api\Infrastructure\Database\Database;

/**
 * Stored file metadata (Database V1.4 §5.2.9). No public URL is ever stored [A].
 */
final readonly class FileRepository
{
    public function __construct(private Database $db) {}

    public function insert(string $key, string $name, string $mime, int $size, string $sha256, string $purpose, int $userId, string $now): int
    {
        return $this->db->insert(
            'INSERT INTO files (storage_key, original_name, mime_detected, size_bytes, sha256, purpose, uploaded_by_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$key, $name, $mime, $size, $sha256, $purpose, $userId, $now],
        );
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->one('SELECT id, storage_key, original_name, mime_detected, size_bytes, sha256, purpose, uploaded_by_user_id, created_at, deleted_at FROM files WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function findByKey(string $key): ?array
    {
        return $this->db->one('SELECT id, storage_key, original_name, purpose, deleted_at FROM files WHERE storage_key = ?', [$key]);
    }

    public function markDeleted(int $id, string $now): void
    {
        $this->db->execute('UPDATE files SET deleted_at = ? WHERE id = ? AND deleted_at IS NULL', [$now, $id]);
    }
}
