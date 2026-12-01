<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;
use Ehf\Api\Http\Error\ErrorDetail;
use Ehf\Api\Http\Response\JsonResponder;
use Ehf\Api\Services\HoursService;
use Ehf\Api\Validation\RequestInput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API §7.9 — hours review, decisions and (R9) four-eyes changes to approved entries.
 */
final readonly class HoursController
{
    use ControllerSupport;

    public function __construct(
        private HoursService $hours,
        private JsonResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['status', 'project_id', 'volunteer_id', 'from', 'to', 'page', 'per_page']);
        $status = $query->oneOf('status', [...HoursService::STATUSES, HoursService::PENDING_CHANGE], false);
        $projectId = $query->optionalInt('project_id');
        $volunteerId = $query->optionalInt('volunteer_id');
        $from = $query->date('from');
        $to = $query->date('to');
        [$page, $perPage] = self::paging($query);
        $query->validate();

        $result = $this->hours->queue(self::principal($request), $status, $projectId, $volunteerId, $from, $to, $page, $perPage);

        return $this->responder->success($request, $result['items'], 200, self::pageMeta($page, $perPage, $result['total']) + ['totals' => $result['totals']]);
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->hours->detail(self::principal($request), self::id($args, 'id'), AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function approve(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['internal_note', 'version']);
        $note = $input->optionalString('internal_note', 1, 5000);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->hours->approve(self::principal($request), self::id($args, 'id'), $version, $note, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function reject(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$reason, $note, $version] = $this->reasoned($request);

        return $this->responder->success($request, $this->hours->reject(self::principal($request), self::id($args, 'id'), $version, $reason, $note, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function requestCorrection(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$reason, $note, $version] = $this->reasoned($request);

        return $this->responder->success($request, $this->hours->requestCorrection(self::principal($request), self::id($args, 'id'), $version, $reason, $note, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function correct(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, [...HoursFields::NAMES, 'reason', 'version']);
        $changes = HoursFields::read($input, false);
        $reason = $input->string('reason', 1, 1000);
        $version = $input->int('version');
        if ($changes === []) {
            throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('fields', 'required', 'Send at least one field to change.')]);
        }
        $input->validate();

        return $this->responder->success($request, $this->hours->correct(self::principal($request), self::id($args, 'id'), $changes, $reason, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function void(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['reason', 'version']);
        $reason = $input->string('reason', 1, 1000);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->hours->void(self::principal($request), self::id($args, 'id'), $reason, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @return array{0: string, 1: ?string, 2: int}
     */
    private function reasoned(ServerRequestInterface $request): array
    {
        $input = RequestInput::body($request, ['reason', 'internal_note', 'version']);
        $reason = $input->string('reason', 1, 1000);
        $note = $input->optionalString('internal_note', 1, 5000);
        $version = $input->int('version');
        $input->validate();

        return [$reason, $note, $version];
    }
}
