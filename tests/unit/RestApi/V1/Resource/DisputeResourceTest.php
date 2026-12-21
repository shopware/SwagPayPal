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
use Shopware\PayPalSDK\Struct\V1\Disputes\Item;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V1\Resource\DisputeResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetDispute;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetDisputesList;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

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
        $this->client = new TestClient();
    }

    public function testListReturnsAllDisputesOfTheResponse(): void
    {
        $disputes = $this->createResource(GetDisputesList::get())->list(TestDefaults::SALES_CHANNEL)->getItems();
        static::assertNotNull($disputes);
        $disputesCount = $disputes->count();
        static::assertSame(3, $disputesCount);

        static::assertSame(GetDisputesList::LAST_ID, $disputes->last()?->getDisputeId());
    }

    public function testListFiltersByDisputeState(): void
    {
        $this->createResource(GetDisputesList::get())->list(TestDefaults::SALES_CHANNEL, Item::DISPUTE_STATE_RESOLVED);

        static::assertSame(
            'dispute_state=' . Item::DISPUTE_STATE_RESOLVED,
            $this->client->getLast()?->getRequest()->getUri()->getQuery(),
        );
    }

    public function testGetReturnsTheRequestedDispute(): void
    {
        $dispute = $this->createResource(GetDispute::get())->get(GetDispute::ID, TestDefaults::SALES_CHANNEL);

        static::assertSame(GetDispute::ID, $dispute->getDisputeId());
    }

    /**
     * @param array<mixed> $response
     */
    private function createResource(array $response): DisputeResource
    {
        $this->client->addResponse(new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR)));
        $contextFactory = new ApiContextFactoryMock();
        $gateways = new TestGateways($this->client, new RequestService());
        $gateways->setCachedToken($contextFactory->getApiContext(TestDefaults::SALES_CHANNEL));

        return new DisputeResource($gateways->customerGateway(), $contextFactory);
    }
}
