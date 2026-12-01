<?php

declare(strict_types=1);

/*
 * Phase 8 status values (migration S04), approved by the project owner (W3-1, R9):
 * these four values were seeded inactive with basis 'interim' (Database V1.4 §5.1.1) and become
 * active and approved. No bundle change: hours.approved.correct / .void stay with no role and are
 * granted only to named people with an expiry of at most 90 days (R9-1 – R9-3 as decided).
 *
 * Part of a released migration once merged: never edit. Change reference data with a new migration.
 *
 * @return list<array{domain: string, code: string}>
 */

return [
    ['domain' => 'hours', 'code' => 'withdrawn'],
    ['domain' => 'hours', 'code' => 'voided'],
    ['domain' => 'hours_revision_kind', 'code' => 'staff_correction'],
    ['domain' => 'hours_decision', 'code' => 'void'],
];
