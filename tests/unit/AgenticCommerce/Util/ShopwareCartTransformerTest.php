<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\AgenticCommerce\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItemFactoryHandler\ProductLineItemFactory;
use Shopware\Core\Checkout\Cart\LineItemFactoryHandler\PromotionLineItemFactory;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateCollection;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryDefinition;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\Salutation\SalutationCollection;
use Shopware\Core\System\Salutation\SalutationDefinition;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\AgenticCommerce\V1\Coupon;
use Shopware\PayPalSDK\Struct\AgenticCommerce\V1\PayPalCart;
use Swag\PayPal\AgenticCommerce\Exception\AgentException;
use Swag\PayPal\AgenticCommerce\Util\ShopwareCartTransformer;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ShopwareCartTransformer::class)]
class ShopwareCartTransformerTest extends TestCase
{
    public function testExtractCustomerData(): void
    {
        $overallRandomId = Uuid::randomHex();
        $idResult = new IdSearchResult(1, [$overallRandomId => ['primaryKey' => $overallRandomId, 'data' => []]], new Criteria(), Context::createDefaultContext());

        $caId = Uuid::randomHex();
        $state1 = new CountryStateEntity();
        $state1->setId($caId);
        $state1->setShortCode('CA');

        $nyId = Uuid::randomHex();
        $state2 = new CountryStateEntity();
        $state2->setId($nyId);
        $state2->setShortCode('US-NY');

        $country1 = new CountryEntity();
        $country1->setId($overallRandomId);
        $country1->setStates(new CountryStateCollection([$state1]));
        $country2 = new CountryEntity();
        $country2->setId($overallRandomId);
        $country2->setStates(new CountryStateCollection([$state2]));

        $salesChannelRepository = static::createStub(SalesChannelRepository::class);
        $salesChannelRepository
            ->method('search')
            ->willReturnOnConsecutiveCalls(
                new EntitySearchResult(CountryDefinition::ENTITY_NAME, 1, new CountryCollection([$country1]), null, new Criteria(), Context::createDefaultContext()),
                new EntitySearchResult(CountryDefinition::ENTITY_NAME, 1, new CountryCollection([$country2]), null, new Criteria(), Context::createDefaultContext())
            );

        /** @var StaticEntityRepository<SalutationCollection> $salutationRepository */
        $salutationRepository = new StaticEntityRepository([$idResult, $idResult], new SalutationDefinition());

        /** @var StaticEntityRepository<CustomerGroupCollection> $customerGroupRepository */
        $customerGroupRepository = new StaticEntityRepository([$idResult], new CustomerGroupDefinition());

        $transformer = new ShopwareCartTransformer(
            $salesChannelRepository,
            $salutationRepository,
            $customerGroupRepository,
            static::createStub(ProductLineItemFactory::class),
            static::createStub(PromotionLineItemFactory::class),
        );

        $customerData = $transformer->extractCustomerData((new PayPalCart())->assign(self::requestCustomerData()), $overallRandomId, Generator::generateSalesChannelContext());

        static::assertSame('John', $customerData['firstName']);
        static::assertSame('Smith', $customerData['lastName']);
        static::assertSame('john.smith@example.com', $customerData['email']);
        static::assertSame('john.smith@example.com', $customerData['email']);
        static::assertSame($overallRandomId, $customerData['salesChannelId']);
        static::assertSame($overallRandomId, $customerData['groupId']);
        static::assertSame($overallRandomId, $customerData['shippingAddress']['salutationId']);
        static::assertSame($overallRandomId, $customerData['shippingAddress']['countryId']);
        static::assertSame($caId, $customerData['shippingAddress']['countryStateId']);
        static::assertArrayHasKey('billingAddress', $customerData);
        static::assertSame($overallRandomId, $customerData['billingAddress']['salutationId']);
        static::assertSame($overallRandomId, $customerData['billingAddress']['countryId']);
        static::assertSame($nyId, $customerData['billingAddress']['countryStateId']);

        static::assertSame('John', $customerData['shippingAddress']['firstName']);
        static::assertSame('Smith', $customerData['shippingAddress']['lastName']);
        static::assertSame('12345', $customerData['shippingAddress']['zipcode']);
        static::assertSame('San Jose', $customerData['shippingAddress']['city']);
        static::assertSame('123 Main Street', $customerData['shippingAddress']['street']);
        static::assertSame('Apt 4B', $customerData['shippingAddress']['additionalAddressLine1']);
        static::assertSame('+1 12345-6789', $customerData['shippingAddress']['phoneNumber']);

        static::assertSame('John', $customerData['billingAddress']['firstName']);
        static::assertSame('Smith', $customerData['billingAddress']['lastName']);
        static::assertSame('10001', $customerData['billingAddress']['zipcode']);
        static::assertSame('New York', $customerData['billingAddress']['city']);
        static::assertSame('456 Payment Boulevard', $customerData['billingAddress']['street']);
        static::assertSame('Suite 789', $customerData['billingAddress']['additionalAddressLine1']);
        static::assertSame('+1 12345-6789', $customerData['billingAddress']['phoneNumber']);
        static::assertTrue($customerData['guest']);
    }

    public function testExtractCustomerDataNoCountryCodeFound(): void
    {
        $exception = AgentException::requiredFieldInvalid('address.countryCode', 'Country not found');

        $this->expectException($exception::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote($exception->getMessage(), '/') . '\z/');

        /** @var StaticEntityRepository<SalutationCollection> $salutationRepository */
        $salutationRepository = new StaticEntityRepository([], new SalutationDefinition());

        /** @var StaticEntityRepository<CustomerGroupCollection> $customerGroupRepository */
        $customerGroupRepository = new StaticEntityRepository([[]], new CustomerGroupDefinition());

        $transformer = new ShopwareCartTransformer(
            static::createStub(SalesChannelRepository::class),
            $salutationRepository,
            $customerGroupRepository,
            static::createStub(ProductLineItemFactory::class),
            static::createStub(PromotionLineItemFactory::class),
        );

        $transformer->extractCustomerData((new PayPalCart())->assign(self::requestCustomerData()), Uuid::randomHex(), Generator::generateSalesChannelContext());
    }

    public function testGetLineItems(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $itemId = Uuid::randomHex();
        $productFactory = static::createStub(ProductLineItemFactory::class);
        $productFactory
            ->method('create')
            ->willReturnCallback(static function (array $data) use ($itemId): LineItem {
                static::assertSame(['id' => $itemId, 'quantity' => 2], $data);

                return new LineItem($itemId, LineItem::PRODUCT_LINE_ITEM_TYPE, $itemId, 2);
            });

        $promotionId = Uuid::randomHex();
        $promotionFactory = $this->createMock(PromotionLineItemFactory::class);
        $promotionFactory
            ->expects($this->once())
            ->method('create')
            ->with(['referencedId' => 'some-code'], $salesChannelContext)
            ->willReturn(new LineItem($promotionId, LineItem::PROMOTION_LINE_ITEM_TYPE, 'some-code'));

        /** @var StaticEntityRepository<SalutationCollection> $salutationRepository */
        $salutationRepository = new StaticEntityRepository([], new SalutationDefinition());

        /** @var StaticEntityRepository<CustomerGroupCollection> $customerGroupRepository */
        $customerGroupRepository = new StaticEntityRepository([], new CustomerGroupDefinition());

        $transformer = new ShopwareCartTransformer(
            static::createStub(SalesChannelRepository::class),
            $salutationRepository,
            $customerGroupRepository,
            $productFactory,
            $promotionFactory,
        );

        $data = [
            'items' => [
                ['variant_id' => $itemId, 'quantity' => 2],
            ],
            'coupons' => [
                ['action' => Coupon::APPLY, 'code' => 'some-code'],
            ],
        ];

        $lineItems = $transformer->getLineItems((new PayPalCart())->assign($data), $salesChannelContext);
        static::assertCount(2, $lineItems);

        static::assertSame($itemId, $lineItems[0]->getId());
        static::assertSame(2, $lineItems[0]->getQuantity());
        static::assertSame(LineItem::PRODUCT_LINE_ITEM_TYPE, $lineItems[0]->getType());

        static::assertSame($promotionId, $lineItems[1]->getId());
        static::assertSame('some-code', $lineItems[1]->getReferencedId());
        static::assertSame(LineItem::PROMOTION_LINE_ITEM_TYPE, $lineItems[1]->getType());
    }

    private static function requestCustomerData(): array
    {
        return [
            'customer' => [
                'name' => [
                    'given_name' => 'John',
                    'surname' => 'Smith',
                ],
                'email_address' => 'john.smith@example.com',
                'phone' => [
                    'country_code' => '1',
                    'national_number' => '12345',
                    'extension_number' => '6789',
                ],
            ],
            'shipping_address' => [
                'address_line_1' => '123 Main Street',
                'address_line_2' => 'Apt 4B',
                'admin_area_2' => 'San Jose',
                'admin_area_1' => 'CA',
                'postal_code' => '12345',
                'country_code' => 'US',
            ],
            'billing_address' => [
                'address_line_1' => '456 Payment Boulevard',
                'address_line_2' => 'Suite 789',
                'admin_area_2' => 'New York',
                'admin_area_1' => 'NY',
                'postal_code' => '10001',
                'country_code' => 'US',
            ],
        ];
    }
}
