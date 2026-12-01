<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Http\Response\JsonResponder;
use Ehf\Api\Services\ProjectService;
use Ehf\Api\Validation\RequestInput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * API §7.5 — projects, activities and project staff.
 */
final readonly class ProjectController
{
    use ControllerSupport;

    /** W2-6 field rules. */
    private const array FIELDS = ['name' => [1, 150], 'description' => [1, 5000], 'objectives' => [1, 5000], 'start_date' => 'date', 'end_date' => 'date'];

    public function __construct(
        private ProjectService $projects,
        private JsonResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['q', 'status', 'page', 'per_page']);
        $q = $query->optionalString('q', 1, 100);
        $status = $query->oneOf('status', ProjectService::STATUSES, false);
        [$page, $perPage] = self::paging($query);
        $query->validate();

        $result = $this->projects->search($q, $status, $page, $perPage);

        return $this->responder->success($request, $result['items'], 200, self::pageMeta($page, $perPage, $result['total']));
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->projects->get(self::id($args, 'id')));
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::body($request, array_keys(self::FIELDS));
        $fields = self::sentFields($input, self::FIELDS);
        foreach (['name', 'start_date'] as $required) {
            if (($fields[$required] ?? null) === null && !$input->has($required)) {
                $input->error($required, 'required', 'This field is required.');
            }
        }
        $input->validate();

        return $this->responder->success($request, $this->projects->create(self::principal($request), $fields, AuditContext::fromRequest($request)), 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, [...array_keys(self::FIELDS), 'version']);
        $fields = self::sentFields($input, self::FIELDS);
        if ($input->isNull('name')) {
            $input->error('name', 'required', 'This field cannot be empty.');
        }
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->projects->update(self::principal($request), self::id($args, 'id'), $fields, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function changeStatus(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['to_status', 'reason', 'version']);
        $to = $input->oneOf('to_status', ProjectService::STATUSES);
        $reason = $input->optionalString('reason', 1, 500);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->projects->changeStatus(self::principal($request), self::id($args, 'id'), (string) $to, $reason, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function activities(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->projects->activities(self::id($args, 'id')));
    }

    /**
     * @param array<string, string> $args
     */
    public function addActivity(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['name']);
        $name = $input->string('name', 1, 120);
        $input->validate();

        return $this->responder->success($request, $this->projects->addActivity(self::principal($request), self::id($args, 'id'), $name, AuditContext::fromRequest($request)), 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function renameActivity(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['name', 'version']);
        $name = $input->string('name', 1, 120);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->projects->renameActivity(self::principal($request), self::id($args, 'id'), self::id($args, 'aid'), $name, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function deactivateActivity(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['reason', 'version']);
        $reason = $input->optionalString('reason', 1, 500);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->projects->deactivateActivity(self::principal($request), self::id($args, 'id'), self::id($args, 'aid'), $reason, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function staff(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->projects->staff(self::id($args, 'id')));
    }

    /**
     * @param array<string, string> $args
     */
    public function addStaff(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['user_id', 'project_role']);
        $userId = $input->int('user_id');
        $role = $input->optionalString('project_role', 1, 40);
        $input->validate();

        return $this->responder->success($request, $this->projects->addStaff(self::principal($request), self::id($args, 'id'), $userId, $role, AuditContext::fromRequest($request)), 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function removeStaff(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['reason']);
        $reason = $input->optionalString('reason', 1, 500);
        $input->validate();
        $this->projects->removeStaff(self::principal($request), self::id($args, 'id'), self::id($args, 'sid'), $reason, AuditContext::fromRequest($request));

        return $this->responder->noContent();
    }
}
