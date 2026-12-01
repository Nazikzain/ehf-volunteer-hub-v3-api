<?php

declare(strict_types=1);

namespace Ehf\Api\Files;

/**
 * Virus scanner (A9-6 as decided by the owner: scanning is required for production).
 */
interface FileScanner
{
    /** Short name reported by GET /system/health: clamav, testing or none. */
    public function mode(): string;

    public function scan(string $path): ScanResult;
}
