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
use Ehf\Api\Infrastructure\Time\UkDate;
use Ehf\Api\Repositories\AssignmentRepository;
use Ehf\Api\Repositories\ProjectRepository;

/**
 * Volunteer assignments to projects (API §7.6; Workflow WF-06) with W1 and W2 approved:
 *
 * - W2-7: active → ended (final); a returning volunteer gets a new assignment.
 * - W2-8: only active projects take new assignments. W1: the volunteer is accepted or active.
 *   One active assignment per volunteer and project (`409 duplicate`, also enforced by the database).
 * - W2-9: dates inside the project's dates; only active assignments are edited; when ending,
 *   end_date is required, not before the start and not in the future (UK date); no automatic ending.
 * - W2-10: an assignment cannot end while the volunteer is the current assignee of an open task in
 *   the project (`409 invalid_transition`); nothing is reassigned automatically.
 * - W2-18: nobody assigns the volunteer record linked to their own account.
 * - Ending an assignment never changes recorded hours (WF-06).
 */
final readonly class AssignmentService
{
    public const array STATUSES = ['active', 'ended'];

    public function __construct(
        private Database $db,
        private AssignmentRepository $assignments,
        private ProjectRepository $projects,
        private WorkGuards $guards,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(?int $volunteerId, ?int $projectId, ?string $status, int $page, int $perPage): array
    {
        return [
            'items' => array_map(self::view(...), $this->assignments->search($volunteerId, $projectId, $status, $perPage, ($page - 1) * $perPage)),
            'total' => $this->assignments->count($volunteerId, $projectId, $status),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(Principal $actor, int $volunteerId, int $projectId, string $role, string $start, ?string $end, AuditContext $context): array
    {
        $this->guards->volunteerFor($actor, $volunteerId, 'volunteer_id', 'assignment.created', 'volunteer', $volunteerId, $context);

        $id = $this->db->transaction(function () use ($actor, $volunteerId, $projectId, $role, $start, $end, $context): int {
            $project = $this->projects->find($projectId, true)
                ?? throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('project_id', 'not_found', 'No such project.')]);
            if (Row::string($project, 'status') !== 'active') {
                throw new ApiException(ErrorCode::InvalidTransition, 'Volunteers can be assigned only to active projects.', [new ErrorDetail('project_id', 'project_not_active', 'The project must be active.')]);
            }
            $this->guards->assertEligible($volunteerId, 'volunteer_id');
            self::assertDates($project, $start, $end);
            if ($this->assignments->activeId($volunteerId, $projectId) !== null) {
                throw new ApiException(ErrorCode::Duplicate, 'This volunteer is already assigned to this project.', [new ErrorDetail('volunteer_id', 'duplicate', 'Already actively assigned.')]);
            }

            $id = $this->assignments->insert($volunteerId, $projectId, $role, $start, $end, $actor->userId);
            $this->audit->success($context, 'assignment.created', 'assignment', $id, ['volunteer_id' => $volunteerId, 'project_id' => $projectId]);

            return $id;
        });

        return $this->get($id);
    }

    /**
     * @param array{role?: string, end_date?: ?string} $changes
     *
     * @return array<string, mixed>
     */
    public function update(Principal $actor, int $id, array $changes, int $version, AuditContext $context): array
    {
        $this->db->transaction(function () use ($actor, $id, $changes, $version, $context): void {
            $assignment = $this->active($id, $version);
            $changes = array_filter($changes, static fn(?string $value, string $field): bool => $value !== Row::stringOrNull($assignment, $field), ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return;
            }
            if (\array_key_exists('end_date', $changes)) {
                $project = $this->projects->find(Row::int($assignment, 'project_id')) ?? throw new ApiException(ErrorCode::NotFound);
                self::assertDates($project, Row::string($assignment, 'start_date'), $changes['end_date']);
            }
            $this->assignments->update($id, $changes, $version, $actor->userId, $this->now()) || throw new ApiException(ErrorCode::StaleVersion);
            $fields = array_keys($changes);
            sort($fields);
            $this->audit->success($context, 'assignment.updated', 'assignment', $id, ['fields' => $fields]);
        });

        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function end(Principal $actor, int $id, string $endDate, ?string $reason, int $version, AuditContext $context): array
    {
        $this->db->transaction(function () use ($actor, $id, $endDate, $reason, $version, $context): void {
            $assignment = $this->active($id, $version);
            if ($endDate < Row::string($assignment, 'start_date')) {
                throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('end_date', 'before_start', 'Must be on or after the start date.')]);
            }
            if ($endDate > UkDate::today($this->clock)) {
                throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('end_date', 'future', 'Cannot be in the future; record a planned end with PATCH end_date.')]);
            }
            $held = $this->assignments->openTasksHeld(Row::int($assignment, 'volunteer_id'), Row::int($assignment, 'project_id'));
            if ($held > 0) {
                throw new ApiException(ErrorCode::InvalidTransition, 'The volunteer still holds open tasks in this project.', [
                    new ErrorDetail('open_tasks', 'must_be_reassigned_or_closed', "{$held} open task(s) must be reassigned, completed or cancelled first."),
                ]);
            }

            $this->assignments->end($id, $endDate, $reason, $version, $actor->userId, $this->now()) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'assignment.ended', 'assignment', $id, ['volunteer_id' => Row::int($assignment, 'volunteer_id'), 'project_id' => Row::int($assignment, 'project_id')]);
        });

        return $this->get($id);
    }

    /**
     * GET /me/assignments: the volunteer's own assignments with limited project fields.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(Principal $principal, ?string $status): array
    {
        if ($principal->volunteerId === null) {
            return [];
        }

        return array_map(static fn(array $row): array => [
            'id' => Row::int($row, 'id'),
            'project' => ['id' => Row::int($row, 'project_id'), 'name' => Row::string($row, 'project_name'), 'status' => Row::string($row, 'project_status')],
            'role' => Row::string($row, 'role'),
            'start_date' => Row::string($row, 'start_date'),
            'end_date' => Row::stringOrNull($row, 'end_date'),
            'status' => Row::string($row, 'status'),
        ], $this->assignments->forVolunteer($principal->volunteerId, $status));
    }

    /**
     * GET /me/projects: projects the volunteer is or was assigned to (limited fields; no staff).
     *
     * @return list<array<string, mixed>>
     */
    public function myProjects(Principal $principal, ?string $status): array
    {
        if ($principal->volunteerId === null) {
            return [];
        }

        return array_map(static fn(array $row): array => [
            'id' => Row::int($row, 'id'),
            'name' => Row::string($row, 'name'),
            'description' => Row::stringOrNull($row, 'description'),
            'start_date' => Row::string($row, 'start_date'),
            'end_date' => Row::stringOrNull($row, 'end_date'),
            'status' => Row::string($row, 'status'),
        ], $this->assignments->projectsForVolunteer($principal->volunteerId, $status));
    }

    /**
     * @return array<string, mixed>
     */
    private function get(int $id): array
    {
        return self::view($this->assignments->find($id) ?? throw new ApiException(ErrorCode::NotFound));
    }

    /**
     * @return array<string, scalar|null>
     */
    private function active(int $id, int $version): array
    {
        $assignment = $this->assignments->find($id, true) ?? throw new ApiException(ErrorCode::NotFound);
        if (Row::string($assignment, 'status') !== 'active') {
            throw new ApiException(ErrorCode::InvalidTransition, 'This assignment has ended.');
        }
        if (Row::int($assignment, 'version') !== $version) {
            throw new ApiException(ErrorCode::StaleVersion);
        }

        return $assignment;
    }

    /**
     * W2-9: inside the project's dates, end on or after start.
     *
     * @param array<string, scalar|null> $project
     */
    private static function assertDates(array $project, string $start, ?string $end): void
    {
        $details = [];
        if ($start < Row::string($project, 'start_date')) {
            $details[] = new ErrorDetail('start_date', 'before_project_start', 'Cannot be before the project starts.');
        }
        if ($end !== null && $end < $start) {
            $details[] = new ErrorDetail('end_date', 'before_start', 'Must be on or after the start date.');
        }
        $projectEnd = Row::stringOrNull($project, 'end_date');
        if ($end !== null && $projectEnd !== null && $end > $projectEnd) {
            $details[] = new ErrorDetail('end_date', 'after_project_end', 'Cannot be after the project ends.');
        }
        if ($details !== []) {
            throw new ApiException(ErrorCode::ValidationFailed, details: $details);
        }
    }

    /**
     * Volunteer basic fields only (API §7.6).
     *
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private static function view(array $row): array
    {
        return [
            'id' => Row::int($row, 'id'),
            'volunteer' => ['id' => Row::int($row, 'volunteer_id'), 'reference' => Row::string($row, 'volunteer_reference'), 'name' => Row::string($row, 'volunteer_name'), 'status' => Row::string($row, 'volunteer_status')],
            'project' => ['id' => Row::int($row, 'project_id'), 'name' => Row::string($row, 'project_name'), 'status' => Row::string($row, 'project_status')],
            'role' => Row::string($row, 'role'),
            'start_date' => Row::string($row, 'start_date'),
            'end_date' => Row::stringOrNull($row, 'end_date'),
            'status' => Row::string($row, 'status'),
            'ended_at' => Row::isoOrNull($row, 'ended_at'),
            'ended_by' => Row::intOrNull($row, 'ended_by_user_id'),
            'end_reason' => Row::stringOrNull($row, 'end_reason'),
            'created_at' => Row::isoOrNull($row, 'created_at'),
            'updated_at' => Row::isoOrNull($row, 'updated_at'),
            'version' => Row::int($row, 'version'),
        ];
    }

    private function now(): string
    {
        return Database::timestamp($this->clock->now());
    }
}
