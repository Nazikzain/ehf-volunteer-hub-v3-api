<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Support;

/**
 * Phase 6 fixtures built through the API as Full Admin, so every rule is exercised. The test clock
 * is 2026-11-24 09:00 UTC (UK date 2026-11-24).
 */
abstract class WorkTestCase extends IntegrationTestCase
{
    protected const string TODAY = '2026-11-24';

    private static ?TestSession $fullAdmin = null;

    private static int $sequence = 0;

    public static function tearDownAfterClass(): void
    {
        self::$fullAdmin = null;
        parent::tearDownAfterClass();
    }

    protected function fa(): TestSession
    {
        return self::$fullAdmin ??= $this->login('full_admin');
    }

    /**
     * @return array<string, mixed>
     */
    protected function project(string $status = 'active', string $start = '2026-01-01', ?string $end = null): array
    {
        $response = $this->call('POST', '/api/v3/projects', $this->fa(), ['name' => 'Project ' . ++self::$sequence, 'start_date' => $start, 'end_date' => $end]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $project = self::data($response);
        foreach (['active' => ['active'], 'on_hold' => ['active', 'on_hold'], 'planned' => []][$status] ?? [] as $to) {
            $project = $this->projectStatus($project, $to, 'Fixture');
        }

        return $project;
    }

    /**
     * @param array<string, mixed> $project
     *
     * @return array<string, mixed>
     */
    protected function projectStatus(array $project, string $to, ?string $reason = null): array
    {
        $response = $this->call('POST', '/api/v3/projects/' . self::int($project['id']) . '/status-changes', $this->fa(), ['to_status' => $to, 'reason' => $reason, 'version' => $project['version']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return self::data($response);
    }

    protected function volunteer(string $status = 'active', ?int $userId = null): int
    {
        return self::createVolunteer(['full_name' => 'Worker ' . ++self::$sequence, 'phone' => '0161 496 0300', 'status' => $status, 'user_id' => $userId]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function assignment(int $volunteerId, int $projectId, string $start = '2026-02-01'): array
    {
        $response = $this->call('POST', '/api/v3/assignments', $this->fa(), ['volunteer_id' => $volunteerId, 'project_id' => $projectId, 'role' => 'Helper', 'start_date' => $start]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return self::data($response);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    protected function task(int $projectId, array $fields = [], ?int $assignee = null): array
    {
        $body = ['project_id' => $projectId, 'title' => 'Task ' . ++self::$sequence, 'priority' => 'medium'] + $fields;
        if ($assignee !== null) {
            $body['assignee_volunteer_id'] = $assignee;
        }
        $response = $this->call('POST', '/api/v3/tasks', $this->fa(), $body);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return self::data($response);
    }

    /**
     * @param array<string, mixed> $task
     *
     * @return array<string, mixed>
     */
    protected function taskStatus(array $task, string $to, ?string $reason = null): array
    {
        $response = $this->call('POST', '/api/v3/tasks/' . self::int($task['id']) . '/status-changes', $this->fa(), ['to_status' => $to, 'reason' => $reason, 'version' => $task['version']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return self::data($response);
    }

    /**
     * Field names of the error details.
     *
     * @return list<mixed>
     */
    protected static function detailFields(\Psr\Http\Message\ResponseInterface $response): array
    {
        return array_column(TestApp::error($response)['details'], 'field');
    }
}
