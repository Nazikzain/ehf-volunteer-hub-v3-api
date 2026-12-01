<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Integration;

use Ehf\Api\Tests\Support\WorkTestCase;

/**
 * Tasks (API §7.7; Workflow WF-07) with W2-11 – W2-18 and W2-20 approved; AC-5 pending (manual).
 */
final class TaskTest extends WorkTestCase
{
    public function testCreationDependsOnTheProjectStatusAndValidates(): void
    {
        $planned = self::int($this->project('planned')['id']);
        $task = $this->task($planned, ['description' => 'Prepare leaflets', 'start_date' => '2026-12-01', 'due_date' => '2026-12-10']);
        self::assertSame('not_started', $task['status']);
        self::assertSame(0, $task['progress_percent']);
        self::assertNull($task['assignee'], 'planned projects may have tasks prepared (W2-8 confirmation)');

        $withAssignee = $this->call('POST', '/api/v3/tasks', $this->fa(), ['project_id' => $planned, 'title' => 'X', 'priority' => 'low', 'assignee_volunteer_id' => $this->volunteer()]);
        self::assertSame('invalid_transition', self::errorCode($withAssignee), 'assignment needs an active project');

        $onHold = self::int($this->project('on_hold')['id']);
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', '/api/v3/tasks', $this->fa(), ['project_id' => $onHold, 'title' => 'X', 'priority' => 'low'])));

        self::assertSame(['priority', 'title'], self::sorted(self::detailFields($this->call('POST', '/api/v3/tasks', $this->fa(), ['project_id' => $planned]))));
        self::assertSame(['due_date'], self::detailFields($this->call('POST', '/api/v3/tasks', $this->fa(), ['project_id' => $planned, 'title' => 'X', 'priority' => 'low', 'start_date' => '2026-12-10', 'due_date' => '2026-12-01'])));
        self::assertSame(['priority'], self::detailFields($this->call('POST', '/api/v3/tasks', $this->fa(), ['project_id' => $planned, 'title' => 'X', 'priority' => 'urgent'])));

        $id = self::int($task['id']);
        $move = $this->call('PATCH', "/api/v3/tasks/{$id}", $this->fa(), ['project_id' => self::int($this->project()['id']), 'version' => $task['version']]);
        self::assertSame('field_not_editable', self::errorCode($move), 'W2-14: project_id never changes');

        $edited = self::data($this->call('PATCH', "/api/v3/tasks/{$id}", $this->fa(), ['title' => 'Prepare posters', 'due_date' => null, 'version' => $task['version']]));
        self::assertSame('Prepare posters', $edited['title']);
        self::assertNull($edited['due_date']);
        $events = self::items($this->call('GET', "/api/v3/tasks/{$id}/events", $this->fa()));
        self::assertSame(['created', 'edited'], array_column($events, 'type'));
        self::assertSame('Fields: due_date, title', $events[1]['note']);
    }

    public function testStatusTransitionsFollowW212(): void
    {
        $task = $this->task(self::int($this->project()['id']));
        $id = self::int($task['id']);

        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/tasks/{$id}/status-changes", $this->fa(), ['to_status' => 'completed', 'version' => $task['version']])), 'no not_started → completed');
        $task = $this->taskStatus($task, 'in_progress');
        $task = $this->taskStatus($task, 'submitted');
        self::assertSame(['reason'], self::detailFields($this->call('POST', "/api/v3/tasks/{$id}/status-changes", $this->fa(), ['to_status' => 'in_progress', 'version' => $task['version']])), 'reason for corrections');
        $task = $this->taskStatus($task, 'in_progress', 'Please add photos');
        $task = $this->taskStatus($task, 'completed');
        self::assertNotNull($task['completed_at']);

        foreach (['in_progress', 'cancelled', 'submitted'] as $to) {
            self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/tasks/{$id}/status-changes", $this->fa(), ['to_status' => $to, 'reason' => 'x', 'version' => $task['version']])), "completed is final ({$to})");
        }
        self::assertSame('invalid_transition', self::errorCode($this->call('PATCH', "/api/v3/tasks/{$id}", $this->fa(), ['title' => 'Late', 'version' => $task['version']])), 'final tasks are read-only');

        $other = $this->task(self::int($this->project()['id']));
        self::assertSame(['reason'], self::detailFields($this->call('POST', '/api/v3/tasks/' . self::int($other['id']) . '/status-changes', $this->fa(), ['to_status' => 'cancelled', 'version' => $other['version']])));
        self::assertSame('cancelled', $this->taskStatus($other, 'cancelled', 'Duplicate task')['status']);

        $history = self::items($this->call('GET', "/api/v3/tasks/{$id}/events", $this->fa()));
        self::assertSame(['not_started→in_progress', 'in_progress→submitted', 'submitted→in_progress', 'in_progress→completed'], array_map(
            static fn(array $e): string => self::string($e['from_status']) . '→' . self::string($e['to_status']),
            array_values(array_filter($history, static fn(array $e): bool => $e['type'] === 'status_changed')),
        ));
    }

    public function testAssignmentAndReassignmentFollowW215AndW216(): void
    {
        $project = self::int($this->project()['id']);
        [$first, $second, $outsider] = [$this->volunteer(), $this->volunteer(), $this->volunteer()];
        $this->assignment($first, $project);
        $this->assignment($second, $project);
        $task = $this->task($project);
        $id = self::int($task['id']);

        $notOnProject = $this->call('POST', "/api/v3/tasks/{$id}/assign", $this->fa(), ['volunteer_id' => $outsider, 'version' => $task['version']]);
        self::assertSame('not_eligible', self::errorCode($notOnProject));
        self::assertSame(['volunteer_id'], self::detailFields($notOnProject));

        $task = self::data($this->call('POST', "/api/v3/tasks/{$id}/assign", $this->fa(), ['volunteer_id' => $first, 'version' => $task['version']]));
        self::assertSame($first, self::map($task['assignee'])['volunteer_id']);
        $task = $this->taskStatus($task, 'in_progress');
        self::db()->insert('UPDATE tasks SET progress_percent = 40 WHERE id = ?', [$id]);
        $task = self::data($this->call('GET', "/api/v3/tasks/{$id}", $this->fa()));

        $same = self::data($this->call('POST', "/api/v3/tasks/{$id}/assign", $this->fa(), ['volunteer_id' => $first, 'version' => $task['version']]));
        self::assertSame($task['version'], $same['version'], 'the same volunteer again changes nothing');

        self::assertSame(['reason'], self::detailFields($this->call('POST', "/api/v3/tasks/{$id}/assign", $this->fa(), ['volunteer_id' => $second, 'version' => $task['version']])));
        $reassigned = self::data($this->call('POST', "/api/v3/tasks/{$id}/assign", $this->fa(), ['volunteer_id' => $second, 'reason' => 'Holiday cover', 'version' => $task['version']]));
        self::assertSame($second, self::map($reassigned['assignee'])['volunteer_id']);
        self::assertSame('in_progress', $reassigned['status'], 'status unchanged');
        self::assertSame(40, $reassigned['progress_percent'], 'progress unchanged');

        $rows = self::db()->rows('SELECT volunteer_id, unassigned_at IS NOT NULL AS ended, reason FROM task_assignees WHERE task_id = ? ORDER BY id', [$id]);
        self::assertSame([[(string) $first, '1', 'Holiday cover'], [(string) $second, '0', null]], array_map(static fn(array $r): array => [(string) $r['volunteer_id'], (string) $r['ended'], $r['reason']], $rows), 'one active assignee; history kept');

        $types = array_column(self::items($this->call('GET', "/api/v3/tasks/{$id}/events", $this->fa())), 'type');
        self::assertSame(['created', 'assigned', 'status_changed', 'unassigned', 'assigned'], $types);
        $audit = self::db()->rows("SELECT details FROM audit_logs WHERE action = 'task.assigned' AND resource_id = ? ORDER BY id", [$id]);
        self::assertEquals(['from_volunteer_id' => $first, 'to_volunteer_id' => $second], json_decode((string) $audit[1]['details'], true));

        $closed = $this->taskStatus($reassigned, 'cancelled', 'Stopped');
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/tasks/{$id}/assign", $this->fa(), ['volunteer_id' => $first, 'reason' => 'x', 'version' => $closed['version']])));
    }

    public function testNobodyAssignsATaskToTheVolunteerRecordLinkedToTheirOwnAccount(): void
    {
        $project = self::int($this->project()['id']);
        $own = $this->volunteer('active', self::$users['full_admin']);
        self::db()->insert("INSERT INTO volunteer_assignments (volunteer_id, project_id, role, start_date, active_key) VALUES (?, ?, 'Fixture', '2026-02-01', 1)", [$own, $project]);
        $task = $this->task($project);
        $before = self::auditCount('task.assigned', 'denied');

        $refused = $this->call('POST', '/api/v3/tasks/' . self::int($task['id']) . '/assign', $this->fa(), ['volunteer_id' => $own, 'version' => $task['version']]);
        self::assertSame('forbidden', self::errorCode($refused));
        self::assertSame($before + 1, self::auditCount('task.assigned', 'denied'));
        self::assertSame('forbidden', self::errorCode($this->call('POST', '/api/v3/tasks', $this->fa(), ['project_id' => $project, 'title' => 'Self', 'priority' => 'low', 'assignee_volunteer_id' => $own])));
    }

    public function testOverdueIsCalculatedWithTheUkDate(): void
    {
        $project = self::int($this->project()['id']);
        $late = $this->task($project, ['due_date' => '2026-11-23']);
        $dueToday = $this->task($project, ['due_date' => self::TODAY]);
        $lateSubmitted = $this->taskStatus($this->taskStatus($this->task($project, ['due_date' => '2026-11-01']), 'in_progress'), 'submitted');
        $noDate = $this->task($project);

        self::assertTrue($late['is_overdue']);
        self::assertFalse($dueToday['is_overdue']);
        self::assertFalse($lateSubmitted['is_overdue'], 'submitted is not overdue (W2-11)');
        self::assertFalse($noDate['is_overdue']);

        $overdue = array_column(self::items($this->call('GET', "/api/v3/tasks?project_id={$project}&overdue=true", $this->fa())), 'id');
        self::assertSame([$late['id']], $overdue);
        $notOverdue = array_column(self::items($this->call('GET', "/api/v3/tasks?project_id={$project}&overdue=false", $this->fa())), 'id');
        self::assertEqualsCanonicalizing([$dueToday['id'], $lateSubmitted['id'], $noDate['id']], $notOverdue);

        // 23:30 UTC on 24 November is still 24 November in London (GMT), so nothing changes.
        // (Fresh sessions: the test session would be idle-expired after moving the clock.)
        self::$clock->advance('+14 hours 30 minutes');
        self::assertFalse(self::data($this->call('GET', '/api/v3/tasks/' . self::int($dueToday['id']), $this->login('full_admin')))['is_overdue']);
        self::$clock->advance('+1 hour');
        self::assertTrue(self::data($this->call('GET', '/api/v3/tasks/' . self::int($dueToday['id']), $this->login('full_admin')))['is_overdue']);
        self::$clock->advance('-15 hours 30 minutes');
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
