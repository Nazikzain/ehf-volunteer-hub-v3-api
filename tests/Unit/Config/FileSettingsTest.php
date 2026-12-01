<?php

declare(strict_types=1);

namespace Ehf\Api\Tests\Unit\Config;

use Ehf\Api\Config\AppEnvironment;
use Ehf\Api\Config\ConfigurationException;
use Ehf\Api\Config\Environment;
use Ehf\Api\Config\FileSettings;
use PHPUnit\Framework\TestCase;

/**
 * File storage and scanner configuration fails closed (A9-4, A9-6).
 */
final class FileSettingsTest extends TestCase
{
    public function testUnsetStorageMeansUploadsOff(): void
    {
        self::assertNull(FileSettings::fromEnvironment(new Environment([]), AppEnvironment::Production, '/srv/app'));
    }

    public function testDefaultsAreTheApprovedLimits(): void
    {
        $files = FileSettings::fromEnvironment(new Environment(['FILE_STORAGE_PATH' => '/srv/ehf-files', 'FILE_SCANNER' => 'clamav', 'CLAMAV_ADDRESS' => 'unix:///run/clamav/clamd.ctl']), AppEnvironment::Production, '/srv/app');
        self::assertNotNull($files);
        self::assertSame(10_485_760, $files->maxFileBytes);
        self::assertSame(5, $files->maxFilesPerVersion);
        self::assertSame('clamav', $files->scanner);
    }

    public function testTestingScannerIsRefusedOutsideLocalAndTesting(): void
    {
        foreach ([AppEnvironment::Staging, AppEnvironment::Production] as $environment) {
            try {
                FileSettings::fromEnvironment(new Environment(['FILE_STORAGE_PATH' => '/srv/ehf-files', 'FILE_SCANNER' => 'testing']), $environment, '/srv/app');
                self::fail('testing scanner accepted in ' . $environment->value);
            } catch (ConfigurationException $e) {
                self::assertStringContainsString('local development only', $e->getMessage());
            }
        }
        self::assertNotNull(FileSettings::fromEnvironment(new Environment(['FILE_STORAGE_PATH' => '/tmp/x', 'FILE_SCANNER' => 'testing']), AppEnvironment::Local, '/srv/app'));
    }

    public function testStorageMustBeOutsideTheWebRoot(): void
    {
        foreach (['/srv/app/public', '/srv/app/public/uploads', 'relative/path', '/srv/app/../app/public'] as $path) {
            try {
                FileSettings::checkedPath($path, '/srv/app');
                self::fail("accepted {$path}");
            } catch (ConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('/srv/app/storage/files', FileSettings::checkedPath('/srv/app/storage/files/', '/srv/app'));
    }

    public function testClamAvNeedsAnAddress(): void
    {
        $this->expectException(ConfigurationException::class);
        FileSettings::fromEnvironment(new Environment(['FILE_STORAGE_PATH' => '/srv/ehf-files', 'FILE_SCANNER' => 'clamav']), AppEnvironment::Production, '/srv/app');
    }
}
