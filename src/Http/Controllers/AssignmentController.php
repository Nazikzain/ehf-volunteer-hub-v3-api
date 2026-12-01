<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Http\Response\JsonResponder;
use Ehf\Api\Services\AssignmentService;
use Ehf\Api\Validation\RequestInput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API §7.6 — volunteer assignments to projects.
 */
final readonly class AssignmentController
{
    use ControllerSupport;

    public function __construct(
        private AssignmentService $assignments,
        private JsonResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['volunteer_id', 'project_id', 'status', 'page', 'per_page']);
        $volunteerId = $query->optionalInt('volunteer_id');
        $projectId = $query->optionalInt('project_id');
        $status = $query->oneOf('status', AssignmentService::STATUSES, false);
        [$page, $perPage] = self::paging($query);
        $query->validate();

        $result = $this->assignments->search($volunteerId, $projectId, $status, $page, $perPage);

        return $this->responder->success($request, $result['items'], 200, self::pageMeta($page, $perPage, $result['total']));
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::body($request, ['volunteer_id', 'project_id', 'role', 'start_date', 'end_date']);
        $volunteerId = $input->int('volunteer_id');
        $projectId = $input->int('project_id');
        $role = $input->string('role', 1, 100);
        $start = $input->date('start_date', true);
        $end = $input->date('end_date');
        $input->validate();

        return $this->responder->success($request, $this->assignments->create(self::principal($request), $volunteerId, $projectId, $role, (string) $start, $end, AuditContext::fromRequest($request)), 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['role', 'end_date', 'version']);
        /** @var array{role?: string, end_date?: ?string} $changes */
        $changes = self::sentFields($input, ['role' => [1, 100], 'end_date' => 'date']);
        if ($input->isNull('role')) {
            $input->error('role', 'required', 'This field cannot be empty.');
        }
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->assignments->update(self::principal($request), self::id($args, 'id'), $changes, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function end(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['end_date', 'reason', 'version']);
        $end = $input->date('end_date', true);
        $reason = $input->optionalString('reason', 1, 500);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->assignments->end(self::principal($request), self::id($args, 'id'), (string) $end, $reason, $version, AuditContext::fromRequest($request)));
    }
}
