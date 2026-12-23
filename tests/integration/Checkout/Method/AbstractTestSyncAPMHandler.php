<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Method;

use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\PluginCollection;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Patch as PatchV2;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Checkout\Exception\OrderFailedException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenCollection;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenDefinition;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\OrdersApi\Builder\Util\AmountProvider;
use Swag\PayPal\OrdersApi\Builder\Util\CustomIdProvider;
use Swag\PayPal\OrdersApi\Builder\Util\ItemListProvider;
use Swag\PayPal\OrdersApi\Builder\Util\PurchaseUnitProvider;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder;
use Swag\PayPal\OrdersApi\Patch\PurchaseUnitPatchBuilder;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Integration\Helper\SalesChannelContextTrait;
use Swag\PayPal\Test\Integration\Helper\ServicesTrait;
use Swag\PayPal\Test\Unit\_fixtures\ConstantsForTesting;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\AuthorizeOrderAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\AuthorizeOrderDenied;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CaptureOrderDeclined;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderAuthorization;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
abstract class AbstractTestSyncAPMHandler extends TestCase
{
    use IntegrationTestBehaviour;
    use OrderTransactionTrait;
    use PayPalLogTrait;
    use SalesChannelContextTrait;
    use ServicesTrait;

    protected EntityRepository $orderTransactionRepo;

    protected StateMachineRegistry $stateMachineRegistry;

    /**
     * @var list<array<mixed>>
     */
    private array $sentPatches = [];

    protected function setUp(): void
    {
        $this->orderTransactionRepo = $this->getContainer()->get(OrderTransactionDefinition::ENTITY_NAME . '.repository');
        $this->stateMachineRegistry = $this->getContainer()->get(StateMachineRegistry::class);
    }

    public function testPayCapture(): void
    {
        $handler = $this->createPaymentHandler($this->getDefaultConfigData(), $this->createOrderResource(GetOrderCapture::get(), CaptureOrderCapture::get()));

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $handler->pay($this->createRequest(GetOrderCapture::ID), $paymentTransaction, Context::createDefaultContext(), null);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_PAID, $transactionId, Context::createDefaultContext());
        $this->assertCustomFields($transactionId, Context::createDefaultContext(), GetOrderCapture::ID, PartnerAttributionId::PAYPAL_PPCP, CaptureOrderCapture::CAPTURE_ID);
        $this->assertPatchData($transactionId);

        $this->assertPayPalLogged(LogCode::CHECKOUT_PAYMENT_CAPTURED, Level::Info, [
            Log::ORDER_TRANSACTION_ID => $transactionId,
            Log::PAYPAL_ORDER_ID => CaptureOrderCapture::ID,
            Log::CAPTURE_ID => CaptureOrderCapture::CAPTURE_ID,
            Log::CAPTURE_STATUS => 'COMPLETED',
        ]);
        $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYMENT_FAILED);
    }

    public function testPayCaptureDeclined(): void
    {
        $handler = $this->createPaymentHandler(
            $this->getDefaultConfigData(),
            $this->createOrderResource([...GetOrderCapture::get(), 'id' => CaptureOrderDeclined::ID], CaptureOrderDeclined::get()),
        );

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $this->expectException(OrderFailedException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Order "%s" failed', CaptureOrderDeclined::ID), '/') . '\z/');
        try {
            $handler->pay($this->createRequest(CaptureOrderDeclined::ID), $paymentTransaction, Context::createDefaultContext(), null);
        } finally {
            $record = $this->assertPayPalLogged(LogCode::CHECKOUT_PAYMENT_DECLINED, Level::Notice, [
                Log::ORDER_TRANSACTION_ID => $transactionId,
                Log::PAYPAL_ORDER_ID => CaptureOrderDeclined::ID,
            ]);
            static::assertNotSame('unknown', $record->context[Log::ORDER_NUMBER] ?? null);
            static::assertSame(OrderFailedException::class, $record->context[Log::EXCEPTION]['class'] ?? null);
            static::assertSame(ConstantsV2::ORDER_CAPTURE_DECLINED, $record->context[Log::EXCEPTION]['parameters']['status'] ?? null);
            $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYMENT_FAILED);
            $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYMENT_CAPTURED);
        }
    }

    public function testPayAuthorize(): void
    {
        $handler = $this->createPaymentHandler($this->getDefaultConfigData(), $this->createOrderResource(GetOrderAuthorization::get(), AuthorizeOrderAuthorization::get()));

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $handler->pay($this->createRequest(GetOrderAuthorization::ID), $paymentTransaction, Context::createDefaultContext(), null);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_AUTHORIZED, $transactionId, Context::createDefaultContext());
        $this->assertCustomFields($transactionId, Context::createDefaultContext(), GetOrderAuthorization::ID, PartnerAttributionId::PAYPAL_PPCP, GetAuthorization::ID);
        $this->assertPatchData($transactionId);
    }

    public function testPayAuthorizeDenied(): void
    {
        $handler = $this->createPaymentHandler(
            $this->getDefaultConfigData(),
            $this->createOrderResource([...GetOrderAuthorization::get(), 'id' => AuthorizeOrderDenied::ID], AuthorizeOrderDenied::get()),
        );

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $this->expectException(OrderFailedException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote(\sprintf('Order "%s" failed', AuthorizeOrderDenied::ID), '/') . '\z/');
        try {
            $handler->pay($this->createRequest(AuthorizeOrderDenied::ID), $paymentTransaction, Context::createDefaultContext(), null);
        } finally {
            $record = $this->assertPayPalLogged(LogCode::CHECKOUT_PAYMENT_DECLINED, Level::Notice, [Log::ORDER_TRANSACTION_ID => $transactionId]);
            static::assertSame(ConstantsV2::ORDER_AUTHORIZATION_DENIED, $record->context[Log::EXCEPTION]['parameters']['status'] ?? null);
            $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYMENT_AUTHORIZED);
        }
    }

    public function testPayWithExceptionDuringPayPalCommunication(): void
    {
        $exception = new PayPalApiException('UNPROCESSABLE_ENTITY', 'The instrument was declined', Response::HTTP_UNPROCESSABLE_ENTITY, 'INSTRUMENT_DECLINED');
        $handler = $this->createPaymentHandler($this->getDefaultConfigData(), $this->createOrderResource(GetOrderCapture::get(), $exception));

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $this->expectExceptionObject($exception);
        try {
            $handler->pay($this->createRequest(GetOrderCapture::ID), $paymentTransaction, Context::createDefaultContext(), null);
        } finally {
            $this->assertPayPalLogged(LogCode::CHECKOUT_PAYMENT_DECLINED, Level::Notice, [Log::ORDER_TRANSACTION_ID => $transactionId]);
            $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYMENT_FAILED);
        }
    }

    public function testPayWithInvalidSettingsException(): void
    {
        $handler = $this->createPaymentHandler();
        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $this->expectException(PayPalSettingsInvalidException::class);
        $handler->pay($this->createRequest(GetOrderCapture::ID), $paymentTransaction, Context::createDefaultContext(), null);
    }

    public function testPayWithoutValidOrderId(): void
    {
        $handler = $this->createPaymentHandler($this->getDefaultConfigData());
        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());

        $paymentTransaction = new PaymentTransactionStruct($transactionId);
        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('PayPal Order ID does not exist in the request. The payment method ' . $handler::class . ' requires a prepared PayPal order.', '/') . '\z/');
        $handler->pay($this->createRequest(), $paymentTransaction, Context::createDefaultContext(), null);
    }

    public function testPayWithDuplicateTransaction(): void
    {
        $handler = $this->createPaymentHandler($this->getDefaultConfigData(), $this->createOrderResource(
            GetOrderCapture::get(),
            new PayPalApiException('UNPROCESSABLE_ENTITY', 'Duplicate invoice ID', Response::HTTP_UNPROCESSABLE_ENTITY, PayPalApiException::ISSUE_DUPLICATE_INVOICE_ID),
            CaptureOrderCapture::get(),
        ));

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $handler->pay($this->createRequest(GetOrderCapture::ID), $paymentTransaction, Context::createDefaultContext(), null);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_PAID, $transactionId, Context::createDefaultContext());
        $this->assertCustomFields($transactionId, Context::createDefaultContext(), GetOrderCapture::ID, PartnerAttributionId::PAYPAL_PPCP, CaptureOrderCapture::CAPTURE_ID);
        $this->assertPatchData($transactionId, true);
    }

    public function assertPatchData(string $orderTransactionId, bool $isDuplicateTransaction = false): void
    {
        $patches = \end($this->sentPatches);
        static::assertIsArray($patches);
        static::assertCount(1, $patches);
        $patch = $patches[0];

        static::assertInstanceOf(PatchV2::class, $patch);
        if ($isDuplicateTransaction && $patch->getPath() === '/purchase_units/@reference_id==\'default\'/invoice_id') {
            static::assertSame(PatchV2::OPERATION_REMOVE, $patch->getOp());
        } else {
            $value = $patch->getValue();
            static::assertIsArray($value);
            static::assertSame(ConstantsForTesting::TEST_ORDER_NUMBER, $value['invoice_id']);
            static::assertStringContainsString($orderTransactionId, $value['custom_id']);
            static::assertSame(PatchV2::OPERATION_REPLACE, $patch->getOp());
        }
    }

    /**
     * @return class-string<AbstractPaymentMethodHandler>
     */
    abstract protected function getPaymentHandlerClassName(): string;

    protected function createCustomIdProvider(): CustomIdProvider
    {
        /** @var StaticEntityRepository<PluginCollection> $pluginRepository */
        $pluginRepository = new StaticEntityRepository([new PluginCollection()]);

        return new CustomIdProvider($pluginRepository, 'shopwareVersion');
    }

    protected function createPaymentHandler(array $settings = [], ?OrderResource $orderResource = null): AbstractPaymentMethodHandler
    {
        $systemConfig = $this->createSystemConfigServiceMock($settings);
        $logger = $this->createPayPalLogger();
        $orderResource ??= static::createStub(OrderResource::class);
        $orderTransactionStateHandler = new OrderTransactionStateHandler($this->stateMachineRegistry);

        $handlerClass = $this->getPaymentHandlerClassName();

        /** @var StaticEntityRepository<VaultTokenCollection> $vaultTokenRepository */
        $vaultTokenRepository = new StaticEntityRepository([], new VaultTokenDefinition());

        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $handler = new $handlerClass(
            new SettingsValidationService($systemConfig, new NullLogger(), new TestModeScope()),
            $this->stateMachineRegistry,
            new OrderExecuteService(
                $orderResource,
                $orderTransactionStateHandler,
                new OrderNumberPatchBuilder(),
                $logger
            ),
            new OrderPatchService(
                $systemConfig,
                new PurchaseUnitPatchBuilder(
                    new PurchaseUnitProvider(
                        new AmountProvider(new PriceFormatter()),
                        new AddressProvider(),
                        $this->createCustomIdProvider(),
                        $systemConfig
                    ),
                    new ItemListProvider(
                        new PriceFormatter(),
                        static::createStub(EventDispatcherInterface::class),
                        new NullLogger(),
                    ),
                ),
                $orderResource,
            ),
            new TransactionDataService(
                $this->orderTransactionRepo,
                new CredentialsUtil($systemConfig, new TestModeScope()),
                static::createStub(\Swag\PayPal\Checkout\Payment\Service\OrderTransactionService::class),
            ),
            $orderResource,
            new VaultTokenService(
                $vaultTokenRepository,
                $customerRepository,
                null,
                new TestModeScope(),
            ),
            $this->orderTransactionRepo,
            $logger,
            new TestModeScope(),
            static::createStub(AbstractOrderBuilder::class),
        );

        return $handler;
    }

    protected function createRequest(?string $orderId = null): Request
    {
        return new Request([], [
            AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => $orderId,
        ]);
    }

    protected function assertCustomFields(string $orderTransactionId, Context $context, string $orderId, string $attributionId, ?string $resourceId): void
    {
        $transaction = $this->getTransaction($orderTransactionId, $this->getContainer(), $context);

        static::assertSame($orderId, $transaction?->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID));
        static::assertSame($attributionId, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_PARTNER_ATTRIBUTION_ID));
        static::assertSame($resourceId, $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID));
    }

    /**
     * @param array<string, mixed> $paypalOrder
     * @param array<string, mixed>|PayPalApiException ...$executions the responses to the capture or authorize calls, in order
     */
    private function createOrderResource(array $paypalOrder, array|PayPalApiException ...$executions): OrderResource
    {
        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('get')->willReturnCallback(static function (string $orderId) use ($paypalOrder): Order {
            static::assertSame($paypalOrder['id'], $orderId);

            return (new Order())->assign($paypalOrder);
        });
        $orderResource->method('update')->willReturnCallback(function (array $patches): void {
            $this->sentPatches[] = $patches;
        });
        $execute = static function () use (&$executions): Order {
            $execution = \array_shift($executions);
            static::assertNotNull($execution, 'PayPal order executed more often than expected');
            if ($execution instanceof PayPalApiException) {
                throw $execution;
            }

            return (new Order())->assign($execution);
        };
        $orderResource->method('capture')->willReturnCallback($execute);
        $orderResource->method('authorize')->willReturnCallback($execute);

        return $orderResource;
    }
}
