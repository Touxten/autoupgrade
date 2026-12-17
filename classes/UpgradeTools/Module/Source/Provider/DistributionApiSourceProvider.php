<?php

/**
 * For the full copyright and license information, please view the
 * LICENSE.md file that was distributed with this source code.
 */

namespace PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\Provider;

use PrestaShop\Module\AutoUpgrade\Exceptions\DistributionApiException;
use PrestaShop\Module\AutoUpgrade\Log\LoggerInterface;
use PrestaShop\Module\AutoUpgrade\Parameters\FileStorage;
use PrestaShop\Module\AutoUpgrade\Parameters\UpgradeFileNames;
use PrestaShop\Module\AutoUpgrade\Services\DistributionApiService;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Module\Source\ModuleSource;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Translator;

/*
 * Get the updates from the Distribution API.
 */
class DistributionApiSourceProvider extends AbstractModuleSourceProvider
{
    /** @var DistributionApiService */
    private $distributionApiService;

    /** @var FileStorage */
    private $fileConfigurationStorage;

    /** @var string */
    private $targetVersionOfPrestaShop;

    /** @var LoggerInterface */
    private $logger;

    /** @var Translator */
    private $translator;

    /** @var bool */
    private $allowMissingCatalogue;

    public function __construct(string $targetVersionOfPrestaShop, DistributionApiService $distributionApiService, FileStorage $fileConfigurationStorage, LoggerInterface $logger, Translator $translator, bool $allowMissingCatalogue = false)
    {
        $this->targetVersionOfPrestaShop = $targetVersionOfPrestaShop;
        $this->distributionApiService = $distributionApiService;
        $this->fileConfigurationStorage = $fileConfigurationStorage;
        $this->logger = $logger;
        $this->translator = $translator;
        $this->allowMissingCatalogue = $allowMissingCatalogue;
    }

    public function warmUp(): void
    {
        if ($this->fileConfigurationStorage->exists(UpgradeFileNames::MODULE_SOURCE_PROVIDER_CACHE_DISTRIBUTION_API)) {
            $this->localModuleZips = $this->fileConfigurationStorage->load(UpgradeFileNames::MODULE_SOURCE_PROVIDER_CACHE_DISTRIBUTION_API);

            return;
        }

        try {
            $modules = $this->distributionApiService->getModules($this->targetVersionOfPrestaShop);
        } catch (DistributionApiException $e) {
            if (!$this->allowMissingCatalogue || $e->getCode() !== DistributionApiException::ENDPOINT_NOT_FOUND_CODE) {
                throw $e;
            }

            $this->logger->warning($this->translator->trans('No official module catalogue is available for PrestaShop %s (HTTP 404). Continuing the local update with the other module sources. Module compatibility must be checked separately.', [$this->targetVersionOfPrestaShop]));
            $modules = [];
        }

        $this->localModuleZips = [];

        foreach ($modules as $moduleData) {
            $this->localModuleZips[] = new ModuleSource(
                $moduleData->getName(),
                $moduleData->getVersion(),
                $moduleData->getDownloadUrl(),
                true
            );
        }

        $this->fileConfigurationStorage->save($this->localModuleZips, UpgradeFileNames::MODULE_SOURCE_PROVIDER_CACHE_DISTRIBUTION_API);
    }
}
