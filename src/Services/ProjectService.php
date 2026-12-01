<?php

declare(strict_types=1);

namespace Ehf\Api\Services;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Audit\AuditLogger;
use Ehf\Api\Authorisation\Principal;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;
use Ehf\Api\Http\Error\ErrorDetail;
use Ehf\Api\Infrastructure\Database\Database;
use Ehf\Api\Infrastructure\Database\Row;
use Ehf\Api\Infrastructure\Time\Clock;
use Ehf\Api\Repositories\ProjectRepository;

/**
 * Projects, activities and project staff (API §7.5; Workflow WF-05) with W2 approved:
 *
 * - W2-2 transitions: planned → active | cancelled; active → on_hold | completed | cancelled;
 *   on_hold → active | completed | cancelled. Completed and cancelled are final. A reason is
 *   required for on_hold, completed and cancelled.
 * - W2-3 blocking: completing or cancelling needs no active assignment and no open task
 *   (`409 invalid_transition`). Nothing is ended or cancelled automatically.
 * - W2-4: final projects are read-only (fields, activities, staff).
 * - W2-5 staff: active accounts holding full_admin or monitoring_admin; project_role is free text.
 * - W2-6: names unique ignoring case (collation) and trimmed; activities deactivated, never deleted.
 */
final readonly class ProjectService
{
    public const array STATUSES = ['planned', 'active', 'on_hold', 'completed', 'cancelled'];

    public const array FINAL = ['completed', 'cancelled'];

    public const array TRANSITIONS = [
        'planned' => ['active', 'cancelled'],
        'active' => ['on_hold', 'completed', 'cancelled'],
        'on_hold' => ['active', 'completed', 'cancelled'],
    ];

    private const array REASON_REQUIRED = ['on_hold', 'completed', 'cancelled'];

    public function __construct(
        private Database $db,
        private ProjectRepository $projects,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(?string $query, ?string $status, int $page, int $perPage): array
    {
        return [
            'items' => array_map(self::view(...), $this->projects->search($query, $status, $perPage, ($page - 1) * $perPage)),
            'total' => $this->projects->count($query, $status),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $id): array
    {
        return self::view($this->existing($id));
    }

    /**
     * @param array<string, ?string> $fields name, description, objectives, start_date, end_date
     *
     * @return array<string, mixed>
     */
    public function create(Principal $actor, array $fields, AuditContext $context): array
    {
        $id = $this->db->transaction(function () use ($actor, $fields, $context): int {
            self::assertDates($fields['start_date'] ?? null, $fields['end_date'] ?? null);
            $this->assertNameFree((string) $fields['name'], null);
            $id = $this->projects->insert($fields, $actor->userId);
            $this->audit->success($context, 'project.created', 'project', $id, ['fields' => self::names($fields)]);

            return $id;
        });

        return $this->get($id);
    }

    /**
     * @param array<string, ?string> $fields
     *
     * @return array<string, mixed>
     */
    public function update(Principal $actor, int $id, array $fields, int $version, AuditContext $context): array
    {
        $this->db->transaction(function () use ($actor, $id, $fields, $version, $context): void {
            $project = $this->editable($id, $version);
            $changes = array_filter($fields, static fn(?string $value, string $field): bool => $value !== Row::stringOrNull($project, $field), ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return;
            }
            if (\array_key_exists('start_date', $changes) && $changes['start_date'] === null) {
                throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('start_date', 'required', 'This field is required.')]);
            }
            self::assertDates(
                \array_key_exists('start_date', $changes) ? $changes['start_date'] : Row::stringOrNull($project, 'start_date'),
                \array_key_exists('end_date', $changes) ? $changes['end_date'] : Row::stringOrNull($project, 'end_date'),
            );
            if (isset($changes['name'])) {
                $this->assertNameFree($changes['name'], $id);
            }
            $this->projects->update($id, $changes, $version, $actor->userId, $this->now()) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'project.updated', 'project', $id, ['fields' => self::names($changes)]);
        });

        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function changeStatus(Principal $actor, int $id, string $to, ?string $reason, int $version, AuditContext $context): array
    {
        $this->db->transaction(function () use ($actor, $id, $to, $reason, $version, $context): void {
            $project = $this->existing($id, true);
            $from = Row::string($project, 'status');
            if (!\in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw new ApiException(ErrorCode::InvalidTransition, details: [new ErrorDetail('to_status', 'invalid_transition', "Not allowed from {$from}.")]);
            }
            if (Row::int($project, 'version') !== $version) {
                throw new ApiException(ErrorCode::StaleVersion);
            }
            if ($reason === null && \in_array($to, self::REASON_REQUIRED, true)) {
                throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('reason', 'required', 'A reason is required for this change.')]);
            }
            if (\in_array($to, self::FINAL, true)) {
                $details = [];
                if (($assignments = Row::int($project, 'active_assignments')) > 0) {
                    $details[] = new ErrorDetail('active_assignments', 'must_be_ended', "{$assignments} active assignment(s) must be ended first.");
                }
                if (($tasks = Row::int($project, 'open_tasks')) > 0) {
                    $details[] = new ErrorDetail('open_tasks', 'must_be_closed', "{$tasks} open task(s) must be completed or cancelled first.");
                }
                if ($details !== []) {
                    throw new ApiException(ErrorCode::InvalidTransition, 'The project still has work in progress.', $details);
                }
            }

            $this->projects->update($id, ['status' => $to], $version, $actor->userId, $this->now()) || throw new ApiException(ErrorCode::StaleVersion);
            // The projects table has no reason column: the reason is kept in the audit record (W2-20).
            $this->audit->success($context, 'project.status_changed', 'project', $id, ['from' => $from, 'to' => $to, 'reason' => $reason]);
        });

        return $this->get($id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function activities(int $projectId): array
    {
        $this->existing($projectId);

        return array_map(self::activityView(...), $this->projects->activities($projectId));
    }

    /**
     * @return array<string, mixed>
     */
    public function addActivity(Principal $actor, int $projectId, string $name, AuditContext $context): array
    {
        return $this->db->transaction(function () use ($actor, $projectId, $name, $context): array {
            $this->openProject($projectId);
            if ($this->projects->activityNameTaken($projectId, $name)) {
                throw new ApiException(ErrorCode::Duplicate, details: [new ErrorDetail('name', 'duplicate', 'This project already has an activity with this name.')]);
            }
            $id = $this->projects->insertActivity($projectId, $name, $actor->userId);
            $this->audit->success($context, 'project.activity_created', 'project_activity', $id, ['project_id' => $projectId]);

            return self::activityView($this->projects->activity($projectId, $id) ?? throw new ApiException(ErrorCode::NotFound));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function renameActivity(Principal $actor, int $projectId, int $activityId, string $name, int $version, AuditContext $context): array
    {
        return $this->db->transaction(function () use ($actor, $projectId, $activityId, $name, $version, $context): array {
            $activity = $this->activeActivity($projectId, $activityId, $version);
            if ($name !== Row::string($activity, 'name')) {
                if ($this->projects->activityNameTaken($projectId, $name, $activityId)) {
                    throw new ApiException(ErrorCode::Duplicate, details: [new ErrorDetail('name', 'duplicate', 'This project already has an activity with this name.')]);
                }
                $this->projects->updateActivity($activityId, ['name' => $name], $version, $actor->userId, $this->now()) || throw new ApiException(ErrorCode::StaleVersion);
                $this->audit->success($context, 'project.activity_updated', 'project_activity', $activityId, ['project_id' => $projectId, 'fields' => ['name']]);
            }

            return self::activityView($this->projects->activity($projectId, $activityId) ?? throw new ApiException(ErrorCode::NotFound));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function deactivateActivity(Principal $actor, int $projectId, int $activityId, ?string $reason, int $version, AuditContext $context): array
    {
        return $this->db->transaction(function () use ($actor, $projectId, $activityId, $reason, $version, $context): array {
            $this->activeActivity($projectId, $activityId, $version);
            $this->projects->updateActivity($activityId, ['active' => 0], $version, $actor->userId, $this->now()) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'project.activity_deactivated', 'project_activity', $activityId, ['project_id' => $projectId, 'reason' => $reason]);

            return self::activityView($this->projects->activity($projectId, $activityId) ?? throw new ApiException(ErrorCode::NotFound));
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function staff(int $projectId): array
    {
        $this->existing($projectId);

        return array_map(self::staffView(...), $this->projects->staff($projectId));
    }

    /**
     * @return array<string, mixed>
     */
    public function addStaff(Principal $actor, int $projectId, int $userId, ?string $role, AuditContext $context): array
    {
        return $this->db->transaction(function () use ($actor, $projectId, $userId, $role, $context): array {
            $this->openProject($projectId);
            if (!$this->projects->isStaffAccount($userId)) {
                throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('user_id', 'not_staff', 'Must be an active Full Admin or Monitoring Admin account.')]);
            }
            if ($this->projects->staffActive($projectId, $userId)) {
                throw new ApiException(ErrorCode::Duplicate, details: [new ErrorDetail('user_id', 'duplicate', 'Already on this project.')]);
            }
            $id = $this->projects->addStaff($projectId, $userId, $role, $actor->userId, $this->now());
            $this->audit->success($context, 'project.staff_added', 'project', $projectId, ['staff_id' => $id, 'user_id' => $userId]);

            return self::staffView($this->projects->staffRow($projectId, $id) ?? throw new ApiException(ErrorCode::NotFound));
        });
    }

    public function removeStaff(Principal $actor, int $projectId, int $staffId, ?string $reason, AuditContext $context): void
    {
        $this->db->transaction(function () use ($actor, $projectId, $staffId, $reason, $context): void {
            $this->openProject($projectId);
            $row = $this->projects->staffRow($projectId, $staffId, true) ?? throw new ApiException(ErrorCode::NotFound);
            if (Row::stringOrNull($row, 'removed_at') !== null) {
                throw new ApiException(ErrorCode::InvalidTransition, 'This staff member was already removed.');
            }
            $this->projects->removeStaff($staffId, $reason, $actor->userId, $this->now());
            $this->audit->success($context, 'project.staff_removed', 'project', $projectId, ['staff_id' => $staffId, 'user_id' => Row::int($row, 'user_id')]);
        });
    }

    /**
     * @return array<string, scalar|null>
     */
    private function existing(int $id, bool $forUpdate = false): array
    {
        return $this->projects->find($id, $forUpdate) ?? throw new ApiException(ErrorCode::NotFound);
    }

    /**
     * W2-4: the project exists, is locked and is not final.
     *
     * @return array<string, scalar|null>
     */
    private function openProject(int $id): array
    {
        $project = $this->existing($id, true);
        if (\in_array(Row::string($project, 'status'), self::FINAL, true)) {
            throw new ApiException(ErrorCode::InvalidTransition, 'This project is closed and can no longer be changed.');
        }

        return $project;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function editable(int $id, int $version): array
    {
        $project = $this->openProject($id);
        if (Row::int($project, 'version') !== $version) {
            throw new ApiException(ErrorCode::StaleVersion);
        }

        return $project;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function activeActivity(int $projectId, int $activityId, int $version): array
    {
        $this->openProject($projectId);
        $activity = $this->projects->activity($projectId, $activityId, true) ?? throw new ApiException(ErrorCode::NotFound);
        if (Row::int($activity, 'active') !== 1) {
            throw new ApiException(ErrorCode::InvalidTransition, 'This activity is deactivated.');
        }
        if (Row::int($activity, 'version') !== $version) {
            throw new ApiException(ErrorCode::StaleVersion);
        }

        return $activity;
    }

    private function assertNameFree(string $name, ?int $exceptId): void
    {
        if ($this->projects->nameTaken($name, $exceptId)) {
            throw new ApiException(ErrorCode::Duplicate, 'A project with this name already exists.', [new ErrorDetail('name', 'duplicate', 'Already used by another project.')]);
        }
    }

    private static function assertDates(?string $start, ?string $end): void
    {
        if ($start !== null && $end !== null && $end < $start) {
            throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('end_date', 'before_start', 'Must be on or after the start date.')]);
        }
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<string>
     */
    private static function names(array $fields): array
    {
        $names = array_keys($fields);
        sort($names);

        return $names;
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private static function view(array $row): array
    {
        return [
            'id' => Row::int($row, 'id'),
            'name' => Row::string($row, 'name'),
            'description' => Row::stringOrNull($row, 'description'),
            'objectives' => Row::stringOrNull($row, 'objectives'),
            'start_date' => Row::string($row, 'start_date'),
            'end_date' => Row::stringOrNull($row, 'end_date'),
            'status' => Row::string($row, 'status'),
            'active_assignments' => Row::int($row, 'active_assignments'),
            'open_tasks' => Row::int($row, 'open_tasks'),
            'created_at' => Row::isoOrNull($row, 'created_at'),
            'updated_at' => Row::isoOrNull($row, 'updated_at'),
            'version' => Row::int($row, 'version'),
        ];
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private static function activityView(array $row): array
    {
        return [
            'id' => Row::int($row, 'id'),
            'project_id' => Row::int($row, 'project_id'),
            'name' => Row::string($row, 'name'),
            'active' => Row::int($row, 'active') === 1,
            'created_at' => Row::isoOrNull($row, 'created_at'),
            'updated_at' => Row::isoOrNull($row, 'updated_at'),
            'version' => Row::int($row, 'version'),
        ];
    }

    /**
     * Staff rows show the display name only (no other account data; API Appendix B).
     *
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private static function staffView(array $row): array
    {
        return [
            'id' => Row::int($row, 'id'),
            'project_id' => Row::int($row, 'project_id'),
            'user_id' => Row::int($row, 'user_id'),
            'display_name' => Row::string($row, 'display_name'),
            'project_role' => Row::stringOrNull($row, 'project_role'),
            'added_by' => Row::int($row, 'added_by_user_id'),
            'added_at' => Row::isoOrNull($row, 'added_at'),
            'removed_at' => Row::isoOrNull($row, 'removed_at'),
            'removed_by' => Row::intOrNull($row, 'removed_by_user_id'),
            'remove_reason' => Row::stringOrNull($row, 'remove_reason'),
        ];
    }

    private function now(): string
    {
        return Database::timestamp($this->clock->now());
    }
}
