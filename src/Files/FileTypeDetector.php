<?php

declare(strict_types=1);

namespace Ehf\Api\Files;

/**
 * A9-1 (approved): PDF, DOCX, XLSX, JPG and PNG only, checked by extension AND by content.
 * DOCX and XLSX must be genuine Office Open XML packages without macros (no vbaProject.bin,
 * no macro-enabled content type); any other archive, executable, script, HTML, SVG or empty
 * file is refused.
 */
final class FileTypeDetector
{
    public const string PDF = 'application/pdf';

    public const string DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const string XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public const string JPEG = 'image/jpeg';

    public const string PNG = 'image/png';

    private const array EXTENSIONS = ['pdf' => self::PDF, 'docx' => self::DOCX, 'xlsx' => self::XLSX, 'jpg' => self::JPEG, 'jpeg' => self::JPEG, 'png' => self::PNG];

    private function __construct() {}

    /**
     * The canonical type when name and content agree on an allowed type; otherwise null.
     */
    public static function detect(string $path, string $originalName): ?string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $expected = self::EXTENSIONS[$extension] ?? null;
        if ($expected === null || !is_file($path) || filesize($path) === 0) {
            return null;
        }
        $sniffed = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        $ok = match ($expected) {
            self::PDF => $sniffed === self::PDF && self::startsWith($path, '%PDF-'),
            self::JPEG => $sniffed === self::JPEG && self::image($path, IMAGETYPE_JPEG),
            self::PNG => $sniffed === self::PNG && self::image($path, IMAGETYPE_PNG),
            self::DOCX => \in_array($sniffed, [self::DOCX, 'application/zip', 'application/octet-stream'], true) && self::ooxml($path, 'word/document.xml', 'wordprocessingml.document.main+xml'),
            self::XLSX => \in_array($sniffed, [self::XLSX, 'application/zip', 'application/octet-stream'], true) && self::ooxml($path, 'xl/workbook.xml', 'spreadsheetml.sheet.main+xml'),
        };

        return $ok ? $expected : null;
    }

    /**
     * @param non-empty-string $magic
     */
    private static function startsWith(string $path, string $magic): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = (string) fread($handle, \strlen($magic));
        fclose($handle);

        return $head === $magic;
    }

    private static function image(string $path, int $type): bool
    {
        $info = @getimagesize($path);

        return \is_array($info) && $info[2] === $type && $info[0] > 0 && $info[1] > 0;
    }

    private static function ooxml(string $path, string $mainPart, string $mainType): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            $types = $zip->getFromName('[Content_Types].xml');
            if ($types === false || $zip->locateName($mainPart) === false || !str_contains($types, $mainType) || stripos($types, 'macroEnabled') !== false) {
                return false;
            }
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = (string) $zip->getNameIndex($i);
                if (stripos($name, 'vbaProject.bin') !== false || stripos($name, 'vbaData.xml') !== false) {
                    return false;
                }
            }

            return true;
        } finally {
            $zip->close();
        }
    }

    /**
     * A safe display name (A9-4): no path, no control characters, no leading dots, ≤ 255 chars.
     */
    public static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F"<>:|?*\/\\\\]+/u', '_', $name);
        $name = ltrim(trim($name), '.');
        if ($name === '') {
            $name = 'file';
        }

        return mb_substr($name, -255);
    }
}
