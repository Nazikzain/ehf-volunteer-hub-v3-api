<?php

declare(strict_types=1);

namespace Ehf\Api\Files;

/**
 * DEVELOPMENT AND AUTOMATED TESTS ONLY (FILE_SCANNER=testing; refused at start-up outside
 * APP_ENV=local or testing). It recognises the standard EICAR anti-virus test string as infected
 * and reports everything else as UNVERIFIED — never as clean. Files it passes are kept apart from
 * scanned files and reported as `testing_unverified`.
 */
final class TestingScanner implements FileScanner
{
    /** The EICAR test string, split so that this source file itself is not flagged by scanners. */
    private const array EICAR = ['X5O!P%@AP[4\PZX54(P^)7CC)7}$', 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*'];

    public function mode(): string
    {
        return 'testing';
    }

    public function scan(string $path): ScanResult
    {
        $content = file_get_contents($path);
        if ($content === false) {
            return ScanResult::unavailable('testing');
        }

        return str_contains($content, implode('', self::EICAR))
            ? ScanResult::infected('testing', 'EICAR-Test-Signature')
            : ScanResult::unverified('testing');
    }
}
