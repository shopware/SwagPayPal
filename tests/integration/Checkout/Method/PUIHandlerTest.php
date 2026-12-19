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
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Swag\PayPal\Checkout\Payment\Method\PUIHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\PUI\Exception\MissingBirthdayException;
use Swag\PayPal\Checkout\PUI\Service\PUICustomerDataService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\OrdersApi\Builder\PUIOrderBuilder;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
use Swag\PayPal\Test\Helper\ServicesTrait;
use Swag\PayPal\Test\Helper\StateMachineStateTrait;
use Swag\PayPal\Test\Integration\Helper\FullCheckoutTrait;
use Swag\PayPal\Test\Integration\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CreateOrderPUI;
use Swag\PayPal\Test\Mock\PayPalSDK\ApiContextFactoryMock;
use Swag\PayPal\Test\Mock\PayPalSDK\GatewayTestBehaviour;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
#[Package('checkout')]
class PUIHandlerTest extends TestCase
{
    use FullCheckoutTrait;
    use GatewayTestBehaviour;
    use IntegrationTestBehaviour;
    use OrderTransactionTrait;
    use PayPalLogTrait;
    use ServicesTrait;
    use StateMachineStateTrait;

    public const PAYMENT_SOURCE_INFO_CANNOT_BE_VERIFIED = 'payment_source_info_cannot_be_verified@example.com';
    public const PAYMENT_SOURCE_DECLINED_BY_PROCESSOR = 'payment_source_declined_by_processor@example.com';

    private Session $session;

    public function testPay(): void
    {
        $productId = $this->createProduct();
        $context = $this->registerUser();
        $cart = $this->addToCart($productId, $context);
        $order = $this->placeOrder($cart, $context);
        $this->processPayment(
            $order,
            [
                PUIHandler::PUI_FRAUD_NET_SESSION_ID => Uuid::randomHex(),
                PUICustomerDataService::PUI_CUSTOMER_DATA_PHONE_NUMBER => '+491234956789',
                PUICustomerDataService::PUI_CUSTOMER_DATA_BIRTHDAY => ['year' => 1980, 'month' => 1, 'day' => 1],
            ],
            $context,
            $this->getDefaultConfigData()
        );

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_IN_PROGRESS, $this->getTransactionFromOrder($order)->getId(), $context->getContext());
        $this->assertCustomFields($this->getTransactionFromOrder($order)->getId(), CreateOrderPUI::ID, PartnerAttributionId::PAYPAL_PPCP);
    }

    public function testPayWithMissingCustomerData(): void
    {
        $productId = $this->createProduct();
        $context = $this->registerUser();
        $cart = $this->addToCart($productId, $context);
        $order = $this->placeOrder($cart, $context);

        $this->expectException(MissingBirthdayException::class);
        $this->expectExceptionMessageMatches('/Birthday is required for PUI for customer /');
        $this->processPayment(
            $order,
            [
                PUIHandler::PUI_FRAUD_NET_SESSION_ID => Uuid::randomHex(),
            ],
            $context,
            $this->getDefaultConfigData()
        );
    }

    public function testPayWithMissingFraudnetId(): void
    {
        $productId = $this->createProduct();
        $context = $this->registerUser();
        $cart = $this->addToCart($productId, $context);
        $order = $this->placeOrder($cart, $context);

        try {
            $this->processPayment(
                $order,
                [
                    PUICustomerDataService::PUI_CUSTOMER_DATA_PHONE_NUMBER => '+491234956789',
                    PUICustomerDataService::PUI_CUSTOMER_DATA_BIRTHDAY => ['year' => 1980, 'month' => 1, 'day' => 1],
                ],
                $context,
                $this->getDefaultConfigData()
            );
            static::fail('Expected a PaymentException');
        } catch (PaymentException $e) {
            static::assertMatchesRegularExpression('/\A' . \preg_quote('The synchronous payment process was interrupted due to the following error:' . \PHP_EOL . 'Missing Fraudnet session id', '/') . '\z/', $e->getMessage());
        }

        $record = $this->assertPayPalLogged(
            LogCode::CHECKOUT_PAYMENT_FAILED,
            Level::Error,
            [Log::ORDER_TRANSACTION_ID => $order->getTransactions()?->first()?->getId()],
            'Could not complete the payment of order transaction {orderTransactionId}: {errorCode}, the payment status of the order is now Failed',
        );
        static::assertSame(PaymentException::class, $record->context[Log::EXCEPTION]['class'] ?? null);
    }

    public function testPayWithInvalidSettingsException(): void
    {
        $productId = $this->createProduct();
        $context = $this->registerUser();
        $cart = $this->addToCart($productId, $context);
        $order = $this->placeOrder($cart, $context);

        $this->expectException(PayPalSettingsInvalidException::class);
        $this->processPayment(
            $order,
            [
                PUIHandler::PUI_FRAUD_NET_SESSION_ID => Uuid::randomHex(),
                PUICustomerDataService::PUI_CUSTOMER_DATA_PHONE_NUMBER => '+491234956789',
                PUICustomerDataService::PUI_CUSTOMER_DATA_BIRTHDAY => ['year' => 1980, 'month' => 1, 'day' => 1],
            ],
            $context,
            []
        );
    }

    public function testPayWithPaymentDeclinedByProcessor(): void
    {
        $productId = $this->createProduct();
        $context = $this->registerUser(self::PAYMENT_SOURCE_DECLINED_BY_PROCESSOR);
        $cart = $this->addToCart($productId, $context);
        $order = $this->placeOrder($cart, $context);

        static::expectExceptionMessageMatches('/\A' . \preg_quote('The error "UNPROCESSABLE_ENTITY" occurred with the following message: The requested action could not be performed, semantically incorrect, or failed business validation. | [PAYMENT_SOURCE_DECLINED_BY_PROCESSOR] The provided payment source is declined by the processor. Please try again with a different payment source by creating a new order.', '/') . '\z/');

        $this->processPayment(
            $order,
            [
                PUIHandler::PUI_FRAUD_NET_SESSION_ID => Uuid::randomHex(),
                PUICustomerDataService::PUI_CUSTOMER_DATA_PHONE_NUMBER => '+491234956789',
                PUICustomerDataService::PUI_CUSTOMER_DATA_BIRTHDAY => ['year' => 1980, 'month' => 1, 'day' => 1],
            ],
            $context,
            $this->getDefaultConfigData()
        );
    }

    public function testPayWithPaymentInfoCannotBeVerified(): void
    {
        $productId = $this->createProduct();
        $context = $this->registerUser(self::PAYMENT_SOURCE_INFO_CANNOT_BE_VERIFIED);
        $cart = $this->addToCart($productId, $context);
        $order = $this->placeOrder($cart, $context);

        static::expectExceptionMessageMatches('/\A' . \preg_quote('The error "UNPROCESSABLE_ENTITY" occurred with the following message: The requested action could not be performed, semantically incorrect, or failed business validation. | [PAYMENT_SOURCE_INFO_CANNOT_BE_VERIFIED] The combination of the payment_source name, billing address, shipping name and shipping address could not be verified. Please correct this information and try again by creating a new order.', '/') . '\z/');

        $this->processPayment(
            $order,
            [
                PUIHandler::PUI_FRAUD_NET_SESSION_ID => Uuid::randomHex(),
                PUICustomerDataService::PUI_CUSTOMER_DATA_PHONE_NUMBER => '+491234956789',
                PUICustomerDataService::PUI_CUSTOMER_DATA_BIRTHDAY => ['year' => 1980, 'month' => 1, 'day' => 1],
            ],
            $context,
            $this->getDefaultConfigData()
        );
    }

    private function processPayment(OrderEntity $order, array $requestData, SalesChannelContext $context, array $settings): void
    {
        $systemConfig = $this->createSystemConfigServiceMock($settings);
        $orderResource = new OrderResource(self::orderGateway(), new ApiContextFactoryMock(), new NullLogger());

        $criteria = new Criteria([$order->getId()]);
        $criteria->getAssociation('transactions')->addSorting(new FieldSorting('createdAt'));

        /** @var EntityRepository $orderRepository */
        $orderRepository = $this->getContainer()->get('order.repository');
        /** @var OrderEntity|null $order */
        $order = $orderRepository->search($criteria, $context->getContext())->getEntities()->first();
        static::assertNotNull($order);

        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request([], $requestData);
        $request->setSession($this->session);

        $handler = new PUIHandler(
            new SettingsValidationService($systemConfig, new NullLogger(), new TestModeScope()),
            $this->getContainer()->get(StateMachineRegistry::class),
            new OrderExecuteService(
                $orderResource,
                $this->getContainer()->get(OrderTransactionStateHandler::class),
                new OrderNumberPatchBuilder(),
                new NullLogger(),
            ),
            $this->getContainer()->get(OrderPatchService::class),
            $this->getContainer()->get(TransactionDataService::class),
            $orderResource,
            $this->getContainer()->get(VaultTokenService::class),
            $this->getContainer()->get('order_transaction.repository'),
            $this->createPayPalLogger(),
            new TestModeScope(),
            $this->getContainer()->get(PUIOrderBuilder::class),
            $this->getContainer()->get(PUICustomerDataService::class),
        );

        $transactions = $order->getTransactions();
        $transaction = $transactions ? $transactions->last() : null;
        static::assertNotNull($transaction);
        $struct = new PaymentTransactionStruct($transaction->getId(), 'http://return.url');
        $handler->pay($request, $struct, $context->getContext(), null);
    }

    private function assertCustomFields(string $orderTransactionId, string $orderId, string $attributionId): void
    {
        /** @var EntityRepository $orderTransactionRepo */
        $orderTransactionRepo = $this->getContainer()->get('order_transaction.repository');
        /** @var OrderTransactionEntity|null $orderTransaction */
        $orderTransaction = $orderTransactionRepo->search(new Criteria([$orderTransactionId]), Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($orderTransaction);

        static::assertSame($orderId, $orderTransaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID));
        static::assertSame($attributionId, $orderTransaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_PARTNER_ATTRIBUTION_ID));
    }

    private function getTransactionFromOrder(OrderEntity $order): OrderTransactionEntity
    {
        $transactions = $order->getTransactions();
        static::assertNotNull($transactions);

        $transaction = $transactions->last();
        static::assertNotNull($transaction);

        return $transaction;
    }
}
