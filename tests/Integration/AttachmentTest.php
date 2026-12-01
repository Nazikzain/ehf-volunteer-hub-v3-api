<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Integration;

use Ehf\Api\Config\FileSettings;
use Ehf\Api\Services\FileService;
use Ehf\Api\Tests\Support\Files\Samples;
use Ehf\Api\Tests\Support\TestApp;
use Ehf\Api\Tests\Support\TestSession;
use Ehf\Api\Tests\Support\WorkTestCase;

/**
 * Attachments, scanning, quarantine and downloads (API §7.8, §10) with A9 approved and A9-6 as
 * decided by the owner (scanning required; testing mode clearly identified).
 */
final class AttachmentTest extends WorkTestCase
{
    private static int $me = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$db !== null) {
            self::$me = self::createVolunteer(['full_name' => 'File Writer', 'phone' => '0161 496 0600', 'user_id' => self::$users['volunteer']]);
        }
    }

    public function testAcceptedTypesSizesCountsAndMalware(): void
    {
        $report = $this->draft();
        $url = '/api/v3/me/task-reports/' . self::int($report['id']) . '/attachments';

        $ok = $this->upload($url, $this->me(), 'Report "final".pdf', Samples::pdf());
        self::assertSame(201, $ok->getStatusCode(), (string) $ok->getBody());
        $file = self::data($ok);
        self::assertSame(['file_id', 'name', 'size', 'mime', 'scan_status'], array_keys($file));
        self::assertSame('Report _final_.pdf', $file['name']);
        self::assertSame('testing_unverified', $file['scan_status'], 'testing mode is never reported as clean');

        foreach (['x.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'x.docm' => Samples::docx(true), 'x.docx' => Samples::docx(true), 'x.zip' => Samples::zip(), 'x.png' => Samples::pdf(), 'x.pdf' => ''] as $name => $content) {
            self::assertSame(415, $this->upload($url, $this->me(), $name, $content)->getStatusCode(), $name);
        }
        self::assertSame(413, $this->upload($url, $this->me(), 'big.pdf', Samples::pdf() . str_repeat('0', FileSettings::DEFAULT_MAX_FILE_BYTES))->getStatusCode());

        $files = (int) self::db()->scalar('SELECT COUNT(*) FROM files');
        $infected = $this->upload($url, $this->me(), 'eicar.pdf', '%PDF-1.4 ' . Samples::eicar());
        self::assertSame(422, $infected->getStatusCode());
        self::assertSame(['malware_detected'], array_column(TestApp::error($infected)['details'], 'code'));
        self::assertSame($files, (int) self::db()->scalar('SELECT COUNT(*) FROM files'), 'nothing recorded');
        self::assertSame(1, self::auditCount('file.uploaded', 'denied'));

        foreach (['b.docx' => Samples::docx(), 'c.xlsx' => Samples::xlsx(), 'd.jpg' => Samples::jpeg(), 'e.png' => Samples::png()] as $name => $content) {
            self::assertSame(201, $this->upload($url, $this->me(), $name, $content)->getStatusCode(), $name);
        }
        $sixth = $this->upload($url, $this->me(), 'f.pdf', Samples::pdf());
        self::assertSame('too_many_files', self::errorCode($sixth), 'A9-2: five per version');
        self::assertSame(0, (int) self::db()->scalar('SELECT COUNT(*) FROM files WHERE original_name = ?', 'f.pdf'));
    }

    public function testSubmissionFreezesFilesCorrectionsCarryThemAndDeletionIsSafe(): void
    {
        $report = $this->draft();
        $id = self::int($report['id']);
        $kept = self::int(self::data($this->upload("/api/v3/me/task-reports/{$id}/attachments", $this->me(), 'kept.pdf', Samples::pdf()))['file_id']);
        $dropped = self::int(self::data($this->upload("/api/v3/me/task-reports/{$id}/attachments", $this->me(), 'dropped.png', Samples::png()))['file_id']);

        // A draft file nobody else uses is deleted immediately (A9-5).
        self::assertSame(204, $this->call('DELETE', "/api/v3/me/task-reports/{$id}/attachments/{$dropped}", $this->me())->getStatusCode());
        self::assertNotNull(self::db()->scalar('SELECT deleted_at FROM files WHERE id = ?', $dropped));
        self::assertSame(0, $this->storedCount((string) self::db()->scalar('SELECT storage_key FROM files WHERE id = ?', $dropped)));

        $report = self::data($this->call('GET', "/api/v3/me/task-reports/{$id}", $this->me()));
        $this->call('POST', "/api/v3/me/task-reports/{$id}/submit", $this->me(), ['version' => $report['version']]);
        $staff = self::data($this->call('GET', "/api/v3/task-reports/{$id}", $this->fa()));
        self::assertSame([$kept], array_column(self::map(self::map(self::map($staff['versions'])[0])['attachments']), 'file_id'));
        $this->call('POST', "/api/v3/task-reports/{$id}/request-correction", $this->fa(), ['feedback' => 'Update', 'version' => $staff['version']]);

        // A9-3: the version's file is carried into the new draft; removing it there keeps it in version 1.
        $mine = self::data($this->call('GET', "/api/v3/me/task-reports/{$id}", $this->me()));
        self::assertSame([$kept], array_column(self::map($mine['attachments']), 'file_id'));
        self::assertSame(204, $this->call('DELETE', "/api/v3/me/task-reports/{$id}/attachments/{$kept}", $this->me())->getStatusCode());
        self::assertNull(self::db()->scalar('SELECT deleted_at FROM files WHERE id = ?', $kept), 'never delete a submitted version\'s file');
        self::assertSame(1, $this->storedCount((string) self::db()->scalar('SELECT storage_key FROM files WHERE id = ?', $kept)));
        self::assertSame(200, $this->call('GET', "/api/v3/files/{$kept}/download", $this->fa())->getStatusCode());
        self::assertSame(404, $this->call('DELETE', "/api/v3/me/task-reports/{$id}/attachments/{$kept}", $this->me())->getStatusCode());
    }

    public function testDownloadsFollowTheOwningRecord(): void
    {
        $report = $this->draft();
        $id = self::int($report['id']);
        $fileId = self::int(self::data($this->upload("/api/v3/me/task-reports/{$id}/attachments", $this->me(), 'evidence.pdf', Samples::pdf()))['file_id']);

        $own = $this->call('GET', "/api/v3/files/{$fileId}/download", $this->me());
        self::assertSame(200, $own->getStatusCode());
        self::assertSame(Samples::pdf(), (string) $own->getBody());
        self::assertSame('application/pdf', $own->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('attachment; filename="evidence.pdf"', $own->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $own->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-store', $own->getHeaderLine('Cache-Control'));
        self::assertSame('testing_unverified', $own->getHeaderLine('X-EHF-Scan-Status'));

        // Draft files are never available to staff (SEC-2/SEC-3).
        foreach (['full_admin', 'monitoring_admin', 'technical_manager', 'owner'] as $persona) {
            self::assertSame(404, $this->call('GET', "/api/v3/files/{$fileId}/download", $this->login($persona))->getStatusCode(), $persona);
        }

        $report = self::data($this->call('GET', "/api/v3/me/task-reports/{$id}", $this->me()));
        $this->call('POST', "/api/v3/me/task-reports/{$id}/submit", $this->me(), ['version' => $report['version']]);
        foreach (['full_admin' => 200, 'monitoring_admin' => 200, 'technical_manager' => 404, 'owner' => 404] as $persona => $status) {
            self::assertSame($status, $this->call('GET', "/api/v3/files/{$fileId}/download", $this->login($persona))->getStatusCode(), $persona);
        }

        // Another volunteer never reaches it.
        self::createVolunteer(['full_name' => 'Other', 'phone' => '0161 496 0601', 'user_id' => self::$users['target']]);
        self::assignRole(self::$users['target'], 'volunteer', self::$users['technical_manager']);
        self::assertSame(404, $this->call('GET', "/api/v3/files/{$fileId}/download", $this->login('target'))->getStatusCode());
        self::assertSame(404, $this->call('GET', '/api/v3/files/999999/download', $this->me())->getStatusCode());
        self::assertGreaterThanOrEqual(3, self::auditCount('file.downloaded', 'success'));

        // SEC-4: no storage key or path ever leaves the server; storage is outside public/.
        $key = (string) self::db()->scalar('SELECT storage_key FROM files WHERE id = ?', $fileId);
        foreach (["/api/v3/me/task-reports/{$id}", "/api/v3/task-reports/{$id}"] as $path) {
            $body = (string) $this->call('GET', $path, str_starts_with($path, '/api/v3/me') ? $this->me() : $this->fa())->getBody();
            self::assertStringNotContainsString($key, $body);
            self::assertStringNotContainsString(self::$storage, $body);
        }
        self::assertStringNotContainsString(\dirname(__DIR__, 2) . '/public', self::$storage);
        $stored = glob(self::$storage . '/*/*/*/' . $key);
        self::assertIsArray($stored);
        self::assertCount(1, $stored);
        self::assertSame('0600', substr(\sprintf('%o', fileperms($stored[0])), -4));
    }

    public function testWithoutAScannerFilesWaitInQuarantineUntilRescanned(): void
    {
        $report = $this->draft();
        $id = self::int($report['id']);
        $testingApp = self::$app;
        self::$app = self::buildApp(self::authSettingsForTests(), FileSettings::SCANNER_NONE);
        try {
            $health = self::data($this->call('GET', '/api/v3/system/health', $this->login('technical_manager')));
            self::assertSame('none', $health['file_scanning']);

            $pending = self::data($this->upload("/api/v3/me/task-reports/{$id}/attachments", $this->me(), 'waiting.pdf', Samples::pdf()));
            self::assertSame('pending', $pending['scan_status']);
            $bad = self::data($this->upload("/api/v3/me/task-reports/{$id}/attachments", $this->me(), 'bad.pdf', '%PDF-1.4 ' . Samples::eicar()));
            self::assertSame('pending', $bad['scan_status'], 'no verdict without a scanner');

            self::assertSame(503, $this->call('GET', '/api/v3/files/' . self::int($pending['file_id']) . '/download', $this->me())->getStatusCode());
            $report = self::data($this->call('GET', "/api/v3/me/task-reports/{$id}", $this->me()));
            $blocked = $this->call('POST', "/api/v3/me/task-reports/{$id}/submit", $this->me(), ['version' => $report['version']]);
            self::assertSame('invalid_transition', self::errorCode($blocked));
            self::assertSame(['scan_pending', 'scan_pending'], array_column(TestApp::error($blocked)['details'], 'code'));
        } finally {
            self::$app = $testingApp;
        }

        // Re-scan (bin/rescan-quarantine) with a scanner available.
        $service = self::$app?->getContainer()?->get(FileService::class);
        self::assertInstanceOf(FileService::class, $service);
        self::assertSame(['clean' => 0, 'unverified' => 1, 'infected' => 1, 'pending' => 0], $service->rescanQuarantine());

        $report = self::data($this->call('GET', "/api/v3/me/task-reports/{$id}", $this->me()));
        self::assertSame([$pending['file_id']], array_column(self::map($report['attachments']), 'file_id'), 'the infected file was removed from the draft');
        self::assertNotNull(self::db()->scalar('SELECT deleted_at FROM files WHERE id = ?', $bad['file_id']));
        self::assertSame('submitted', self::data($this->call('POST', "/api/v3/me/task-reports/{$id}/submit", $this->me(), ['version' => $report['version']]))['status']);
    }

    public function testHealthIdentifiesTestingMode(): void
    {
        self::assertSame('testing', self::data($this->call('GET', '/api/v3/system/health', $this->login('technical_manager')))['file_scanning']);
    }

    /**
     * @return array<string, mixed>
     */
    private function draft(): array
    {
        $project = self::int($this->project()['id']);
        $this->assignment(self::$me, $project);
        $task = $this->task($project, [], self::$me);
        $response = $this->call('POST', '/api/v3/me/task-reports', $this->me(), ['task_id' => $task['id'], 'title' => 'With files', 'work_summary' => 'See attached']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return self::data($response);
    }

    private function storedCount(string $key): int
    {
        $found = glob(self::$storage . '/*/*/*/' . $key);

        return $found === false ? 0 : \count($found);
    }

    private function me(): TestSession
    {
        return $this->login('volunteer');
    }
}
