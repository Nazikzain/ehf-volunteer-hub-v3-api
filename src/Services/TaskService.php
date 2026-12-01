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
use Ehf\Api\Repositories\TaskRepository;
use Ehf\Api\Repositories\VolunteerRepository;

/**
 * Tasks, task assignment and volunteer progress (API §7.3, §7.7; Workflow WF-07) with W2 approved:
 *
 * - W2-11: overdue = due date before today (UK) while not_started or in_progress; never stored.
 * - W2-12 (manual while AC-5 is pending; Full Admin only): not_started → in_progress | cancelled;
 *   in_progress → submitted | completed | cancelled; submitted → in_progress | completed | cancelled.
 *   Completed and cancelled are final. A reason is required for cancelled and submitted → in_progress.
 * - W2-13: progress by the current assignee on an open task; progress only, never the status.
 * - W2-14: tasks are created in planned or active projects; project_id never changes; final tasks
 *   are read-only; tasks in on-hold projects can be edited but not created.
 * - W2-15/16: one active assignee; the assignee is accepted or active (W1) and actively assigned to
 *   the project; reassignment closes the previous assignee row, keeps status and progress, needs a
 *   reason, and is recorded; assigning the same volunteer again changes nothing. Assignment needs
 *   an active project (W2-4). W2-17: no unassign without a replacement.
 * - W2-18: nobody assigns the volunteer record linked to their own account.
 * - W2-20: every change is a task event; audit details hold names and ids, never values. A
 *   volunteer sees their own task's events without staff identities or staff notes.
 */
final readonly class TaskService
{
    public const array STATUSES = ['not_started', 'in_progress', 'submitted', 'completed', 'cancelled'];

    public const array PRIORITIES = ['high', 'medium', 'low'];

    public const array TRANSITIONS = [
        'not_started' => ['in_progress', 'cancelled'],
        'in_progress' => ['submitted', 'completed', 'cancelled'],
        'submitted' => ['in_progress', 'completed', 'cancelled'],
    ];

    /** Editable task fields (PATCH /tasks/{id}); project_id is never editable. */
    public const array FIELDS = ['title', 'description', 'instructions', 'deliverables', 'priority', 'start_date', 'due_date'];

    public function __construct(
        private Database $db,
        private TaskRepository $tasks,
        private ProjectRepository $projects,
        private AssignmentRepository $assignments,
        private VolunteerRepository $volunteers,
        private WorkGuards $guards,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(?int $projectId, ?int $volunteerId, ?string $status, ?bool $overdue, int $page, int $perPage): array
    {
        $today = UkDate::today($this->clock);

        return [
            'items' => array_map(fn(array $row): array => $this->view($row), $this->tasks->search($projectId, $volunteerId, $status, $overdue, $today, $perPage, ($page - 1) * $perPage)),
            'total' => $this->tasks->count($projectId, $volunteerId, $status, $overdue, $today),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $id): array
    {
        return $this->view($this->existing($id));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(int $id): array
    {
        $this->existing($id);

        return array_map(static fn(array $row): array => [
            'id' => Row::int($row, 'id'),
            'type' => Row::string($row, 'event_type'),
            'from_status' => Row::stringOrNull($row, 'from_status'),
            'to_status' => Row::stringOrNull($row, 'to_status'),
            'progress_percent' => Row::intOrNull($row, 'progress_percent'),
            'note' => Row::stringOrNull($row, 'note'),
            'actor_user_id' => Row::intOrNull($row, 'actor_user_id'),
            'occurred_at' => Row::isoOrNull($row, 'occurred_at'),
        ], $this->tasks->events($id));
    }

    /**
     * @param array<string, ?string> $fields
     *
     * @return array<string, mixed>
     */
    public function create(Principal $actor, int $projectId, array $fields, ?int $assignee, AuditContext $context): array
    {
        if ($assignee !== null) {
            $this->guards->volunteerFor($actor, $assignee, 'assignee_volunteer_id', 'task.created', 'project', $projectId, $context);
        }

        $id = $this->db->transaction(function () use ($actor, $projectId, $fields, $assignee, $context): int {
            $project = $this->projects->find($projectId, true)
                ?? throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('project_id', 'not_found', 'No such project.')]);
            if (!\in_array(Row::string($project, 'status'), ['planned', 'active'], true)) {
                throw new ApiException(ErrorCode::InvalidTransition, 'Tasks can be created only in planned or active projects.', [new ErrorDetail('project_id', 'project_not_open', 'The project must be planned or active.')]);
            }
            self::assertDates($fields['start_date'] ?? null, $fields['due_date'] ?? null);

            $now = $this->now();
            $id = $this->tasks->insert(['project_id' => $projectId] + $fields, $actor->userId);
            $this->tasks->event($id, 'created', null, 'not_started', 0, null, $actor->userId, $now);
            $this->audit->success($context, 'task.created', 'task', $id, ['project_id' => $projectId, 'fields' => self::names($fields)]);
            if ($assignee !== null) {
                $this->assignWithin($actor, $id, $project, $assignee, null, null, 'assignee_volunteer_id', $context, $now);
            }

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
            $task = $this->open($id, $version);
            $changes = array_filter($fields, static fn(?string $value, string $field): bool => $value !== Row::stringOrNull($task, $field), ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return;
            }
            foreach (['title', 'priority'] as $required) {
                if (\array_key_exists($required, $changes) && $changes[$required] === null) {
                    throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail($required, 'required', 'This field cannot be empty.')]);
                }
            }
            self::assertDates(
                \array_key_exists('start_date', $changes) ? $changes['start_date'] : Row::stringOrNull($task, 'start_date'),
                \array_key_exists('due_date', $changes) ? $changes['due_date'] : Row::stringOrNull($task, 'due_date'),
            );
            $now = $this->now();
            $this->tasks->update($id, $changes, $version, $actor->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $names = self::names($changes);
            $this->tasks->event($id, 'edited', null, null, null, 'Fields: ' . implode(', ', $names), $actor->userId, $now);
            $this->audit->success($context, 'task.updated', 'task', $id, ['fields' => $names]);
        });

        return $this->get($id);
    }

    /**
     * POST /tasks/{id}/assign — assign or reassign (W2-15, W2-16).
     *
     * @return array<string, mixed>
     */
    public function assign(Principal $actor, int $id, int $volunteerId, ?string $reason, int $version, AuditContext $context): array
    {
        $this->guards->volunteerFor($actor, $volunteerId, 'volunteer_id', 'task.assigned', 'task', $id, $context);

        $this->db->transaction(function () use ($actor, $id, $volunteerId, $reason, $version, $context): void {
            $task = $this->open($id, $version);
            if (Row::intOrNull($task, 'assignee_id') === $volunteerId) {
                return; // the same volunteer again: no change, no event (W2-16)
            }
            $project = $this->projects->find(Row::int($task, 'project_id'), true) ?? throw new ApiException(ErrorCode::NotFound);
            $now = $this->now();
            $this->assignWithin($actor, $id, $project, $volunteerId, $task, $reason, 'volunteer_id', $context, $now);
            $this->tasks->update($id, [], $version, $actor->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
        });

        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function changeStatus(Principal $actor, int $id, string $to, ?string $reason, int $version, AuditContext $context): array
    {
        $this->db->transaction(function () use ($actor, $id, $to, $reason, $version, $context): void {
            $task = $this->existing($id, true);
            $from = Row::string($task, 'status');
            if (!\in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw new ApiException(ErrorCode::InvalidTransition, details: [new ErrorDetail('to_status', 'invalid_transition', "Not allowed from {$from}.")]);
            }
            if (Row::int($task, 'version') !== $version) {
                throw new ApiException(ErrorCode::StaleVersion);
            }
            if ($reason === null && ($to === 'cancelled' || ($from === 'submitted' && $to === 'in_progress'))) {
                throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('reason', 'required', 'A reason is required for this change.')]);
            }

            $now = $this->now();
            $this->tasks->update($id, ['status' => $to, 'completed_at' => $to === 'completed' ? $now : null], $version, $actor->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $this->tasks->event($id, 'status_changed', $from, $to, null, $reason, $actor->userId, $now);
            $this->audit->success($context, 'task.status_changed', 'task', $id, ['from' => $from, 'to' => $to]);
        });

        return $this->get($id);
    }

    /**
     * GET /me/tasks: tasks whose current assignee is the caller (W2-16).
     *
     * @return list<array<string, mixed>>
     */
    public function mine(Principal $principal, ?string $status): array
    {
        if ($principal->volunteerId === null) {
            return [];
        }

        return array_map(fn(array $row): array => $this->volunteerView($row), $this->tasks->forAssignee($principal->volunteerId, $status));
    }

    /**
     * GET /me/tasks/{id}: own task with its history as the volunteer may see it (W2-20).
     *
     * @return array<string, mixed>
     */
    public function myTask(Principal $principal, int $id): array
    {
        $task = $this->ownTask($principal, $id);
        $events = array_map(static function (array $row) use ($principal): array {
            $own = Row::intOrNull($row, 'actor_user_id') === $principal->userId;

            return [
                'type' => Row::string($row, 'event_type'),
                'from_status' => Row::stringOrNull($row, 'from_status'),
                'to_status' => Row::stringOrNull($row, 'to_status'),
                'progress_percent' => Row::intOrNull($row, 'progress_percent'),
                'note' => $own ? Row::stringOrNull($row, 'note') : null,
                'by' => $own ? 'you' : 'staff',
                'occurred_at' => Row::isoOrNull($row, 'occurred_at'),
            ];
        }, $this->tasks->events($id));

        return $this->volunteerView($task) + ['events' => $events];
    }

    /**
     * POST /me/tasks/{id}/progress (W2-13).
     *
     * @return array<string, mixed>
     */
    public function progress(Principal $principal, int $id, int $percent, ?string $note, AuditContext $context): array
    {
        $this->db->transaction(function () use ($principal, $id, $percent, $note, $context): void {
            $task = $this->existing($id, true);
            if ($principal->volunteerId === null || Row::intOrNull($task, 'assignee_id') !== $principal->volunteerId) {
                throw new ApiException(ErrorCode::NotFound);
            }
            if (!\in_array(Row::string($task, 'status'), TaskRepository::OPEN, true) || \in_array(Row::string($task, 'project_status'), ProjectService::FINAL, true)) {
                throw new ApiException(ErrorCode::InvalidTransition, 'Progress can be updated only on open tasks.');
            }
            $now = $this->now();
            $this->tasks->update($id, ['progress_percent' => $percent], Row::int($task, 'version'), $principal->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $this->tasks->event($id, 'progress', null, null, $percent, $note, $principal->userId, $now);
            $this->audit->success($context, 'task.progress_updated', 'task', $id, ['progress_percent' => $percent]);
        });

        return $this->myTask($principal, $id);
    }

    /**
     * Records an assignment inside the caller's transaction. The project row is locked; the
     * volunteer's assignment row is locked so it cannot end meanwhile (W2-10).
     *
     * @param array<string, scalar|null>      $project
     * @param array<string, scalar|null>|null $task    current task when reassigning
     */
    private function assignWithin(Principal $actor, int $taskId, array $project, int $volunteerId, ?array $task, ?string $reason, string $field, AuditContext $context, string $now): void
    {
        if (Row::string($project, 'status') !== 'active') {
            throw new ApiException(ErrorCode::InvalidTransition, 'Tasks can be assigned only in active projects.', [new ErrorDetail($field, 'project_not_active', 'The project must be active.')]);
        }
        $this->guards->assertEligible($volunteerId, $field);
        if ($this->assignments->activeId($volunteerId, Row::int($project, 'id')) === null) {
            throw new ApiException(ErrorCode::NotEligible, 'The volunteer is not actively assigned to this project.', [new ErrorDetail($field, 'not_assigned_to_project', 'Assign the volunteer to the project first.')]);
        }

        $previous = $task === null ? null : Row::intOrNull($task, 'assignee_id');
        if ($previous !== null) {
            if ($reason === null) {
                throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('reason', 'required', 'A reason is required when replacing the assignee.')]);
            }
            $this->tasks->unassign($taskId, $reason, $actor->userId, $now);
            $this->tasks->event($taskId, 'unassigned', null, null, null, 'Unassigned ' . $this->reference($previous) . '. Reason: ' . $reason, $actor->userId, $now);
        }
        $this->tasks->assign($taskId, $volunteerId, $actor->userId, $now);
        $this->tasks->event($taskId, 'assigned', null, null, null, 'Assigned to ' . $this->reference($volunteerId) . ($reason === null ? '' : '. Reason: ' . $reason), $actor->userId, $now);
        $this->audit->success($context, 'task.assigned', 'task', $taskId, ['from_volunteer_id' => $previous, 'to_volunteer_id' => $volunteerId]);
    }

    private function reference(int $volunteerId): string
    {
        $volunteer = $this->volunteers->find($volunteerId);

        return $volunteer === null ? "volunteer {$volunteerId}" : Row::string($volunteer, 'reference');
    }

    /**
     * @return array<string, scalar|null>
     */
    private function existing(int $id, bool $forUpdate = false): array
    {
        return $this->tasks->find($id, $forUpdate) ?? throw new ApiException(ErrorCode::NotFound);
    }

    /**
     * The task exists, is locked, is not final (W2-14) and has the expected version.
     *
     * @return array<string, scalar|null>
     */
    private function open(int $id, int $version): array
    {
        $task = $this->existing($id, true);
        if (!\in_array(Row::string($task, 'status'), TaskRepository::OPEN, true)) {
            throw new ApiException(ErrorCode::InvalidTransition, 'This task is closed and can no longer be changed.');
        }
        if (Row::int($task, 'version') !== $version) {
            throw new ApiException(ErrorCode::StaleVersion);
        }

        return $task;
    }

    /**
     * The caller's own task: they are its current assignee (otherwise `404`).
     *
     * @return array<string, scalar|null>
     */
    private function ownTask(Principal $principal, int $id): array
    {
        $task = $this->tasks->find($id);
        if ($task === null || $principal->volunteerId === null || Row::intOrNull($task, 'assignee_id') !== $principal->volunteerId) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $task;
    }

    private static function assertDates(?string $start, ?string $due): void
    {
        if ($start !== null && $due !== null && $due < $start) {
            throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('due_date', 'before_start', 'Must be on or after the start date.')]);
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
    private function view(array $row): array
    {
        $assignee = Row::intOrNull($row, 'assignee_id');

        return $this->common($row) + [
            'assignee' => $assignee === null ? null : ['volunteer_id' => $assignee, 'reference' => Row::string($row, 'assignee_reference'), 'name' => Row::string($row, 'assignee_name')],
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
    private function volunteerView(array $row): array
    {
        return $this->common($row);
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private function common(array $row): array
    {
        $due = Row::stringOrNull($row, 'due_date');
        $status = Row::string($row, 'status');

        return [
            'id' => Row::int($row, 'id'),
            'project' => ['id' => Row::int($row, 'project_id'), 'name' => Row::string($row, 'project_name'), 'status' => Row::string($row, 'project_status')],
            'title' => Row::string($row, 'title'),
            'description' => Row::stringOrNull($row, 'description'),
            'instructions' => Row::stringOrNull($row, 'instructions'),
            'deliverables' => Row::stringOrNull($row, 'deliverables'),
            'priority' => Row::string($row, 'priority'),
            'start_date' => Row::stringOrNull($row, 'start_date'),
            'due_date' => $due,
            'status' => $status,
            'progress_percent' => Row::int($row, 'progress_percent'),
            'is_overdue' => $due !== null && $due < UkDate::today($this->clock) && \in_array($status, TaskRepository::CAN_BE_OVERDUE, true),
            'completed_at' => Row::isoOrNull($row, 'completed_at'),
        ];
    }

    private function now(): string
    {
        return Database::timestamp($this->clock->now());
    }
}
