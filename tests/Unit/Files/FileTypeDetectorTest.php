<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Unit\Files;

use Ehf\Api\Files\FileTypeDetector;
use Ehf\Api\Tests\Support\Files\Samples;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A9-1: PDF, DOCX, XLSX, JPG and PNG only, by extension AND content.
 */
final class FileTypeDetectorTest extends TestCase
{
    /**
     * @return array<string, array{string, string, ?string}>
     */
    public static function cases(): array
    {
        return [
            'pdf' => ['report.pdf', Samples::pdf(), FileTypeDetector::PDF],
            'png' => ['photo.png', Samples::png(), FileTypeDetector::PNG],
            'jpg' => ['photo.jpg', Samples::jpeg(), FileTypeDetector::JPEG],
            'jpeg' => ['photo.JPEG', Samples::jpeg(), FileTypeDetector::JPEG],
            'docx' => ['notes.docx', Samples::docx(), FileTypeDetector::DOCX],
            'xlsx' => ['sheet.xlsx', Samples::xlsx(), FileTypeDetector::XLSX],
            'macro docx' => ['notes.docx', Samples::docx(true), null],
            'docm' => ['notes.docm', Samples::docx(true), null],
            'zip archive' => ['files.zip', Samples::zip(), null],
            'zip renamed docx' => ['files.docx', Samples::zip(), null],
            'xlsx named docx' => ['sheet.docx', Samples::xlsx(), null],
            'png named pdf' => ['photo.pdf', Samples::png(), null],
            'pdf named png' => ['report.png', Samples::pdf(), null],
            'svg' => ['image.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', null],
            'html' => ['page.html', '<html><body>x</body></html>', null],
            'exe' => ['tool.exe', "MZ\x90\x00" . str_repeat("\x00", 64), null],
            'php named jpg' => ['shell.jpg', '<?php echo 1;', null],
            'empty pdf' => ['empty.pdf', '', null],
            'no extension' => ['report', Samples::pdf(), null],
            'old doc' => ['old.doc', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 64), null],
        ];
    }

    #[DataProvider('cases')]
    public function testDetection(string $name, string $content, ?string $expected): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ehf-type-');
        file_put_contents($path, $content);
        try {
            self::assertSame($expected, FileTypeDetector::detect($path, $name));
        } finally {
            unlink($path);
        }
    }

    public function testNamesAreCleanedForDisplayOnly(): void
    {
        self::assertSame('passwd', FileTypeDetector::cleanName('../../etc/passwd'));
        self::assertSame('report.pdf', FileTypeDetector::cleanName('C:\\Users\\x\\report.pdf'));
        self::assertSame('a_b.pdf', FileTypeDetector::cleanName("a\x00\"<>b.pdf"));
        self::assertSame('htaccess', FileTypeDetector::cleanName('.htaccess'));
        self::assertSame('file', FileTypeDetector::cleanName('...'));
        self::assertSame(255, mb_strlen(FileTypeDetector::cleanName(str_repeat('é', 300) . '.pdf')));
    }
}
