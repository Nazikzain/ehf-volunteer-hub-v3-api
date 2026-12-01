<?php

declare(strict_types=1);

namespace Ehf\Api\Files;

/**
 * No scanner configured: every file stays in quarantine (never production-safe).
 */
final class NoScanner implements FileScanner
{
    public function mode(): string
    {
        return 'none';
    }

    public function scan(string $path): ScanResult
    {
        return ScanResult::unavailable('none');
    }
}
