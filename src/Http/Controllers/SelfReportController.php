<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;
use Ehf\Api\Http\Error\ErrorDetail;
use Ehf\Api\Http\Response\JsonResponder;
use Ehf\Api\Services\TaskReportService;
use Ehf\Api\Validation\RequestInput;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * API §7.3 — the volunteer's own task reports and attachments.
 */
final readonly class SelfReportController
{
    use ControllerSupport;

    /** API §7.8 report field lengths. */
    private const array TEXT = ['title' => [1, 200], 'work_summary' => [1, 5000], 'activities' => [1, 5000], 'results' => [1, 5000], 'challenges' => [1, 5000], 'comments' => [1, 2000]];

    public function __construct(
        private TaskReportService $reports,
        private JsonResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $query = RequestInput::query($request, ['status']);
        $status = $query->oneOf('status', TaskReportService::ALL_STATUSES, false);
        $query->validate();

        return $this->responder->success($request, $this->reports->mine(self::principal($request), $status));
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->responder->success($request, $this->reports->myReport(self::principal($request), self::id($args, 'id')));
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::body($request, ['task_id', ...array_keys(self::TEXT), 'progress_percent', 'reported_minutes']);
        $taskId = $input->int('task_id');
        $fields = self::fields($input);
        $input->validate();

        return $this->responder->success($request, $this->reports->create(self::principal($request), $taskId, $fields, AuditContext::fromRequest($request)), 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, [...array_keys(self::TEXT), 'progress_percent', 'reported_minutes', 'version']);
        $fields = self::fields($input);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->reports->update(self::principal($request), self::id($args, 'id'), $fields, $version, AuditContext::fromRequest($request)));
    }

    /**
     * @param array<string, string> $args
     */
    public function submit(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $input = RequestInput::body($request, ['version']);
        $version = $input->int('version');
        $input->validate();

        return $this->responder->success($request, $this->reports->submit(self::principal($request), self::id($args, 'id'), $version, AuditContext::fromRequest($request)));
    }

    /**
     * multipart/form-data with one part named `file`.
     *
     * @param array<string, string> $args
     */
    public function addAttachment(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $files = $request->getUploadedFiles();
        $file = $files['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || \count($files) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('file', 'required', 'Send exactly one file in the "file" part.')]);
        }

        return $this->responder->success($request, $this->reports->addAttachment(self::principal($request), self::id($args, 'id'), $file, AuditContext::fromRequest($request)), 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function removeAttachment(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->reports->removeAttachment(self::principal($request), self::id($args, 'id'), self::id($args, 'fileId'), AuditContext::fromRequest($request));

        return $this->responder->noContent();
    }

    /**
     * @return array<string, scalar|null>
     */
    private static function fields(RequestInput $input): array
    {
        $fields = self::sentFields($input, self::TEXT);
        foreach (['progress_percent' => [0, 100], 'reported_minutes' => [1, 100_000]] as $field => [$min, $max]) {
            if (\in_array($field, $input->sentFields(), true)) {
                $fields[$field] = $input->isNull($field) ? null : $input->optionalInt($field, $min, false, $max);
            }
        }

        return $fields;
    }
}
