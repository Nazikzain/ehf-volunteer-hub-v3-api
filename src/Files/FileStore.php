<?php

declare(strict_types=1);

namespace Ehf\Api\Files;

use Ehf\Api\Config\Settings;
use Ehf\Api\Http\Error\ApiException;
use Ehf\Api\Http\Error\ErrorCode;

/**
 * Private file storage outside the web root (A9-4), with the quarantine workflow (A9-6 as decided):
 *
 *   <root>/quarantine/ab/cd/<key>   received, awaiting a verdict (pending)       — never served
 *   <root>/clean/ab/cd/<key>        passed the production scanner (clean)
 *   <root>/unverified/ab/cd/<key>   passed only the TESTING scanner (testing_unverified)
 *
 * The approved `files` table has no scan column, so the area IS the scan state. Keys are 32 random
 * bytes (64 hex). Folders 0700, files 0600; a deny-all .htaccess is added as a second safeguard.
 */
final readonly class FileStore
{
    public const string QUARANTINE = 'quarantine';

    public const string CLEAN = 'clean';

    public const string UNVERIFIED = 'unverified';

    /** Area => scan_status reported in API responses. */
    public const array STATUS = [self::QUARANTINE => 'pending', self::CLEAN => 'clean', self::UNVERIFIED => 'testing_unverified'];

    public function __construct(private Settings $settings) {}

    public function configured(): bool
    {
        return $this->settings->files !== null;
    }

    public static function newKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Copies a stream into quarantine under the key; returns [size, sha256].
     *
     * @param resource $source
     *
     * @return array{0: int, 1: string}
     */
    public function receive($source, string $key, int $maxBytes): array
    {
        $target = $this->path(self::QUARANTINE, $key, true);
        $temp = $target . '.part';
        $out = fopen($temp, 'xb');
        if ($out === false) {
            throw new \RuntimeException('Cannot write to file storage.');
        }
        chmod($temp, 0o600);
        $hash = hash_init('sha256');
        $size = 0;
        try {
            while (!feof($source)) {
                $chunk = fread($source, 65536);
                if ($chunk === false) {
                    throw new \RuntimeException('Cannot read the upload.');
                }
                $size += \strlen($chunk);
                if ($size > $maxBytes) {
                    throw new ApiException(ErrorCode::PayloadTooLarge, 'The file is larger than the allowed size.');
                }
                hash_update($hash, $chunk);
                fwrite($out, $chunk);
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($temp);

            throw $e;
        }
        fclose($out);
        rename($temp, $target);

        return [$size, hash_final($hash)];
    }

    public function move(string $key, string $from, string $to): void
    {
        if (!rename($this->path($from, $key), $this->path($to, $key, true))) {
            throw new \RuntimeException('Cannot move a stored file.');
        }
    }

    /**
     * The area holding the key, or null if the bytes are gone.
     */
    public function locate(string $key): ?string
    {
        foreach ([self::CLEAN, self::UNVERIFIED, self::QUARANTINE] as $area) {
            if (is_file($this->path($area, $key))) {
                return $area;
            }
        }

        return null;
    }

    public function delete(string $key): void
    {
        foreach ([self::CLEAN, self::UNVERIFIED, self::QUARANTINE] as $area) {
            $path = $this->path($area, $key);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function path(string $area, string $key, bool $create = false): string
    {
        $files = $this->settings->files ?? throw new ApiException(ErrorCode::Maintenance, 'File storage is not configured.');
        if (preg_match('/^[a-f0-9]{64}$/', $key) !== 1 || !\array_key_exists($area, self::STATUS)) {
            throw new \LogicException('Invalid storage key or area.');
        }
        $dir = "{$files->storagePath}/{$area}/" . substr($key, 0, 2) . '/' . substr($key, 2, 2);
        if ($create) {
            $this->prepare($files->storagePath, $dir);
        }

        return "{$dir}/{$key}";
    }

    /**
     * @return list<string> keys currently in quarantine
     */
    public function quarantined(): array
    {
        $root = ($this->settings->files ?? throw new ApiException(ErrorCode::Maintenance))->storagePath . '/' . self::QUARANTINE;
        if (!is_dir($root)) {
            return [];
        }
        $keys = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && preg_match('/^[a-f0-9]{64}$/', $file->getFilename()) === 1) {
                $keys[] = $file->getFilename();
            }
        }
        sort($keys);

        return $keys;
    }

    private function prepare(string $root, string $dir): void
    {
        if (!is_dir($root)) {
            mkdir($root, 0o700, true);
        }
        if (!is_file("{$root}/.htaccess")) {
            file_put_contents("{$root}/.htaccess", "Require all denied\nDeny from all\n");
        }
        if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create a storage folder.');
        }
    }
}
