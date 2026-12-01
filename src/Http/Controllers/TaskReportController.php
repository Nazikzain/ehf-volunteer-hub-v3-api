<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Http\Response\JsonResponder;
use Ehf\Api\Services\TaskReportService;
use Ehf\Api\Validation\RequestInput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API §7.8 — the staff review queue and decisions (submitted versions only).
 */
final readonly class TaskReportController
{
    use ControllerSupport;

    public function __construct(
        private TaskReportService $reports,
        private JsonResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['status', 'project_id', 'volunteer_id', 'from', 'to', 'page', 'per_page']);
        $status = $query->oneOf('status', TaskReportService::STAFF_STATUSES, false);
        $projectId = $query->optionalInt('project_id');
        $volunteerId = $query->optionalInt('volunteer_id');
        $from = $query->date('from');
        $to = $query->date('to');
        [$page, $perPage] = self::paging($query);
        $query->validate();

        $result = $this->reports->queue(self::principal($request), $status, $projectId, $volunteerId, $from, $to, $page, $perPage);

        return $this->responder->success($request, $result['items'], 200, self::pageMeta($page, $perPage, $result['total']));
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->reports->detail(self::principal($request), self::id($args, 'id'), AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function startReview(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['version']);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->reports->startReview(self::principal($request), self::id($args, 'id'), $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function accept(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['feedback', 'internal_note', 'version']);
        $feedback = $input->optionalString('feedback', 1, 2000);
        $note = $input->optionalString('internal_note', 1, 5000);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->reports->accept(self::principal($request), self::id($args, 'id'), $version, $feedback, $note, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function requestCorrection(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['feedback', 'internal_note', 'version']);
        $feedback = $input->string('feedback', 1, 2000);
        $note = $input->optionalString('internal_note', 1, 5000);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->reports->requestCorrection(self::principal($request), self::id($args, 'id'), $version, $feedback, $note, AuditContext::fromRequest($request)));
    }
}
