<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Services\HoursService;
use Ehf\Api\Validation\RequestInput;

/**
 * API §7.9 entry fields [A]: project_id, task_id?, activity_date, duration_minutes (1–1,440, W3-4),
 * description (1–2000), location? (≤200). No start/end time fields (W3-3).
 */
final class HoursFields
{
    public const array NAMES = ['project_id', 'task_id', 'activity_date', 'duration_minutes', 'description', 'location'];

    private function __construct() {}

    /**
     * All fields when $complete (create); otherwise only the fields sent (edit, correct).
     *
     * @return array<string, scalar|null>
     */
    public static function read(RequestInput $input, bool $complete): array
    {
        $sent = $input->sentFields();
        $fields = [];
        foreach (self::NAMES as $name) {
            if (!$complete && !\in_array($name, $sent, true)) {
                continue;
            }
            $fields[$name] = match ($name) {
                'project_id' => $input->optionalInt('project_id', 1, true),
                'task_id' => $input->optionalInt('task_id'),
                'activity_date' => $input->date('activity_date', true),
                'duration_minutes' => $input->optionalInt('duration_minutes', 1, true, HoursService::MAX_MINUTES),
                'description' => $input->string('description', 1, 2000),
                default => $input->optionalString('location', 1, 200),
            };
        }

        return $fields;
    }
}
