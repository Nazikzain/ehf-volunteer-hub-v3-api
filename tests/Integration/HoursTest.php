<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Integration;

use Ehf\Api\Tests\Support\TestApp;
use Ehf\Api\Tests\Support\TestSession;
use Ehf\Api\Tests\Support\WorkTestCase;

/**
 * Manual hours (API §7.3, §7.9; WF-09, WF-10) with W3 approved. Test clock: 2026-11-24 (UK).
 */
final class HoursTest extends WorkTestCase
{
    private static int $me = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$db !== null) {
            self::$me = self::createVolunteer(['full_name' => 'Hours Volunteer', 'phone' => '0161 496 0700', 'email' => 'hours@example.test', 'user_id' => self::$users['volunteer']]);
        }
    }

    public function testValidationFollowsW3(): void
    {
        $project = $this->myProject();
        $base = ['project_id' => $project, 'activity_date' => '2026-11-20', 'duration_minutes' => 120, 'description' => 'Health stall'];

        $ok = $this->call('POST', '/api/v3/me/hours', $this->me(), $base);
        self::assertSame(201, $ok->getStatusCode(), (string) $ok->getBody());
        $entry = self::data($ok);
        self::assertSame('submitted', $entry['status']);
        self::assertSame(1, $entry['current_revision_no']);

        $cases = [
            'future' => [['activity_date' => '2026-11-25'], 'activity_date'],
            'older than 90 days' => [['activity_date' => '2026-08-25'], 'activity_date'],
            'zero minutes' => [['duration_minutes' => 0], 'duration_minutes'],
            'over 1440' => [['duration_minutes' => 1441], 'duration_minutes'],
            'before the assignment' => [['activity_date' => '2026-01-15'], 'project_id'],
            'empty description' => [['description' => ''], 'description'],
        ];
        foreach ($cases as $label => [$change, $field]) {
            $response = $this->call('POST', '/api/v3/me/hours', $this->me(), $change + $base);
            self::assertSame(422, $response->getStatusCode(), $label);
            self::assertContains($field, array_column(TestApp::error($response)['details'], 'field'), $label);
        }
        self::assertSame(201, $this->call('POST', '/api/v3/me/hours', $this->me(), ['activity_date' => '2026-08-26', 'description' => 'Exactly 90 days back'] + $base)->getStatusCode());

        self::assertSame('duplicate', self::errorCode($this->call('POST', '/api/v3/me/hours', $this->me(), $base)), 'W3-6 exact duplicate');
        self::assertSame(400, $this->call('POST', '/api/v3/me/hours', $this->me(), ['start_time' => '09:00'] + $base)->getStatusCode(), 'W3-3: no start/end times');

        // Daily limit across live entries (W3-4).
        self::assertSame(201, $this->call('POST', '/api/v3/me/hours', $this->me(), ['duration_minutes' => 1320, 'description' => 'Long day'] + $base)->getStatusCode());
        $over = $this->call('POST', '/api/v3/me/hours', $this->me(), ['duration_minutes' => 1, 'description' => 'One more minute'] + $base);
        self::assertSame(['daily_total_exceeded'], array_column(TestApp::error($over)['details'], 'code'));

        // A task must be one of the volunteer's tasks in that project.
        $other = self::int($this->task($project)['id']);
        self::assertSame(['task_id'], array_column(TestApp::error($this->call('POST', '/api/v3/me/hours', $this->me(), ['activity_date' => '2026-11-19', 'task_id' => $other] + $base))['details'], 'field'));
        $mine = self::int($this->task($project, [], self::$me)['id']);
        self::assertSame(201, $this->call('POST', '/api/v3/me/hours', $this->me(), ['activity_date' => '2026-11-19', 'task_id' => $mine] + $base)->getStatusCode());
    }

    public function testLifecycleReasonsAndRevisions(): void
    {
        $id = $this->submit('2026-11-18', 90);
        $entry = self::data($this->call('GET', "/api/v3/hours/{$id}", $this->fa()));
        self::assertSame(['volunteer', 'project', 'task', 'assignment'], array_keys(self::map($entry['context'])));
        self::assertTrue(self::map(self::map($entry['context'])['assignment'])['active_on_activity_date']);

        self::assertSame('invalid_transition', self::errorCode($this->call('PATCH', "/api/v3/me/hours/{$id}", $this->me(), ['duration_minutes' => 60, 'version' => $entry['version']])), 'edit only when a correction was requested');
        $entry = self::data($this->call('POST', "/api/v3/hours/{$id}/request-correction", $this->login('monitoring_admin'), ['reason' => 'Please split the travel time', 'version' => $entry['version']]));
        self::assertSame('correction_requested', $entry['status']);
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/me/hours/{$id}/withdraw", $this->me(), ['version' => $entry['version']])), 'withdraw only while submitted');

        $mine = self::data($this->call('PATCH', "/api/v3/me/hours/{$id}", $this->me(), ['duration_minutes' => 60, 'version' => $entry['version']]));
        self::assertSame('submitted', $mine['status']);
        self::assertSame(['submission', 'resubmission'], array_column(self::map($mine['revisions']), 'kind'));
        $decision = self::map(self::map($mine['decisions'])[0]);
        self::assertSame(['revision_no', 'decision', 'reason', 'decided_at'], array_keys($decision), 'W3-9: no decider identity, no notes');
        self::assertSame('Please split the travel time', $decision['reason']);

        $approved = self::data($this->call('POST', "/api/v3/hours/{$id}/approve", $this->login('monitoring_admin'), ['version' => $mine['version']]));
        self::assertSame('approved', $approved['status']);
        self::assertSame(60, $approved['duration_minutes']);
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/approve", $this->fa(), ['version' => $approved['version']])));

        $rejected = $this->submit('2026-11-17', 30);
        $entry = self::data($this->call('GET', "/api/v3/hours/{$rejected}", $this->fa()));
        self::assertSame(['reason'], array_column(TestApp::error($this->call('POST', "/api/v3/hours/{$rejected}/reject", $this->fa(), ['version' => $entry['version']]))['details'], 'field'));
        self::assertSame('rejected', self::data($this->call('POST', "/api/v3/hours/{$rejected}/reject", $this->fa(), ['reason' => 'Not EHF activity', 'version' => $entry['version']]))['status']);

        $withdrawn = $this->submit('2026-11-16', 45);
        $own = self::data($this->call('GET', "/api/v3/me/hours/{$withdrawn}", $this->me()));
        self::assertSame('withdrawn', self::data($this->call('POST', "/api/v3/me/hours/{$withdrawn}/withdraw", $this->me(), ['version' => $own['version']]))['status']);
        self::assertSame(201, $this->call('POST', '/api/v3/me/hours', $this->me(), ['project_id' => $this->projectOf($withdrawn), 'activity_date' => '2026-11-16', 'duration_minutes' => 45, 'description' => 'Hours 2026-11-16'])->getStatusCode(), 'a withdrawn entry is not live');

        $list = $this->call('GET', '/api/v3/me/hours', $this->me());
        $totals = self::map(self::map(TestApp::json($list)['meta'])['totals']);
        self::assertGreaterThanOrEqual(60, $totals['approved_minutes']);
        self::assertSame(30, $totals['rejected_minutes']);
        self::assertArrayHasKey('totals', self::map(TestApp::json($this->call('GET', '/api/v3/hours', $this->fa()))['meta']));

        // Another volunteer never sees this entry.
        self::createVolunteer(['full_name' => 'Other Volunteer', 'phone' => '0161 496 0701', 'user_id' => self::$users['target']]);
        self::assignRole(self::$users['target'], 'volunteer', self::$users['technical_manager']);
        self::assertSame(404, $this->call('GET', "/api/v3/me/hours/{$id}", $this->login('target'))->getStatusCode());
    }

    public function testSelfDecisionAndNotesFollowG1AndR17(): void
    {
        $id = $this->submit('2026-11-15', 50);
        $entry = self::data($this->call('GET', "/api/v3/hours/{$id}", $this->fa()));

        // G1 by linked volunteer record: link the entry's volunteer to the Full Admin account temporarily.
        self::db()->insert('UPDATE volunteers SET user_id = NULL WHERE id = ?', [self::$me]);
        self::db()->insert('UPDATE volunteers SET user_id = ? WHERE id = ?', [self::$users['full_admin'], self::$me]);
        try {
            $refused = $this->call('POST', "/api/v3/hours/{$id}/approve", $this->login('full_admin'), ['version' => $entry['version']]);
            self::assertSame('self_decision_forbidden', self::errorCode($refused));
            self::assertSame(1, self::auditCount('hours.approved', 'denied'));
        } finally {
            self::db()->insert('UPDATE volunteers SET user_id = ? WHERE id = ?', [self::$users['volunteer'], self::$me]);
        }

        self::assertSame('field_not_permitted', self::errorCode($this->call('POST', "/api/v3/hours/{$id}/approve", $this->login('monitoring_admin'), ['internal_note' => 'MA note', 'version' => $entry['version']])));
        $approved = self::data($this->call('POST', "/api/v3/hours/{$id}/approve", $this->login('full_admin'), ['internal_note' => 'SENTINEL hours note', 'version' => $entry['version']]));
        self::assertSame('SENTINEL hours note', self::map(self::map($approved['decisions'])[0])['internal_note']);
        self::assertStringNotContainsString('SENTINEL', (string) $this->call('GET', "/api/v3/me/hours/{$id}", $this->me())->getBody());
        self::assertStringNotContainsString('SENTINEL', (string) $this->call('GET', "/api/v3/hours/{$id}", $this->login('monitoring_admin'))->getBody());
        self::assertStringNotContainsString('SENTINEL', (string) self::db()->scalar("SELECT GROUP_CONCAT(COALESCE(details, '')) FROM audit_logs"));
        self::assertGreaterThan(0, self::auditCount('note.viewed', 'success'));
    }

    public function testReportedMinutesNeverBecomeHours(): void
    {
        $project = $this->myProject();
        $task = $this->task($project, [], self::$me);
        $before = (int) self::db()->scalar('SELECT COUNT(*) FROM hours_entries');
        $report = $this->call('POST', '/api/v3/me/task-reports', $this->me(), ['task_id' => $task['id'], 'title' => 'Work', 'work_summary' => 'Done', 'reported_minutes' => 300]);
        self::assertSame(201, $report->getStatusCode());
        $draft = self::data($report);
        $this->call('POST', '/api/v3/me/task-reports/' . self::int($draft['id']) . '/submit', $this->me(), ['version' => $draft['version']]);

        self::assertSame($before, (int) self::db()->scalar('SELECT COUNT(*) FROM hours_entries'), 'W3-12');
    }

    public function testAnUnchangedOldDateCanStillBeResubmitted(): void
    {
        $id = $this->submit('2026-09-01', 40);
        $entry = self::data($this->call('GET', "/api/v3/hours/{$id}", $this->fa()));
        $entry = self::data($this->call('POST', "/api/v3/hours/{$id}/request-correction", $this->fa(), ['reason' => 'Add the location', 'version' => $entry['version']]));

        self::$clock->advance('+30 days'); // 2026-09-01 is now more than 90 days ago.
        try {
            $me = $this->login('volunteer');
            $moved = $this->call('PATCH', "/api/v3/me/hours/{$id}", $me, ['activity_date' => '2026-08-31', 'version' => $entry['version']]);
            self::assertSame(422, $moved->getStatusCode(), 'the backdating limit applies when the date changes');
            $edited = $this->call('PATCH', "/api/v3/me/hours/{$id}", $me, ['location' => 'Longsight Library', 'version' => $entry['version']]);
            self::assertSame(200, $edited->getStatusCode(), (string) $edited->getBody());
        } finally {
            self::$clock->advance('-30 days');
        }
    }

    private function myProject(): int
    {
        $project = self::int($this->project()['id']);
        $this->assignment(self::$me, $project);

        return $project;
    }

    private function submit(string $date, int $minutes): int
    {
        $response = $this->call('POST', '/api/v3/me/hours', $this->me(), ['project_id' => $this->myProject(), 'activity_date' => $date, 'duration_minutes' => $minutes, 'description' => "Hours {$date}"]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return self::int(self::data($response)['id']);
    }

    private function projectOf(int $entryId): int
    {
        return (int) self::db()->scalar('SELECT project_id FROM hours_entries WHERE id = ?', $entryId);
    }

    private function me(): TestSession
    {
        return $this->login('volunteer');
    }
}
