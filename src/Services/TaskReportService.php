<?php

declare(strict_types=1);

namespace Ehf\Api\Services;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Audit\AuditLogger;
use Ehf\Api\Authorisation\FieldPolicy;
use Ehf\Api\Authorisation\Principal;
use Ehf\Api\Config\FileSettings;
use Ehf\Api\Config\Settings;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;
use Ehf\Api\Http\Error\ErrorDetail;
use Ehf\Api\Infrastructure\Database\Database;
use Ehf\Api\Infrastructure\Database\Row;
use Ehf\Api\Infrastructure\Time\Clock;
use Ehf\Api\Repositories\TaskReportRepository;
use Ehf\Api\Repositories\TaskRepository;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Task reports (API §7.3, §7.8; Workflow WF-08) with W4, A9, R17, W9 and the former-assignee
 * rules approved (docs/phase-7-decisions.md):
 *
 * - W4-1: draft → submitted → (under_review) → accepted | changes_requested → resubmitted;
 *   accepted is final; no outright rejection (W4-2).
 * - W4-3: new reports by the task's current assignee on an open task in a non-final project.
 * - W4-4: drafts may be partial; title and work_summary are required at submission.
 * - W4-5/6: reported_minutes (1–100,000) and progress_percent are stored only; never counted as
 *   hours, never change the task (AC-5 pending).
 * - W4-7: each submission freezes a new version with its attachments.
 * - W4-8: decisions by holders of task_reports.decide; G1; version required; feedback required
 *   for corrections; internal_note needs confidential.decision_notes.create (R17).
 * - W9: one open report (draft, submitted, under_review, changes_requested) per task per volunteer.
 * - FA-1/FA-2: a former assignee's draft is frozen; a report returned for correction may still
 *   be corrected and resubmitted by its author.
 * - SEC-1/2: volunteers see their own reports (feedback only); staff see submitted versions only.
 */
final readonly class TaskReportService
{
    public const array STAFF_STATUSES = ['submitted', 'under_review', 'changes_requested', 'accepted'];

    public const array ALL_STATUSES = ['draft', 'submitted', 'under_review', 'changes_requested', 'accepted'];

    public function __construct(
        private Database $db,
        private TaskReportRepository $reports,
        private TaskRepository $tasks,
        private FileService $files,
        private FieldPolicy $fields,
        private AuditLogger $audit,
        private Clock $clock,
        private Settings $settings,
    ) {}

    // ---------------------------------------------------------------- volunteer (API §7.3)

    /**
     * @return list<array<string, mixed>>
     */
    public function mine(Principal $principal, ?string $status): array
    {
        if ($principal->volunteerId === null) {
            return [];
        }

        return array_map(fn(array $row): array => [
            'id' => Row::int($row, 'id'),
            'task' => ['id' => Row::int($row, 'task_id'), 'title' => Row::string($row, 'task_title')],
            'status' => Row::string($row, 'status'),
            'title' => Row::stringOrNull($row, 'title'),
            'current_version_no' => Row::int($row, 'current_version_no'),
            'frozen' => $this->frozen($row),
            'updated_at' => Row::isoOrNull($row, 'updated_at') ?? Row::isoOrNull($row, 'created_at'),
        ], $this->reports->forVolunteer($principal->volunteerId, $status));
    }

    /**
     * @return array<string, mixed>
     */
    public function myReport(Principal $principal, int $id): array
    {
        $row = $this->own($principal, $id);
        $attachments = array_map(fn(array $a): array => $this->attachmentView($a), $this->reports->draftAttachments($id));
        $byVersion = $this->versionAttachments($id);
        $decisions = $this->reports->decisions($id);

        return [
            'id' => $id,
            'task' => ['id' => Row::int($row, 'task_id'), 'title' => Row::string($row, 'task_title'), 'status' => Row::string($row, 'task_status')],
            'status' => Row::string($row, 'status'),
            'editable' => $this->editable($row),
            'frozen' => $this->frozen($row),
            ...self::content($row),
            'attachments' => $attachments,
            'versions' => array_map(static fn(array $v): array => [
                'version_no' => Row::int($v, 'version_no'),
                'submitted_at' => Row::isoOrNull($v, 'submitted_at'),
                ...self::content($v),
                'attachments' => $byVersion[Row::int($v, 'id')] ?? [],
                // SEC-1: feedback only; no internal notes, no decider identity.
                'decisions' => array_values(array_map(static fn(array $d): array => [
                    'decision' => Row::string($d, 'decision'),
                    'feedback' => Row::stringOrNull($d, 'feedback'),
                    'decided_at' => Row::isoOrNull($d, 'decided_at'),
                ], array_filter($decisions, static fn(array $d): bool => Row::int($d, 'version_id') === Row::int($v, 'id')))),
            ], $this->reports->versions($id)),
            'created_at' => Row::isoOrNull($row, 'created_at'),
            'updated_at' => Row::isoOrNull($row, 'updated_at'),
            'version' => Row::int($row, 'version'),
        ];
    }

    /**
     * @param array<string, scalar|null> $fields
     *
     * @return array<string, mixed>
     */
    public function create(Principal $principal, int $taskId, array $fields, AuditContext $context): array
    {
        $volunteerId = $principal->volunteerId ?? throw new ApiException(ErrorCode::NotFound);
        $id = $this->db->transaction(function () use ($principal, $volunteerId, $taskId, $fields, $context): int {
            $task = $this->tasks->find($taskId, true);
            if ($task === null || Row::intOrNull($task, 'assignee_id') !== $volunteerId) {
                throw new ApiException(ErrorCode::NotFound);
            }
            if (!\in_array(Row::string($task, 'status'), TaskRepository::OPEN, true) || \in_array(Row::string($task, 'project_status'), ProjectService::FINAL, true)) {
                throw new ApiException(ErrorCode::InvalidTransition, 'Reports can be started only on open tasks.');
            }
            $existing = $this->reports->openFor($taskId, $volunteerId);
            if ($existing !== null) {
                throw new ApiException(ErrorCode::Duplicate, 'You already have an open report for this task.', [new ErrorDetail('task_id', 'open_report_exists', "Continue report {$existing}.")]);
            }
            $id = $this->reports->insert($taskId, $volunteerId, $fields, $principal->userId);
            $this->audit->success($context, 'task_report.created', 'task_report', $id, ['task_id' => $taskId, 'fields' => self::names($fields)]);

            return $id;
        });

        return $this->myReport($principal, $id);
    }

    /**
     * @param array<string, scalar|null> $fields
     *
     * @return array<string, mixed>
     */
    public function update(Principal $principal, int $id, array $fields, int $version, AuditContext $context): array
    {
        $this->db->transaction(function () use ($principal, $id, $fields, $version, $context): void {
            $row = $this->editableOwn($principal, $id, $version);
            $changes = array_filter($fields, static fn(mixed $value, string $field): bool => $value !== self::content($row)[$field], ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return;
            }
            $this->reports->update($id, $changes, $version, $principal->userId, $this->now()) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'task_report.updated', 'task_report', $id, ['fields' => self::names($changes)]);
        });

        return $this->myReport($principal, $id);
    }

    /**
     * W4-7: freezes the working copy and the draft attachments as a new version.
     *
     * @return array<string, mixed>
     */
    public function submit(Principal $principal, int $id, int $version, AuditContext $context): array
    {
        $this->db->transaction(function () use ($principal, $id, $version, $context): void {
            $row = $this->editableOwn($principal, $id, $version);
            $content = self::content($row);
            $missing = array_values(array_filter(['title', 'work_summary'], static fn(string $f): bool => $content[$f] === null || $content[$f] === ''));
            if ($missing !== []) {
                throw new ApiException(ErrorCode::ValidationFailed, details: array_map(static fn(string $f): ErrorDetail => new ErrorDetail($f, 'required', 'Required before submitting.'), $missing));
            }
            $attachments = $this->reports->draftAttachments($id);
            $pending = array_values(array_filter($attachments, fn(array $a): bool => $this->files->scanStatus(Row::string($a, 'storage_key')) !== 'clean' && !$this->testingAllowed($a)));
            if ($pending !== []) {
                throw new ApiException(ErrorCode::InvalidTransition, 'Some attachments have not passed the virus scan yet.', array_map(
                    static fn(array $a): ErrorDetail => new ErrorDetail('attachments', 'scan_pending', 'File ' . Row::int($a, 'file_id') . ' is waiting for a virus scan.'),
                    $pending,
                ));
            }

            $now = $this->now();
            $versionNo = Row::int($row, 'current_version_no') + 1;
            $versionId = $this->reports->insertVersion($id, $versionNo, $content, $principal->userId, $now);
            $bound = $this->reports->bindDraft($id, $versionId);
            $this->reports->update($id, ['status' => 'submitted', 'current_version_no' => $versionNo], $version, $principal->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, 'task_report.submitted', 'task_report', $id, ['version_no' => $versionNo, 'attachments' => $bound]);
        });

        return $this->myReport($principal, $id);
    }

    /**
     * @return array<string, mixed> {file_id, name, size, mime, scan_status}
     */
    public function addAttachment(Principal $principal, int $id, UploadedFileInterface $upload, AuditContext $context): array
    {
        // Checked before receiving the bytes, and again under the lock below.
        $this->assertCanAttach($principal, $id);
        $received = $this->files->receive($upload, $context, $id);

        try {
            $fileId = $this->db->transaction(function () use ($principal, $id, $received, $context): int {
                $this->assertCanAttach($principal, $id, true);
                $fileId = $this->files->record($received, $principal->userId);
                $this->reports->addAttachment($id, $fileId, $this->now());
                $this->audit->success($context, 'file.uploaded', 'task_report', $id, ['file_id' => $fileId, 'size' => $received['size'], 'mime' => $received['mime'], 'scan_status' => $received['scan_status']]);

                return $fileId;
            });
        } catch (\Throwable $e) {
            $this->files->discard($received['key']);

            throw $e;
        }

        return ['file_id' => $fileId, 'name' => $received['name'], 'size' => $received['size'], 'mime' => $received['mime'], 'scan_status' => $received['scan_status']];
    }

    public function removeAttachment(Principal $principal, int $id, int $fileId, AuditContext $context): void
    {
        $this->db->transaction(function () use ($principal, $id, $fileId, $context): void {
            $row = $this->own($principal, $id, true);
            $this->assertEditable($row);
            if (!$this->reports->removeDraftAttachment($id, $fileId, $this->now())) {
                throw new ApiException(ErrorCode::NotFound);
            }
            $deleted = $this->files->deleteIfUnused($fileId);
            $this->audit->success($context, 'file.removed', 'task_report', $id, ['file_id' => $fileId, 'file_deleted' => $deleted]);
        });
    }

    // ---------------------------------------------------------------- staff (API §7.8)

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function queue(Principal $principal, ?string $status, ?int $projectId, ?int $volunteerId, ?string $from, ?string $to, int $page, int $perPage): array
    {
        $items = array_map(fn(array $row): array => [
            'id' => Row::int($row, 'id'),
            'status' => Row::string($row, 'status'),
            'current_version_no' => Row::int($row, 'current_version_no'),
            'context' => $this->context($principal, $row),
        ], $this->reports->queue($status, $projectId, $volunteerId, $from, $to, $perPage, ($page - 1) * $perPage));

        return ['items' => $items, 'total' => $this->reports->countQueue($status, $projectId, $volunteerId, $from, $to)];
    }

    /**
     * SEC-2: built from versions, decisions and version-bound attachments only.
     *
     * @return array<string, mixed>
     */
    public function detail(Principal $principal, int $id, AuditContext $context): array
    {
        $row = $this->submitted($id);
        $notes = $principal->can('confidential.decision_notes.view');
        $byVersion = $this->versionAttachments($id);
        $decisions = $this->reports->decisions($id);
        $notesShown = 0;

        $versions = array_map(function (array $v) use ($byVersion, $decisions, $notes, &$notesShown): array {
            $own = array_values(array_filter($decisions, static fn(array $d): bool => Row::int($d, 'version_id') === Row::int($v, 'id')));

            return [
                'version_no' => Row::int($v, 'version_no'),
                'submitted_at' => Row::isoOrNull($v, 'submitted_at'),
                ...self::content($v),
                'attachments' => $byVersion[Row::int($v, 'id')] ?? [],
                'decisions' => array_map(static function (array $d) use ($notes, &$notesShown): array {
                    $view = [
                        'decision' => Row::string($d, 'decision'),
                        'feedback' => Row::stringOrNull($d, 'feedback'),
                        'decided_by' => Row::int($d, 'decided_by_user_id'),
                        'decided_at' => Row::isoOrNull($d, 'decided_at'),
                    ];
                    if ($notes) {
                        $view['internal_note'] = Row::stringOrNull($d, 'note');
                        $notesShown += $view['internal_note'] === null ? 0 : 1;
                    }

                    return $view;
                }, $own),
            ];
        }, $this->reports->versions($id));

        if ($notesShown > 0) {
            $this->audit->success($context, 'note.viewed', 'task_report', $id, ['count' => $notesShown]);
        }

        return [
            'id' => $id,
            'status' => Row::string($row, 'status'),
            'current_version_no' => Row::int($row, 'current_version_no'),
            'versions' => $versions,
            'context' => $this->context($principal, $row),
            'version' => Row::int($row, 'version'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function startReview(Principal $principal, int $id, int $version, AuditContext $context): array
    {
        return $this->decide($principal, $id, $version, 'start_review', ['submitted'], 'under_review', null, null, 'task_report.review_started', $context);
    }

    /**
     * @return array<string, mixed>
     */
    public function accept(Principal $principal, int $id, int $version, ?string $feedback, ?string $note, AuditContext $context): array
    {
        return $this->decide($principal, $id, $version, 'accept', ['submitted', 'under_review'], 'accepted', $feedback, $note, 'task_report.accepted', $context);
    }

    /**
     * @return array<string, mixed>
     */
    public function requestCorrection(Principal $principal, int $id, int $version, string $feedback, ?string $note, AuditContext $context): array
    {
        return $this->decide($principal, $id, $version, 'request_correction', ['submitted', 'under_review'], 'changes_requested', $feedback, $note, 'task_report.correction_requested', $context);
    }

    /**
     * @param list<string> $from
     *
     * @return array<string, mixed>
     */
    private function decide(Principal $principal, int $id, int $version, string $decision, array $from, string $to, ?string $feedback, ?string $note, string $event, AuditContext $context): array
    {
        $row = $this->submitted($id);
        // G1: not the person who submitted (account or linked volunteer record). Audited outside the transaction.
        if (Row::intOrNull($row, 'volunteer_user_id') === $principal->userId || $principal->volunteerId === Row::int($row, 'volunteer_id')) {
            $this->audit->denied($context, $event, 'task_report', $id, ['reason' => 'self_decision_forbidden']);

            throw new ApiException(ErrorCode::SelfDecisionForbidden);
        }
        // R17: an internal note needs the create code (API §7.8).
        if ($note !== null && !$principal->can('confidential.decision_notes.create')) {
            $this->audit->denied($context, $event, 'task_report', $id, ['reason' => 'field_not_permitted', 'fields' => ['internal_note']]);

            throw new ApiException(ErrorCode::FieldNotPermitted, details: [new ErrorDetail('internal_note', 'field_not_permitted', 'You may not record internal notes.')]);
        }

        $this->db->transaction(function () use ($principal, $id, $version, $decision, $from, $to, $feedback, $note, $event, $context): void {
            $row = $this->submitted($id, true);
            if (!\in_array(Row::string($row, 'status'), $from, true)) {
                throw new ApiException(ErrorCode::InvalidTransition);
            }
            if (Row::int($row, 'version') !== $version) {
                throw new ApiException(ErrorCode::StaleVersion);
            }
            $now = $this->now();
            $versionNo = Row::int($row, 'current_version_no');
            $versionId = $this->reports->versionId($id, $versionNo);
            $decisionId = $this->reports->insertDecision($id, $versionId, $decision, $feedback, $principal->userId, $now);
            if ($note !== null) {
                $this->reports->insertNote($decisionId, $note, $principal->userId, $now);
            }
            if ($decision === 'request_correction') {
                $this->reports->carryForward($id, $versionId, $now); // A9-3
            }
            $this->reports->update($id, ['status' => $to], $version, $principal->userId, $now) || throw new ApiException(ErrorCode::StaleVersion);
            $this->audit->success($context, $event, 'task_report', $id, ['version_no' => $versionNo, 'internal_note' => $note !== null]);
        });

        return $this->detail($principal, $id, $context);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The caller's own report (any status), else `404`.
     *
     * @return array<string, scalar|null>
     */
    private function own(Principal $principal, int $id, bool $forUpdate = false): array
    {
        $row = $this->reports->find($id, $forUpdate);
        if ($row === null || $principal->volunteerId === null || Row::int($row, 'volunteer_id') !== $principal->volunteerId) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function editableOwn(Principal $principal, int $id, int $version): array
    {
        $row = $this->own($principal, $id, true);
        $this->assertEditable($row);
        if (Row::int($row, 'version') !== $version) {
            throw new ApiException(ErrorCode::StaleVersion);
        }

        return $row;
    }

    private function assertCanAttach(Principal $principal, int $id, bool $forUpdate = false): void
    {
        $row = $this->own($principal, $id, $forUpdate);
        $this->assertEditable($row);
        $limit = $this->settings->files === null ? FileSettings::DEFAULT_MAX_FILES_PER_VERSION : $this->settings->files->maxFilesPerVersion;
        if (\count($this->reports->draftAttachments($id)) >= $limit) {
            throw new ApiException(ErrorCode::TooManyFiles, "A report version can have at most {$limit} files.");
        }
    }

    /**
     * Draft or changes_requested; task not cancelled; FA-1 (drafts of former assignees frozen).
     *
     * @param array<string, scalar|null> $row
     */
    private function assertEditable(array $row): void
    {
        if (!\in_array(Row::string($row, 'status'), ['draft', 'changes_requested'], true) || Row::string($row, 'task_status') === 'cancelled') {
            throw new ApiException(ErrorCode::InvalidTransition, 'This report cannot be changed now.');
        }
        if ($this->frozen($row)) {
            throw new ApiException(ErrorCode::InvalidTransition, 'You are no longer assigned to this task, so this draft is frozen.');
        }
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function editable(array $row): bool
    {
        try {
            $this->assertEditable($row);

            return true;
        } catch (ApiException) {
            return false;
        }
    }

    /**
     * FA-1: an unsubmitted draft whose author is no longer the task's assignee.
     *
     * @param array<string, scalar|null> $row
     */
    private function frozen(array $row): bool
    {
        return Row::string($row, 'status') === 'draft' && Row::intOrNull($row, 'current_assignee_id') !== Row::int($row, 'volunteer_id');
    }

    /**
     * Staff may see only reports with at least one submitted version (SEC-2).
     *
     * @return array<string, scalar|null>
     */
    private function submitted(int $id, bool $forUpdate = false): array
    {
        $row = $this->reports->find($id, $forUpdate);
        if ($row === null || Row::int($row, 'current_version_no') === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * Decision context (API §6.6 level 1): volunteer basic fields plus the contact fields the
     * decider may read there (R13), project, task, and assignment on the submission date.
     *
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private function context(Principal $principal, array $row): array
    {
        $volunteer = ['id' => Row::int($row, 'volunteer_id'), 'reference' => Row::string($row, 'volunteer_reference'), 'name' => Row::string($row, 'volunteer_name'), 'status' => Row::string($row, 'volunteer_status')];
        foreach (['email', 'phone'] as $field) {
            if ($this->fields->canReadInDecisionContext($principal, $field)) {
                $volunteer[$field] = Row::stringOrNull($row, 'volunteer_' . $field);
            }
        }
        $versions = $this->reports->versions(Row::int($row, 'id'));
        $last = $versions === [] ? null : $versions[\count($versions) - 1];
        $submittedOn = $last === null ? null : substr(Row::string($last, 'submitted_at'), 0, 10);

        return [
            'volunteer' => $volunteer,
            'project' => ['id' => Row::int($row, 'project_id'), 'name' => Row::string($row, 'project_name'), 'status' => Row::string($row, 'project_status')],
            'task' => ['id' => Row::int($row, 'task_id'), 'title' => Row::string($row, 'task_title'), 'status' => Row::string($row, 'task_status'), 'due_date' => Row::stringOrNull($row, 'task_due_date')],
            'assignment' => ['active_on_submission_date' => $submittedOn !== null && $this->reports->assignedOn(Row::int($row, 'volunteer_id'), Row::int($row, 'project_id'), $submittedOn)],
        ];
    }

    /**
     * @return array<int, list<array<string, mixed>>> version id => attachments
     */
    private function versionAttachments(int $reportId): array
    {
        $byVersion = [];
        foreach ($this->reports->versionAttachments($reportId) as $a) {
            $byVersion[Row::int($a, 'version_id')][] = $this->attachmentView($a);
        }

        return $byVersion;
    }

    /**
     * @param array<string, scalar|null> $a
     *
     * @return array<string, mixed>
     */
    private function attachmentView(array $a): array
    {
        return [
            'file_id' => Row::int($a, 'file_id'),
            'name' => Row::string($a, 'original_name'),
            'size' => Row::int($a, 'size_bytes'),
            'mime' => Row::string($a, 'mime_detected'),
            'scan_status' => $this->files->scanStatus(Row::string($a, 'storage_key')),
        ];
    }

    /**
     * Testing mode only (local/testing environments): unverified files may be submitted so the
     * workflow can be exercised; they are always reported as testing_unverified.
     *
     * @param array<string, scalar|null> $a
     */
    private function testingAllowed(array $a): bool
    {
        return $this->files->scanStatus(Row::string($a, 'storage_key')) === 'testing_unverified';
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, scalar|null>
     */
    private static function content(array $row): array
    {
        $content = [];
        foreach (TaskReportRepository::FIELDS as $field) {
            $content[$field] = \in_array($field, ['progress_percent', 'reported_minutes'], true) ? Row::intOrNull($row, $field) : Row::stringOrNull($row, $field);
        }

        return $content;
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

    private function now(): string
    {
        return Database::timestamp($this->clock->now());
    }
}
