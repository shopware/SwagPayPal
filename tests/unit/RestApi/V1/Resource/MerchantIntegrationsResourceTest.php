<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V1\Resource;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\PartnerId;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V1\Resource\MerchantIntegrationsResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetResourceMerchantIntegrations;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(MerchantIntegrationsResource::class)]
class MerchantIntegrationsResourceTest extends TestCase
{
    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = new TestClient();
    }

    public function testGetRequestsTheIntegrationsOfTheMerchantAtTheSandboxPartner(): void
    {
        $integrations = $this->createResource(GetResourceMerchantIntegrations::get())->get('merchantId', TestDefaults::SALES_CHANNEL);

        static::assertSame(GetResourceMerchantIntegrations::LEGAL_NAME, $integrations->getLegalName());
        static::assertStringEndsWith(
            '/partners/' . PartnerId::SANDBOX . '/merchant-integrations/merchantId',
            (string) $this->client->getLast()?->getRequest()->getUri()->getPath(),
        );
    }

    /**
     * @param array<mixed> $response
     */
    private function createResource(array $response): MerchantIntegrationsResource
    {
        $this->client->addResponse(new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR)));
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways($this->client, new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new MerchantIntegrationsResource($gateways->customerGateway(), $contextFactory);
    }
}
