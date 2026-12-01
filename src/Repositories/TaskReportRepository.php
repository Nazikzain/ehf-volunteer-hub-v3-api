<?php

declare(strict_types=1);

namespace Ehf\Api\Repositories;

use Ehf\Api\Infrastructure\Database\Database;

/**
 * Task reports, frozen versions, attachments, decisions and decision notes (Database V1.4 §5.7).
 * Staff-facing reads use versions only; the working columns of task_reports are the volunteer's
 * private draft (API §7.8).
 */
final readonly class TaskReportRepository
{
    /** W9-1: open report statuses. */
    public const array OPEN = ['draft', 'submitted', 'under_review', 'changes_requested'];

    /** Report content fields (API §7.8). */
    public const array FIELDS = ['title', 'work_summary', 'activities', 'results', 'challenges', 'comments', 'progress_percent', 'reported_minutes'];

    private const string SELECT = 'SELECT r.id, r.task_id, r.volunteer_id, r.status, r.current_version_no, r.title, r.work_summary, r.activities, r.results,
        r.challenges, r.comments, r.progress_percent, r.reported_minutes, r.created_at, r.updated_at, r.version,
        t.title AS task_title, t.status AS task_status, t.due_date AS task_due_date, t.project_id, p.name AS project_name, p.status AS project_status,
        ta.volunteer_id AS current_assignee_id,
        v.reference AS volunteer_reference, v.full_name AS volunteer_name, v.status AS volunteer_status, v.user_id AS volunteer_user_id, v.email AS volunteer_email, v.phone AS volunteer_phone
        FROM task_reports r JOIN tasks t ON t.id = r.task_id JOIN projects p ON p.id = t.project_id
        JOIN volunteers v ON v.id = r.volunteer_id
        LEFT JOIN task_assignees ta ON ta.task_id = t.id AND ta.active_key = 1';

    public function __construct(private Database $db) {}

    /**
     * @return array<string, scalar|null>|null
     */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        if ($forUpdate) {
            $this->db->value('SELECT id FROM task_reports WHERE id = ? FOR UPDATE', [$id]);
        }

        return $this->db->one(self::SELECT . ' WHERE r.id = ?', [$id]);
    }

    public function openFor(int $taskId, int $volunteerId): ?int
    {
        $id = $this->db->value(
            'SELECT id FROM task_reports WHERE task_id = ? AND volunteer_id = ? AND status IN (' . self::placeholders(self::OPEN) . ') ORDER BY id LIMIT 1',
            [$taskId, $volunteerId, ...self::OPEN],
        );

        return $id === null ? null : (int) $id;
    }

    /**
     * @param array<string, scalar|null> $fields
     */
    public function insert(int $taskId, int $volunteerId, array $fields, int $userId): int
    {
        $columns = ['task_id' => $taskId, 'volunteer_id' => $volunteerId, 'created_by_user_id' => $userId] + $fields;

        return $this->db->insert(
            'INSERT INTO task_reports (' . implode(', ', array_keys($columns)) . ') VALUES (' . self::placeholders($columns) . ')',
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
            'UPDATE task_reports SET ' . implode(', ', [...$set, 'updated_at = ?', 'updated_by_user_id = ?', 'version = version + 1']) . ' WHERE id = ? AND version = ?',
            [...array_values($columns), $now, $userId, $id, $version],
        ) > 0;
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function forVolunteer(int $volunteerId, ?string $status): array
    {
        return $this->db->all(self::SELECT . ' WHERE r.volunteer_id = ?' . ($status === null ? '' : ' AND r.status = ?') . ' ORDER BY r.updated_at DESC, r.id DESC', $status === null ? [$volunteerId] : [$volunteerId, $status]);
    }

    /**
     * Review queue: submitted reports only (current_version_no > 0), never drafts.
     *
     * @return list<array<string, scalar|null>>
     */
    public function queue(?string $status, ?int $projectId, ?int $volunteerId, ?string $from, ?string $to, int $limit, int $offset): array
    {
        [$where, $params] = self::queueFilters($status, $projectId, $volunteerId, $from, $to);

        return $this->db->all(self::SELECT . " {$where} ORDER BY r.updated_at, r.id LIMIT {$limit} OFFSET {$offset}", $params);
    }

    public function countQueue(?string $status, ?int $projectId, ?int $volunteerId, ?string $from, ?string $to): int
    {
        [$where, $params] = self::queueFilters($status, $projectId, $volunteerId, $from, $to);

        return (int) $this->db->value("SELECT COUNT(*) FROM task_reports r JOIN tasks t ON t.id = r.task_id {$where}", $params);
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function versions(int $reportId): array
    {
        return $this->db->all('SELECT id, version_no, title, work_summary, activities, results, challenges, comments, progress_percent, reported_minutes, submitted_by_user_id, submitted_at FROM task_report_versions WHERE task_report_id = ? ORDER BY version_no', [$reportId]);
    }

    /**
     * @param array<string, scalar|null> $fields
     */
    public function insertVersion(int $reportId, int $versionNo, array $fields, int $userId, string $now): int
    {
        $columns = ['task_report_id' => $reportId, 'version_no' => $versionNo, 'submitted_by_user_id' => $userId, 'submitted_at' => $now] + $fields;

        return $this->db->insert(
            'INSERT INTO task_report_versions (' . implode(', ', array_keys($columns)) . ') VALUES (' . self::placeholders($columns) . ')',
            array_values($columns),
        );
    }

    public function versionId(int $reportId, int $versionNo): int
    {
        return (int) $this->db->value('SELECT id FROM task_report_versions WHERE task_report_id = ? AND version_no = ?', [$reportId, $versionNo]);
    }

    /**
     * Attachments of the editable draft set (not yet bound to a version, not removed).
     *
     * @return list<array<string, scalar|null>>
     */
    public function draftAttachments(int $reportId): array
    {
        return $this->db->all(
            'SELECT a.id, a.file_id, f.storage_key, f.original_name, f.mime_detected, f.size_bytes, a.added_at FROM task_report_attachments a JOIN files f ON f.id = a.file_id
             WHERE a.task_report_id = ? AND a.version_id IS NULL AND a.removed_at IS NULL ORDER BY a.id',
            [$reportId],
        );
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function versionAttachments(int $reportId): array
    {
        return $this->db->all(
            'SELECT a.id, a.version_id, a.file_id, f.storage_key, f.original_name, f.mime_detected, f.size_bytes FROM task_report_attachments a JOIN files f ON f.id = a.file_id
             WHERE a.task_report_id = ? AND a.version_id IS NOT NULL ORDER BY a.version_id, a.id',
            [$reportId],
        );
    }

    public function addAttachment(int $reportId, int $fileId, string $now): void
    {
        $this->db->execute('INSERT INTO task_report_attachments (task_report_id, file_id, added_at) VALUES (?, ?, ?)', [$reportId, $fileId, $now]);
    }

    public function removeDraftAttachment(int $reportId, int $fileId, string $now): bool
    {
        return $this->db->execute('UPDATE task_report_attachments SET removed_at = ? WHERE task_report_id = ? AND file_id = ? AND version_id IS NULL AND removed_at IS NULL', [$now, $reportId, $fileId]) > 0;
    }

    /**
     * A9-5: is the file used by a submitted version or by any other live draft set?
     */
    public function fileStillUsed(int $fileId): bool
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM task_report_attachments WHERE file_id = ? AND (version_id IS NOT NULL OR removed_at IS NULL)', [$fileId]) > 0;
    }

    public function bindDraft(int $reportId, int $versionId): int
    {
        return $this->db->execute('UPDATE task_report_attachments SET version_id = ? WHERE task_report_id = ? AND version_id IS NULL AND removed_at IS NULL', [$versionId, $reportId]);
    }

    /**
     * A9-3: the decided version's files become the next draft set (same files, new rows).
     */
    public function carryForward(int $reportId, int $versionId, string $now): void
    {
        $this->db->execute(
            'INSERT INTO task_report_attachments (task_report_id, file_id, added_at) SELECT task_report_id, file_id, ? FROM task_report_attachments WHERE task_report_id = ? AND version_id = ?',
            [$now, $reportId, $versionId],
        );
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function decisions(int $reportId): array
    {
        return $this->db->all(
            'SELECT d.id, d.version_id, d.decision, d.feedback, d.decided_by_user_id, d.decided_at, n.note FROM task_report_decisions d
             LEFT JOIN task_report_decision_notes n ON n.decision_id = d.id WHERE d.task_report_id = ? ORDER BY d.decided_at, d.id',
            [$reportId],
        );
    }

    public function insertDecision(int $reportId, int $versionId, string $decision, ?string $feedback, int $userId, string $now): int
    {
        return $this->db->insert(
            'INSERT INTO task_report_decisions (task_report_id, version_id, decision, feedback, decided_by_user_id, decided_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$reportId, $versionId, $decision, $feedback, $userId, $now],
        );
    }

    public function insertNote(int $decisionId, string $note, int $userId, string $now): void
    {
        $this->db->execute('INSERT INTO task_report_decision_notes (decision_id, note, created_by_user_id, created_at) VALUES (?, ?, ?, ?)', [$decisionId, $note, $userId, $now]);
    }

    /**
     * Rows that attach a file, with the owning report's author (for download checks).
     *
     * @return list<array<string, scalar|null>>
     */
    public function attachmentsOfFile(int $fileId): array
    {
        return $this->db->all('SELECT a.task_report_id, a.version_id, a.removed_at, r.volunteer_id FROM task_report_attachments a JOIN task_reports r ON r.id = a.task_report_id WHERE a.file_id = ?', [$fileId]);
    }

    /**
     * Was the volunteer actively assigned to the project on the date (decision context, API §6.6)?
     */
    public function assignedOn(int $volunteerId, int $projectId, string $date): bool
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM volunteer_assignments WHERE volunteer_id = ? AND project_id = ? AND start_date <= ? AND (end_date IS NULL OR end_date >= ?)',
            [$volunteerId, $projectId, $date, $date],
        ) > 0;
    }

    /**
     * @return array{0: string, 1: list<scalar|null>}
     */
    private static function queueFilters(?string $status, ?int $projectId, ?int $volunteerId, ?string $from, ?string $to): array
    {
        $conditions = ['r.current_version_no > 0'];
        $params = [];
        foreach (['r.status' => $status, 't.project_id' => $projectId, 'r.volunteer_id' => $volunteerId] as $column => $value) {
            if ($value !== null) {
                $conditions[] = "{$column} = ?";
                $params[] = $value;
            }
        }
        $latest = '(SELECT MAX(s.submitted_at) FROM task_report_versions s WHERE s.task_report_id = r.id)';
        if ($from !== null) {
            $conditions[] = "{$latest} >= ?";
            $params[] = $from . ' 00:00:00';
        }
        if ($to !== null) {
            $conditions[] = "{$latest} < DATE_ADD(?, INTERVAL 1 DAY)";
            $params[] = $to;
        }

        return ['WHERE ' . implode(' AND ', $conditions), $params];
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, \count($values), '?'));
    }
}
