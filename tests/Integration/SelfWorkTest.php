<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Integration;

use Ehf\Api\Tests\Support\TestSession;
use Ehf\Api\Tests\Support\WorkTestCase;

/**
 * The volunteer's own projects, assignments and tasks (API §7.3) with W2-13, W2-16 and W2-20
 * approved: view only (G9), progress on own open tasks, history without staff identities or notes.
 */
final class SelfWorkTest extends WorkTestCase
{
    private static int $me = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$db !== null) {
            self::$me = self::createVolunteer(['full_name' => 'Self Worker', 'phone' => '0161 496 0400', 'user_id' => self::$users['volunteer']]);
        }
    }

    public function testOwnProjectsAndAssignmentsOnly(): void
    {
        $mine = $this->project();
        $notMine = $this->project();
        $this->assignment(self::$me, self::int($mine['id']));
        $this->assignment($this->volunteer(), self::int($notMine['id']));

        $projects = self::items($this->call('GET', '/api/v3/me/projects', $this->me()));
        self::assertSame([$mine['id']], array_column($projects, 'id'));
        self::assertSame(['id', 'name', 'description', 'start_date', 'end_date', 'status'], array_keys($projects[0]), 'limited fields; no staff or counts');

        $assignments = self::items($this->call('GET', '/api/v3/me/assignments?status=active', $this->me()));
        self::assertCount(1, $assignments);
        self::assertSame(['id', 'project', 'role', 'start_date', 'end_date', 'status'], array_keys($assignments[0]));
        self::assertSame([], self::items($this->call('GET', '/api/v3/me/assignments?status=ended', $this->me())));
    }

    public function testProgressUpdatesOwnOpenTasksOnlyAndNeverTheStatus(): void
    {
        $project = self::int($this->project()['id']);
        $this->assignment(self::$me, $project);
        $task = $this->task($project, ['instructions' => 'Hand out leaflets'], self::$me);
        $id = self::int($task['id']);

        $updated = $this->call('POST', "/api/v3/me/tasks/{$id}/progress", $this->me(), ['progress_percent' => 60, 'note' => 'Half the streets done']);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getBody());
        $mine = self::data($updated);
        self::assertSame(60, $mine['progress_percent']);
        self::assertSame('not_started', $mine['status'], 'AC-5 pending: progress never changes the status');
        self::assertArrayNotHasKey('assignee', $mine);

        $lower = self::data($this->call('POST', "/api/v3/me/tasks/{$id}/progress", $this->me(), ['progress_percent' => 50]));
        self::assertSame(50, $lower['progress_percent'], 'progress may go down');
        self::assertSame(422, $this->call('POST', "/api/v3/me/tasks/{$id}/progress", $this->me(), ['progress_percent' => 101])->getStatusCode());
        self::assertSame(422, $this->call('POST', "/api/v3/me/tasks/{$id}/progress", $this->me(), [])->getStatusCode());

        $current = self::data($this->call('GET', "/api/v3/tasks/{$id}", $this->fa()));
        $this->taskStatus($this->taskStatus($current, 'in_progress'), 'completed');
        self::assertSame('invalid_transition', self::errorCode($this->call('POST', "/api/v3/me/tasks/{$id}/progress", $this->me(), ['progress_percent' => 100])), 'closed task');

        self::assertSame(2, self::auditCount('task.progress_updated', 'success'));
    }

    public function testHistoryHidesStaffIdentitiesAndNotes(): void
    {
        $project = self::int($this->project()['id']);
        $this->assignment(self::$me, $project);
        $task = $this->task($project, [], self::$me);
        $id = self::int($task['id']);
        $this->call('POST', "/api/v3/me/tasks/{$id}/progress", $this->me(), ['progress_percent' => 20, 'note' => 'Started today']);
        $this->taskStatus(self::data($this->call('GET', "/api/v3/tasks/{$id}", $this->fa())), 'in_progress');

        $response = $this->call('GET', "/api/v3/me/tasks/{$id}", $this->me());
        $events = self::map(self::data($response)['events']);
        self::assertSame(['created', 'assigned', 'progress', 'status_changed'], array_column($events, 'type'));
        self::assertSame(['staff', 'staff', 'you', 'staff'], array_column($events, 'by'));
        self::assertSame([null, null, 'Started today', null], array_column($events, 'note'), 'own notes only');
        $body = (string) $response->getBody();
        self::assertStringNotContainsString('actor_user_id', $body);
        self::assertStringNotContainsString('Assigned to V-', $body);

        // Staff see the full history.
        $staffEvents = self::items($this->call('GET', "/api/v3/tasks/{$id}/events", $this->fa()));
        self::assertSame(self::$users['full_admin'], $staffEvents[0]['actor_user_id']);
        self::assertStringStartsWith('Assigned to V-', self::string($staffEvents[1]['note']));
    }

    public function testAFormerAssigneeLosesTheTaskButOthersNeverSeeIt(): void
    {
        $project = self::int($this->project()['id']);
        $this->assignment(self::$me, $project);
        $colleague = $this->volunteer();
        $this->assignment($colleague, $project);
        $task = $this->task($project, [], self::$me);
        $id = self::int($task['id']);
        $theirs = $this->task($project, [], $colleague);

        self::assertContains($id, array_column(self::items($this->call('GET', '/api/v3/me/tasks', $this->me())), 'id'));
        self::assertSame(404, $this->call('GET', '/api/v3/me/tasks/' . self::int($theirs['id']), $this->me())->getStatusCode(), "another volunteer's task");
        self::assertSame(404, $this->call('POST', '/api/v3/me/tasks/' . self::int($theirs['id']) . '/progress', $this->me(), ['progress_percent' => 10])->getStatusCode());

        $this->call('POST', "/api/v3/tasks/{$id}/assign", $this->fa(), ['volunteer_id' => $colleague, 'reason' => 'Reallocation', 'version' => $task['version']]);

        self::assertNotContains($id, array_column(self::items($this->call('GET', '/api/v3/me/tasks', $this->me())), 'id'), 'W2-16');
        self::assertSame(404, $this->call('GET', "/api/v3/me/tasks/{$id}", $this->me())->getStatusCode());
        self::assertSame(404, $this->call('POST', "/api/v3/me/tasks/{$id}/progress", $this->me(), ['progress_percent' => 10])->getStatusCode());
    }

    public function testAVolunteerWithoutARecordSeesNothing(): void
    {
        $user = self::createUser('no.record.work@example.test', 'No Record');
        self::assignRole($user, 'volunteer', self::$users['technical_manager']);
        $session = $this->login('none', 'no.record.work@example.test');

        foreach (['/api/v3/me/projects', '/api/v3/me/assignments', '/api/v3/me/tasks'] as $path) {
            self::assertSame([], self::items($this->call('GET', $path, $session)), $path);
        }
    }

    private function me(): TestSession
    {
        return $this->login('volunteer');
    }
}
