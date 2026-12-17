<?php
/**
 * For the full copyright and license information, please view the
 * LICENSE.md file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use PrestaShop\Module\AutoUpgrade\Exceptions\DistributionApiException;
use PrestaShop\Module\AutoUpgrade\Services\DistributionApiService;
use PrestaShop\Module\AutoUpgrade\UpgradeTools\Translator;

class DistributionApiResponseTest extends TestCase
{
    /** @dataProvider errorResponses */
    public function testHttpErrorsAreNotSuccessfulCatalogues($body, int $status, int $code)
    {
        $service = new class(new Translator('')) extends DistributionApiService {
            public $response;

            protected function getApiResponse(string $endPoint): array
            {
                return $this->response;
            }
        };
        $service->response = [$body, $status];
        $this->expectException(DistributionApiException::class);
        $this->expectExceptionCode($code);
        $service->getApiEndpoint('modules/9.1.8');
    }

    public static function errorResponses(): array
    {
        return [
            ['<html>Not found</html>', 404, DistributionApiException::ENDPOINT_NOT_FOUND_CODE],
            [false, 404, DistributionApiException::ENDPOINT_NOT_FOUND_CODE],
            ['{}', 500, DistributionApiException::API_NOT_CALLABLE_CODE],
            ['{}', 403, DistributionApiException::API_NOT_CALLABLE_CODE],
            ['{}', 429, DistributionApiException::API_NOT_CALLABLE_CODE],
            [false, 0, DistributionApiException::API_NOT_CALLABLE_CODE],
            ['not json', 200, DistributionApiException::API_NOT_CALLABLE_CODE],
        ];
    }

    public function testSuccessfulResponseStillDecodesTheCatalogue()
    {
        $service = new class(new Translator('')) extends DistributionApiService {
            public $response;

            protected function getApiResponse(string $endPoint): array
            {
                return $this->response;
            }
        };
        $service->response = ['{"ps_apiresources":{"version":"1.0.0"}}', 200];
        $this->assertSame(['ps_apiresources' => ['version' => '1.0.0']], $service->getApiEndpoint('modules/9.1.8'));
    }
}
