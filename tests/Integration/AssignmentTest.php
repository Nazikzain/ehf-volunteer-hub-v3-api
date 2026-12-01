<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Integration;

use Ehf\Api\Tests\Support\WorkTestCase;

/**
 * Volunteer assignments (API §7.6; Workflow WF-06) with W1, W2-7 – W2-10, W2-18 and W2-19 approved.
 */
final class AssignmentTest extends WorkTestCase
{
    public function testOnlyActiveProjectsAndEligibleVolunteersAndNoDuplicates(): void
    {
        $volunteer = $this->volunteer();
        $planned = self::int($this->project('planned')['id']);
        $onHold = self::int($this->project('on_hold')['id']);
        $active = self::int($this->project()['id']);

        foreach ([$planned, $onHold] as $projectId) {
            $refused = $this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => $volunteer, 'project_id' => $projectId, 'role' => 'Helper', 'start_date' => '2026-02-01']);
            self::assertSame('invalid_transition', self::errorCode($refused), 'W2-8: active projects only');
            self::assertSame(['project_id'], self::detailFields($refused));
        }

        foreach (['draft', 'inactive', 'ended', 'withdrawn'] as $status) {
            $refused = $this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => $this->volunteer($status), 'project_id' => $active, 'role' => 'Helper', 'start_date' => '2026-02-01']);
            self::assertSame('not_eligible', self::errorCode($refused), "W1: {$status}");
        }
        $accepted = $this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => $this->volunteer('accepted'), 'project_id' => $active, 'role' => 'Helper', 'start_date' => '2026-02-01']);
        self::assertSame(201, $accepted->getStatusCode());

        $assignment = $this->assignment($volunteer, $active);
        self::assertSame(['id', 'reference', 'name', 'status'], array_keys(self::map($assignment['volunteer'])), 'volunteer basic fields only');
        self::assertSame('active', $assignment['status']);
        self::assertSame('duplicate', self::errorCode($this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => $volunteer, 'project_id' => $active, 'role' => 'Again', 'start_date' => '2026-03-01'])));

        self::assertSame(['volunteer_id'], self::detailFields($this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => 999999, 'project_id' => $active, 'role' => 'Helper', 'start_date' => '2026-02-01'])));
        self::assertSame(['project_id'], self::detailFields($this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => $volunteer, 'project_id' => 999999, 'role' => 'Helper', 'start_date' => '2026-02-01'])));
    }

    public function testDatesStayInsideTheProject(): void
    {
        $project = self::int($this->project('active', '2026-03-01', '2026-12-31')['id']);
        $volunteer = $this->volunteer();
        $body = ['volunteer_id' => $volunteer, 'project_id' => $project, 'role' => 'Helper'];

        self::assertSame(['start_date'], self::detailFields($this->call('POST', '/api/v3/assignments', $this->fa(), $body + ['start_date' => '2026-02-28'])));
        self::assertSame(['end_date'], self::detailFields($this->call('POST', '/api/v3/assignments', $this->fa(), $body + ['start_date' => '2026-03-01', 'end_date' => '2027-01-01'])));
        self::assertSame(['end_date'], self::detailFields($this->call('POST', '/api/v3/assignments', $this->fa(), $body + ['start_date' => '2026-05-01', 'end_date' => '2026-04-01'])));
        self::assertSame(['role'], self::detailFields($this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => $volunteer, 'project_id' => $project, 'start_date' => '2026-03-01'])));

        $assignment = self::data($this->call('POST', '/api/v3/assignments', $this->fa(), $body + ['start_date' => '2026-03-01']));
        $id = self::int($assignment['id']);
        $edited = self::data($this->call('PATCH', "/api/v3/assignments/{$id}", $this->fa(), ['role' => 'Lead helper', 'end_date' => '2026-12-31', 'version' => $assignment['version']]));
        self::assertSame('Lead helper', $edited['role']);
        self::assertSame(['end_date'], self::detailFields($this->call('PATCH', "/api/v3/assignments/{$id}", $this->fa(), ['end_date' => '2027-06-01', 'version' => $edited['version']])));
        self::assertSame('stale_version', self::errorCode($this->call('PATCH', "/api/v3/assignments/{$id}", $this->fa(), ['role' => 'Old', 'version' => $assignment['version']])));
    }

    public function testEndingIsExplicitFinalAndBlockedWhileTasksAreHeld(): void
    {
        $project = self::int($this->project()['id']);
        $volunteer = $this->volunteer();
        $other = $this->volunteer();
        $assignment = $this->assignment($volunteer, $project);
        $this->assignment($other, $project);
        $task = $this->task($project, [], $volunteer);
        $id = self::int($assignment['id']);

        self::assertSame(['end_date'], self::detailFields($this->call('POST', "/api/v3/assignments/{$id}/end", $this->fa(), ['end_date' => '2026-11-25', 'version' => $assignment['version']])), 'not in the future (UK date)');
        self::assertSame(['end_date'], self::detailFields($this->call('POST', "/api/v3/assignments/{$id}/end", $this->fa(), ['end_date' => '2026-01-15', 'version' => $assignment['version']])), 'not before the start');

        $held = $this->call('POST', "/api/v3/assignments/{$id}/end", $this->fa(), ['end_date' => self::TODAY, 'version' => $assignment['version']]);
        self::assertSame('invalid_transition', self::errorCode($held), 'W2-10');
        self::assertSame(['open_tasks'], self::detailFields($held));
        self::assertSame($volunteer, (int) self::db()->scalar('SELECT volunteer_id FROM task_assignees WHERE task_id = ? AND active_key = 1', $task['id']), 'no automatic unassignment');

        $this->call('POST', '/api/v3/tasks/' . self::int($task['id']) . '/assign', $this->fa(), ['volunteer_id' => $other, 'reason' => 'Handover', 'version' => $task['version']]);
        $ended = self::data($this->call('POST', "/api/v3/assignments/{$id}/end", $this->fa(), ['end_date' => self::TODAY, 'reason' => 'Moved away', 'version' => $assignment['version']]));
        self::assertSame('ended', $ended['status']);
        self::assertSame(self::TODAY, $ended['end_date']);
        self::assertSame('Moved away', $ended['end_reason']);

        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/assignments/{$id}/end", $this->fa(), ['end_date' => self::TODAY, 'version' => $ended['version']])), 'ended is final');
        self::assertSame('invalid_transition', self::errorCode($this->call('PATCH', "/api/v3/assignments/{$id}", $this->fa(), ['role' => 'x', 'version' => $ended['version']])));

        // W2-7: returning means a new assignment; the old row is history.
        $again = $this->assignment($volunteer, $project, '2026-11-24');
        self::assertNotSame($id, $again['id']);
        self::assertCount(2, self::items($this->call('GET', "/api/v3/assignments?volunteer_id={$volunteer}&project_id={$project}", $this->fa())));
        self::assertCount(1, self::items($this->call('GET', "/api/v3/assignments?volunteer_id={$volunteer}&status=ended", $this->fa())));
    }

    public function testNobodyAssignsTheVolunteerRecordLinkedToTheirOwnAccount(): void
    {
        $project = self::int($this->project()['id']);
        $own = $this->volunteer('active', self::$users['full_admin']);
        $before = self::auditCount('assignment.created', 'denied');

        $refused = $this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => $own, 'project_id' => $project, 'role' => 'Helper', 'start_date' => '2026-02-01']);

        self::assertSame(403, $refused->getStatusCode());
        self::assertSame('forbidden', self::errorCode($refused));
        self::assertSame($before + 1, self::auditCount('assignment.created', 'denied'));
        self::assertSame(0, (int) self::db()->scalar('SELECT COUNT(*) FROM volunteer_assignments WHERE volunteer_id = ?', $own));
    }

    public function testVolunteerStatusChangesLeaveAssignmentsAloneButBlockNewWork(): void
    {
        $project = self::int($this->project()['id']);
        $volunteer = $this->volunteer();
        $assignment = $this->assignment($volunteer, $project);
        $version = (int) self::db()->scalar('SELECT version FROM volunteers WHERE id = ?', $volunteer);

        $ended = $this->call('POST', "/api/v3/volunteers/{$volunteer}/status-changes", $this->fa(), ['to_status' => 'ended', 'reason' => 'Left', 'version' => $version]);
        self::assertSame(200, $ended->getStatusCode(), (string) $ended->getBody());

        $list = self::items($this->call('GET', "/api/v3/assignments?project_id={$project}", $this->fa()));
        self::assertSame('active', $list[0]['status'], 'W2-19: no automatic change');
        self::assertSame('ended', self::map($list[0]['volunteer'])['status'], 'visible to Full Admin');
        self::assertSame('not_eligible', self::errorCode($this->call('POST', '/api/v3/tasks', $this->fa(), ['project_id' => $project, 'title' => 'New', 'priority' => 'low', 'assignee_volunteer_id' => $volunteer])));
        self::assertSame(200, $this->call('POST', '/api/v3/assignments/' . self::int($assignment['id']) . '/end', $this->fa(), ['end_date' => self::TODAY, 'version' => $assignment['version']])->getStatusCode());
    }
}
