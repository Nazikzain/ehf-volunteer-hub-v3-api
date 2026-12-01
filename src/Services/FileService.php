<?php

declare(strict_types=1);

namespace Ehf\Api\Services;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Audit\AuditLogger;
use Ehf\Api\Authorisation\Principal;
use Ehf\Api\Config\Settings;
use Ehf\Api\Files\FileScanner;
use Ehf\Api\Files\FileStore;
use Ehf\Api\Files\FileTypeDetector;
use Ehf\Api\Files\ScanResult;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;
use Ehf\Api\Http\Error\ErrorDetail;
use Ehf\Api\Infrastructure\Database\Database;
use Ehf\Api\Infrastructure\Database\Row;
use Ehf\Api\Infrastructure\Time\Clock;
use Ehf\Api\Repositories\FileRepository;
use Ehf\Api\Repositories\TaskReportRepository;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;

/**
 * Uploads, scanning, quarantine and downloads (API §7.8, §10; A9 approved; A9-6 as decided by the
 * owner: scanning is required for production).
 *
 * Upload: received into quarantine → type checked by extension and content (A9-1) → scanned.
 * Clean → clean area. Infected → deleted, refused (`422`, audited). No verdict → stays in
 * quarantine as `pending` (not downloadable, not submittable) until `rescanQuarantine()`.
 * Testing scanner → unverified area, reported as `testing_unverified`, never as clean.
 *
 * Download (SEC-3): the owning record decides — the author volunteer for their own files; holders of
 * task_reports.view for files bound to a submitted version; everyone else `404`.
 */
final readonly class FileService
{
    public const string PURPOSE_REPORT = 'report_attachment';

    public function __construct(
        private Settings $settings,
        private FileStore $store,
        private FileScanner $scanner,
        private FileRepository $files,
        private TaskReportRepository $reports,
        private Database $db,
        private AuditLogger $audit,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    public function scannerMode(): string
    {
        return $this->settings->files === null ? 'not_configured' : $this->scanner->mode();
    }

    /**
     * Validates, stores and scans one upload. Returns the stored file's key, clean name, type, size,
     * hash and scan status. Nothing is written to the database here.
     *
     * @return array{key: string, name: string, mime: string, size: int, sha256: string, scan_status: string}
     */
    public function receive(UploadedFileInterface $upload, AuditContext $context, int $reportId): array
    {
        $limits = $this->settings->files ?? throw new ApiException(ErrorCode::Maintenance, 'File uploads are not configured.');
        match ($upload->getError()) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw new ApiException(ErrorCode::PayloadTooLarge),
            UPLOAD_ERR_NO_FILE => throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('file', 'required', 'Choose a file.')]),
            default => throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('file', 'upload_failed', 'The upload did not complete.')]),
        };
        if (($upload->getSize() ?? 0) > $limits->maxFileBytes) {
            throw new ApiException(ErrorCode::PayloadTooLarge, 'The file is larger than the allowed size.');
        }

        $name = FileTypeDetector::cleanName((string) $upload->getClientFilename());
        $key = FileStore::newKey();
        $stream = $upload->getStream();
        $resource = $stream->detach();
        if (!\is_resource($resource)) {
            throw new ApiException(ErrorCode::ValidationFailed, details: [new ErrorDetail('file', 'upload_failed', 'The upload could not be read.')]);
        }
        rewind($resource);
        try {
            [$size, $sha256] = $this->store->receive($resource, $key, $limits->maxFileBytes);
        } finally {
            fclose($resource);
        }

        $path = $this->store->path(FileStore::QUARANTINE, $key);
        $mime = FileTypeDetector::detect($path, $name);
        if ($mime === null) {
            $this->store->delete($key);

            throw new ApiException(ErrorCode::UnsupportedMediaType, 'Only PDF, DOCX, XLSX, JPG and PNG files are accepted.');
        }

        $result = $this->scanner->scan($path);
        if ($result->outcome === ScanResult::INFECTED) {
            $this->store->delete($key);
            $this->audit->denied($context, 'file.uploaded', 'task_report', $reportId, ['reason' => 'malware_detected', 'engine' => $result->engine, 'signature' => $result->signature]);
            $this->logger->warning('Upload refused: malware detected', ['engine' => $result->engine, 'signature' => $result->signature]);

            throw new ApiException(ErrorCode::ValidationFailed, 'The file was refused by the virus scanner.', [new ErrorDetail('file', 'malware_detected', 'The file failed the virus scan.')]);
        }
        $area = $this->settle($key, $result);

        return ['key' => $key, 'name' => $name, 'mime' => $mime, 'size' => $size, 'sha256' => $sha256, 'scan_status' => FileStore::STATUS[$area]];
    }

    /**
     * Records the file row (inside the caller's transaction).
     *
     * @param array{key: string, name: string, mime: string, size: int, sha256: string, scan_status: string} $received
     */
    public function record(array $received, int $userId): int
    {
        return $this->files->insert($received['key'], $received['name'], $received['mime'], $received['size'], $received['sha256'], self::PURPOSE_REPORT, $userId, $this->now());
    }

    /**
     * Discards stored bytes when the database step failed.
     */
    public function discard(string $key): void
    {
        $this->store->delete($key);
    }

    /**
     * A9-5: delete the bytes of a file no submitted version or live draft uses.
     */
    public function deleteIfUnused(int $fileId): bool
    {
        if ($this->reports->fileStillUsed($fileId)) {
            return false;
        }
        $file = $this->files->find($fileId);
        if ($file === null) {
            return false;
        }
        $this->files->markDeleted($fileId, $this->now());
        $this->store->delete(Row::string($file, 'storage_key'));

        return true;
    }

    public function scanStatus(string $key): string
    {
        $area = $this->settings->files === null ? null : $this->store->locate($key);

        return $area === null ? 'missing' : FileStore::STATUS[$area];
    }

    /**
     * Download access check (SEC-3). Returns the file row and its path; `404` if not permitted.
     *
     * @return array{file: array<string, scalar|null>, path: string, scan_status: string}
     */
    public function forDownload(Principal $principal, int $fileId, AuditContext $context): array
    {
        $file = $this->files->find($fileId);
        if ($file === null || Row::stringOrNull($file, 'deleted_at') !== null || Row::string($file, 'purpose') !== self::PURPOSE_REPORT || $this->settings->files === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $allowed = false;
        foreach ($this->reports->attachmentsOfFile($fileId) as $row) {
            $own = $principal->volunteerId !== null && Row::int($row, 'volunteer_id') === $principal->volunteerId && $principal->can('self.reports.view');
            $staff = Row::intOrNull($row, 'version_id') !== null && $principal->can('task_reports.view');
            if ($own || $staff) {
                $allowed = true;

                break;
            }
        }
        if (!$allowed) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $key = Row::string($file, 'storage_key');
        $area = $this->store->locate($key) ?? throw new ApiException(ErrorCode::NotFound);
        if ($area === FileStore::QUARANTINE) {
            throw new ApiException(ErrorCode::Maintenance, 'This file is waiting for a virus scan and cannot be downloaded yet.');
        }
        $this->audit->success($context, 'file.downloaded', 'file', $fileId, ['scan_status' => FileStore::STATUS[$area]]);

        return ['file' => $file, 'path' => $this->store->path($area, $key), 'scan_status' => FileStore::STATUS[$area]];
    }

    /**
     * Retries every quarantined file (command line: bin/rescan-quarantine). Infected files are
     * deleted and removed from the drafts that held them.
     *
     * @return array{clean: int, unverified: int, infected: int, pending: int}
     */
    public function rescanQuarantine(): array
    {
        $counts = ['clean' => 0, 'unverified' => 0, 'infected' => 0, 'pending' => 0];
        foreach ($this->store->quarantined() as $key) {
            $result = $this->scanner->scan($this->store->path(FileStore::QUARANTINE, $key));
            if ($result->outcome === ScanResult::INFECTED) {
                $this->quarantineInfected($key, $result);
                ++$counts['infected'];

                continue;
            }
            $area = $this->settle($key, $result);
            ++$counts[match ($area) {
                FileStore::CLEAN => 'clean',
                FileStore::UNVERIFIED => 'unverified',
                default => 'pending',
            }];
        }

        return $counts;
    }

    private function settle(string $key, ScanResult $result): string
    {
        $area = match ($result->outcome) {
            ScanResult::CLEAN => FileStore::CLEAN,
            ScanResult::UNVERIFIED => FileStore::UNVERIFIED,
            default => FileStore::QUARANTINE,
        };
        if ($area !== FileStore::QUARANTINE) {
            $this->store->move($key, FileStore::QUARANTINE, $area);
        }

        return $area;
    }

    private function quarantineInfected(string $key, ScanResult $result): void
    {
        $file = $this->files->findByKey($key);
        $this->db->transaction(function () use ($file, $result): void {
            if ($file === null) {
                return;
            }
            $id = Row::int($file, 'id');
            $now = $this->now();
            $this->db->execute('UPDATE task_report_attachments SET removed_at = ? WHERE file_id = ? AND version_id IS NULL AND removed_at IS NULL', [$now, $id]);
            $this->files->markDeleted($id, $now);
            $this->audit->success(new AuditContext(null, null, null, null), 'file.removed', 'file', $id, ['reason' => 'malware_detected', 'engine' => $result->engine, 'signature' => $result->signature]);
        });
        $this->store->delete($key);
        $this->logger->warning('Quarantined file deleted: malware detected', ['engine' => $result->engine, 'signature' => $result->signature]);
    }

    private function now(): string
    {
        return Database::timestamp($this->clock->now());
    }
}
