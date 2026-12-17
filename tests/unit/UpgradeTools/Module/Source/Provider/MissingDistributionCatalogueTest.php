<?php
/**
 * For the full copyright and license information, please view the
 * LICENSE.md file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use PrestaShop\Module\AutoUpgrade\Exceptions\DistributionApiException;
use PrestaShop\Module\AutoUpgrade\Log\LoggerInterface;
use PrestaShop\Module\AutoUpgrade\Parameters\FileStorage;
use PrestaShop\Module\AutoUpgrade\Parameters\UpgradeFileNames;
use PrestaShop\Module\AutoUpgrade\Services\DistributionApiService;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\ModuleDownloaderContext;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\ModuleSource;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\ModuleSourceAggregate;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\Provider\AbstractModuleSourceProvider;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\Provider\DistributionApiSourceProvider;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Translator;

class MissingDistributionCatalogueTest extends TestCase
{
    public function testLocalUpdateWarnsAndCachesMissingCatalogueOnce()
    {
        $api = $this->createMock(DistributionApiService::class);
        $api->expects($this->once())->method('getModules')->with('9.1.8')
            ->willThrowException(new DistributionApiException('Not found', DistributionApiException::ENDPOINT_NOT_FOUND_CODE));
        $storage = $this->createMock(FileStorage::class);
        $storage->method('exists')->willReturn(false);
        $storage->expects($this->once())->method('save')->with([], UpgradeFileNames::MODULE_SOURCE_PROVIDER_CACHE_DISTRIBUTION_API);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('9.1.8 (HTTP 404)'));
        $provider = new DistributionApiSourceProvider('9.1.8', $api, $storage, $logger, new Translator(''), true);
        $this->assertSame([], $provider->getUpdatesOfModule('alma', '1.0.0'));
        $this->assertSame([], $provider->getUpdatesOfModule('ps_apiresources', '1.0.0'));
    }

    public function testMissingCatalogueKeepsOtherModuleSources()
    {
        $api = $this->createMock(DistributionApiService::class);
        $api->method('getModules')->willThrowException(new DistributionApiException('Not found', DistributionApiException::ENDPOINT_NOT_FOUND_CODE));
        $storage = $this->createMock(FileStorage::class);
        $storage->method('exists')->willReturn(false);
        $distribution = new DistributionApiSourceProvider('9.1.8', $api, $storage, $this->createMock(LoggerInterface::class), new Translator(''), true);
        $bundled = $this->createMock(AbstractModuleSourceProvider::class);
        $source = new ModuleSource('ps_apiresources', '1.1.0', '/local/modules/ps_apiresources', false);
        $bundled->method('getUpdatesOfModule')->willReturn([$source]);
        $aggregate = new ModuleSourceAggregate([$bundled, $distribution]);
        $context = new ModuleDownloaderContext(['name' => 'ps_apiresources', 'currentVersion' => '1.0.0']);
        $aggregate->setSourcesIn($context);
        $this->assertSame([$source], $context->getUpdateSources());
    }

    /** @dataProvider blockingFailures */
    public function testOtherFailuresRemainBlocking(bool $local, int $code)
    {
        $api = $this->createMock(DistributionApiService::class);
        $api->method('getModules')->willThrowException(new DistributionApiException('Failure', $code));
        $storage = $this->createMock(FileStorage::class);
        $storage->method('exists')->willReturn(false);
        $storage->expects($this->never())->method('save');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $provider = new DistributionApiSourceProvider('9.1.8', $api, $storage, $logger, new Translator(''), $local);
        $this->expectException(DistributionApiException::class);
        $this->expectExceptionCode($code);
        $provider->getUpdatesOfModule('alma', '1.0.0');
    }

    public static function blockingFailures(): array
    {
        return [
            [false, DistributionApiException::ENDPOINT_NOT_FOUND_CODE],
            [false, DistributionApiException::API_NOT_CALLABLE_CODE],
            [true, DistributionApiException::API_NOT_CALLABLE_CODE],
            [true, DistributionApiException::EMPTY_DATA_CODE],
            [true, DistributionApiException::VERSION_NOT_FOUND_CODE],
        ];
    }

    public function testCachedAbsenceDoesNotCallApiOrWarnAgain()
    {
        $api = $this->createMock(DistributionApiService::class);
        $api->expects($this->never())->method('getModules');
        $storage = $this->createMock(FileStorage::class);
        $storage->method('exists')->willReturn(true);
        $storage->method('load')->willReturn([]);
        $storage->expects($this->never())->method('save');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $provider = new DistributionApiSourceProvider('9.1.8', $api, $storage, $logger, new Translator(''), true);
        $this->assertSame([], $provider->getUpdatesOfModule('alma', '1.0.0'));
    }
}
