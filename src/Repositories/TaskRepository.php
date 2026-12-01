<?php

declare(strict_types=1);

namespace Ehf\Api\Repositories;

use Ehf\Api\Infrastructure\Database\Database;

/**
 * Tasks, their assignees and their history (Database V1.4 §5.6).
 */
final readonly class TaskRepository
{
    public const array OPEN = ['not_started', 'in_progress', 'submitted'];

    /** W2-11: statuses that can be overdue. */
    public const array CAN_BE_OVERDUE = ['not_started', 'in_progress'];

    private const string SELECT = 'SELECT t.id, t.project_id, p.name AS project_name, p.status AS project_status, t.title, t.description, t.instructions, t.deliverables,
        t.priority, t.start_date, t.due_date, t.status, t.progress_percent, t.completed_at, t.created_at, t.updated_at, t.version,
        ta.volunteer_id AS assignee_id, v.reference AS assignee_reference, v.full_name AS assignee_name
        FROM tasks t JOIN projects p ON p.id = t.project_id
        LEFT JOIN task_assignees ta ON ta.task_id = t.id AND ta.active_key = 1
        LEFT JOIN volunteers v ON v.id = ta.volunteer_id';

    public function __construct(private Database $db) {}

    /**
     * @return array<string, scalar|null>|null
     */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        if ($forUpdate) {
            $this->db->value('SELECT id FROM tasks WHERE id = ? FOR UPDATE', [$id]);
        }

        return $this->db->one(self::SELECT . ' WHERE t.id = ?', [$id]);
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function search(?int $projectId, ?int $volunteerId, ?string $status, ?bool $overdue, string $today, int $limit, int $offset): array
    {
        [$where, $params] = self::filters($projectId, $volunteerId, $status, $overdue, $today);

        return $this->db->all(self::SELECT . " {$where} ORDER BY t.due_date IS NULL, t.due_date, t.id LIMIT {$limit} OFFSET {$offset}", $params);
    }

    public function count(?int $projectId, ?int $volunteerId, ?string $status, ?bool $overdue, string $today): int
    {
        [$where, $params] = self::filters($projectId, $volunteerId, $status, $overdue, $today);

        return (int) $this->db->value("SELECT COUNT(*) FROM tasks t LEFT JOIN task_assignees ta ON ta.task_id = t.id AND ta.active_key = 1 {$where}", $params);
    }

    /**
     * Tasks whose current assignee is the volunteer (W2-16: former assignees no longer see them).
     *
     * @return list<array<string, scalar|null>>
     */
    public function forAssignee(int $volunteerId, ?string $status): array
    {
        $sql = self::SELECT . ' WHERE ta.volunteer_id = ?' . ($status === null ? '' : ' AND t.status = ?') . ' ORDER BY t.due_date IS NULL, t.due_date, t.id';

        return $this->db->all($sql, $status === null ? [$volunteerId] : [$volunteerId, $status]);
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    public function insert(array $columns, int $userId): int
    {
        $columns['created_by_user_id'] = $userId;

        return $this->db->insert(
            'INSERT INTO tasks (' . implode(', ', array_keys($columns)) . ') VALUES (' . implode(', ', array_fill(0, \count($columns), '?')) . ')',
            array_values($columns),
        );
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    public function update(int $id, array $columns, int $version, ?int $userId, string $now): bool
    {
        $set = array_map(static fn(string $c): string => "{$c} = ?", array_keys($columns));

        return $this->db->execute(
            'UPDATE tasks SET ' . implode(', ', [...$set, 'updated_at = ?', 'updated_by_user_id = ?', 'version = version + 1']) . ' WHERE id = ? AND version = ?',
            [...array_values($columns), $now, $userId, $id, $version],
        ) > 0;
    }

    public function assign(int $taskId, int $volunteerId, int $userId, string $now): void
    {
        $this->db->execute('INSERT INTO task_assignees (task_id, volunteer_id, assigned_by_user_id, assigned_at, active_key) VALUES (?, ?, ?, ?, 1)', [$taskId, $volunteerId, $userId, $now]);
    }

    public function unassign(int $taskId, ?string $reason, int $userId, string $now): void
    {
        $this->db->execute('UPDATE task_assignees SET unassigned_at = ?, unassigned_by_user_id = ?, reason = ?, active_key = NULL WHERE task_id = ? AND active_key = 1', [$now, $userId, $reason, $taskId]);
    }

    public function event(int $taskId, string $type, ?string $from, ?string $to, ?int $progress, ?string $note, ?int $actor, string $now): void
    {
        $this->db->execute(
            'INSERT INTO task_events (task_id, event_type, from_status, to_status, progress_percent, note, actor_user_id, occurred_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$taskId, $type, $from, $to, $progress, $note === null ? null : mb_substr($note, 0, 1000), $actor, $now],
        );
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function events(int $taskId): array
    {
        return $this->db->all('SELECT id, event_type, from_status, to_status, progress_percent, note, actor_user_id, occurred_at FROM task_events WHERE task_id = ? ORDER BY occurred_at, id', [$taskId]);
    }

    /**
     * @return array{0: string, 1: list<scalar|null>}
     */
    private static function filters(?int $projectId, ?int $volunteerId, ?string $status, ?bool $overdue, string $today): array
    {
        $conditions = [];
        $params = [];
        foreach (['t.project_id' => $projectId, 'ta.volunteer_id' => $volunteerId, 't.status' => $status] as $column => $value) {
            if ($value !== null) {
                $conditions[] = "{$column} = ?";
                $params[] = $value;
            }
        }
        $overdueSql = "(t.due_date < ? AND t.status IN ('" . implode("', '", self::CAN_BE_OVERDUE) . "'))";
        if ($overdue === true) {
            $conditions[] = $overdueSql;
            $params[] = $today;
        } elseif ($overdue === false) {
            $conditions[] = "COALESCE({$overdueSql}, 0) = 0";
            $params[] = $today;
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $params];
    }
}
