<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Dispute\Administration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Exception\InvalidSalesChannelIdException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\PayPalSDK\Struct\V1\Disputes;
use Shopware\PayPalSDK\Struct\V1\Disputes\Item;
use Swag\PayPal\Dispute\Administration\DisputeController;
use Swag\PayPal\RestApi\V1\Resource\DisputeResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetDispute;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\GetDisputesList;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(DisputeController::class)]
class DisputeControllerTest extends TestCase
{
    public function testDisputeListReturnsItemsAndLinks(): void
    {
        $response = $this->createController()->disputeList(new Request());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $content = $response->getContent();
        static::assertNotFalse($content);
        $data = \json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('items', $data);
        static::assertArrayHasKey('links', $data);
        static::assertCount(3, $data['items']);
    }

    public function testDisputeListInvalidSalesChannelId(): void
    {
        $this->expectException(InvalidSalesChannelIdException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The provided salesChannelId "invalidSalesChannelId" is invalid.', '/') . '\z/');
        $this->createController()->disputeList(new Request(['salesChannelId' => 'invalidSalesChannelId']));
    }

    public function testDisputeListValidDisputeStateFilter(): void
    {
        $disputeResource = $this->createMock(DisputeResource::class);
        $disputeResource->expects($this->once())
            ->method('list')
            ->with(null, Item::DISPUTE_STATE_RESOLVED)
            ->willReturn((new Disputes())->assign(GetDisputesList::get()));

        $response = (new DisputeController($disputeResource))->disputeList(new Request(['disputeStateFilter' => Item::DISPUTE_STATE_RESOLVED]));

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testDisputeListInvalidDisputeStateFilter(): void
    {
        $this->expectException(RoutingException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The parameter "disputeStateFilter" is invalid.', '/') . '\z/');
        $this->createController()->disputeList(new Request(['disputeStateFilter' => Item::DISPUTE_STATE_RESOLVED . ',InvalidState']));
    }

    public function testDisputeDetailsReturnTheRequestedDispute(): void
    {
        $response = $this->createController()->disputeDetails(GetDispute::ID, new Request());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $content = $response->getContent();
        static::assertNotFalse($content);
        $data = \json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('dispute_id', $data);
        static::assertSame(GetDispute::ID, $data['dispute_id']);
    }

    private function createController(): DisputeController
    {
        $disputeResource = static::createStub(DisputeResource::class);
        $disputeResource->method('list')->willReturn((new Disputes())->assign(GetDisputesList::get()));
        $disputeResource->method('get')->willReturn((new Item())->assign(GetDispute::get()));

        return new DisputeController($disputeResource);
    }
}
