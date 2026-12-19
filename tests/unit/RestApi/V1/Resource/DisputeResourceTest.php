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
use Shopware\PayPalSDK\Struct\V1\Disputes\Item;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\V1\Resource\DisputeResource;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetDispute;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetDisputesList;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\MockRequestHandler;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(DisputeResource::class)]
class DisputeResourceTest extends TestCase
{
    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = MockRequestHandler::createClient();
    }

    public function testList(): void
    {
        $disputes = $this->createResource()->list(TestDefaults::SALES_CHANNEL)->getItems();
        static::assertNotNull($disputes);
        $disputesCount = $disputes->count();
        static::assertSame(3, $disputesCount);

        static::assertSame(GetDisputesList::LAST_ID, $disputes->last()?->getDisputeId());
    }

    public function testListFiltersByDisputeState(): void
    {
        $this->createResource()->list(TestDefaults::SALES_CHANNEL, Item::DISPUTE_STATE_RESOLVED);

        static::assertSame(
            'dispute_state=' . Item::DISPUTE_STATE_RESOLVED,
            $this->client->getLast()?->getRequest()->getUri()->getQuery(),
        );
    }

    public function testGet(): void
    {
        $dispute = $this->createResource()->get(GetDispute::ID, TestDefaults::SALES_CHANNEL);

        static::assertSame(GetDispute::ID, $dispute->getDisputeId());
    }

    private function createResource(): DisputeResource
    {
        return new DisputeResource(MockRequestHandler::createGateways($this->client)->customerGateway(), new ApiContextFactoryMock());
    }
}
