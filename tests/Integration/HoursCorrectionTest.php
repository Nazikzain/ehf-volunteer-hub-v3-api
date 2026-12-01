<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Integration;

use Ehf\Api\Tests\Support\TestApp;
use Ehf\Api\Tests\Support\TestSession;
use Ehf\Api\Tests\Support\WorkTestCase;

/**
 * Approved-hours corrections and voids (API §7.9) with R9 as decided by the owner: explicit,
 * named, ≤ 90-day grants; four-eyes approval for corrections AND voids; counted hours unchanged
 * until the second person approves; refusals audited; no free text in audit details.
 */
final class HoursCorrectionTest extends WorkTestCase
{
    private static int $me = 0;

    private static int $project = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$db !== null) {
            self::$me = self::createVolunteer(['full_name' => 'Corrected Volunteer', 'phone' => '0161 496 0800', 'user_id' => self::$users['volunteer']]);
        }
    }

    public function testGrantsAreNamedTimeLimitedAndNeverByRole(): void
    {
        $tm = $this->login('technical_manager');
        $fa = self::$users['full_admin'];
        $grant = static fn(int $user, ?string $expires): array => ['permission' => 'hours.approved.correct', 'reason' => 'Hours supervisor'] + ($expires === null ? [] : ['expires_at' => $expires]);

        self::assertSame(['expires_at'], array_column(TestApp::error($this->call('POST', "/api/v3/users/{$fa}/grants", $tm, $grant($fa, null)))['details'], 'field'), 'expiry required');
        self::assertSame(['expires_at'], array_column(TestApp::error($this->call('POST', "/api/v3/users/{$fa}/grants", $tm, $grant($fa, '2027-02-23T09:00:01Z')))['details'], 'field'), 'more than 90 days');
        self::assertSame(['permission'], array_column(TestApp::error($this->call('POST', '/api/v3/users/' . self::$users['volunteer'] . '/grants', $tm, $grant(0, '2026-12-24T09:00:00Z')))['details'], 'field'), 'Full Admin or Monitoring Admin only');
        $tm2 = self::createUser('tm.hours@example.test', 'TM Two');
        self::grantTechnicalManager($tm2, self::membershipId(self::$users['owner']), self::$users['owner']);
        self::assertSame('use_operational_exception', self::errorCode($this->call('POST', "/api/v3/users/{$tm2}/grants", $tm, $grant($tm2, '2026-12-24T09:00:00Z'))), 'G5');

        self::assertSame(201, $this->call('POST', "/api/v3/users/{$fa}/grants", $tm, $grant($fa, '2027-02-22T09:00:00Z'))->getStatusCode(), 'exactly 90 days');
        self::assertSame(0, (int) self::db()->scalar("SELECT COUNT(*) FROM role_permissions WHERE permission_code LIKE 'hours.approved.%'"), 'never by role');
        self::assertGreaterThan(0, self::auditCount('permission.granted', 'success'));
    }

    public function testCorrectionNeedsASecondPersonAndKeepsCountedHoursUntilApproved(): void
    {
        $this->grantViaApi('full_admin', 'hours.approved.correct');
        $id = $this->approvedEntry('2026-11-10', 60);
        $entry = self::data($this->call('GET', "/api/v3/hours/{$id}", $this->fa()));

        $proposed = self::data($this->call('POST', "/api/v3/hours/{$id}/correct", $this->fa(), ['duration_minutes' => 90, 'reason' => 'Volunteer stayed for the debrief', 'version' => $entry['version']]));
        self::assertSame('approved', $proposed['status']);
        self::assertSame(60, $proposed['duration_minutes'], 'counted values unchanged while pending');
        self::assertSame('correction', self::map($proposed['pending_change'])['type']);
        self::assertSame(60, $this->approvedMinutes());

        $mine = self::data($this->call('GET', "/api/v3/me/hours/{$id}", $this->me()));
        self::assertSame('Volunteer stayed for the debrief', self::map($mine['pending_change'])['reason'], 'reason visible to the volunteer');
        self::assertArrayNotHasKey('requested_by', self::map($mine['pending_change']));

        // Four-eyes: the initiator cannot approve; the second person can.
        $own = $this->call('POST', "/api/v3/hours/{$id}/approve", $this->fa(), ['version' => $proposed['version']]);
        self::assertSame('self_decision_forbidden', self::errorCode($own));
        self::assertSame(1, self::auditCount('hours.approved', 'denied'));
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/request-correction", $this->login('monitoring_admin'), ['reason' => 'x', 'version' => $proposed['version']])));

        $approved = self::data($this->call('POST', "/api/v3/hours/{$id}/approve", $this->login('monitoring_admin'), ['version' => $proposed['version']]));
        self::assertSame(90, $approved['duration_minutes']);
        self::assertNull($approved['pending_change']);
        self::assertSame(['submission', 'staff_correction'], array_column(self::map($approved['revisions']), 'kind'), 'original kept');
        self::assertSame([[1, 'approve'], [2, 'approve']], array_map(static fn(mixed $d): array => [self::map($d)['revision_no'], self::map($d)['decision']], self::map($approved['decisions'])));
        self::assertSame(90, $this->approvedMinutes());

        $audit = json_decode((string) self::db()->scalar("SELECT details FROM audit_logs WHERE action = 'hours.corrected' AND resource_id = ? ORDER BY id DESC LIMIT 1", $id), true);
        self::assertIsArray($audit);
        self::assertSame([60, 90, ['duration_minutes']], [$audit['minutes_before'], $audit['minutes_after'], $audit['fields']]);
        self::assertStringNotContainsString('debrief', (string) self::db()->scalar("SELECT GROUP_CONCAT(COALESCE(details, '')) FROM audit_logs"), 'no free text in audit');
    }

    public function testADeclinedCorrectionLeavesTheEntryApproved(): void
    {
        $this->grantViaApi('full_admin', 'hours.approved.correct');
        $id = $this->approvedEntry('2026-11-09', 45);
        $entry = self::data($this->call('GET', "/api/v3/hours/{$id}", $this->fa()));
        $proposed = self::data($this->call('POST', "/api/v3/hours/{$id}/correct", $this->fa(), ['description' => 'Corrected wording', 'reason' => 'Typo', 'version' => $entry['version']]));

        $declined = self::data($this->call('POST', "/api/v3/hours/{$id}/reject", $this->login('monitoring_admin'), ['reason' => 'Original was right', 'version' => $proposed['version']]));
        self::assertSame('approved', $declined['status']);
        self::assertSame('Hours 2026-11-09', $declined['description']);
        self::assertNull($declined['pending_change']);

        // A new correction may follow.
        self::assertSame(200, $this->call('POST', "/api/v3/hours/{$id}/correct", $this->fa(), ['duration_minutes' => 50, 'reason' => 'Retry', 'version' => $declined['version']])->getStatusCode());
    }

    public function testVoidNeedsASecondPersonAndOnlyOneChangeMayBePending(): void
    {
        $this->grantViaApi('full_admin', 'hours.approved.void');
        $this->grantViaApi('full_admin', 'hours.approved.correct');
        $id = $this->approvedEntry('2026-11-08', 30);
        $before = $this->approvedMinutes();
        $entry = self::data($this->call('GET', "/api/v3/hours/{$id}", $this->fa()));

        $requested = self::data($this->call('POST', "/api/v3/hours/{$id}/void", $this->fa(), ['reason' => 'Duplicate of a paper record', 'version' => $entry['version']]));
        self::assertSame('approved', $requested['status'], 'a void needs a second person');
        self::assertSame('void', self::map($requested['pending_change'])['type']);
        self::assertSame($before, $this->approvedMinutes(), 'still counted while pending');
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/correct", $this->fa(), ['duration_minutes' => 10, 'reason' => 'x', 'version' => $requested['version']])), 'one pending change at a time');
        self::assertSame('self_decision_forbidden', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/approve", $this->fa(), ['version' => $requested['version']])));

        $queue = array_column(self::items($this->call('GET', '/api/v3/hours?status=pending_change', $this->login('monitoring_admin'))), 'id');
        self::assertContains($id, $queue);

        $voided = self::data($this->call('POST', "/api/v3/hours/{$id}/approve", $this->login('monitoring_admin'), ['version' => $requested['version']]));
        self::assertSame('voided', $voided['status']);
        self::assertSame($before - 30, $this->approvedMinutes());
        self::assertSame(['void', 'void'], \array_slice(array_column(self::map($voided['decisions']), 'decision'), -2), 'two people recorded');
        self::assertSame('Duplicate of a paper record', self::map(self::map(self::data($this->call('GET', "/api/v3/me/hours/{$id}", $this->me()))['decisions'])[1])['reason']);
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/void", $this->fa(), ['reason' => 'again', 'version' => $voided['version']])), 'voided is final');
    }

    public function testGuardsGrantExpiryAndLocks(): void
    {
        $this->grantViaApi('full_admin', 'hours.approved.correct');
        $id = $this->approvedEntry('2026-11-07', 20);
        $entry = self::data($this->call('GET', "/api/v3/hours/{$id}", $this->fa()));

        // Without a grant (route code), Monitoring Admin is refused.
        self::assertSame('forbidden', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/correct", $this->login('monitoring_admin'), ['duration_minutes' => 25, 'reason' => 'x', 'version' => $entry['version']])));

        // Completed volunteering period covering the date (R9-7).
        $period = self::db()->insert(
            "INSERT INTO volunteering_periods (volunteer_id, start_date, end_date, status, completed_at, completed_by_user_id, approved_minutes_snapshot) VALUES (?, '2026-11-01', '2026-11-07', 'completed', NOW(6), ?, 0)",
            [self::$me, self::$users['full_admin']],
        );
        self::assertSame('period_completed', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/correct", $this->fa(), ['duration_minutes' => 25, 'reason' => 'x', 'version' => $entry['version']])));
        self::db()->insert("UPDATE volunteering_periods SET end_date = '2026-11-06' WHERE id = ?", [$period]);

        // The grant expires after 90 days at most: the route then refuses.
        self::$clock->advance('+91 days');
        try {
            self::assertSame('forbidden', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/correct", $this->login('full_admin'), ['duration_minutes' => 25, 'reason' => 'x', 'version' => $entry['version']])));
        } finally {
            self::$clock->advance('-91 days');
        }
    }

    private function grantViaApi(string $persona, string $code): void
    {
        $user = self::$users[$persona];
        if ((int) self::db()->scalar('SELECT COUNT(*) FROM user_permission_grants WHERE user_id = ? AND permission_code = ? AND revoked_at IS NULL', $user, $code) > 0) {
            return;
        }
        $response = $this->call('POST', "/api/v3/users/{$user}/grants", $this->login('technical_manager'), ['permission' => $code, 'reason' => 'Hours supervisor', 'expires_at' => '2027-01-31T00:00:00Z']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    private function approvedEntry(string $date, int $minutes): int
    {
        if (self::$project === 0) {
            self::$project = self::int($this->project()['id']);
            $this->assignment(self::$me, self::$project);
        }
        $submitted = $this->call('POST', '/api/v3/me/hours', $this->me(), ['project_id' => self::$project, 'activity_date' => $date, 'duration_minutes' => $minutes, 'description' => "Hours {$date}"]);
        self::assertSame(201, $submitted->getStatusCode(), (string) $submitted->getBody());
        $entry = self::data($submitted);
        $approved = $this->call('POST', '/api/v3/hours/' . self::int($entry['id']) . '/approve', $this->login('monitoring_admin'), ['version' => $entry['version']]);
        self::assertSame(200, $approved->getStatusCode(), (string) $approved->getBody());

        return self::int($entry['id']);
    }

    private function approvedMinutes(): int
    {
        return self::int(self::map(self::map(TestApp::json($this->call('GET', '/api/v3/me/hours', $this->me()))['meta'])['totals'])['approved_minutes']);
    }

    /**
     * Fresh session each time: a new grant signs the grantee out everywhere (Phase 4 rule).
     */
    protected function fa(): TestSession
    {
        return $this->login('full_admin');
    }

    private function me(): TestSession
    {
        return $this->login('volunteer');
    }
}
