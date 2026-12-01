<?php

declare(strict_types=1);

namespace Ehf\Api\Files;

/**
 * ClamAV daemon (clamd) client using the INSTREAM command: the file is streamed in chunks, each
 * prefixed with its length as a 4-byte big-endian integer, ended by a zero-length chunk. Replies:
 * "stream: OK", "stream: <signature> FOUND" or "... ERROR". Any connection or protocol problem
 * is UNAVAILABLE, so the file stays in quarantine (fail closed).
 */
final readonly class ClamAvScanner implements FileScanner
{
    private const int CHUNK = 65536;

    public function __construct(private string $address, private float $timeoutSeconds = 30.0) {}

    public function mode(): string
    {
        return 'clamav';
    }

    public function scan(string $path): ScanResult
    {
        $file = @fopen($path, 'rb');
        $socket = @stream_socket_client($this->address, $errno, $error, $this->timeoutSeconds);
        if ($file === false || $socket === false) {
            if (\is_resource($file)) {
                fclose($file);
            }

            return ScanResult::unavailable('clamav');
        }

        try {
            stream_set_timeout($socket, (int) ceil($this->timeoutSeconds));
            if (fwrite($socket, "zINSTREAM\0") === false) {
                return ScanResult::unavailable('clamav');
            }
            while (!feof($file)) {
                $chunk = fread($file, self::CHUNK);
                if ($chunk === false) {
                    return ScanResult::unavailable('clamav');
                }
                if ($chunk === '') {
                    continue;
                }
                if (fwrite($socket, pack('N', \strlen($chunk)) . $chunk) === false) {
                    return ScanResult::unavailable('clamav');
                }
            }
            fwrite($socket, pack('N', 0));

            $reply = trim((string) stream_get_contents($socket), "\0\r\n ");

            return self::interpret($reply);
        } finally {
            fclose($file);
            fclose($socket);
        }
    }

    public static function interpret(string $reply): ScanResult
    {
        if (preg_match('/^stream: OK$/', $reply) === 1) {
            return ScanResult::clean('clamav');
        }
        if (preg_match('/^stream: (.+) FOUND$/', $reply, $m) === 1) {
            return ScanResult::infected('clamav', mb_substr($m[1], 0, 100));
        }

        return ScanResult::unavailable('clamav');
    }
}
