<?php

declare(strict_types=1);

namespace Ehf\Api\Repositories;

use Ehf\Api\Infrastructure\Database\Database;

/**
 * Manual hours (Database V1.4 §5.8): entries, immutable revisions, decisions and decision notes.
 * The entry's own fields always hold the COUNTED values (W3, R9-7 as decided); a pending staff
 * correction lives only in its revision until a second person approves it.
 */
final readonly class HoursRepository
{
    /** W3-4/W3-6: statuses that count towards the daily limit and duplicate checks. */
    public const array LIVE = ['submitted', 'correction_requested', 'approved'];

    public const array FIELDS = ['project_id', 'task_id', 'activity_date', 'duration_minutes', 'description', 'location'];

    private const string SELECT = 'SELECT h.id, h.volunteer_id, h.project_id, p.name AS project_name, p.status AS project_status, h.task_id, t.title AS task_title,
        h.activity_date, h.duration_minutes, h.description, h.location, h.status, h.current_revision_no, h.created_at, h.updated_at, h.version,
        v.reference AS volunteer_reference, v.full_name AS volunteer_name, v.status AS volunteer_status, v.user_id AS volunteer_user_id,
        v.email AS volunteer_email, v.phone AS volunteer_phone
        FROM hours_entries h JOIN projects p ON p.id = h.project_id JOIN volunteers v ON v.id = h.volunteer_id LEFT JOIN tasks t ON t.id = h.task_id';

    public function __construct(private Database $db) {}

    /**
     * @return array<string, scalar|null>|null
     */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        if ($forUpdate) {
            $this->db->value('SELECT id FROM hours_entries WHERE id = ? FOR UPDATE', [$id]);
        }

        return $this->db->one(self::SELECT . ' WHERE h.id = ?', [$id]);
    }

    /**
     * Serialises the daily-limit and duplicate checks for one volunteer (W3-6).
     */
    public function lockVolunteer(int $volunteerId): void
    {
        $this->db->value('SELECT id FROM volunteers WHERE id = ? FOR UPDATE', [$volunteerId]);
    }

    public function dayTotal(int $volunteerId, string $date, ?int $exceptId): int
    {
        return (int) $this->db->value(
            'SELECT COALESCE(SUM(duration_minutes), 0) FROM hours_entries WHERE volunteer_id = ? AND activity_date = ? AND status IN (' . self::in(self::LIVE) . ') AND id <> ?',
            [$volunteerId, $date, ...self::LIVE, $exceptId ?? 0],
        );
    }

    /**
     * @param array<string, scalar|null> $f
     */
    public function duplicateOf(int $volunteerId, array $f, ?int $exceptId): ?int
    {
        $id = $this->db->value(
            'SELECT id FROM hours_entries WHERE volunteer_id = ? AND activity_date = ? AND project_id = ? AND task_id <=> ? AND duration_minutes = ? AND description = ?
             AND status IN (' . self::in(self::LIVE) . ') AND id <> ? LIMIT 1',
            [$volunteerId, $f['activity_date'], $f['project_id'], $f['task_id'], $f['duration_minutes'], $f['description'], ...self::LIVE, $exceptId ?? 0],
        );

        return $id === null ? null : (int) $id;
    }

    /**
     * W3-2: an assignment (active or ended) to the project covering the date.
     */
    public function assignedOn(int $volunteerId, int $projectId, string $date): bool
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM volunteer_assignments WHERE volunteer_id = ? AND project_id = ? AND start_date <= ? AND (end_date IS NULL OR end_date >= ?)',
            [$volunteerId, $projectId, $date, $date],
        ) > 0;
    }

    /**
     * W3-2: the task belongs to the project and the volunteer is or was its assignee.
     */
    public function taskOfVolunteer(int $taskId, int $projectId, int $volunteerId): bool
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM tasks t JOIN task_assignees ta ON ta.task_id = t.id WHERE t.id = ? AND t.project_id = ? AND ta.volunteer_id = ?',
            [$taskId, $projectId, $volunteerId],
        ) > 0;
    }

    /**
     * @param array<string, scalar|null> $fields
     */
    public function insertEntry(int $volunteerId, array $fields, int $userId): int
    {
        $columns = ['volunteer_id' => $volunteerId, 'created_by_user_id' => $userId] + $fields;

        return $this->db->insert('INSERT INTO hours_entries (' . implode(', ', array_keys($columns)) . ') VALUES (' . self::in($columns) . ')', array_values($columns));
    }

    /**
     * @param array<string, scalar|null> $fields
     */
    public function insertRevision(int $entryId, int $revisionNo, string $kind, array $fields, ?string $reason, int $userId, string $now): void
    {
        $columns = ['hours_entry_id' => $entryId, 'revision_no' => $revisionNo, 'kind' => $kind, 'reason' => $reason, 'created_by_user_id' => $userId, 'created_at' => $now] + $fields;
        $this->db->execute('INSERT INTO hours_entry_revisions (' . implode(', ', array_keys($columns)) . ') VALUES (' . self::in($columns) . ')', array_values($columns));
    }

    /**
     * @param array<string, scalar|null> $columns
     */
    public function update(int $id, array $columns, int $version, int $userId, string $now): bool
    {
        $set = array_map(static fn(string $c): string => "{$c} = ?", array_keys($columns));

        return $this->db->execute(
            'UPDATE hours_entries SET ' . implode(', ', [...$set, 'updated_at = ?', 'updated_by_user_id = ?', 'version = version + 1']) . ' WHERE id = ? AND version = ?',
            [...array_values($columns), $now, $userId, $id, $version],
        ) > 0;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function revisions(int $entryId): array
    {
        return $this->db->all('SELECT revision_no, kind, project_id, task_id, activity_date, duration_minutes, description, location, reason, created_by_user_id, created_at FROM hours_entry_revisions WHERE hours_entry_id = ? ORDER BY revision_no', [$entryId]);
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function revision(int $entryId, int $revisionNo): ?array
    {
        return $this->db->one('SELECT revision_no, kind, project_id, task_id, activity_date, duration_minutes, description, location, reason, created_by_user_id, created_at FROM hours_entry_revisions WHERE hours_entry_id = ? AND revision_no = ?', [$entryId, $revisionNo]);
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function decisions(int $entryId): array
    {
        return $this->db->all(
            'SELECT d.id, d.revision_no, d.decision, d.reason, d.decided_by_user_id, d.decided_at, n.note FROM hours_decisions d
             LEFT JOIN hours_decision_notes n ON n.decision_id = d.id WHERE d.hours_entry_id = ? ORDER BY d.decided_at, d.id',
            [$entryId],
        );
    }

    public function insertDecision(int $entryId, int $revisionNo, string $decision, ?string $reason, int $userId, string $now): int
    {
        return $this->db->insert(
            'INSERT INTO hours_decisions (hours_entry_id, revision_no, decision, reason, decided_by_user_id, decided_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$entryId, $revisionNo, $decision, $reason, $userId, $now],
        );
    }

    public function insertNote(int $decisionId, string $note, int $userId, string $now): void
    {
        $this->db->execute('INSERT INTO hours_decision_notes (decision_id, note, created_by_user_id, created_at) VALUES (?, ?, ?, ?)', [$decisionId, $note, $userId, $now]);
    }

    /**
     * R9-7 guard: an issued certificate covers the entry (inert until Phase 10).
     */
    public function lockedByCertificate(int $entryId): bool
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM certificate_hours ch JOIN certificates c ON c.id = ch.certificate_id WHERE ch.hours_entry_id = ? AND c.status = 'issued'", [$entryId]) > 0;
    }

    /**
     * R9-7 guard: the date lies inside a completed volunteering period (inert until Phase 10).
     */
    public function inCompletedPeriod(int $volunteerId, string $date): bool
    {
        return (int) $this->db->value(
            "SELECT COUNT(*) FROM volunteering_periods WHERE volunteer_id = ? AND status = 'completed' AND start_date <= ? AND (end_date IS NULL OR end_date >= ?)",
            [$volunteerId, $date, $date],
        ) > 0;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function search(?string $status, ?int $projectId, ?int $volunteerId, ?string $from, ?string $to, int $limit, int $offset): array
    {
        [$where, $params] = self::filters($status, $projectId, $volunteerId, $from, $to);

        return $this->db->all(self::SELECT . " {$where} ORDER BY h.activity_date, h.id LIMIT {$limit} OFFSET {$offset}", $params);
    }

    public function count(?string $status, ?int $projectId, ?int $volunteerId, ?string $from, ?string $to): int
    {
        [$where, $params] = self::filters($status, $projectId, $volunteerId, $from, $to);

        return (int) $this->db->value("SELECT COUNT(*) FROM hours_entries h {$where}", $params);
    }

    /**
     * Totals by status over the same filters (status filter ignored).
     *
     * @return array<string, int>
     */
    public function totals(?int $projectId, ?int $volunteerId, ?string $from, ?string $to): array
    {
        [$where, $params] = self::filters(null, $projectId, $volunteerId, $from, $to);
        $totals = [];
        foreach ($this->db->all("SELECT h.status, COALESCE(SUM(h.duration_minutes), 0) AS minutes FROM hours_entries h {$where} GROUP BY h.status", $params) as $row) {
            $totals[(string) $row['status']] = (int) $row['minutes'];
        }

        return $totals;
    }

    /**
     * @return array{0: string, 1: list<scalar|null>}
     */
    private static function filters(?string $status, ?int $projectId, ?int $volunteerId, ?string $from, ?string $to): array
    {
        $conditions = [];
        $params = [];
        foreach (['h.status = ?' => $status, 'h.project_id = ?' => $projectId, 'h.volunteer_id = ?' => $volunteerId, 'h.activity_date >= ?' => $from, 'h.activity_date <= ?' => $to] as $sql => $value) {
            if ($value !== null) {
                $conditions[] = $sql;
                $params[] = $value;
            }
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $params];
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function in(array $values): string
    {
        return implode(', ', array_fill(0, \count($values), '?'));
    }
}
