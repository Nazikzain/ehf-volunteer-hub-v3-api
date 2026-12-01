<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Unit\Files;

use Ehf\Api\Files\ClamAvScanner;
use Ehf\Api\Files\NoScanner;
use Ehf\Api\Files\ScanResult;
use Ehf\Api\Files\TestingScanner;
use Ehf\Api\Tests\Support\Files\Samples;
use PHPUnit\Framework\TestCase;

/**
 * A9-6 as decided by the owner: a scanner interface; the ClamAV client speaks the clamd INSTREAM
 * protocol; the testing scanner never reports "clean"; no scanner means no verdict.
 */
final class ScannerTest extends TestCase
{
    public function testClamAvRepliesAreInterpretedFailClosed(): void
    {
        self::assertSame(ScanResult::CLEAN, ClamAvScanner::interpret('stream: OK')->outcome);
        $infected = ClamAvScanner::interpret('stream: Win.Test.EICAR_HDB-1 FOUND');
        self::assertSame(ScanResult::INFECTED, $infected->outcome);
        self::assertSame('Win.Test.EICAR_HDB-1', $infected->signature);
        foreach (['', 'stream: Size limit exceeded. ERROR', 'INSTREAM size limit exceeded. ERROR', 'garbage'] as $reply) {
            self::assertSame(ScanResult::UNAVAILABLE, ClamAvScanner::interpret($reply)->outcome, $reply);
        }
    }

    public function testClamAvSpeaksInstreamToADaemon(): void
    {
        [$process, $port] = $this->fakeClamd();
        try {
            $scanner = new ClamAvScanner("tcp://127.0.0.1:{$port}", 5.0);
            self::assertSame(ScanResult::CLEAN, $scanner->scan($this->file(Samples::pdf()))->outcome);
            $infected = $scanner->scan($this->file(Samples::eicar()));
            self::assertSame(ScanResult::INFECTED, $infected->outcome);
            self::assertSame('Eicar-Signature', $infected->signature);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testUnreachableClamAvMeansNoVerdict(): void
    {
        $result = (new ClamAvScanner('tcp://127.0.0.1:9', 1.0))->scan($this->file(Samples::pdf()));
        self::assertSame(ScanResult::UNAVAILABLE, $result->outcome);
    }

    public function testTestingScannerNeverSaysClean(): void
    {
        $scanner = new TestingScanner();
        self::assertSame('testing', $scanner->mode());
        self::assertSame(ScanResult::UNVERIFIED, $scanner->scan($this->file(Samples::pdf()))->outcome);
        self::assertSame(ScanResult::INFECTED, $scanner->scan($this->file(Samples::eicar()))->outcome);
        self::assertSame(ScanResult::UNAVAILABLE, (new NoScanner())->scan($this->file(Samples::pdf()))->outcome);
    }

    private function file(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ehf-scan-');
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * A minimal clamd stand-in: reads one INSTREAM request and answers like clamd.
     *
     * @return array{0: resource, 1: int}
     */
    private function fakeClamd(): array
    {
        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            fwrite(STDOUT, explode(':', (string) stream_socket_get_name($server, false))[1] . "\n");
            fflush(STDOUT);
            while ($client = @stream_socket_accept($server, 30)) {
                $command = '';
                while (!str_ends_with($command, "\0")) { $command .= fread($client, 1); }
                $data = '';
                while (true) {
                    $length = unpack('N', fread($client, 4))[1];
                    if ($length === 0) { break; }
                    while ($length > 0) { $chunk = fread($client, $length); $data .= $chunk; $length -= strlen($chunk); }
                }
                fwrite($client, str_contains($data, 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE') ? "stream: Eicar-Signature FOUND\0" : "stream: OK\0");
                fclose($client);
            }
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $port = (int) trim((string) fgets($pipes[1]));
        self::assertGreaterThan(0, $port);

        return [$process, $port];
    }
}
