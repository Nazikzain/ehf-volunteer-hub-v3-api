<?php

declare(strict_types=1);

namespace Ehf\Api\Http\Controllers;

use Ehf\Api\Audit\AuditContext;
use Ehf\Api\Infrastructure\Database\Row;
use Ehf\Api\Services\FileService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\StreamFactory;

/**
 * API §7.8 `GET /files/{id}/download` — access is decided by the record that owns the file, on
 * every request [A]. Always downloaded as an attachment, never shown inline (API §10).
 */
final readonly class FileController
{
    use ControllerSupport;

    public function __construct(private FileService $files) {}

    /**
     * @param array<string, string> $args
     */
    public function download(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $found = $this->files->forDownload(self::principal($request), self::id($args, 'id'), AuditContext::fromRequest($request));
        $name = Row::string($found['file'], 'original_name');
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);

        return $response
            ->withHeader('Content-Type', Row::string($found['file'], 'mime_detected'))
            ->withHeader('Content-Length', (string) Row::int($found['file'], 'size_bytes'))
            ->withHeader('Content-Disposition', \sprintf('attachment; filename="%s"; filename*=UTF-8\'\'%s', $ascii, rawurlencode($name)))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-EHF-Scan-Status', $found['scan_status'])
            ->withBody((new StreamFactory())->createStreamFromFile($found['path'], 'rb'));
    }
}
