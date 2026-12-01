<?php

declare(strict_types=1);

namespace Ehf\Api\Repositories;

use Ehf\Api\Infrastructure\Database\Database;

/**
 * Volunteer assignments to projects (Database V1.4 §5.5 `volunteer_assignments`). Responses carry
 * the volunteer's basic fields only (API §7.6).
 */
final readonly class AssignmentRepository
{
    private const string SELECT = 'SELECT a.id, a.volunteer_id, v.reference AS volunteer_reference, v.full_name AS volunteer_name, v.status AS volunteer_status,
        a.project_id, p.name AS project_name, p.status AS project_status, a.role, a.start_date, a.end_date, a.status,
        a.ended_at, a.ended_by_user_id, a.end_reason, a.created_at, a.updated_at, a.version
        FROM volunteer_assignments a JOIN volunteers v ON v.id = a.volunteer_id JOIN projects p ON p.id = a.project_id';

    public function __construct(private Database $db) {}

    /**
     * @return array<string, scalar|null>|null
     */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        if ($forUpdate) {
            $this->db->value('SELECT id FROM volunteer_assignments WHERE id = ? FOR UPDATE', [$id]);
        }

        return $this->db->one(self::SELECT . ' WHERE a.id = ?', [$id]);
    }

    /**
     * The volunteer's active assignment to the project, locked so it cannot end meanwhile.
     */
    public function activeId(int $volunteerId, int $projectId): ?int
    {
        $id = $this->db->value("SELECT id FROM volunteer_assignments WHERE volunteer_id = ? AND project_id = ? AND status = 'active' FOR UPDATE", [$volunteerId, $projectId]);

        return $id === null ? null : (int) $id;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function search(?int $volunteerId, ?int $projectId, ?string $status, int $limit, int $offset): array
    {
        [$where, $params] = self::filters($volunteerId, $projectId, $status);

        return $this->db->all(self::SELECT . " {$where} ORDER BY a.start_date DESC, a.id DESC LIMIT {$limit} OFFSET {$offset}", $params);
    }

    public function count(?int $volunteerId, ?int $projectId, ?string $status): int
    {
        [$where, $params] = self::filters($volunteerId, $projectId, $status);

        return (int) $this->db->value("SELECT COUNT(*) FROM volunteer_assignments a {$where}", $params);
    }

    public function insert(int $volunteerId, int $projectId, string $role, string $start, ?string $end, int $userId): int
    {
        return $this->db->insert(
            'INSERT INTO volunteer_assignments (volunteer_id, project_id, role, start_date, end_date, active_key, created_by_user_id) VALUES (?, ?, ?, ?, ?, 1, ?)',
            [$volunteerId, $projectId, $role, $start, $end, $userId],
        );
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    public function update(int $id, array $columns, int $version, int $userId, string $now): bool
    {
        $set = array_map(static fn(string $c): string => "{$c} = ?", array_keys($columns));

        return $this->db->execute(
            'UPDATE volunteer_assignments SET ' . implode(', ', [...$set, 'updated_at = ?', 'updated_by_user_id = ?', 'version = version + 1']) . ' WHERE id = ? AND version = ?',
            [...array_values($columns), $now, $userId, $id, $version],
        ) > 0;
    }

    public function end(int $id, string $endDate, ?string $reason, int $version, int $userId, string $now): bool
    {
        return $this->db->execute(
            "UPDATE volunteer_assignments SET status = 'ended', active_key = NULL, end_date = ?, end_reason = ?, ended_at = ?, ended_by_user_id = ?,
             updated_at = ?, updated_by_user_id = ?, version = version + 1 WHERE id = ? AND version = ? AND status = 'active'",
            [$endDate, $reason, $now, $userId, $now, $userId, $id, $version],
        ) > 0;
    }

    /**
     * W2-10: open tasks in the project whose current assignee is this volunteer.
     */
    public function openTasksHeld(int $volunteerId, int $projectId): int
    {
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM tasks t JOIN task_assignees ta ON ta.task_id = t.id AND ta.active_key = 1
             WHERE ta.volunteer_id = ? AND t.project_id = ? AND t.status IN ('not_started', 'in_progress', 'submitted')",
            [$volunteerId, $projectId],
        );
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function forVolunteer(int $volunteerId, ?string $status): array
    {
        $sql = self::SELECT . ' WHERE a.volunteer_id = ?' . ($status === null ? '' : ' AND a.status = ?') . ' ORDER BY a.start_date DESC, a.id DESC';

        return $this->db->all($sql, $status === null ? [$volunteerId] : [$volunteerId, $status]);
    }

    /**
     * Projects the volunteer is or was assigned to (limited fields).
     *
     * @return list<array<string, scalar|null>>
     */
    public function projectsForVolunteer(int $volunteerId, ?string $status): array
    {
        $sql = 'SELECT p.id, p.name, p.description, p.start_date, p.end_date, p.status FROM projects p
                WHERE EXISTS (SELECT 1 FROM volunteer_assignments a WHERE a.project_id = p.id AND a.volunteer_id = ?)'
            . ($status === null ? '' : ' AND p.status = ?') . ' ORDER BY p.name, p.id';

        return $this->db->all($sql, $status === null ? [$volunteerId] : [$volunteerId, $status]);
    }

    /**
     * @return array{0: string, 1: list<scalar|null>}
     */
    private static function filters(?int $volunteerId, ?int $projectId, ?string $status): array
    {
        $conditions = [];
        $params = [];
        foreach (['a.volunteer_id' => $volunteerId, 'a.project_id' => $projectId, 'a.status' => $status] as $column => $value) {
            if ($value !== null) {
                $conditions[] = "{$column} = ?";
                $params[] = $value;
            }
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $params];
    }
}
