<?php

declare(strict_types=1);

/*
 * Phase 7 decision notes (migration S03), approved by the project owner (R17-1):
 * the Full Admin bundle gains confidential.decision_notes.view and .create. These codes cover
 * task report decision notes now and hours decision notes in Phase 8.
 *
 * Monitoring Admin is deliberately NOT given these codes: API V1.3.1 §6.7 "Always [A]" requires
 * explicit authorisation, so they are granted per person through POST /users/{id}/grants (R17-2).
 * Review notes (confidential.review_notes.*) stay with no role until Phase 9 (R17-3).
 *
 * Part of a released migration once merged: never edit. Change reference data with a new migration.
 *
 * @return array<string, list<string>>
 */

return [
    'full_admin' => ['confidential.decision_notes.view', 'confidential.decision_notes.create'],
];
