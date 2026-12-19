<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V1\Resource;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\PartnerId;
use Swag\PayPal\RestApi\V1\Resource\MerchantIntegrationsResource;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetResourceMerchantIntegrations;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\MockRequestHandler;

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
        $this->client = MockRequestHandler::createClient();
    }

    public function testGet(): void
    {
        $resource = new MerchantIntegrationsResource(MockRequestHandler::createGateways($this->client)->customerGateway(), new ApiContextFactoryMock());

        $integrations = $resource->get('merchantId', TestDefaults::SALES_CHANNEL);

        static::assertSame(GetResourceMerchantIntegrations::LEGAL_NAME, $integrations->getLegalName());
        static::assertStringEndsWith(
            '/partners/' . PartnerId::SANDBOX . '/merchant-integrations/merchantId',
            (string) $this->client->getLast()?->getRequest()->getUri()->getPath(),
        );
    }
}
