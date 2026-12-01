<?php

declare(strict_types=1);

namespace Ehf\Api\Services;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Audit\AuditLogger;
use Ehf\Api\Authorisation\FieldPolicy;
use Ehf\Api\Authorisation\Principal;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;
use Ehf\Api\Http\Error\ErrorDetail;
use Ehf\Api\Infrastructure\Database\Database;
use Ehf\Api\Infrastructure\Database\Row;
use Ehf\Api\Infrastructure\Time\Clock;
use Ehf\Api\Infrastructure\Time\UkDate;
use Ehf\Api\Repositories\HoursRepository;

/**
 * Manual volunteering hours (API §7.3, §7.9; Workflow WF-09, WF-10) with W3 and R9 approved
 * (docs/phase-8-decisions.md):
 *
 * - W3-1: submitted → approved | rejected | correction_requested; correction_requested → submitted
 *   (new revision); submitted → withdrawn. Rejected, withdrawn and voided are final.
 * - W3-2 – W3-6: minutes only (1–1,440); at most 1,440 live minutes per volunteer per UK day; no
 *   future dates; at most 90 days back (checked when the date is set or changed); assigned to the
 *   project on the date; a task must be the volunteer's (current or past) task in that project;
 *   exact duplicates of live entries refused; checks serialised per volunteer.
 * - W3-9/10: volunteers see reasons only; Full Admin and Monitoring Admin decide under G1;
 *   decision notes follow R17.
 * - W3-12: hours never come from task report minutes.
 * - R9 (as decided): correcting and voiding approved entries need explicit, time-limited grants
 *   (route codes hours.approved.correct / .void) and a second person's approval — never the
 *   initiator, never the volunteer. Until then the entry and its counted minutes are unchanged.
 *   Refused while an issued certificate or a completed period covers the entry.
 */
final readonly class HoursService
{
    public const int MAX_MINUTES = 1440;

    public const int MAX_BACKDATING_DAYS = 90;

    public const array STATUSES = ['submitted', 'approved', 'rejected', 'correction_requested', 'withdrawn', 'voided'];

    /** Virtual filter for the review queue: approved entries with a staff change awaiting a second person. */
    public const string PENDING_CHANGE = 'pending_change';

    public function __construct(
        private Database $db,
        private HoursRepository $hours,
        private FieldPolicy $fields,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    // ---------------------------------------------------------------- volunteer (API §7.3)

    /**
     * @return array{items: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function mine(Principal $principal, ?string $status, ?string $from, ?string $to): array
    {
        if ($principal->volunteerId === null) {
            return ['items' => [], 'totals' => self::totals([])];
        }
        $rows = $this->hours->search($status, null, $principal->volunteerId, $from, $to, 1000, 0);

        return [
            'items' => array_map(fn(array $row): array => $this->volunteerView($row), $rows),
            'totals' => self::totals($this->hours->totals(null, $principal->volunteerId, $from, $to)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function myEntry(Principal $principal, int $id): array
    {
        $row = $this->own($principal, $id);
        $revisions = $this->hours->revisions($id);

        return $this->volunteerView($row) + [
            'revisions' => array_map(static fn(array $r): array => self::revisionView($r, false), $revisions),
            // W3-9: reasons only — no internal notes, no decider identity.
            'decisions' => array_map(static fn(array $d): array => [
                'revision_no' => Row::int($d, 'revision_no'),
                'decision' => Row::string($d, 'decision'),
                'reason' => Row::stringOrNull($d, 'reason'),
                'decided_at' => Row::isoOrNull($d, 'decided_at'),
            ], $this->hours->decisions($id)),
        ];
    }

    /**
     * @param array<string, scalar|null> $fields project_id, task_id, activity_date, duration_minutes, description, location
     *
     * @return array<string, mixed>
     */
    public function submit(Principal $principal, array $fields, AuditContext $context): array
    {
        $volunteerId = $principal->volunteerId ?? throw new ApiException(ErrorCode::NotFound);
        $id = $this->db->transaction(function () use ($principal, $volunteerId, $fields, $context): int {
            $this->hours->lockVolunteer($volunteerId);
            $this->validate($volunteerId, $fields, null, true);
            $now = $this->now();
            $id = $this->hours->insertEntry($volunteerId, $fields, $principal->userId);
            $this->hours->insertRevision($id, 1, 'submission', $fields, null, $principal->userId, $now);
            $this->audit->success($context, 'hours.submitted', 'hours_entry', $id, ['revision_no' => 1, 'duration_minutes' => $fields['duration_minutes']]);

            return $id;
        });

        return $this->myEntry($principal, $id);
    }

    /**
     * W3-8: only when a correction was requested; creates a `resubmission` revision.
     *
     * @param array<string, scalar|null> $changes
     *
     * @return array<string, mixed>
     */
    public function edit(Principal $principal, int $id, array $changes, int $version, AuditContext $context): array
    {
        $volunteerId = $principal->volunteerId ?? throw new ApiException(ErrorCode::NotFound);
        $this->db->transaction(function () use ($principal, $volunteerId, $id, $changes, $version, $context): void {
            $this->hours->lockVolunteer($volunteerId);
            $row = $this->own($principal, $id, true);
            $this->expect($row, 'correction_requested', $version);
            $fields = array_merge(self::content($row), $changes);
            $this->validate($volunteerId, $fields, $id, $fields['activity_date'] !== Row::string($row, 'activity_date'));

            $now = $this->now();
            $revision = Row::int($row, 'current_revision_no') + 1;
            $this->hours->insertRevision($id, $revision, 'resubmission', $fields, null, $principal->userId, $now);
            $this->hours->update($id, $fields + ['status' => 'submitted', 'current_revision_no' => $revision], $version, $principal->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'hours.resubmitted', 'hours_entry', $id, ['revision_no' => $revision, 'duration_minutes' => $fields['duration_minutes'], 'fields' => self::names($changes)]);
        });

        return $this->myEntry($principal, $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function withdraw(Principal $principal, int $id, int $version, AuditContext $context): array
    {
        $this->db->transaction(function () use ($principal, $id, $version, $context): void {
            $row = $this->own($principal, $id, true);
            $this->expect($row, 'submitted', $version);
            $this->hours->update($id, ['status' => 'withdrawn'], $version, $principal->userId, $this->now()) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'hours.withdrawn', 'hours_entry', $id, ['revision_no' => Row::int($row, 'current_revision_no')]);
        });

        return $this->myEntry($principal, $id);
    }

    // ---------------------------------------------------------------- staff (API §7.9)

    /**
     * @return array{items: list<array<string, mixed>>, total: int, totals: array<string, int>}
     */
    public function queue(Principal $principal, ?string $status, ?int $projectId, ?int $volunteerId, ?string $from, ?string $to, int $page, int $perPage): array
    {
        if ($status === self::PENDING_CHANGE) {
            $rows = array_values(array_filter(
                $this->hours->search('approved', $projectId, $volunteerId, $from, $to, 100000, 0),
                fn(array $row): bool => $this->pendingChange(Row::int($row, 'id'), $row) !== null,
            ));
            $total = \count($rows);
            $rows = \array_slice($rows, ($page - 1) * $perPage, $perPage);
        } else {
            $rows = $this->hours->search($status, $projectId, $volunteerId, $from, $to, $perPage, ($page - 1) * $perPage);
            $total = $this->hours->count($status, $projectId, $volunteerId, $from, $to);
        }

        return [
            'items' => array_map(fn(array $row): array => $this->staffSummary($principal, $row), $rows),
            'total' => $total,
            'totals' => self::totals($this->hours->totals($projectId, $volunteerId, $from, $to)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(Principal $principal, int $id, AuditContext $context): array
    {
        $row = $this->hours->find($id) ?? throw new ApiException(ErrorCode::NotFound);
        $notes = $principal->can('confidential.decision_notes.view');
        $shown = 0;
        $decisions = array_map(static function (array $d) use ($notes, &$shown): array {
            $view = [
                'revision_no' => Row::int($d, 'revision_no'),
                'decision' => Row::string($d, 'decision'),
                'reason' => Row::stringOrNull($d, 'reason'),
                'decided_by' => Row::int($d, 'decided_by_user_id'),
                'decided_at' => Row::isoOrNull($d, 'decided_at'),
            ];
            if ($notes) {
                $view['internal_note'] = Row::stringOrNull($d, 'note');
                $shown += $view['internal_note'] === null ? 0 : 1;
            }

            return $view;
        }, $this->hours->decisions($id));
        if ($shown > 0) {
            $this->audit->success($context, 'note.viewed', 'hours_entry', $id, ['count' => $shown]);
        }

        return $this->staffSummary($principal, $row) + [
            'revisions' => array_map(static fn(array $r): array => self::revisionView($r, true), $this->hours->revisions($id)),
            'decisions' => $decisions,
        ];
    }

    /**
     * Approves a submitted entry — or, as the second person, a pending staff correction or void.
     *
     * @return array<string, mixed>
     */
    public function approve(Principal $principal, int $id, int $version, ?string $note, AuditContext $context): array
    {
        return $this->decide($principal, $id, $version, 'approve', null, $note, 'hours.approved', $context);
    }

    /**
     * Rejects a submitted entry — or declines a pending staff correction or void (the entry stays approved).
     *
     * @return array<string, mixed>
     */
    public function reject(Principal $principal, int $id, int $version, string $reason, ?string $note, AuditContext $context): array
    {
        return $this->decide($principal, $id, $version, 'reject', $reason, $note, 'hours.rejected', $context);
    }

    /**
     * @return array<string, mixed>
     */
    public function requestCorrection(Principal $principal, int $id, int $version, string $reason, ?string $note, AuditContext $context): array
    {
        return $this->decide($principal, $id, $version, 'request_correction', $reason, $note, 'hours.correction_requested', $context);
    }

    /**
     * R9: starts a staff correction of an approved entry (first person). Counted values are unchanged
     * until a second person approves.
     *
     * @param array<string, scalar|null> $changes
     *
     * @return array<string, mixed>
     */
    public function correct(Principal $principal, int $id, array $changes, string $reason, int $version, AuditContext $context): array
    {
        $row = $this->hours->find($id) ?? throw new ApiException(ErrorCode::NotFound);
        $this->assertNotOwn($principal, $row, 'hours.corrected', $context);

        $this->db->transaction(function () use ($principal, $id, $changes, $reason, $version, $context): void {
            $row = $this->hours->find($id, true) ?? throw new ApiException(ErrorCode::NotFound);
            $volunteerId = Row::int($row, 'volunteer_id');
            $this->hours->lockVolunteer($volunteerId);
            $this->expectApprovedWithoutPending($row, $version);
            $this->assertUnlocked($row);
            $before = self::content($row);
            $fields = array_merge($before, $changes);
            if ($fields === $before) {
                throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('fields', 'no_change', 'The correction changes nothing.')]);
            }
            $this->validate($volunteerId, $fields, $id, $fields['activity_date'] !== $before['activity_date']);
            $this->assertNotLockedOn($volunteerId, (string) $fields['activity_date']);

            $now = $this->now();
            $revision = Row::int($row, 'current_revision_no') + 1;
            $this->hours->insertRevision($id, $revision, 'staff_correction', $fields, $reason, $principal->userId, $now);
            $this->hours->update($id, ['current_revision_no' => $revision], $version, $principal->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'hours.corrected', 'hours_entry', $id, [
                'stage' => 'requested', 'revision_no' => $revision,
                'minutes_before' => $before['duration_minutes'], 'minutes_after' => $fields['duration_minutes'],
                'fields' => self::names(array_filter($fields, static fn(mixed $value, string $field): bool => $value !== $before[$field], ARRAY_FILTER_USE_BOTH)),
            ]);
        });

        return $this->detail($principal, $id, $context);
    }

    /**
     * R9: requests voiding an approved entry (first person). It stays approved and counted until a
     * second person confirms with approve.
     *
     * @return array<string, mixed>
     */
    public function void(Principal $principal, int $id, string $reason, int $version, AuditContext $context): array
    {
        $row = $this->hours->find($id) ?? throw new ApiException(ErrorCode::NotFound);
        $this->assertNotOwn($principal, $row, 'hours.voided', $context);

        $this->db->transaction(function () use ($principal, $id, $reason, $version, $context): void {
            $row = $this->hours->find($id, true) ?? throw new ApiException(ErrorCode::NotFound);
            $this->expectApprovedWithoutPending($row, $version);
            $this->assertUnlocked($row);
            $now = $this->now();
            $counted = $this->countedRevision($id);
            $this->hours->insertDecision($id, $counted, 'void', $reason, $principal->userId, $now);
            $this->hours->update($id, [], $version, $principal->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'hours.voided', 'hours_entry', $id, ['stage' => 'requested', 'revision_no' => $counted, 'duration_minutes' => Row::int($row, 'duration_minutes')]);
        });

        return $this->detail($principal, $id, $context);
    }

    // ---------------------------------------------------------------- decisions

    /**
     * @return array<string, mixed>
     */
    private function decide(Principal $principal, int $id, int $version, string $decision, ?string $reason, ?string $note, string $event, AuditContext $context): array
    {
        $row = $this->hours->find($id) ?? throw new ApiException(ErrorCode::NotFound);
        $this->assertNotOwn($principal, $row, $event, $context);
        $this->assertNoteAllowed($principal, $note, $event, $id, $context);
        $pending = $this->pendingChange($id, $row);
        // R9 four-eyes: the initiator of a staff change may not approve it.
        if ($pending !== null && $decision === 'approve' && $pending['requested_by'] === $principal->userId) {
            $this->audit->denied($context, $event, 'hours_entry', $id, ['reason' => 'four_eyes']);

            throw new ApiException(ErrorCode::SelfDecisionForbidden, 'A second person must approve this change.');
        }

        $this->db->transaction(function () use ($principal, $id, $version, $decision, $reason, $note, $event, $context): void {
            $row = $this->hours->find($id, true) ?? throw new ApiException(ErrorCode::NotFound);
            if (Row::int($row, 'version') !== $version) {
                throw new ApiException(ErrorCode::StaleVersion);
            }
            $pending = $this->pendingChange($id, $row);
            $now = $this->now();
            $details = [];

            if ($pending !== null) {
                if ($decision === 'request_correction' || ($decision === 'approve' && $pending['requested_by'] === $principal->userId)) {
                    throw new ApiException(ErrorCode::InvalidTransition, 'A staff change is waiting for a second person.');
                }
                $this->assertUnlocked($row);
                if ($pending['type'] === 'correction') {
                    $revision = $pending['revision_no'];
                    $decisionId = $this->hours->insertDecision($id, $revision, $decision, $reason, $principal->userId, $now);
                    $changes = [];
                    if ($decision === 'approve') {
                        $corrected = $this->hours->revision($id, $revision) ?? throw new ApiException(ErrorCode::NotFound);
                        $changes = self::content($corrected);
                    }
                    $details = ['change' => 'correction', 'revision_no' => $revision, 'minutes_before' => Row::int($row, 'duration_minutes'), 'minutes_after' => $decision === 'approve' ? $changes['duration_minutes'] : Row::int($row, 'duration_minutes')];
                } else {
                    $counted = $this->countedRevision($id);
                    // Confirmation is recorded as the second person's own `void` decision; declining as `reject`.
                    $decisionId = $this->hours->insertDecision($id, $counted, $decision === 'approve' ? 'void' : 'reject', $reason ?? $pending['reason'], $principal->userId, $now);
                    $changes = $decision === 'approve' ? ['status' => 'voided'] : [];
                    $details = ['change' => 'void', 'revision_no' => $counted, 'minutes_removed' => $decision === 'approve' ? Row::int($row, 'duration_minutes') : 0];
                }
            } else {
                if (Row::string($row, 'status') !== 'submitted') {
                    throw new ApiException(ErrorCode::InvalidTransition);
                }
                $revision = Row::int($row, 'current_revision_no');
                $decisionId = $this->hours->insertDecision($id, $revision, $decision, $reason, $principal->userId, $now);
                $changes = ['status' => ['approve' => 'approved', 'reject' => 'rejected', 'request_correction' => 'correction_requested'][$decision]];
                $details = ['revision_no' => $revision, 'duration_minutes' => Row::int($row, 'duration_minutes')];
            }

            if ($note !== null) {
                $this->hours->insertNote($decisionId, $note, $principal->userId, $now);
            }
            $this->hours->update($id, $changes, $version, $principal->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, $event, 'hours_entry', $id, $details + ['internal_note' => $note !== null]);
        });

        return $this->detail($principal, $id, $context);
    }

    /**
     * The staff change awaiting a second person, if any.
     *
     * @param array<string, scalar|null> $row
     *
     * @return array{type: string, revision_no: int, requested_by: int, requested_at: ?string, reason: string}|null
     */
    public function pendingChange(int $id, array $row): ?array
    {
        if (Row::string($row, 'status') !== 'approved') {
            return null;
        }
        $current = $this->hours->revision($id, Row::int($row, 'current_revision_no'));
        $decisions = $this->hours->decisions($id);
        if ($current !== null && Row::string($current, 'kind') === 'staff_correction') {
            $decided = array_filter($decisions, static fn(array $d): bool => Row::int($d, 'revision_no') === Row::int($current, 'revision_no'));
            if ($decided === []) {
                return ['type' => 'correction', 'revision_no' => Row::int($current, 'revision_no'), 'requested_by' => Row::int($current, 'created_by_user_id'), 'requested_at' => Row::isoOrNull($current, 'created_at'), 'reason' => (string) Row::stringOrNull($current, 'reason')];
            }
        }
        $last = $decisions === [] ? null : $decisions[\count($decisions) - 1];
        if ($last !== null && Row::string($last, 'decision') === 'void') {
            return ['type' => 'void', 'revision_no' => Row::int($last, 'revision_no'), 'requested_by' => Row::int($last, 'decided_by_user_id'), 'requested_at' => Row::isoOrNull($last, 'decided_at'), 'reason' => (string) Row::stringOrNull($last, 'reason')];
        }

        return null;
    }

    // ---------------------------------------------------------------- rules

    /**
     * W3-2 – W3-6. Call inside a transaction holding the volunteer lock.
     *
     * @param array<string, scalar|null> $f
     */
    private function validate(int $volunteerId, array $f, ?int $exceptId, bool $dateChanged): void
    {
        $date = (string) $f['activity_date'];
        $minutes = (int) $f['duration_minutes'];
        $projectId = (int) $f['project_id'];
        $today = UkDate::today($this->clock);
        $errors = [];
        if ($date > $today) {
            $errors[] = new ErrorDetail('activity_date', 'future', 'Cannot be in the future.');
        } elseif ($dateChanged && $date < (new \DateTimeImmutable($today))->modify('-' . self::MAX_BACKDATING_DAYS . ' days')->format('Y-m-d')) {
            $errors[] = new ErrorDetail('activity_date', 'too_old', 'Hours can be recorded up to 90 days back.');
        }
        if (!$this->hours->assignedOn($volunteerId, $projectId, $date)) {
            $errors[] = new ErrorDetail('project_id', 'not_assigned_on_date', 'You were not assigned to this project on that date.');
        }
        if ($f['task_id'] !== null && !$this->hours->taskOfVolunteer((int) $f['task_id'], $projectId, $volunteerId)) {
            $errors[] = new ErrorDetail('task_id', 'not_your_task', 'The task must be one of your tasks in this project.');
        }
        if ($errors === [] && $this->hours->dayTotal($volunteerId, $date, $exceptId) + $minutes > self::MAX_MINUTES) {
            $errors[] = new ErrorDetail('duration_minutes', 'daily_total_exceeded', 'No more than 1,440 minutes can be recorded for one day.');
        }
        if ($errors !== []) {
            throw new ApiException(ErrorCode::ValidationFailed, details: $errors);
        }
        $duplicate = $this->hours->duplicateOf($volunteerId, $f, $exceptId);
        if ($duplicate !== null) {
            throw new ApiException(ErrorCode::Duplicate, 'The same hours are already recorded.', [new ErrorDetail('activity_date', 'duplicate', "Same as entry {$duplicate}.")]);
        }
    }

    /**
     * G1: not the volunteer who owns the entry (account or linked record). Audited outside transactions.
     *
     * @param array<string, scalar|null> $row
     */
    private function assertNotOwn(Principal $principal, array $row, string $event, AuditContext $context): void
    {
        if (Row::intOrNull($row, 'volunteer_user_id') === $principal->userId || $principal->volunteerId === Row::int($row, 'volunteer_id')) {
            $this->audit->denied($context, $event, 'hours_entry', Row::int($row, 'id'), ['reason' => 'self_decision_forbidden']);

            throw new ApiException(ErrorCode::SelfDecisionForbidden);
        }
    }

    private function assertNoteAllowed(Principal $principal, ?string $note, string $event, int $id, AuditContext $context): void
    {
        if ($note !== null && !$principal->can('confidential.decision_notes.create')) {
            $this->audit->denied($context, $event, 'hours_entry', $id, ['reason' => 'field_not_permitted', 'fields' => ['internal_note']]);

            throw new ApiException(ErrorCode::FieldNotPermitted, details: [new ErrorDetail('internal_note', 'field_not_permitted', 'You may not record internal notes.')]);
        }
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function expect(array $row, string $status, int $version): void
    {
        if (Row::string($row, 'status') !== $status) {
            throw new ApiException(ErrorCode::InvalidTransition);
        }
        if (Row::int($row, 'version') !== $version) {
            throw new ApiException(ErrorCode::StaleVersion);
        }
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function expectApprovedWithoutPending(array $row, int $version): void
    {
        $this->expect($row, 'approved', $version);
        if ($this->pendingChange(Row::int($row, 'id'), $row) !== null) {
            throw new ApiException(ErrorCode::InvalidTransition, 'Another staff change is already waiting for a second person.');
        }
    }

    /**
     * R9-7 guards (inert until certificates and periods exist in Phase 10).
     *
     * @param array<string, scalar|null> $row
     */
    private function assertUnlocked(array $row): void
    {
        if ($this->hours->lockedByCertificate(Row::int($row, 'id'))) {
            throw new ApiException(ErrorCode::LockedByCertificate);
        }
        $this->assertNotLockedOn(Row::int($row, 'volunteer_id'), Row::string($row, 'activity_date'));
    }

    private function assertNotLockedOn(int $volunteerId, string $date): void
    {
        if ($this->hours->inCompletedPeriod($volunteerId, $date)) {
            throw new ApiException(ErrorCode::PeriodCompleted);
        }
    }

    private function countedRevision(int $id): int
    {
        $approved = array_filter($this->hours->decisions($id), static fn(array $d): bool => Row::string($d, 'decision') === 'approve');

        return $approved === [] ? 1 : max(array_map(static fn(array $d): int => Row::int($d, 'revision_no'), $approved));
    }

    /**
     * @return array<string, scalar|null>
     */
    private function own(Principal $principal, int $id, bool $forUpdate = false): array
    {
        $row = $this->hours->find($id, $forUpdate);
        if ($row === null || $principal->volunteerId === null || Row::int($row, 'volunteer_id') !== $principal->volunteerId) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    // ---------------------------------------------------------------- views

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private function volunteerView(array $row): array
    {
        $pending = $this->pendingChange(Row::int($row, 'id'), $row);

        return self::entryView($row) + ['pending_change' => $pending === null ? null : ['type' => $pending['type'], 'reason' => $pending['reason'], 'requested_at' => $pending['requested_at']]];
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private function staffSummary(Principal $principal, array $row): array
    {
        $volunteer = ['id' => Row::int($row, 'volunteer_id'), 'reference' => Row::string($row, 'volunteer_reference'), 'name' => Row::string($row, 'volunteer_name'), 'status' => Row::string($row, 'volunteer_status')];
        foreach (['email', 'phone'] as $field) {
            if ($this->fields->canReadInDecisionContext($principal, $field)) {
                $volunteer[$field] = Row::stringOrNull($row, 'volunteer_' . $field);
            }
        }

        return self::entryView($row) + [
            'pending_change' => $this->pendingChange(Row::int($row, 'id'), $row),
            'context' => [
                'volunteer' => $volunteer,
                'project' => ['id' => Row::int($row, 'project_id'), 'name' => Row::string($row, 'project_name'), 'status' => Row::string($row, 'project_status')],
                'task' => Row::intOrNull($row, 'task_id') === null ? null : ['id' => Row::int($row, 'task_id'), 'title' => Row::string($row, 'task_title')],
                'assignment' => ['active_on_activity_date' => $this->hours->assignedOn(Row::int($row, 'volunteer_id'), Row::int($row, 'project_id'), Row::string($row, 'activity_date'))],
            ],
        ];
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private static function entryView(array $row): array
    {
        return [
            'id' => Row::int($row, 'id'),
            'project' => ['id' => Row::int($row, 'project_id'), 'name' => Row::string($row, 'project_name')],
            'task' => Row::intOrNull($row, 'task_id') === null ? null : ['id' => Row::int($row, 'task_id'), 'title' => Row::string($row, 'task_title')],
            'activity_date' => Row::string($row, 'activity_date'),
            'duration_minutes' => Row::int($row, 'duration_minutes'),
            'description' => Row::string($row, 'description'),
            'location' => Row::stringOrNull($row, 'location'),
            'status' => Row::string($row, 'status'),
            'current_revision_no' => Row::int($row, 'current_revision_no'),
            'created_at' => Row::isoOrNull($row, 'created_at'),
            'updated_at' => Row::isoOrNull($row, 'updated_at'),
            'version' => Row::int($row, 'version'),
        ];
    }

    /**
     * @param array<string, scalar|null> $r
     *
     * @return array<string, mixed>
     */
    private static function revisionView(array $r, bool $staff): array
    {
        $view = [
            'revision_no' => Row::int($r, 'revision_no'),
            'kind' => Row::string($r, 'kind'),
            'project_id' => Row::int($r, 'project_id'),
            'task_id' => Row::intOrNull($r, 'task_id'),
            'activity_date' => Row::string($r, 'activity_date'),
            'duration_minutes' => Row::int($r, 'duration_minutes'),
            'description' => Row::string($r, 'description'),
            'location' => Row::stringOrNull($r, 'location'),
            'reason' => Row::stringOrNull($r, 'reason'),
            'created_at' => Row::isoOrNull($r, 'created_at'),
        ];
        if ($staff) {
            $view['created_by'] = Row::int($r, 'created_by_user_id');
        }

        return $view;
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, scalar|null>
     */
    private static function content(array $row): array
    {
        return [
            'project_id' => Row::int($row, 'project_id'),
            'task_id' => Row::intOrNull($row, 'task_id'),
            'activity_date' => Row::string($row, 'activity_date'),
            'duration_minutes' => Row::int($row, 'duration_minutes'),
            'description' => Row::string($row, 'description'),
            'location' => Row::stringOrNull($row, 'location'),
        ];
    }

    /**
     * @param array<string, int> $byStatus
     *
     * @return array<string, int>
     */
    private static function totals(array $byStatus): array
    {
        return [
            'submitted_minutes' => $byStatus['submitted'] ?? 0,
            'approved_minutes' => $byStatus['approved'] ?? 0,
            'rejected_minutes' => $byStatus['rejected'] ?? 0,
        ];
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<string>
     */
    private static function names(array $fields): array
    {
        $names = array_map('strval', array_keys($fields));
        sort($names);

        return $names;
    }

    private function now(): string
    {
        return Database::timestamp($this->clock->now());
    }
}
