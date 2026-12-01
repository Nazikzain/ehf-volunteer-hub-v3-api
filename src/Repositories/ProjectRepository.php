<?php

declare(strict_types=1);

namespace Ehf\Api\Repositories;

use Ehf\Api\Infrastructure\Database\Database;

/**
 * Projects, project activities and project staff (Database V1.4 §5.2.4, §5.5).
 */
final readonly class ProjectRepository
{
    private const string COLUMNS = 'p.id, p.name, p.description, p.objectives, p.start_date, p.end_date, p.status, p.created_at, p.updated_at, p.version,
        (SELECT COUNT(*) FROM volunteer_assignments a WHERE a.project_id = p.id AND a.status = \'active\') AS active_assignments,
        (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.status IN (\'not_started\', \'in_progress\', \'submitted\')) AS open_tasks';

    public function __construct(private Database $db) {}

    /**
     * @return array<string, scalar|null>|null
     */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        if ($forUpdate) {
            $this->db->value('SELECT id FROM projects WHERE id = ? FOR UPDATE', [$id]);
        }

        return $this->db->one('SELECT ' . self::COLUMNS . ' FROM projects p WHERE p.id = ?', [$id]);
    }

    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        // The column collation (utf8mb4_unicode_ci) compares without regard to case.
        $id = $this->db->value('SELECT id FROM projects WHERE name = ?', [$name]);

        return $id !== null && (int) $id !== $exceptId;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function search(?string $query, ?string $status, int $limit, int $offset): array
    {
        [$where, $params] = self::filters($query, $status);

        return $this->db->all('SELECT ' . self::COLUMNS . " FROM projects p {$where} ORDER BY p.name, p.id LIMIT {$limit} OFFSET {$offset}", $params);
    }

    public function count(?string $query, ?string $status): int
    {
        [$where, $params] = self::filters($query, $status);

        return (int) $this->db->value("SELECT COUNT(*) FROM projects p {$where}", $params);
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    public function insert(array $columns, int $userId): int
    {
        $columns['created_by_user_id'] = $userId;

        return $this->db->insert(
            'INSERT INTO projects (' . implode(', ', array_keys($columns)) . ') VALUES (' . implode(', ', array_fill(0, \count($columns), '?')) . ')',
            array_values($columns),
        );
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    public function update(int $id, array $columns, int $version, int $userId, string $now): bool
    {
        $set = array_map(static fn(string $c): string => "{$c} = ?", array_keys($columns));

        return $this->db->execute(
            'UPDATE projects SET ' . implode(', ', [...$set, 'updated_at = ?', 'updated_by_user_id = ?', 'version = version + 1']) . ' WHERE id = ? AND version = ?',
            [...array_values($columns), $now, $userId, $id, $version],
        ) > 0;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function activities(int $projectId): array
    {
        return $this->db->all('SELECT id, project_id, name, active, created_at, updated_at, version FROM project_activities WHERE project_id = ? ORDER BY name, id', [$projectId]);
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function activity(int $projectId, int $activityId, bool $forUpdate = false): ?array
    {
        return $this->db->one('SELECT id, project_id, name, active, created_at, updated_at, version FROM project_activities WHERE id = ? AND project_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$activityId, $projectId]);
    }

    public function activityNameTaken(int $projectId, string $name, ?int $exceptId = null): bool
    {
        $id = $this->db->value('SELECT id FROM project_activities WHERE project_id = ? AND name = ?', [$projectId, $name]);

        return $id !== null && (int) $id !== $exceptId;
    }

    public function insertActivity(int $projectId, string $name, int $userId): int
    {
        return $this->db->insert('INSERT INTO project_activities (project_id, name, created_by_user_id) VALUES (?, ?, ?)', [$projectId, $name, $userId]);
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    public function updateActivity(int $id, array $columns, int $version, int $userId, string $now): bool
    {
        $set = array_map(static fn(string $c): string => "{$c} = ?", array_keys($columns));

        return $this->db->execute(
            'UPDATE project_activities SET ' . implode(', ', [...$set, 'updated_at = ?', 'updated_by_user_id = ?', 'version = version + 1']) . ' WHERE id = ? AND version = ?',
            [...array_values($columns), $now, $userId, $id, $version],
        ) > 0;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function staff(int $projectId): array
    {
        return $this->db->all(
            'SELECT s.id, s.project_id, s.user_id, u.display_name, s.project_role, s.added_by_user_id, s.added_at, s.removed_at, s.removed_by_user_id, s.remove_reason
             FROM project_staff s JOIN users u ON u.id = s.user_id WHERE s.project_id = ? ORDER BY s.removed_at IS NOT NULL, s.added_at, s.id',
            [$projectId],
        );
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function staffRow(int $projectId, int $staffId, bool $forUpdate = false): ?array
    {
        return $this->db->one(
            'SELECT s.id, s.project_id, s.user_id, u.display_name, s.project_role, s.added_by_user_id, s.added_at, s.removed_at, s.removed_by_user_id, s.remove_reason
             FROM project_staff s JOIN users u ON u.id = s.user_id WHERE s.id = ? AND s.project_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''),
            [$staffId, $projectId],
        );
    }

    /**
     * W2-5: an active account holding an active full_admin or monitoring_admin role.
     */
    public function isStaffAccount(int $userId): bool
    {
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM users u JOIN user_roles r ON r.user_id = u.id AND r.revoked_at IS NULL AND r.role_code IN ('full_admin', 'monitoring_admin') WHERE u.id = ? AND u.status = 'active'",
            [$userId],
        ) > 0;
    }

    public function staffActive(int $projectId, int $userId): bool
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM project_staff WHERE project_id = ? AND active_key = ?', [$projectId, $userId]) > 0;
    }

    public function addStaff(int $projectId, int $userId, ?string $role, int $addedBy, string $now): int
    {
        return $this->db->insert(
            'INSERT INTO project_staff (project_id, user_id, project_role, added_by_user_id, added_at, active_key) VALUES (?, ?, ?, ?, ?, ?)',
            [$projectId, $userId, $role, $addedBy, $now, $userId],
        );
    }

    public function removeStaff(int $staffId, ?string $reason, int $userId, string $now): void
    {
        $this->db->execute('UPDATE project_staff SET removed_at = ?, removed_by_user_id = ?, remove_reason = ?, active_key = NULL WHERE id = ? AND removed_at IS NULL', [$now, $userId, $reason, $staffId]);
    }

    /**
     * @return array{0: string, 1: list<scalar|null>}
     */
    private static function filters(?string $query, ?string $status): array
    {
        $conditions = [];
        $params = [];
        if ($query !== null) {
            $conditions[] = 'p.name LIKE ?';
            $params[] = '%' . addcslashes($query, '%_\\') . '%';
        }
        if ($status !== null) {
            $conditions[] = 'p.status = ?';
            $params[] = $status;
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $params];
    }
}
