<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Http\Response\JsonResponder;
use Ehf\Api\Services\HoursService;
use Ehf\Api\Validation\RequestInput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API §7.3 — the volunteer's own hours (W3). Minutes only; no start or end times (W3-3).
 */
final readonly class SelfHoursController
{
    use ControllerSupport;

    public function __construct(
        private HoursService $hours,
        private JsonResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['status', 'from', 'to']);
        $status = $query->oneOf('status', HoursService::STATUSES, false);
        $from = $query->date('from');
        $to = $query->date('to');
        $query->validate();

        $result = $this->hours->mine(self::principal($request), $status, $from, $to);

        return $this->responder->success($request, $result['items'], 200, ['totals' => $result['totals']]);
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->hours->myEntry(self::principal($request), self::id($args, 'id')));
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::body($request, HoursFields::NAMES);
        $fields = HoursFields::read($input, true);
        $input->validate();

        return $this->responder->success($request, $this->hours->submit(self::principal($request), $fields, AuditContext::fromRequest($request)), 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function edit(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, [...HoursFields::NAMES, 'version']);
        $fields = HoursFields::read($input, false);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->hours->edit(self::principal($request), self::id($args, 'id'), $fields, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function withdraw(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['version']);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->hours->withdraw(self::principal($request), self::id($args, 'id'), $version, AuditContext::fromRequest($request)));
    }
}
