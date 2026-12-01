<?php

declare(strict_types=1);

use Ehf\Api\Database\SchemaMigration;

/**
 * S04 — Phase 8 (W3-1, R9 approved; reference data only, no schema change): activates the hours
 * values withdrawn and voided, the revision kind staff_correction and the decision void.
 * Rolling back returns them to inactive / interim.
 */
final class ActivatePhase8HoursStatuses extends SchemaMigration
{
    public function up(): void
    {
        foreach ($this->values() as $row) {
            $this->execute("UPDATE status_catalogue SET active = 1, basis = 'approved' WHERE domain = ? AND code = ?", [$row['domain'], $row['code']]);
        }
    }

    public function down(): void
    {
        foreach ($this->values() as $row) {
            $this->execute("UPDATE status_catalogue SET active = 0, basis = 'interim' WHERE domain = ? AND code = ?", [$row['domain'], $row['code']]);
        }
    }

    /**
     * @return list<array{domain: string, code: string}>
     */
    private function values(): array
    {
        /** @var list<array{domain: string, code: string}> $values */
        $values = require dirname(__DIR__) . '/reference/phase8_hours_statuses.php';

        return $values;
    }
}
