<?php

declare(strict_types=1);

namespace Ehf\Api\Config;

/**
 * File uploads and private storage (Phase 7; A9 approved).
 *
 * - FILE_STORAGE_PATH: absolute directory outside the web root (A9-4). Unset: uploads are off
 *   (`503 maintenance`), downloads find nothing.
 * - FILE_SCANNER (A9-6 as decided by the owner): `clamav` (production scanner; needs
 *   CLAMAV_ADDRESS, e.g. unix:///run/clamav/clamd.ctl or tcp://127.0.0.1:3310), `testing`
 *   (development only: refused unless APP_ENV is local or testing; never production-safe), or unset
 *   (no scanner: uploads wait in quarantine and are unusable until scanned).
 * - UPLOAD_MAX_FILE_BYTES (default 10 MB) and UPLOAD_MAX_FILES_PER_VERSION (default 5) (A9-2).
 */
final readonly class FileSettings
{
    public const int DEFAULT_MAX_FILE_BYTES = 10_485_760;

    public const int DEFAULT_MAX_FILES_PER_VERSION = 5;

    public const string SCANNER_CLAMAV = 'clamav';

    public const string SCANNER_TESTING = 'testing';

    public const string SCANNER_NONE = 'none';

    public function __construct(
        public string $storagePath,
        public string $scanner,
        public ?string $clamavAddress,
        public int $maxFileBytes = self::DEFAULT_MAX_FILE_BYTES,
        public int $maxFilesPerVersion = self::DEFAULT_MAX_FILES_PER_VERSION,
    ) {}

    public static function fromEnvironment(Environment $env, AppEnvironment $environment, string $projectRoot): ?self
    {
        $path = $env->get('FILE_STORAGE_PATH');
        $scanner = $env->get('FILE_SCANNER') ?? self::SCANNER_NONE;
        if (!\in_array($scanner, [self::SCANNER_CLAMAV, self::SCANNER_TESTING, self::SCANNER_NONE], true)) {
            throw new ConfigurationException('FILE_SCANNER must be clamav, testing or empty.');
        }
        if ($scanner === self::SCANNER_TESTING && !\in_array($environment, [AppEnvironment::Local, AppEnvironment::Testing], true)) {
            throw new ConfigurationException('FILE_SCANNER=testing is for local development only; staging and production need clamav.');
        }
        $address = $env->get('CLAMAV_ADDRESS');
        if ($scanner === self::SCANNER_CLAMAV && ($address === null || preg_match('#^(unix://\S+|tcp://[A-Za-z0-9.\-]+:\d{1,5})$#', $address) !== 1)) {
            throw new ConfigurationException('CLAMAV_ADDRESS must be unix:///path/to/socket or tcp://host:port when FILE_SCANNER=clamav.');
        }
        if ($path === null) {
            return null;
        }

        return new self(
            storagePath: self::checkedPath($path, $projectRoot),
            scanner: $scanner,
            clamavAddress: $address,
            maxFileBytes: self::positive($env, 'UPLOAD_MAX_FILE_BYTES', self::DEFAULT_MAX_FILE_BYTES),
            maxFilesPerVersion: self::positive($env, 'UPLOAD_MAX_FILES_PER_VERSION', self::DEFAULT_MAX_FILES_PER_VERSION),
        );
    }

    /**
     * Absolute, and never inside the web root (public/) — A9-4.
     */
    public static function checkedPath(string $path, string $projectRoot): string
    {
        $path = rtrim($path, '/');
        if ($path === '' || !str_starts_with($path, '/') || str_contains($path, '..')) {
            throw new ConfigurationException('FILE_STORAGE_PATH must be an absolute path without "..".');
        }
        $public = rtrim($projectRoot, '/') . '/public';
        if ($path === $public || str_starts_with($path . '/', $public . '/')) {
            throw new ConfigurationException('FILE_STORAGE_PATH must be outside the web root (public/).');
        }

        return $path;
    }

    private static function positive(Environment $env, string $name, int $default): int
    {
        $value = $env->get($name);
        if ($value === null) {
            return $default;
        }
        if (preg_match('/^[1-9]\d{0,9}$/', $value) !== 1) {
            throw new ConfigurationException("{$name} must be a positive whole number.");
        }

        return (int) $value;
    }
}
