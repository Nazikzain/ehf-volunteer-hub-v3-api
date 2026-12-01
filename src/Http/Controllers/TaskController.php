<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;
use Ehf\Api\Http\Error\ErrorDetail;
use Ehf\Api\Http\Response\JsonResponder;
use Ehf\Api\Services\TaskService;
use Ehf\Api\Validation\RequestInput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API §7.7 — tasks, assignment and status (staff).
 */
final readonly class TaskController
{
    use ControllerSupport;

    /** W2-14 field rules. */
    private const array FIELDS = [
        'title' => [1, 200], 'description' => [1, 10000], 'instructions' => [1, 10000], 'deliverables' => [1, 10000],
        'start_date' => 'date', 'due_date' => 'date',
    ];

    public function __construct(
        private TaskService $tasks,
        private JsonResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['project_id', 'volunteer_id', 'status', 'overdue', 'page', 'per_page']);
        $projectId = $query->optionalInt('project_id');
        $volunteerId = $query->optionalInt('volunteer_id');
        $status = $query->oneOf('status', TaskService::STATUSES, false);
        $overdue = $query->oneOf('overdue', ['true', 'false'], false);
        [$page, $perPage] = self::paging($query);
        $query->validate();

        $result = $this->tasks->search($projectId, $volunteerId, $status, $overdue === null ? null : $overdue === 'true', $page, $perPage);

        return $this->responder->success($request, $result['items'], 200, self::pageMeta($page, $perPage, $result['total']));
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->tasks->get(self::id($args, 'id')));
    }

    /**
     * @param array<string, string> $args
     */
    public function events(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->tasks->events(self::id($args, 'id')));
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::body($request, ['project_id', ...array_keys(self::FIELDS), 'priority', 'assignee_volunteer_id']);
        $projectId = $input->int('project_id');
        $fields = self::sentFields($input, self::FIELDS);
        $fields['priority'] = $input->oneOf('priority', TaskService::PRIORITIES);
        if (!$input->has('title')) {
            $input->error('title', 'required', 'This field is required.');
        }
        $assignee = $input->optionalInt('assignee_volunteer_id');
        $input->validate();

        return $this->responder->success($request, $this->tasks->create(self::principal($request), $projectId, $fields, $assignee, AuditContext::fromRequest($request)), 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['project_id', ...array_keys(self::FIELDS), 'priority', 'version']);
        if (\in_array('project_id', $input->sentFields(), true)) {
            throw new ApiException(ErrorCode::FieldNotEditable, details: [new ErrorDetail('project_id', 'field_not_editable', 'A task cannot move to another project.')]);
        }
        $fields = self::sentFields($input, self::FIELDS);
        if (\in_array('priority', $input->sentFields(), true)) {
            $fields['priority'] = $input->oneOf('priority', TaskService::PRIORITIES);
        }
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->tasks->update(self::principal($request), self::id($args, 'id'), $fields, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function assign(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['volunteer_id', 'reason', 'version']);
        $volunteerId = $input->int('volunteer_id');
        $reason = $input->optionalString('reason', 1, 500);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->tasks->assign(self::principal($request), self::id($args, 'id'), $volunteerId, $reason, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function changeStatus(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['to_status', 'reason', 'version']);
        $to = $input->oneOf('to_status', TaskService::STATUSES);
        $reason = $input->optionalString('reason', 1, 500);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->tasks->changeStatus(self::principal($request), self::id($args, 'id'), (string) $to, $reason, $version, AuditContext::fromRequest($request)));
    }
}
