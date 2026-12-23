<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Handler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStructFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Card;
use Shopware\PayPalSDK\Struct\V3\PaymentToken;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Webhook\Exception\WebhookOrderTransactionInvalidIdException;
use Swag\PayPal\Webhook\Handler\VaultPaymentTokenCreated;
use Swag\PayPal\Webhook\WebhookEnvironment;
use Swag\PayPal\Webhook\WebhookEventTypes;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(VaultPaymentTokenCreated::class)]
class VaultPaymentTokenCreatedTest extends TestCase
{
    public function testGetEventType(): void
    {
        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepository */
        $orderTransactionRepository = new StaticEntityRepository([], new OrderTransactionDefinition());

        $handler = new VaultPaymentTokenCreated(
            $orderTransactionRepository,
            static::createStub(OrderTransactionStateHandler::class),
            static::createStub(VaultTokenService::class),
            static::createStub(PaymentTransactionStructFactory::class),
            static::createStub(OrderResource::class),
            new TestModeScope(),
        );

        static::assertSame(WebhookEventTypes::VAULT_PAYMENT_TOKEN_CREATED, $handler->getEventType());
    }

    public function testInvokeSavesTheVaultTokenOfTheCardOfThePayPalOrder(): void
    {
        $context = Context::createDefaultContext();

        $card = new Card();
        $order = new OrderEntity();
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('orderTransactionId');
        $orderTransaction->setOrder($order);
        $order->setSalesChannelId('salesChannelId');
        $struct = new PaymentTransactionStruct($orderTransaction->getId());

        $payPalOrder = new Order();
        $payPalOrder->assign(['payment_source' => ['card' => $card]]);

        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->with($struct, $orderTransaction, $card, 'customerId', $context);
        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([static function (Criteria $criteria) use ($orderTransaction): OrderTransactionCollection {
            static::assertCount(1, $criteria->getFilters());
            $filter = $criteria->getFilters()[0];
            static::assertInstanceOf(EqualsFilter::class, $filter);
            static::assertSame('customFields.' . SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID, $filter->getField());
            static::assertSame('00D91479YH268914P', $filter->getValue());

            return new OrderTransactionCollection([$orderTransaction]);
        }]);
        $paymentTransactionStructFactory = $this->createMock(PaymentTransactionStructFactory::class);
        $paymentTransactionStructFactory
            ->expects($this->once())
            ->method('build')
            ->with($orderTransaction->getId(), $context)
            ->willReturn($struct);
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->with('00D91479YH268914P', 'salesChannelId')
            ->willReturn($payPalOrder);

        $webhook = new Event();
        $webhook->assign($this->getResourceFixture());

        $handler = new VaultPaymentTokenCreated(
            $orderTransactionRepo,
            static::createStub(OrderTransactionStateHandler::class),
            $vaultTokenService,
            $paymentTransactionStructFactory,
            $orderResource,
            new TestModeScope(),
        );

        $handler->invoke($webhook, $context);

        static::assertSame('2s74054860464102r', $card->getAttributes()?->getVault()?->getId());
        static::assertSame('PCIUEjnlWD', $card->getAttributes()->getVault()->getCustomer()?->getId());
    }

    public function testInvokeForATestOrderRunsInTestMode(): void
    {
        $testModeScope = new TestModeScope();

        $order = TestOrderFactory::createOrder();
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $order->setSalesChannelId('salesChannelId');
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('orderTransactionId');
        $orderTransaction->setOrder($order);

        $payPalOrder = new Order();
        $payPalOrder->assign(['payment_source' => ['card' => new Card()]]);

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function () use ($testModeScope, $payPalOrder): Order {
                static::assertTrue($testModeScope->isActive(), 'The PayPal order of a test order must be fetched from the sandbox');

                return $payPalOrder;
            });
        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService
            ->expects($this->once())
            ->method('saveToken')
            ->willReturnCallback(static function () use ($testModeScope): void {
                // keeps the sandbox token away from the customer's saved payment methods
                static::assertTrue($testModeScope->isActive());
            });
        $paymentTransactionStructFactory = static::createStub(PaymentTransactionStructFactory::class);
        $paymentTransactionStructFactory->method('build')->willReturn(new PaymentTransactionStruct($orderTransaction->getId()));
        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([new OrderTransactionCollection([$orderTransaction])]);

        $webhook = new Event();
        $webhook->assign($this->getResourceFixture());

        $handler = new VaultPaymentTokenCreated(
            $orderTransactionRepo,
            static::createStub(OrderTransactionStateHandler::class),
            $vaultTokenService,
            $paymentTransactionStructFactory,
            $orderResource,
            $testModeScope,
        );

        $handler->invoke($webhook, Context::createDefaultContext());

        static::assertFalse($testModeScope->isActive());
    }

    #[DataProvider('provideEventsOfAnotherWebhook')]
    public function testInvokeIgnoresTheEventOfAnotherWebhook(bool $testOrder, WebhookEnvironment $environment, string $reason): void
    {
        $order = TestOrderFactory::createOrder($testOrder);
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('orderTransactionId');
        $orderTransaction->setOrder($order);
        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([new OrderTransactionCollection([$orderTransaction])]);

        // without the PayPal order there's no token to save
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->expects($this->never())->method('get');

        $webhook = new Event();
        $webhook->assign($this->getResourceFixture());
        $context = Context::createDefaultContext();
        $context->addExtension(WebhookEnvironment::EXTENSION_NAME, $environment);

        $handler = new VaultPaymentTokenCreated(
            $orderTransactionRepo,
            static::createStub(OrderTransactionStateHandler::class),
            static::createStub(VaultTokenService::class),
            static::createStub(PaymentTransactionStructFactory::class),
            $orderResource,
            new TestModeScope(),
        );

        $this->expectExceptionObject(new WebhookOrderTransactionInvalidIdException('"orderTransactionId": ' . $reason, WebhookEventTypes::VAULT_PAYMENT_TOKEN_CREATED));
        $handler->invoke($webhook, $context);
    }

    /**
     * @return iterable<string, array{bool, WebhookEnvironment, string}>
     */
    public static function provideEventsOfAnotherWebhook(): iterable
    {
        yield 'live order, sandbox webhook' => [false, new WebhookEnvironment(true, true), 'the sandbox webhook only updates test orders'];
        yield 'test order, live webhook' => [true, new WebhookEnvironment(false, false), 'a test order only takes events from the PayPal sandbox'];
    }

    public function testInvokeWithoutPayPalOrderId(): void
    {
        $context = Context::createDefaultContext();

        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService
            ->expects($this->never())
            ->method('saveToken');

        $webhook = new Event();
        $webhook->assign($this->getResourceFixture());
        $resource = $webhook->getResource();
        static::assertInstanceOf(PaymentToken::class, $resource);
        $resource->setMetadata(null);

        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([]);

        $handler = new VaultPaymentTokenCreated(
            $orderTransactionRepo,
            static::createStub(OrderTransactionStateHandler::class),
            $vaultTokenService,
            static::createStub(PaymentTransactionStructFactory::class),
            static::createStub(OrderResource::class),
            new TestModeScope(),
        );

        $handler->invoke($webhook, $context);
    }

    public function testInvokeWithoutMatchingOrder(): void
    {
        $context = Context::createDefaultContext();

        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService
            ->expects($this->never())
            ->method('saveToken');

        $webhook = new Event();
        $webhook->assign($this->getResourceFixture());

        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([new OrderTransactionCollection()]);

        $handler = new VaultPaymentTokenCreated(
            $orderTransactionRepo,
            static::createStub(OrderTransactionStateHandler::class),
            $vaultTokenService,
            static::createStub(PaymentTransactionStructFactory::class),
            static::createStub(OrderResource::class),
            new TestModeScope(),
        );

        $handler->invoke($webhook, $context);
    }

    public function testInvokeWithoutCustomerId(): void
    {
        $context = Context::createDefaultContext();

        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService
            ->expects($this->never())
            ->method('saveToken');

        $order = new OrderEntity();
        $orderCustomer = new OrderCustomerEntity();
        $order->setOrderCustomer($orderCustomer);
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('orderTransactionId');
        $orderTransaction->setOrder($order);

        $webhook = new Event();
        $webhook->assign($this->getResourceFixture());

        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([new OrderTransactionCollection([$orderTransaction])]);

        $handler = new VaultPaymentTokenCreated(
            $orderTransactionRepo,
            static::createStub(OrderTransactionStateHandler::class),
            $vaultTokenService,
            static::createStub(PaymentTransactionStructFactory::class),
            static::createStub(OrderResource::class),
            new TestModeScope(),
        );

        $handler->invoke($webhook, $context);
    }

    public function testInvokeWithoutVaultablePaymentSource(): void
    {
        $context = Context::createDefaultContext();

        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService
            ->expects($this->never())
            ->method('saveToken');

        $order = new OrderEntity();
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setCustomerId('customerId');
        $order->setOrderCustomer($orderCustomer);
        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId('orderTransactionId');
        $orderTransaction->setOrder($order);
        $order->setSalesChannelId('salesChannelId');
        $struct = new PaymentTransactionStruct($orderTransaction->getId());

        $webhook = new Event();
        $webhook->assign($this->getResourceFixture());

        $paymentTransactionStructFactory = $this->createMock(PaymentTransactionStructFactory::class);
        $paymentTransactionStructFactory
            ->expects($this->once())
            ->method('build')
            ->with($orderTransaction->getId(), $context)
            ->willReturn($struct);
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->with('00D91479YH268914P', 'salesChannelId')
            ->willReturn(new Order());

        /** @var StaticEntityRepository<OrderTransactionCollection> $orderTransactionRepo */
        $orderTransactionRepo = new StaticEntityRepository([new OrderTransactionCollection([$orderTransaction])]);

        $handler = new VaultPaymentTokenCreated(
            $orderTransactionRepo,
            static::createStub(OrderTransactionStateHandler::class),
            $vaultTokenService,
            $paymentTransactionStructFactory,
            $orderResource,
            new TestModeScope(),
        );

        $handler->invoke($webhook, $context);
    }

    private function getResourceFixture(): array
    {
        return [
            'id' => 'WH-11J22278B8396011J-3A783786PX1819045',
            'event_version' => '1.0',
            'create_time' => '2024-02-15T08:57:10.918Z',
            'resource_type' => 'payment_token',
            'resource_version' => '3.0',
            'event_type' => 'VAULT.PAYMENT-TOKEN.CREATED',
            'summary' => 'A payment token has been created.',
            'resource' => [
                'metadata' => [
                    'order_id' => '00D91479YH268914P',
                ],
                'time_created' => '2024-02-15T00:56:38.367PST',
                'links' => [
                    [
                        'href' => 'https://api.sandbox.paypal.com/v3/vault/payment-tokens/2s74054860464102r',
                        'rel' => 'self',
                        'method' => 'GET',
                        'encType' => 'application/json',
                    ],
                    [
                        'href' => 'https://api.sandbox.paypal.com/v3/vault/payment-tokens/2s74054860464102r',
                        'rel' => 'delete',
                        'method' => 'DELETE',
                        'encType' => 'application/json',
                    ],
                ],
                'id' => '2s74054860464102r',
                'payment_source' => [
                    'card' => [
                        'name' => 'Fritz von Berlichingen',
                        'last_digits' => '1091',
                        'brand' => 'VISA',
                        'expiry' => '2025-12',
                        'billing_address' => [
                            'address_line_1' => 'Albert-Einstein-Ring 2-6',
                            'address_line_2' => 'PayPal',
                            'admin_area_2' => 'Kleinmachnow',
                            'admin_area_1' => 'Brandenburg',
                            'postal_code' => '14532',
                            'country_code' => 'DE',
                        ],
                        'verification_status' => 'VERIFIED',
                        'verification' => [
                            'network_transaction_id' => '100018666069163',
                            'time' => '2024-02-15T00:56:37Z',
                            'amount' => [
                                'currency_code' => 'EUR',
                                'value' => '0.00',
                            ],
                            'processor_response' => [
                                'avs_code' => 'Y',
                                'cvv_code' => 'M',
                                'response_code' => '0000',
                            ],
                            'three_d_secure' => [
                                'type' => 'THREE_DS_AUTHENTICATION',
                                'eci_flag' => 'FULLY_AUTHENTICATED_TRANSACTION',
                                'card_brand' => 'VISA',
                                'enrolled' => 'Y',
                                'pares_status' => 'Y',
                            ],
                        ],
                    ],
                ],
                'customer' => [
                    'id' => 'PCIUEjnlWD',
                ],
            ],
            'links' => [
                [
                    'href' => 'https://api.sandbox.paypal.com/v1/notifications/webhooks-events/WH-11J22278B8396011J-3A783786PX1819045',
                    'rel' => 'self',
                    'method' => 'GET',
                ],
                [
                    'href' => 'https://api.sandbox.paypal.com/v1/notifications/webhooks-events/WH-11J22278B8396011J-3A783786PX1819045/resend',
                    'rel' => 'resend',
                    'method' => 'POST',
                ],
            ],
        ];
    }
}
