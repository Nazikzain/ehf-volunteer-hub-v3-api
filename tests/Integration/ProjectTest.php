<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Integration;

use Ehf\Api\Tests\Support\WorkTestCase;

/**
 * Projects, activities and staff (API §7.5; Workflow WF-05) with W2-1 – W2-6 approved.
 */
final class ProjectTest extends WorkTestCase
{
    public function testCreateValidatesAndNamesAreUniqueIgnoringCase(): void
    {
        $created = $this->call('POST', '/api/v3/projects', $this->fa(), ['name' => '  Health Walks  ', 'description' => 'Weekly walks', 'start_date' => '2026-03-01', 'end_date' => '2026-12-31']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $project = self::data($created);
        self::assertSame('Health Walks', $project['name'], 'trimmed');
        self::assertSame('planned', $project['status']);
        self::assertSame(0, $project['active_assignments']);
        self::assertSame(0, $project['open_tasks']);

        self::assertSame('duplicate', self::errorCode($this->call('POST', '/api/v3/projects', $this->fa(), ['name' => 'HEALTH WALKS', 'start_date' => '2026-03-01'])));
        self::assertSame(['end_date'], self::detailFields($this->call('POST', '/api/v3/projects', $this->fa(), ['name' => 'Backwards', 'start_date' => '2026-03-01', 'end_date' => '2026-02-01'])));
        self::assertSame(['name', 'start_date'], self::detailFields($this->call('POST', '/api/v3/projects', $this->fa(), ['description' => 'x'])));
        self::assertSame(['start_date'], self::detailFields($this->call('POST', '/api/v3/projects', $this->fa(), ['name' => 'Bad Date', 'start_date' => '2026-02-30'])));

        $renamed = $this->call('PATCH', '/api/v3/projects/' . self::int($project['id']), $this->fa(), ['name' => 'Health Walks 2026', 'end_date' => null, 'version' => $project['version']]);
        self::assertSame(200, $renamed->getStatusCode(), (string) $renamed->getBody());
        self::assertNull(self::data($renamed)['end_date']);
        $details = (string) self::db()->scalar("SELECT details FROM audit_logs WHERE action = 'project.updated' AND resource_id = ? ORDER BY id DESC LIMIT 1", $project['id']);
        self::assertStringContainsString('end_date', $details);
        self::assertStringNotContainsString('2026', $details, 'field names only');
    }

    public function testStatusTransitionsFollowW22(): void
    {
        $project = $this->project('planned');
        $id = self::int($project['id']);

        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/projects/{$id}/status-changes", $this->fa(), ['to_status' => 'completed', 'reason' => 'Done', 'version' => $project['version']])), 'no planned → completed');
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/projects/{$id}/status-changes", $this->fa(), ['to_status' => 'on_hold', 'reason' => 'x', 'version' => $project['version']])));

        $active = $this->projectStatus($project, 'active');
        $noReason = $this->call('POST', "/api/v3/projects/{$id}/status-changes", $this->fa(), ['to_status' => 'on_hold', 'version' => $active['version']]);
        self::assertSame(['reason'], self::detailFields($noReason));
        self::assertSame('stale_version', self::errorCode($this->call('POST', "/api/v3/projects/{$id}/status-changes", $this->fa(), ['to_status' => 'on_hold', 'reason' => 'Pause', 'version' => $project['version']])));

        $held = $this->projectStatus($active, 'on_hold', 'Funding pause');
        $resumed = $this->projectStatus($held, 'active');
        $completed = $this->projectStatus($resumed, 'completed', 'Finished');
        self::assertSame('completed', $completed['status']);

        foreach (['active', 'on_hold', 'cancelled'] as $to) {
            self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/projects/{$id}/status-changes", $this->fa(), ['to_status' => $to, 'reason' => 'x', 'version' => $completed['version']])), "completed is final ({$to})");
        }
        self::assertSame('invalid_transition', self::errorCode($this->call('PATCH', "/api/v3/projects/{$id}", $this->fa(), ['description' => 'Late edit', 'version' => $completed['version']])), 'W2-4: read-only');

        $details = self::db()->rows("SELECT details FROM audit_logs WHERE action = 'project.status_changed' AND resource_id = ? ORDER BY id", [$id]);
        self::assertCount(4, $details);
        self::assertEquals(['from' => 'active', 'to' => 'on_hold', 'reason' => 'Funding pause'], json_decode((string) $details[1]['details'], true));

        $cancelled = $this->projectStatus($this->project('planned'), 'cancelled', 'Not going ahead');
        self::assertSame('cancelled', $cancelled['status']);
    }

    public function testClosingIsBlockedWhileWorkIsOpenAndNothingChangesAutomatically(): void
    {
        $project = $this->project();
        $id = self::int($project['id']);
        $volunteer = $this->volunteer();
        $assignment = $this->assignment($volunteer, $id);
        $task = $this->task($id, [], $volunteer);
        $project = self::data($this->call('GET', "/api/v3/projects/{$id}", $this->fa()));
        self::assertSame(1, $project['active_assignments']);
        self::assertSame(1, $project['open_tasks']);

        foreach (['completed', 'cancelled'] as $to) {
            $refused = $this->call('POST', "/api/v3/projects/{$id}/status-changes", $this->fa(), ['to_status' => $to, 'reason' => 'Close', 'version' => $project['version']]);
            self::assertSame(409, $refused->getStatusCode());
            self::assertSame('invalid_transition', self::errorCode($refused));
            self::assertSame(['active_assignments', 'open_tasks'], self::detailFields($refused));
        }
        self::assertSame('active', self::db()->scalar('SELECT status FROM volunteer_assignments WHERE id = ?', $assignment['id']), 'W2-3: no cascade');
        self::assertSame('not_started', self::db()->scalar('SELECT status FROM tasks WHERE id = ?', $task['id']));

        // Full Admin closes the work explicitly, then the project.
        $this->taskStatus($task, 'cancelled', 'No longer needed');
        $ended = $this->call('POST', '/api/v3/assignments/' . self::int($assignment['id']) . '/end', $this->fa(), ['end_date' => self::TODAY, 'version' => $assignment['version']]);
        self::assertSame(200, $ended->getStatusCode(), (string) $ended->getBody());
        $project = self::data($this->call('GET', "/api/v3/projects/{$id}", $this->fa()));
        self::assertSame('completed', $this->projectStatus($project, 'completed', 'Finished')['status']);
    }

    public function testActivitiesAreUniquePerProjectAndNeverDeleted(): void
    {
        $id = self::int($this->project()['id']);

        $walk = self::data($this->call('POST', "/api/v3/projects/{$id}/activities", $this->fa(), ['name' => 'Walk']));
        self::assertTrue($walk['active']);
        self::assertSame('duplicate', self::errorCode($this->call('POST', "/api/v3/projects/{$id}/activities", $this->fa(), ['name' => 'WALK'])));
        self::assertSame(201, $this->call('POST', '/api/v3/projects/' . self::int($this->project()['id']) . '/activities', $this->fa(), ['name' => 'Walk'])->getStatusCode(), 'unique per project only');

        $renamed = self::data($this->call('PATCH', "/api/v3/projects/{$id}/activities/" . self::int($walk['id']), $this->fa(), ['name' => 'Long walk', 'version' => $walk['version']]));
        self::assertSame('Long walk', $renamed['name']);
        $off = self::data($this->call('POST', "/api/v3/projects/{$id}/activities/" . self::int($walk['id']) . '/deactivate', $this->fa(), ['reason' => 'Season over', 'version' => $renamed['version']]));
        self::assertFalse($off['active']);
        self::assertSame('invalid_transition', self::errorCode($this->call('PATCH', "/api/v3/projects/{$id}/activities/" . self::int($walk['id']), $this->fa(), ['name' => 'Again', 'version' => $off['version']])));
        self::assertSame([false], array_column(self::items($this->call('GET', "/api/v3/projects/{$id}/activities", $this->fa())), 'active'));
        self::assertSame(404, $this->call('PATCH', '/api/v3/projects/999999/activities/' . self::int($walk['id']), $this->fa(), ['name' => 'X', 'version' => 1])->getStatusCode());
    }

    public function testStaffAreActiveFullOrMonitoringAdminsAndRowsAreKept(): void
    {
        $id = self::int($this->project()['id']);

        $added = $this->call('POST', "/api/v3/projects/{$id}/staff", $this->fa(), ['user_id' => self::$users['monitoring_admin'], 'project_role' => 'Coordinator']);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $row = self::data($added);
        self::assertSame(['id', 'project_id', 'user_id', 'display_name', 'project_role', 'added_by', 'added_at', 'removed_at', 'removed_by', 'remove_reason'], array_keys($row), 'no account data beyond the display name');

        self::assertSame('duplicate', self::errorCode($this->call('POST', "/api/v3/projects/{$id}/staff", $this->fa(), ['user_id' => self::$users['monitoring_admin']])));
        foreach (['volunteer', 'technical_manager', 'owner', 'target'] as $persona) {
            $refused = $this->call('POST', "/api/v3/projects/{$id}/staff", $this->fa(), ['user_id' => self::$users[$persona]]);
            self::assertSame(['user_id'], self::detailFields($refused), $persona);
        }

        self::assertSame(204, $this->call('DELETE', "/api/v3/projects/{$id}/staff/" . self::int($row['id']), $this->fa(), ['reason' => 'Moved team'])->getStatusCode());
        self::assertSame('invalid_transition', self::errorCode($this->call('DELETE', "/api/v3/projects/{$id}/staff/" . self::int($row['id']), $this->fa(), [])));
        self::assertSame(201, $this->call('POST', "/api/v3/projects/{$id}/staff", $this->fa(), ['user_id' => self::$users['monitoring_admin']])->getStatusCode(), 'can rejoin after removal');

        $staff = self::items($this->call('GET', "/api/v3/projects/{$id}/staff", $this->fa()));
        self::assertCount(2, $staff);
        self::assertSame('Moved team', $staff[1]['remove_reason']);
    }
}
