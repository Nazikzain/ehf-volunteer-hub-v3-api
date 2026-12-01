<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Integration;

use Ehf\Api\Tests\Support\TestApp;
use Ehf\Api\Tests\Support\TestSession;
use Ehf\Api\Tests\Support\WorkTestCase;

/**
 * Task reports (API §7.3, §7.8; WF-08) with W4, R17, W9 and the former-assignee rules approved.
 */
final class TaskReportTest extends WorkTestCase
{
    private static int $me = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$db !== null) {
            self::$me = self::createVolunteer(['full_name' => 'Report Writer', 'phone' => '0161 496 0500', 'email' => 'writer@example.test', 'user_id' => self::$users['volunteer']]);
        }
    }

    public function testLifecycleFromDraftToAcceptedWithVersionsAndFeedback(): void
    {
        $taskId = $this->myTask();
        $draft = $this->create($taskId, ['title' => 'Leaflet round', 'reported_minutes' => 90]);
        $id = self::int($draft['id']);
        self::assertSame('draft', $draft['status']);
        self::assertTrue($draft['editable']);

        // Drafts are never visible to staff (SEC-2).
        self::assertSame([], array_column(self::items($this->call('GET', '/api/v3/task-reports', $this->fa())), 'id'));
        self::assertSame(404, $this->call('GET', "/api/v3/task-reports/{$id}", $this->fa())->getStatusCode());

        $missing = $this->call('POST', "/api/v3/me/task-reports/{$id}/submit", $this->me(), ['version' => $draft['version']]);
        self::assertSame(['work_summary'], array_column(TestApp::error($missing)['details'], 'field'), 'W4-4');

        $draft = self::data($this->call('PATCH', "/api/v3/me/task-reports/{$id}", $this->me(), ['work_summary' => 'Covered Longsight', 'progress_percent' => 70, 'version' => $draft['version']]));
        $submitted = self::data($this->call('POST', "/api/v3/me/task-reports/{$id}/submit", $this->me(), ['version' => $draft['version']]));
        self::assertSame('submitted', $submitted['status']);
        self::assertCount(1, self::map($submitted['versions']));
        self::assertFalse($submitted['editable']);
        self::assertSame('invalid_transition', self::errorCode($this->call('PATCH', "/api/v3/me/task-reports/{$id}", $this->me(), ['title' => 'Late', 'version' => $submitted['version']])));

        $task = self::data($this->call('GET', "/api/v3/tasks/{$taskId}", $this->fa()));
        self::assertSame('not_started', $task['status'], 'W4-6/AC-5: reports never change the task');
        self::assertSame(0, $task['progress_percent']);
        self::assertSame(0, (int) self::db()->scalar('SELECT COUNT(*) FROM hours_entries'), 'W4-5: reported minutes are never hours');

        $staff = self::data($this->call('GET', "/api/v3/task-reports/{$id}", $this->fa()));
        $staff = self::data($this->call('POST', "/api/v3/task-reports/{$id}/start-review", $this->fa(), ['version' => $staff['version']]));
        self::assertSame('under_review', $staff['status']);
        self::assertSame(['feedback'], array_column(TestApp::error($this->call('POST', "/api/v3/task-reports/{$id}/request-correction", $this->fa(), ['version' => $staff['version']]))['details'], 'field'));
        $staff = self::data($this->call('POST', "/api/v3/task-reports/{$id}/request-correction", $this->fa(), ['feedback' => 'Please add the street list.', 'version' => $staff['version']]));
        self::assertSame('changes_requested', $staff['status']);

        // The volunteer sees the feedback, not who decided (SEC-1), and edits privately.
        $mine = self::data($this->call('GET', "/api/v3/me/task-reports/{$id}", $this->me()));
        $decisions = self::map(self::map(self::map($mine['versions'])[0])['decisions']);
        self::assertSame(['decision', 'feedback', 'decided_at'], array_keys(self::map($decisions[1])));
        self::assertSame('Please add the street list.', self::map($decisions[1])['feedback']);
        $mine = self::data($this->call('PATCH', "/api/v3/me/task-reports/{$id}", $this->me(), ['results' => 'Private working note', 'version' => $mine['version']]));
        self::assertStringNotContainsString('Private working note', (string) $this->call('GET', "/api/v3/task-reports/{$id}", $this->fa())->getBody(), 'staff never see the working copy');

        $resubmitted = self::data($this->call('POST', "/api/v3/me/task-reports/{$id}/submit", $this->me(), ['version' => $mine['version']]));
        self::assertSame(2, $resubmitted['versions'] === [] ? 0 : \count(self::map($resubmitted['versions'])));

        $staff = self::data($this->call('GET', "/api/v3/task-reports/{$id}", $this->fa()));
        self::assertSame(2, $staff['current_version_no']);
        $accepted = self::data($this->call('POST', "/api/v3/task-reports/{$id}/accept", $this->fa(), ['feedback' => 'Thank you', 'version' => $staff['version']]));
        self::assertSame('accepted', $accepted['status']);
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/task-reports/{$id}/accept", $this->fa(), ['version' => $accepted['version']])), 'accepted is final');

        $context = self::map($accepted['context']);
        self::assertSame('Report Writer', self::map($context['volunteer'])['name']);
        self::assertTrue(self::map($context['assignment'])['active_on_submission_date']);

        foreach (['task_report.created', 'task_report.updated', 'task_report.submitted', 'task_report.review_started', 'task_report.correction_requested', 'task_report.accepted'] as $event) {
            self::assertGreaterThan(0, self::auditCount($event, 'success'), $event);
        }
        self::assertStringNotContainsString('Longsight', (string) self::db()->scalar("SELECT GROUP_CONCAT(COALESCE(details, '')) FROM audit_logs"), 'AUD-2: no report text');
    }

    public function testCreationRulesAndOneOpenReportPerTask(): void
    {
        $taskId = $this->myTask();
        $notMine = self::int($this->task(self::int($this->project()['id']))['id']);
        self::assertSame(404, $this->call('POST', '/api/v3/me/task-reports', $this->me(), ['task_id' => $notMine])->getStatusCode());

        $first = $this->create($taskId);
        $again = $this->call('POST', '/api/v3/me/task-reports', $this->me(), ['task_id' => $taskId]);
        self::assertSame('duplicate', self::errorCode($again), 'W9');

        foreach ([['reported_minutes' => 0], ['reported_minutes' => 100_001], ['progress_percent' => 101], ['title' => str_repeat('x', 201)]] as $bad) {
            self::assertSame(422, $this->call('PATCH', '/api/v3/me/task-reports/' . self::int($first['id']), $this->me(), $bad + ['version' => $first['version']])->getStatusCode());
        }

        // After acceptance another report may follow while the task is still open (W9-1).
        $this->acceptAsFullAdmin($this->submitted($first));
        self::assertSame(201, $this->call('POST', '/api/v3/me/task-reports', $this->me(), ['task_id' => $taskId])->getStatusCode());

        $closedTask = $this->myTask();
        $task = self::data($this->call('GET', "/api/v3/tasks/{$closedTask}", $this->fa()));
        $this->taskStatus($this->taskStatus($task, 'in_progress'), 'completed');
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', '/api/v3/me/task-reports', $this->me(), ['task_id' => $closedTask])));
    }

    public function testSelfDecisionIsRefusedAndAudited(): void
    {
        // A Monitoring Admin whose own account is linked to the author's volunteer record (G1).
        $volunteer = self::createVolunteer(['full_name' => 'Staff Volunteer', 'phone' => '0161 496 0501', 'user_id' => self::$users['monitoring_admin']]);
        $taskId = self::int($this->task(self::int($this->project()['id']))['id']);
        $report = self::db()->insert("INSERT INTO task_reports (task_id, volunteer_id, status, current_version_no, title) VALUES (?, ?, 'submitted', 1, 'Own work')", [$taskId, $volunteer]);
        self::db()->insert('INSERT INTO task_report_versions (task_report_id, version_no, title, submitted_by_user_id) VALUES (?, 1, ?, ?)', [$report, 'Own work', self::$users['monitoring_admin']]);
        $before = self::auditCount('task_report.accepted', 'denied');

        $refused = $this->call('POST', "/api/v3/task-reports/{$report}/accept", $this->login('monitoring_admin'), ['version' => 1]);

        self::assertSame(403, $refused->getStatusCode());
        self::assertSame('self_decision_forbidden', self::errorCode($refused));
        self::assertSame($before + 1, self::auditCount('task_report.accepted', 'denied'));
        self::assertSame(200, $this->call('POST', "/api/v3/task-reports/{$report}/accept", $this->fa(), ['version' => 1])->getStatusCode(), 'another decider may decide');
    }

    public function testDecisionNotesFollowR17(): void
    {
        $report = $this->submitted($this->create($this->myTask(), ['title' => 'Notes test', 'work_summary' => 'Done']));
        $id = self::int($report['id']);
        $ma = $this->login('monitoring_admin');

        // Monitoring Admin without an explicit grant: no notes in, no notes out.
        $refused = $this->call('POST', "/api/v3/task-reports/{$id}/request-correction", $ma, ['feedback' => 'More detail', 'internal_note' => 'MA note', 'version' => $report['version']]);
        self::assertSame('field_not_permitted', self::errorCode($refused));
        self::assertSame(1, self::auditCount('task_report.correction_requested', 'denied'));

        // Full Admin by role (R17-1).
        $decided = self::data($this->call('POST', "/api/v3/task-reports/{$id}/request-correction", $this->fa(), ['feedback' => 'More detail', 'internal_note' => 'SENTINEL staff-only reason', 'version' => $report['version']]));
        $decision = self::map(self::map(self::map(self::map($decided['versions'])[0])['decisions'])[0]);
        self::assertSame('SENTINEL staff-only reason', $decision['internal_note']);
        self::assertGreaterThan(0, self::auditCount('note.viewed', 'success'));
        self::assertStringNotContainsString('SENTINEL', (string) self::db()->scalar("SELECT GROUP_CONCAT(COALESCE(details, '')) FROM audit_logs"));

        $maView = (string) $this->call('GET', "/api/v3/task-reports/{$id}", $ma)->getBody();
        self::assertStringNotContainsString('SENTINEL', $maView);
        self::assertStringNotContainsString('internal_note', $maView);
        self::assertStringNotContainsString('SENTINEL', (string) $this->call('GET', "/api/v3/me/task-reports/{$id}", $this->me())->getBody(), 'never to the volunteer');

        // Explicit, audited grant (R17-2).
        $granted = $this->call('POST', '/api/v3/users/' . self::$users['monitoring_admin'] . '/grants', $this->login('technical_manager'), ['permission' => 'confidential.decision_notes.view', 'reason' => 'Decision quality reviews']);
        self::assertSame(201, $granted->getStatusCode(), (string) $granted->getBody());
        self::assertStringContainsString('SENTINEL', (string) $this->call('GET', "/api/v3/task-reports/{$id}", $this->login('monitoring_admin'))->getBody());
    }

    public function testFormerAssigneeDraftIsFrozenButReturnedReportsCanBeCorrected(): void
    {
        $project = self::int($this->project()['id']);
        $this->assignment(self::$me, $project);
        $colleague = self::createVolunteer(['full_name' => 'Colleague', 'phone' => '0161 496 0502', 'user_id' => self::$users['target']]);
        self::assignRole(self::$users['target'], 'volunteer', self::$users['technical_manager']);
        $this->assignment($colleague, $project);

        $taskA = $this->task($project, [], self::$me);
        $draft = $this->create(self::int($taskA['id']), ['title' => 'Unfinished']);
        $taskB = $this->task($project, [], self::$me);
        $returned = $this->submitted($this->create(self::int($taskB['id']), ['title' => 'Returned', 'work_summary' => 'Some']));
        $this->call('POST', '/api/v3/task-reports/' . self::int($returned['id']) . '/request-correction', $this->fa(), ['feedback' => 'Fix', 'version' => $returned['version']]);

        foreach ([$taskA, $taskB] as $task) {
            $this->call('POST', '/api/v3/tasks/' . self::int($task['id']) . '/assign', $this->fa(), ['volunteer_id' => $colleague, 'reason' => 'Cover', 'version' => $task['version']]);
        }

        // FA-1: frozen draft — readable by its author, nothing else.
        $frozen = self::data($this->call('GET', '/api/v3/me/task-reports/' . self::int($draft['id']), $this->me()));
        self::assertTrue($frozen['frozen']);
        self::assertFalse($frozen['editable']);
        self::assertSame('invalid_transition', self::errorCode($this->call('PATCH', '/api/v3/me/task-reports/' . self::int($draft['id']), $this->me(), ['title' => 'x', 'version' => $frozen['version']])));
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', '/api/v3/me/task-reports/' . self::int($draft['id']) . '/submit', $this->me(), ['version' => $frozen['version']])));
        self::assertSame(404, $this->call('GET', '/api/v3/task-reports/' . self::int($draft['id']), $this->fa())->getStatusCode());

        // The new assignee has their own report (W9 is per volunteer).
        self::assertSame(201, $this->call('POST', '/api/v3/me/task-reports', $this->login('target'), ['task_id' => $taskA['id']])->getStatusCode());

        // FA-2: the returned report can still be corrected and resubmitted by its author.
        $mine = self::data($this->call('GET', '/api/v3/me/task-reports/' . self::int($returned['id']), $this->me()));
        self::assertFalse($mine['frozen']);
        $mine = self::data($this->call('PATCH', '/api/v3/me/task-reports/' . self::int($returned['id']), $this->me(), ['work_summary' => 'Fixed', 'version' => $mine['version']]));
        self::assertSame('submitted', self::data($this->call('POST', '/api/v3/me/task-reports/' . self::int($returned['id']) . '/submit', $this->me(), ['version' => $mine['version']]))['status']);

        // FA-3: reports stay with their author.
        self::assertSame(self::$me, (int) self::db()->scalar('SELECT volunteer_id FROM task_reports WHERE id = ?', $returned['id']));
        $theirs = self::items($this->call('GET', '/api/v3/me/task-reports', $this->login('target')));
        self::assertCount(1, $theirs, 'the colleague sees only their own report');
        self::assertSame($taskA['id'], self::map($theirs[0]['task'])['id']);
    }

    private function myTask(): int
    {
        $project = self::int($this->project()['id']);
        $this->assignment(self::$me, $project);

        return self::int($this->task($project, [], self::$me)['id']);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function create(int $taskId, array $fields = []): array
    {
        $response = $this->call('POST', '/api/v3/me/task-reports', $this->me(), ['task_id' => $taskId] + $fields);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return self::data($response);
    }

    /**
     * Fills required content if needed and submits; returns the staff view.
     *
     * @param array<string, mixed> $report
     *
     * @return array<string, mixed>
     */
    private function submitted(array $report): array
    {
        $id = self::int($report['id']);
        if ($report['work_summary'] === null || $report['title'] === null) {
            $report = self::data($this->call('PATCH', "/api/v3/me/task-reports/{$id}", $this->me(), ['title' => $report['title'] ?? 'Report', 'work_summary' => $report['work_summary'] ?? 'Summary', 'version' => $report['version']]));
        }
        $response = $this->call('POST', "/api/v3/me/task-reports/{$id}/submit", $this->me(), ['version' => $report['version']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return self::data($this->call('GET', "/api/v3/task-reports/{$id}", $this->fa()));
    }

    /**
     * @param array<string, mixed> $staffView
     */
    private function acceptAsFullAdmin(array $staffView): void
    {
        $response = $this->call('POST', '/api/v3/task-reports/' . self::int($staffView['id']) . '/accept', $this->fa(), ['version' => $staffView['version']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    private function me(): TestSession
    {
        return $this->login('volunteer');
    }
}
