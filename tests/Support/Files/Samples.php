<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Support\Files;

/**
 * Small, valid sample files built in memory (no binary fixtures in the repository).
 */
final class Samples
{
    private function __construct() {}

    public static function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
    }

    public static function png(): string
    {
        return self::decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    public static function jpeg(): string
    {
        return self::decode(
            '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////'
            . '2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAP/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFAEBAAAAAAAAAAAAAAAAAAAAAP/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/AKAP/9k=',
        );
    }

    public static function docx(bool $macro = false): string
    {
        return self::ooxml('word/document.xml', $macro ? 'application/vnd.ms-word.document.macroEnabled.main+xml' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml', $macro ? 'word/vbaProject.bin' : null);
    }

    public static function xlsx(): string
    {
        return self::ooxml('xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml', null);
    }

    public static function zip(): string
    {
        return self::archive(['notes.txt' => 'plain archive']);
    }

    /** The EICAR anti-virus test string (harmless; recognised by every scanner). */
    public static function eicar(): string
    {
        return 'X5O!P%@AP[4\PZX54(P^)7CC)7}$' . 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
    }

    private static function decode(string $base64): string
    {
        $bytes = base64_decode($base64, true);
        if ($bytes === false) {
            throw new \LogicException('Invalid sample data.');
        }

        return $bytes;
    }

    private static function ooxml(string $main, string $type, ?string $macroPart): string
    {
        $types = '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="xml" ContentType="application/xml"/><Override PartName="/' . $main . '" ContentType="' . $type . '"/></Types>';
        $parts = ['[Content_Types].xml' => $types, $main => '<?xml version="1.0"?><root/>'];
        if ($macroPart !== null) {
            $parts[$macroPart] = 'macro';
        }

        return self::archive($parts);
    }

    /**
     * @param array<string, string> $parts
     */
    private static function archive(array $parts): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ehf-zip-');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
