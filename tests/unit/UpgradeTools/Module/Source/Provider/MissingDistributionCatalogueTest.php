<?php
/**
 * For the full copyright and license information, please view the
 * LICENSE.md file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use PrestaShop\Module\AutoUpgrade\Exceptions\DistributionApiException;
use PrestaShop\Module\AutoUpgrade\Exceptions\MarketplaceApiException;
use PrestaShop\Module\AutoUpgrade\Log\Logger;
use PrestaShop\Module\AutoUpgrade\Models\Module\Marketplace\Module;
use PrestaShop\Module\AutoUpgrade\Parameters\FileStorage;
use PrestaShop\Module\AutoUpgrade\Parameters\UpgradeFileNames;
use PrestaShop\Module\AutoUpgrade\Services\DistributionApiService;
use PrestaShop\Module\AutoUpgrade\Services\MarketplaceService;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\ModuleCompatibilityChecker;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\ModuleDownloaderContext;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\ModuleSource;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\ModuleSourceAggregate;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\Provider\AbstractModuleSourceProvider;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\Provider\DistributionApiSourceProvider;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Translator;

class MissingDistributionCatalogueTest extends TestCase
{
    private function api(int $code = DistributionApiException::ENDPOINT_NOT_FOUND_CODE): DistributionApiService
    {
        return new class(new Translator(''), $code) extends DistributionApiService {
            public $calls = [];
            private $code;

            public function __construct(Translator $translator, int $code)
            {
                parent::__construct($translator);
                $this->code = $code;
            }

            public function getApiEndpoint(string $endPoint)
            {
                $this->calls[] = $endPoint;
                throw new DistributionApiException('Failure', $this->code);
            }
        };
    }

    private function storage(bool $cached = false): FileStorage
    {
        return new class($cached) extends FileStorage {
            public $saved = [];
            private $cached;

            public function __construct(bool $cached)
            {
                $this->cached = $cached;
            }

            public function exists(string $fileName): bool
            {
                return $this->cached;
            }

            public function load(string $fileName = '')
            {
                return [];
            }

            public function save($config, string $fileName): bool
            {
                $this->saved[$fileName] = $config;

                return true;
            }
        };
    }

    private function logger(): Logger
    {
        return new class() extends Logger {
            public $messages = [];

            public function getLastInfo(): ?string
            {
                return null;
            }

            public function log($level, string $message, array $context = []): void
            {
                $this->messages[] = [$level, $message];
            }
        };
    }

    private function marketplace(): MarketplaceService
    {
        return new class(new Translator('')) extends MarketplaceService {
            public function getModuleDetail(string $module): Module
            {
                throw new MarketplaceApiException('Unknown module');
            }
        };
    }

    public function testLocalUpdateWarnsAndCachesMissingCatalogueOnce()
    {
        $api = $this->api();
        $storage = $this->storage();
        $logger = $this->logger();
        $provider = new DistributionApiSourceProvider('9.1.8', $api, $storage, $logger, new Translator(''), true);
        $this->assertSame([], $provider->getUpdatesOfModule('alma', '1.0.0'));
        $this->assertSame([], $provider->getUpdatesOfModule('ps_apiresources', '1.0.0'));
        $this->assertSame(['modules/9.1.8'], $api->calls);
        $this->assertSame([UpgradeFileNames::MODULE_SOURCE_PROVIDER_CACHE_DISTRIBUTION_API => []], $storage->saved);
        $this->assertCount(1, $logger->messages);
        $this->assertSame(Logger::WARNING, $logger->messages[0][0]);
        $this->assertContains('9.1.8 (HTTP 404)', $logger->messages[0][1]);
    }

    public function testMissingCatalogueKeepsOtherModuleSources()
    {
        $distribution = new DistributionApiSourceProvider('9.1.8', $this->api(), $this->storage(), $this->logger(), new Translator(''), true);
        $source = new ModuleSource('ps_apiresources', '1.1.0', '/local/modules/ps_apiresources', false);
        $bundled = new class($source) extends AbstractModuleSourceProvider {
            public function __construct(ModuleSource $source)
            {
                $this->localModuleZips = [$source];
            }

            public function warmUp(): void
            {
            }
        };
        $aggregate = new ModuleSourceAggregate([$bundled, $distribution]);
        $context = new ModuleDownloaderContext(['name' => 'ps_apiresources', 'currentVersion' => '1.0.0']);
        $aggregate->setSourcesIn($context);
        $this->assertSame([$source], $context->getUpdateSources());
    }

    /** @dataProvider blockingFailures */
    public function testOtherFailuresRemainBlocking(bool $local, int $code)
    {
        $storage = $this->storage();
        $logger = $this->logger();
        $provider = new DistributionApiSourceProvider('9.1.8', $this->api($code), $storage, $logger, new Translator(''), $local);
        $this->expectException(DistributionApiException::class);
        $this->expectExceptionCode($code);
        try {
            $provider->getUpdatesOfModule('alma', '1.0.0');
        } finally {
            $this->assertSame([], $storage->saved);
            $this->assertSame([], $logger->messages);
        }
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
        $api = $this->api();
        $storage = $this->storage(true);
        $logger = $this->logger();
        $provider = new DistributionApiSourceProvider('9.1.8', $api, $storage, $logger, new Translator(''), true);
        $this->assertSame([], $provider->getUpdatesOfModule('alma', '1.0.0'));
        $this->assertSame([], $api->calls);
        $this->assertSame([], $storage->saved);
        $this->assertSame([], $logger->messages);
    }

    /** @dataProvider compatibilityCheckContexts */
    public function testLocalCompatibilityCheckKeepsUnknownModulesUncertain(bool $downloadFirst)
    {
        $api = $this->api();
        $logger = $this->logger();
        if ($downloadFirst) {
            $provider = new DistributionApiSourceProvider('9.1.8', $api, $this->storage(), $logger, new Translator(''), true);
            $provider->getUpdatesOfModule('alma', '1.0.0');
        }
        // Also cover a fresh request, as UninstallModules runs after DownloadModules.
        $checker = new ModuleCompatibilityChecker($api, $this->marketplace(), $logger);
        $result = $checker->getModulesRequiringAttention([['name' => 'alma', 'currentVersion' => '1.0.0']], '9.1.8', '9.0.0');
        $this->assertSame([], $result['incompatible_modules']);
        $this->assertSame(['alma'], $result['uncertain_modules']);
        $this->assertSame(['alma' => null], $result['compatibility']);
        $this->assertSame(['modules/9.1.8'], $api->calls);
        $this->assertCount(1, $logger->messages);
    }

    public static function compatibilityCheckContexts(): array
    {
        return [[false], [true]];
    }

    /** @dataProvider blockingFailures */
    public function testCompatibilityCheckOtherFailuresRemainBlocking(bool $local, int $code)
    {
        $logger = $this->logger();
        $checker = new ModuleCompatibilityChecker($this->api($code), $this->marketplace(), $local ? $logger : null);
        $this->expectException(DistributionApiException::class);
        $this->expectExceptionCode($code);
        try {
            $checker->getModulesRequiringAttention([], '9.1.8');
        } finally {
            $this->assertSame([], $logger->messages);
        }
    }

    public function testLocalAbsenceIsCachedPerVersionAndDoesNotMaskStrictCalls()
    {
        $api = $this->api();
        $logger = $this->logger();
        $this->assertSame([], $api->getModulesForLocalUpdate('9.1.8', $logger));
        $this->assertSame([], $api->getModulesForLocalUpdate('9.1.8', $logger));
        $this->assertSame([], $api->getModulesForLocalUpdate('9.1.9', $logger));
        $this->assertSame(['modules/9.1.8', 'modules/9.1.9'], $api->calls);
        $this->assertCount(2, $logger->messages);
        $this->expectException(DistributionApiException::class);
        $this->expectExceptionCode(DistributionApiException::ENDPOINT_NOT_FOUND_CODE);
        $api->getModules('9.1.8');
    }
}
