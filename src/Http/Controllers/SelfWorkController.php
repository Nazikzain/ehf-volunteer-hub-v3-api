<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Http\Response\JsonResponder;
use Ehf\Api\Services\AssignmentService;
use Ehf\Api\Services\ProjectService;
use Ehf\Api\Services\TaskService;
use Ehf\Api\Validation\RequestInput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API §7.3 — the volunteer's own projects, assignments and tasks (view only) and task progress.
 * The volunteer comes only from the session; nothing here creates, assigns or manages work (G9).
 */
final readonly class SelfWorkController
{
    use ControllerSupport;

    public function __construct(
        private AssignmentService $assignments,
        private TaskService $tasks,
        private JsonResponder $responder,
    ) {}

    public function projects(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['status']);
        $status = $query->oneOf('status', ProjectService::STATUSES, false);
        $query->validate();

        return $this->responder->success($request, $this->assignments->myProjects(self::principal($request), $status));
    }

    public function assignments(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['status']);
        $status = $query->oneOf('status', AssignmentService::STATUSES, false);
        $query->validate();

        return $this->responder->success($request, $this->assignments->mine(self::principal($request), $status));
    }

    public function tasks(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['status']);
        $status = $query->oneOf('status', TaskService::STATUSES, false);
        $query->validate();

        return $this->responder->success($request, $this->tasks->mine(self::principal($request), $status));
    }

    /**
     * @param array<string, string> $args
     */
    public function task(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->tasks->myTask(self::principal($request), self::id($args, 'id')));
    }

    /**
     * @param array<string, string> $args
     */
    public function progress(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['progress_percent', 'note']);
        $percent = $input->optionalInt('progress_percent', 0, true, 100) ?? 0;
        $note = $input->optionalString('note', 1, 1000);
        $input->validate();

        return $this->responder->success($request, $this->tasks->progress(self::principal($request), self::id($args, 'id'), $percent, $note, AuditContext::fromRequest($request)));
    }
}
