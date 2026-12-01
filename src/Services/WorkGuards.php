<?php

declare(strict_types=1);

namespace Ehf\Api\Services;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Audit\AuditLogger;
use Ehf\Api\Authorisation\Principal;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;
use Ehf\Api\Http\Error\ErrorDetail;
use Ehf\Api\Infrastructure\Database\Row;
use Ehf\Api\Repositories\VolunteerRepository;

/**
 * Checks shared by assignments and task assignment (W1, W2-15, W2-18).
 */
final readonly class WorkGuards
{
    /** W1 (approved): statuses eligible for assignments and tasks. */
    public const array ELIGIBLE = ['accepted', 'active'];

    public function __construct(
        private VolunteerRepository $volunteers,
        private AuditLogger $audit,
    ) {}

    /**
     * The volunteer named in the request exists (`422` otherwise) and is not linked to the caller's
     * own account (W2-18: `403 forbidden`, audited as refused). Runs outside any transaction so the
     * refusal record is kept.
     *
     * @return array<string, scalar|null>
     */
    public function volunteerFor(Principal $actor, int $volunteerId, string $field, string $event, string $resourceType, ?int $resourceId, AuditContext $context): array
    {
        $volunteer = $this->volunteers->find($volunteerId)
            ?? throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail($field, 'not_found', 'No such volunteer.')]);
        if (Row::intOrNull($volunteer, 'user_id') === $actor->userId) {
            $this->audit->denied($context, $event, $resourceType, $resourceId, ['reason' => 'own_volunteer_record']);

            throw new ApiException(ErrorCode::Forbidden, 'You cannot assign the volunteer record linked to your own account.');
        }

        return $volunteer;
    }

    /**
     * W1: accepted or active (`409 not_eligible`). Call inside the transaction with a locked row.
     */
    public function assertEligible(int $volunteerId, string $field): void
    {
        $volunteer = $this->volunteers->find($volunteerId, true);
        if ($volunteer === null || !\in_array(Row::string($volunteer, 'status'), self::ELIGIBLE, true)) {
            throw new ApiException(ErrorCode::NotEligible, 'This volunteer cannot take on new work.', [new ErrorDetail($field, 'not_eligible', 'The volunteer must be accepted or active.')]);
        }
    }
}
