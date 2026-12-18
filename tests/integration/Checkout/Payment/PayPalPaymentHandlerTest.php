<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Payment;

use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\ConstantsV2;
use Shopware\PayPalSDK\Struct\V2\Common\Link;
use Shopware\PayPalSDK\Struct\V2\Common\LinkCollection;
use Shopware\PayPalSDK\Struct\V2\Order;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\Attributes\Vault;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Common\ExperienceContext;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\Paypal;
use Shopware\PayPalSDK\Struct\V2\PatchCollection;
use Swag\PayPal\Checkout\Payment\Exception\PayerActionRequiredException;
use Swag\PayPal\Checkout\Payment\Method\AbstractPaymentMethodHandler;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\Payment\Service\OrderExecuteService;
use Swag\PayPal\Checkout\Payment\Service\OrderPatchService;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\Payment\Service\VaultTokenService;
use Swag\PayPal\Checkout\SalesChannel\CreateOrderRoute;
use Swag\PayPal\OrdersApi\Builder\AbstractOrderBuilder;
use Swag\PayPal\OrdersApi\Builder\Util\AddressProvider;
use Swag\PayPal\OrdersApi\Builder\Util\AmountProvider;
use Swag\PayPal\OrdersApi\Builder\Util\ItemListProvider;
use Swag\PayPal\OrdersApi\Builder\Util\PurchaseUnitProvider;
use Swag\PayPal\OrdersApi\Patch\OrderNumberPatchBuilder as OrderNumberPatchBuilderV2;
use Swag\PayPal\OrdersApi\Patch\PurchaseUnitPatchBuilder;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Helper\PaymentTransactionTrait;
use Swag\PayPal\Test\Helper\PayPalLogTrait;
use Swag\PayPal\Test\Helper\ServicesTrait;
use Swag\PayPal\Test\Integration\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Integration\Helper\SalesChannelContextTrait;
use Swag\PayPal\Test\Mock\CustomIdProviderMock;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\AuthorizeOrderAuthorization;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CaptureOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CaptureOrderPending;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CreateOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetAuthorization;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetAuthorizedOrderAuthorization;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetCapturedOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetOrderAuthorization;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetOrderCapture;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
class PayPalPaymentHandlerTest extends TestCase
{
    use IntegrationTestBehaviour;
    use OrderTransactionTrait;
    use PaymentTransactionTrait;
    use PayPalLogTrait;
    use SalesChannelContextTrait;
    use ServicesTrait;

    public const PAYER_ID_PAYMENT_INCOMPLETE = 'testPayerIdIncomplete';
    public const PAYER_ID_DUPLICATE_TRANSACTION = 'testPayerIdDuplicateTransaction';
    private const CONFIRMED_APPROVAL_URL = 'https://www.sandbox.paypal.com/checkoutnow?token=' . GetOrderCapture::ID . '&confirmed=1';
    private const RETURN_URL = 'https://example.com/payment/finalize-transaction?_sw_payment_token=testToken';
    private const MOBILE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) Mobile/15E148 Safari/604.1';
    private const TEST_CUSTOMER_STREET = 'Street 1';
    private const TEST_CUSTOMER_FIRST_NAME = 'FirstName';
    private const TEST_CUSTOMER_LAST_NAME = 'LastName';
    private const TEST_AMOUNT = '20028.00';
    private const TEST_SHIPPING = '10.00';

    private EntityRepository $orderTransactionRepo;

    private StateMachineRegistry $stateMachineRegistry;

    /**
     * @var list<Order>
     */
    private array $createdOrders = [];

    /**
     * @var list<array<mixed>>
     */
    private array $sentPatches = [];

    /**
     * @var list<PaymentSource>
     */
    private array $confirmedPaymentSources = [];

    protected function setUp(): void
    {
        $this->orderTransactionRepo = $this->getContainer()->get(OrderTransactionDefinition::ENTITY_NAME . '.repository');
        $this->stateMachineRegistry = $this->getContainer()->get(StateMachineRegistry::class);
    }

    public function testPay(): void
    {
        $settings = $this->getDefaultConfigData();
        $handler = $this->createPayPalPaymentHandler($settings, orderResource: $this->createOrderResource());

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);
        $response = $handler->pay(new Request(), $paymentTransaction, Context::createDefaultContext(), null);

        static::assertSame(CreateOrderCapture::APPROVE_URL, $response?->getTargetUrl());
        static::assertSame(
            CreateOrderCapture::ID,
            $this->getTransaction($transactionId, $this->getContainer(), Context::createDefaultContext())?->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID)
        );

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_UNCONFIRMED, $transactionId, Context::createDefaultContext());
    }

    public function testPayAndFinalizePendingCapture(): void
    {
        $settings = $this->getDefaultConfigData();
        $handler = $this->createPayPalPaymentHandler($settings, orderResource: $this->createOrderResource(CaptureOrderPending::get()));
        $context = Context::createDefaultContext();

        $transactionId = $this->getTransactionId($context, $this->getContainer());
        $response = $handler->pay(new Request(), new PaymentTransactionStruct($transactionId), $context, null);
        static::assertNotNull($response);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_UNCONFIRMED, $transactionId, $context);

        $this->orderTransactionRepo->update([[
            'id' => $transactionId,
            'customFields' => [
                SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => CaptureOrderPending::ID,
            ],
        ]], $context);

        $handler->finalize(new Request(), new PaymentTransactionStruct($transactionId), $context);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_IN_PROGRESS, $transactionId, $context);
    }

    public function testPayWithEcs(): void
    {
        $settings = $this->getDefaultConfigData();
        $handler = $this->createPayPalPaymentHandler($settings, orderResource: $this->createOrderResource(GetOrderCapture::get(), CaptureOrderCapture::get()));

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);
        $paypalOrderId = GetOrderCapture::ID;

        $response = $handler->pay(new Request([], [
            PayPalPaymentHandler::PAYPAL_EXPRESS_CHECKOUT_ID => true,
            AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => $paypalOrderId,
        ]), $paymentTransaction, Context::createDefaultContext(), null);

        static::assertNull($response);
        static::assertSame(
            $paypalOrderId,
            $this->getTransaction($transactionId, $this->getContainer(), Context::createDefaultContext())?->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID)
        );

        $body = \json_decode((string) \json_encode(\end($this->sentPatches)), true);
        static::assertIsArray($body);
        $patches = PatchCollection::createFromAssociative($body);
        static::assertCount(1, $patches);
        $patch = $patches->getAt(0);
        static::assertNotNull($patch);
        static::assertSame('/purchase_units/@reference_id==\'default\'', $patch->getPath());
        $patchValue = $patch->getValue();
        static::assertIsArray($patchValue);
        static::assertSame(self::TEST_CUSTOMER_STREET, $patchValue['shipping']['address']['address_line_1']);
        static::assertSame(\sprintf('%s %s', self::TEST_CUSTOMER_FIRST_NAME, self::TEST_CUSTOMER_LAST_NAME), $patchValue['shipping']['name']['full_name']);
        static::assertSame(self::TEST_AMOUNT, $patchValue['amount']['value']);
        static::assertSame(self::TEST_SHIPPING, $patchValue['amount']['breakdown']['shipping']['value']);
        static::assertSame(1, $patchValue['items'][0]['quantity']);

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_PAID, $transactionId, Context::createDefaultContext());
    }

    public function testPayWithEcsPayerActionRequiredConfirmsPaymentSourceAndRedirects(): void
    {
        $handler = $this->createPayPalPaymentHandler($this->getDefaultConfigData(), orderResource: $this->createPayerActionRequiredOrderResource());

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId, self::RETURN_URL);

        $response = $handler->pay(new Request([], [
            PayPalPaymentHandler::PAYPAL_EXPRESS_CHECKOUT_ID => true,
            AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => GetOrderCapture::ID,
        ]), $paymentTransaction, Context::createDefaultContext(), null);

        static::assertInstanceOf(RedirectResponse::class, $response);
        // the approval the confirmed payment source reopened, not the one of the rejected capture
        static::assertSame(self::CONFIRMED_APPROVAL_URL, $response->getTargetUrl());

        static::assertCount(1, $this->confirmedPaymentSources);
        $paypalSource = \json_decode((string) \json_encode($this->confirmedPaymentSources[0]), true)['paypal'] ?? null;
        static::assertIsArray($paypalSource);
        // the payer returns into finalize, which resumes the payment from its own token
        static::assertSame(self::RETURN_URL, $paypalSource['experience_context']['return_url'] ?? null);
        static::assertSame(self::RETURN_URL . '&cancel=1', $paypalSource['experience_context']['cancel_url'] ?? null);
        // a renewed approval with PAY_NOW does not let PayPal capture the changed amount
        static::assertSame('CONTINUE', $paypalSource['experience_context']['user_action'] ?? null);

        // no new PayPal order, which would orphan the one the payer approved
        static::assertSame([], $this->createdOrders);

        $orderTransaction = $this->getTransaction($transactionId, $this->getContainer(), Context::createDefaultContext());
        static::assertNotNull($orderTransaction);
        static::assertSame(
            GetOrderCapture::ID,
            $orderTransaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID)
        );

        $this->assertOrderTransactionState(OrderTransactionStates::STATE_UNCONFIRMED, $transactionId, Context::createDefaultContext());

        $record = $this->assertPayPalLogged(LogCode::CHECKOUT_PAYER_ACTION_REDIRECT, Level::Info, [
            Log::ORDER_TRANSACTION_ID => $transactionId,
            Log::PAYPAL_ORDER_ID => GetOrderCapture::ID,
        ]);
        static::assertArrayHasKey(Log::ORDER_NUMBER, $record->context);
        $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYMENT_FAILED);
    }

    /**
     * App Switch returns report the approval in the URL fragment, which never reaches the shop,
     * so the renewed approval must not switch into the PayPal app again.
     */
    public function testPayWithSpbPayerActionRequiredConfirmsWithoutAppSwitchContext(): void
    {
        $settings = $this->getDefaultConfigData();
        $settings[Settings::SPB_APP_SWITCH_ENABLED] = true;
        $handler = $this->createPayPalPaymentHandler($settings, orderResource: $this->createPayerActionRequiredOrderResource());

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId, self::RETURN_URL);

        $payload = [
            AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => GetOrderCapture::ID,
            'product' => 'spb',
            CreateOrderRoute::PAYPAL_BUYER_USER_AGENT => self::MOBILE_USER_AGENT,
        ];

        // the very same payload builds an App Switch order {@see PayPalOrderBuilderTest::testGetOrderAddsAppSwitchContext}
        $response = $handler->pay(new Request([], $payload), $paymentTransaction, Context::createDefaultContext(), null);

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame(self::CONFIRMED_APPROVAL_URL, $response->getTargetUrl());

        static::assertCount(1, $this->confirmedPaymentSources);
        $paypalSource = \json_decode((string) \json_encode($this->confirmedPaymentSources[0]), true)['paypal'] ?? null;
        static::assertIsArray($paypalSource);
        static::assertNull($paypalSource['experience_context']['app_switch_context'] ?? null);
        // an existing vault token would capture without any payer, so the renewed consent must be interactive
        static::assertArrayNotHasKey('vault_id', $paypalSource);
        static::assertSame(self::RETURN_URL, $paypalSource['experience_context']['return_url'] ?? null);
        // nothing was ticked, so nothing is vaulted
        static::assertArrayNotHasKey('vault', $paypalSource['attributes'] ?? []);
    }

    public function testPayerActionRecoveryLeavesTheVaultingToThePreparedOrder(): void
    {
        $confirmationRequest = null;
        $orderBuilder = $this->createMock(AbstractOrderBuilder::class);
        $orderBuilder->method('getOrder')->willReturnCallback(
            static function (
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
                Request $request,
            ) use (&$confirmationRequest): Order {
                $confirmationRequest = $request;

                // what a subscription order still builds, even without the payer's request
                $vault = new Vault();
                $vault->setStoreInVault(Vault::STORE_IN_VAULT_ON_SUCCESS);
                $attributes = new Attributes();
                $attributes->setVault($vault);
                $paypal = new Paypal();
                $paypal->setAttributes($attributes);
                $paypal->setExperienceContext(new ExperienceContext());
                $paymentSource = new PaymentSource();
                $paymentSource->setPaypal($paypal);

                $paypalOrder = new Order();
                $paypalOrder->setPaymentSource($paymentSource);

                return $paypalOrder;
            }
        );

        $confirmed = new Order();
        $link = new Link();
        $link->setRel(Link::RELATION_PAYER_ACTION);
        $link->setHref(self::CONFIRMED_APPROVAL_URL);
        $confirmed->setLinks(new LinkCollection([$link]));

        $confirmedSource = null;
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('confirm')->willReturnCallback(
            static function (string $orderId, PaymentSource $paymentSource) use (&$confirmedSource, $confirmed): Order {
                $confirmedSource = $paymentSource;

                return $confirmed;
            }
        );

        $handler = new class(...$this->createHandlerDependencies($orderResource, $orderBuilder)) extends PayPalPaymentHandler {
            public function recoverFromPayerActionOf(
                PayerActionRequiredException $exception,
                Request $request,
                string $preparedOrderId,
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
            ): RedirectResponse {
                return $this->recoverFromPayerAction($exception, $request, $preparedOrderId, $transaction, $orderTransaction, $order, $context);
            }
        };

        $payerRequest = new Request([], [
            'product' => 'spb',
            CreateOrderRoute::PAYPAL_BUYER_USER_AGENT => self::MOBILE_USER_AGENT,
            VaultTokenService::REQUEST_CREATE_VAULT => true,
        ]);

        $handler->recoverFromPayerActionOf(
            PayerActionRequiredException::payerActionRequired(GetOrderCapture::ID),
            $payerRequest,
            GetOrderCapture::ID,
            new PaymentTransactionStruct('orderTransactionId', self::RETURN_URL),
            (new OrderTransactionEntity())->assign(['id' => 'orderTransactionId']),
            $this->createOrderWithSalesChannel(),
            Context::createDefaultContext(),
        );

        static::assertInstanceOf(PaymentSource::class, $confirmedSource);
        $confirmedPaypal = $confirmedSource->getPaypal();
        static::assertNotNull($confirmedPaypal);
        // the prepared order already requested the vaulting the payer ticked; requested again on the
        // confirmation, PayPal captures the order but never vaults the payment method
        static::assertNull($confirmedPaypal->getAttributes());
        static::assertSame(ExperienceContext::USER_ACTION_CONTINUE, $confirmedPaypal->getExperienceContext()->getUserAction());

        static::assertInstanceOf(Request::class, $confirmationRequest);
        // everything that would make the return silent or non-interactive stays behind
        static::assertTrue($confirmationRequest->attributes->getBoolean(AbstractOrderBuilder::PRELIMINARY_ATTRIBUTE));
        static::assertFalse($confirmationRequest->request->getBoolean(VaultTokenService::REQUEST_CREATE_VAULT));
        static::assertSame('', $confirmationRequest->request->getString('product'));
        static::assertSame('', $confirmationRequest->request->getString(CreateOrderRoute::PAYPAL_BUYER_USER_AGENT));
    }

    public function testPayerActionRecoveryDoesNotInventVaultingThePayerDidNotAskFor(): void
    {
        $confirmationRequest = null;
        $orderBuilder = $this->createMock(AbstractOrderBuilder::class);
        $orderBuilder->method('getOrder')->willReturnCallback(
            static function (
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
                Request $request,
            ) use (&$confirmationRequest): Order {
                $confirmationRequest = $request;

                $paypalOrder = new Order();
                $paypalOrder->setPaymentSource(new PaymentSource());

                return $paypalOrder;
            }
        );

        $confirmed = new Order();
        $link = new Link();
        $link->setRel(Link::RELATION_PAYER_ACTION);
        $link->setHref(self::CONFIRMED_APPROVAL_URL);
        $confirmed->setLinks(new LinkCollection([$link]));

        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('confirm')->willReturn($confirmed);

        $handler = new class(...$this->createHandlerDependencies($orderResource, $orderBuilder)) extends PayPalPaymentHandler {
            public function recoverFromPayerActionOf(
                PayerActionRequiredException $exception,
                Request $request,
                string $preparedOrderId,
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
            ): RedirectResponse {
                return $this->recoverFromPayerAction($exception, $request, $preparedOrderId, $transaction, $orderTransaction, $order, $context);
            }
        };

        $handler->recoverFromPayerActionOf(
            PayerActionRequiredException::payerActionRequired(GetOrderCapture::ID),
            new Request([], ['product' => 'spb']),
            GetOrderCapture::ID,
            new PaymentTransactionStruct('orderTransactionId', self::RETURN_URL),
            (new OrderTransactionEntity())->assign(['id' => 'orderTransactionId']),
            $this->createOrderWithSalesChannel(),
            Context::createDefaultContext(),
        );

        static::assertInstanceOf(Request::class, $confirmationRequest);
        static::assertFalse($confirmationRequest->request->getBoolean(VaultTokenService::REQUEST_CREATE_VAULT));
    }

    public function testPayWithEcsPayerActionRequiredWithoutReturnUrlFails(): void
    {
        $handler = $this->createPayPalPaymentHandler($this->getDefaultConfigData(), orderResource: $this->createPayerActionRequiredOrderResource());

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        try {
            $handler->pay(new Request([], [
                PayPalPaymentHandler::PAYPAL_EXPRESS_CHECKOUT_ID => true,
                AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => GetOrderCapture::ID,
            ]), $paymentTransaction, Context::createDefaultContext(), null);
        } catch (PayerActionRequiredException $e) {
            // without a return URL the renewed approval could not lead back into the shop
            static::assertSame([], $this->confirmedPaymentSources);

            return;
        }

        static::fail(\sprintf('Expected a %s', PayerActionRequiredException::class));
    }

    /**
     * A PayPal order the shop created itself was never approved, so there is no approval to renew.
     */
    public function testPayerActionRecoveryRequiresAPreparedOrder(): void
    {
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->expects($this->never())->method('confirm');

        $handler = new class(...$this->createHandlerDependencies($orderResource)) extends PayPalPaymentHandler {
            public function recoverFromPayerActionOf(
                PayerActionRequiredException $exception,
                Request $request,
                string $preparedOrderId,
                PaymentTransactionStruct $transaction,
                OrderTransactionEntity $orderTransaction,
                OrderEntity $order,
                Context $context,
            ): RedirectResponse {
                return $this->recoverFromPayerAction($exception, $request, $preparedOrderId, $transaction, $orderTransaction, $order, $context);
            }
        };

        $this->expectException(PayerActionRequiredException::class);

        $handler->recoverFromPayerActionOf(
            PayerActionRequiredException::payerActionRequired(GetOrderCapture::ID),
            new Request(),
            '',
            new PaymentTransactionStruct('orderTransactionId', self::RETURN_URL),
            new OrderTransactionEntity(),
            new OrderEntity(),
            Context::createDefaultContext(),
        );
    }

    /**
     * Order::$links has no default and PayPal may omit it, which must not raise an uninitialized property error.
     */
    public function testResolveRedirectToleratesOrdersWithoutLinks(): void
    {
        $handler = new class(...$this->createHandlerDependencies()) extends PayPalPaymentHandler {
            public function resolveRedirectOf(?Order $order): ?string
            {
                return $this->resolveRedirect($order);
            }
        };

        static::assertNull($handler->resolveRedirectOf(null));
        static::assertNull($handler->resolveRedirectOf(new Order()));

        $approved = (new Order())->assign(['links' => [['rel' => Link::RELATION_APPROVE, 'href' => 'https://paypal.test/approve']]]);
        static::assertSame('https://paypal.test/approve', $handler->resolveRedirectOf($approved));

        $actionRequired = (new Order())->assign(['links' => [['rel' => Link::RELATION_PAYER_ACTION, 'href' => 'https://paypal.test/payer-action']]]);
        static::assertSame('https://paypal.test/payer-action', $handler->resolveRedirectOf($actionRequired));
    }

    public function testPayWithEcsThrowsException(): void
    {
        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('update')->willThrowException(new PayPalApiException('TEST', 'generalClientExceptionMessage', Response::HTTP_BAD_REQUEST));
        $handler = $this->createPayPalPaymentHandler($this->getDefaultConfigData(), orderResource: $orderResource);

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: generalClientExceptionMessage', '/') . '\z/');
        $handler->pay(new Request([], [
            PayPalPaymentHandler::PAYPAL_EXPRESS_CHECKOUT_ID => true,
            AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => GetOrderCapture::ID,
        ]), $paymentTransaction, Context::createDefaultContext(), null);
    }

    public function testPayWithSpb(): void
    {
        $settings = $this->getDefaultConfigData();
        $handler = $this->createPayPalPaymentHandler($settings, orderResource: $this->createOrderResource(GetOrderCapture::get(), CaptureOrderCapture::get()));

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);
        $paypalOrderId = GetOrderCapture::ID;

        $response = $handler->pay(
            new Request([], [
                AbstractPaymentMethodHandler::PAYPAL_PAYMENT_ORDER_ID_INPUT_NAME => $paypalOrderId,
            ]),
            $paymentTransaction,
            Context::createDefaultContext(),
            null
        );

        static::assertNull($response);
        static::assertSame(
            $paypalOrderId,
            $this->getTransaction($transactionId, $this->getContainer(), Context::createDefaultContext())?->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID)
        );

        $body = \json_decode((string) \json_encode(\end($this->sentPatches)), true);
        static::assertIsArray($body);
        $patches = PatchCollection::createFromAssociative($body);
        static::assertCount(1, $patches);
        $patch = $patches->getAt(0);
        static::assertNotNull($patch);
        static::assertSame('/purchase_units/@reference_id==\'default\'', $patch->getPath());
        $patchValue = $patch->getValue();
        static::assertIsArray($patchValue);
        static::assertSame(self::TEST_CUSTOMER_STREET, $patchValue['shipping']['address']['address_line_1']);
        static::assertSame(\sprintf('%s %s', self::TEST_CUSTOMER_FIRST_NAME, self::TEST_CUSTOMER_LAST_NAME), $patchValue['shipping']['name']['full_name']);
        static::assertSame(self::TEST_AMOUNT, $patchValue['amount']['value']);
        static::assertSame(self::TEST_SHIPPING, $patchValue['amount']['breakdown']['shipping']['value']);
        static::assertSame(1, $patchValue['items'][0]['quantity']);
    }

    public function testPayWithInvalidSettingsException(): void
    {
        $handler = $this->createPayPalPaymentHandler();
        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());
        $paymentTransaction = new PaymentTransactionStruct($transactionId);

        $this->expectException(PayPalSettingsInvalidException::class);
        $handler->pay(new Request(), $paymentTransaction, Context::createDefaultContext(), null);
    }

    public function testFinalizeWithCancel(): void
    {
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->expects($this->once())->method('get')
            ->with(GetCapturedOrderCapture::ID)
            ->willReturn((new Order())->assign([
                'id' => GetCapturedOrderCapture::ID,
                'status' => 'CREATED',
                'purchase_units' => [['reference_id' => 'default']],
            ]));
        $orderResource->expects($this->never())->method('capture');
        $orderResource->expects($this->never())->method('authorize');

        $this->expectException(PaymentException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The customer canceled the external payment process. Customer canceled the payment on the PayPal page', '/') . '\z/');
        $this->createPayPalPaymentHandler(orderResource: $orderResource)->finalize(
            new Request([PayPalPaymentHandler::PAYPAL_REQUEST_PARAMETER_CANCEL => true]),
            new PaymentTransactionStruct($this->getTransactionId(Context::createDefaultContext(), $this->getContainer())),
            Context::createDefaultContext(),
        );
    }

    public function testFinalizeWithCancelLogsTheCancellation(): void
    {
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource->method('get')->willReturn((new Order())->assign([
            'id' => GetCapturedOrderCapture::ID,
            'status' => 'CREATED',
            'purchase_units' => [['reference_id' => 'default']],
        ]));

        $transactionId = $this->getTransactionId(Context::createDefaultContext(), $this->getContainer());

        try {
            $this->createPayPalPaymentHandler(orderResource: $orderResource)->finalize(
                new Request([PayPalPaymentHandler::PAYPAL_REQUEST_PARAMETER_CANCEL => true]),
                new PaymentTransactionStruct($transactionId),
                Context::createDefaultContext(),
            );
            static::fail('Expected the cancellation to be rethrown');
        } catch (PaymentException $e) {
            $record = $this->assertPayPalLogged(LogCode::CHECKOUT_PAYMENT_CANCELLED, Level::Notice, [Log::ORDER_TRANSACTION_ID => $transactionId]);
            static::assertSame($e::class, $record->context[Log::EXCEPTION]['class'] ?? null);
            static::assertSame($e->getMessage(), $record->context[Log::EXCEPTION]['message'] ?? null);
            $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYMENT_FAILED);
            $this->assertPayPalNotLogged(LogCode::CHECKOUT_PAYMENT_DECLINED);
        }
    }

    #[DataProvider('pendingTransactionStateProvider')]
    public function testFinalizeWithCancelPreservesTransactionAwaitingPaymentReconciliation(string $state): void
    {
        $context = Context::createDefaultContext();
        $transactionId = $this->getTransactionId($context, $this->getContainer(), $state);

        $this->createPayPalPaymentHandler(orderResource: $this->createOrderResource(GetCapturedOrderCapture::get()))->finalize(
            new Request([PayPalPaymentHandler::PAYPAL_REQUEST_PARAMETER_CANCEL => true]),
            new PaymentTransactionStruct($transactionId),
            $context,
        );

        $this->assertOrderTransactionState($state, $transactionId, $context);
    }

    public static function pendingTransactionStateProvider(): \Generator
    {
        yield 'unconfirmed transaction already captured by PayPal' => [OrderTransactionStates::STATE_UNCONFIRMED];
        yield 'in-progress transaction already captured by PayPal' => [OrderTransactionStates::STATE_IN_PROGRESS];
    }

    #[DataProvider('successfulTransactionStateProvider')]
    public function testFinalizeWithCancelLeavesSuccessfulTransactionUnchanged(string $state): void
    {
        $context = Context::createDefaultContext();
        $transactionId = $this->getTransactionId($context, $this->getContainer(), $state);

        $this->createPayPalPaymentHandler()->finalize(
            new Request([PayPalPaymentHandler::PAYPAL_REQUEST_PARAMETER_CANCEL => true]),
            new PaymentTransactionStruct($transactionId),
            $context,
        );

        $this->assertOrderTransactionState($state, $transactionId, $context);
    }

    public static function successfulTransactionStateProvider(): \Generator
    {
        yield 'paid transaction' => [OrderTransactionStates::STATE_PAID];
        yield 'authorized transaction' => [OrderTransactionStates::STATE_AUTHORIZED];
    }

    #[DataProvider('successfulFinalizeProvider')]
    /**
     * @param array<string, mixed> $paypalOrder
     */
    public function testFinalizeSuccessfulTransactionPersistsPaymentData(string $state, string $paypalOrderId, array $paypalOrder, string $resourceId): void
    {
        $context = Context::createDefaultContext();
        $transactionId = $this->getTransactionId($context, $this->getContainer(), $state);
        $this->orderTransactionRepo->update([[
            'id' => $transactionId,
            'customFields' => [
                SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => $paypalOrderId,
            ],
        ]], $context);
        $vaultTokenService = $this->createMock(VaultTokenService::class);
        $vaultTokenService->expects($this->once())->method('saveToken');

        $this->createPayPalPaymentHandler(vaultTokenService: $vaultTokenService, orderResource: $this->createOrderResource($paypalOrder))->finalize(
            new Request(),
            new PaymentTransactionStruct($transactionId),
            $context,
        );

        $this->assertOrderTransactionState($state, $transactionId, $context);
        static::assertSame(
            $resourceId,
            $this->getTransaction($transactionId, $this->getContainer(), $context)?->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID),
        );
    }

    public static function successfulFinalizeProvider(): \Generator
    {
        yield 'paid transaction' => [OrderTransactionStates::STATE_PAID, GetCapturedOrderCapture::ID, GetCapturedOrderCapture::get(), GetCapture::ID];
        yield 'authorized transaction' => [OrderTransactionStates::STATE_AUTHORIZED, GetAuthorizedOrderAuthorization::ID, GetAuthorizedOrderAuthorization::get(), GetAuthorization::ID];
    }

    public function testFinalizePayPalOrderCapture(): void
    {
        $this->assertFinalizeRequest(
            $this->createOrderResource(GetOrderCapture::get(), CaptureOrderCapture::get()),
            GetOrderCapture::ID,
            OrderTransactionStates::STATE_PAID,
            CaptureOrderCapture::CAPTURE_ID,
        );
    }

    public function testFinalizePendingCapture(): void
    {
        $this->assertFinalizeRequest(
            $this->createOrderResource(CaptureOrderPending::get()),
            CaptureOrderPending::ID,
            OrderTransactionStates::STATE_IN_PROGRESS,
            CaptureOrderPending::CAPTURE_ID,
        );
    }

    public function testFinalizePayPalOrderAuthorize(): void
    {
        $this->assertFinalizeRequest(
            $this->createOrderResource(GetOrderAuthorization::get(), AuthorizeOrderAuthorization::get()),
            GetOrderAuthorization::ID,
            OrderTransactionStates::STATE_AUTHORIZED,
            GetAuthorization::ID,
        );
    }

    public function testFinalizePayPalOrderCaptureWithException(): void
    {
        $exception = new PayPalApiException('UNPROCESSABLE_ENTITY', 'The instrument was declined', Response::HTTP_UNPROCESSABLE_ENTITY, 'INSTRUMENT_DECLINED');

        $this->expectExceptionObject($exception);

        $this->assertFinalizeRequest($this->createOrderResource(GetOrderCapture::get(), $exception), GetOrderCapture::ID);
    }

    public function testFinalizePayPalOrderPatchOrderNumber(): void
    {
        $this->assertFinalizeRequest(
            $this->createOrderResource(GetOrderCapture::get(), CaptureOrderCapture::get()),
            GetOrderCapture::ID,
            OrderTransactionStates::STATE_PAID,
            CaptureOrderCapture::CAPTURE_ID,
        );
    }

    public function testFinalizePayPalOrderPatchOrderNumberDuplicate(): void
    {
        $this->assertFinalizeRequest(
            $this->createOrderResource(
                GetOrderCapture::get(),
                new PayPalApiException('UNPROCESSABLE_ENTITY', 'Duplicate invoice ID', Response::HTTP_UNPROCESSABLE_ENTITY, PayPalApiException::ISSUE_DUPLICATE_INVOICE_ID),
                CaptureOrderCapture::get(),
            ),
            GetOrderCapture::ID,
            OrderTransactionStates::STATE_PAID,
            CaptureOrderCapture::CAPTURE_ID,
        );
    }

    private function createOrderWithSalesChannel(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setSalesChannelId(TestDefaults::SALES_CHANNEL);

        return $order;
    }

    /**
     * @return array<int, mixed>
     */
    private function createHandlerDependencies(
        ?OrderResource $orderResource = null,
        ?AbstractOrderBuilder $orderBuilder = null,
    ): array {
        return [
            $this->createMock(SettingsValidationServiceInterface::class),
            $this->createMock(StateMachineRegistry::class),
            $this->createMock(OrderExecuteService::class),
            $this->createMock(OrderPatchService::class),
            $this->createMock(TransactionDataService::class),
            $orderResource ?? $this->createMock(OrderResource::class),
            $this->createMock(VaultTokenService::class),
            $this->createMock(EntityRepository::class),
            new NullLogger(),
            $orderBuilder ?? $this->createMock(AbstractOrderBuilder::class),
        ];
    }

    private function createPayPalPaymentHandler(array $settings = [], ?VaultTokenService $vaultTokenService = null, ?OrderResource $orderResource = null): PayPalPaymentHandler
    {
        $systemConfig = $this->createSystemConfigServiceMock($settings);
        $logger = $this->createPayPalLogger();
        $orderResource ??= static::createStub(OrderResource::class);
        $orderTransactionStateHandler = new OrderTransactionStateHandler($this->stateMachineRegistry);

        $handler = new PayPalPaymentHandler(
            new SettingsValidationService($systemConfig, new NullLogger()),
            $this->stateMachineRegistry,
            new OrderExecuteService(
                $orderResource,
                $orderTransactionStateHandler,
                new OrderNumberPatchBuilderV2(),
                $logger
            ),
            new OrderPatchService(
                $systemConfig,
                new PurchaseUnitPatchBuilder(
                    new PurchaseUnitProvider(
                        new AmountProvider(new PriceFormatter()),
                        new AddressProvider(),
                        new CustomIdProviderMock(),
                        $systemConfig
                    ),
                    new ItemListProvider(
                        new PriceFormatter(),
                        $this->createMock(EventDispatcherInterface::class),
                        new NullLogger(),
                    ),
                ),
                $orderResource,
            ),
            new TransactionDataService(
                $this->orderTransactionRepo,
                new CredentialsUtil($systemConfig),
                $this->createMock(\Swag\PayPal\Checkout\Payment\Service\OrderTransactionService::class),
            ),
            $orderResource,
            $vaultTokenService ?? $this->createMock(VaultTokenService::class),
            $this->orderTransactionRepo,
            $logger,
            $this->createOrderBuilder($systemConfig),
        );

        return $handler;
    }

    /**
     * @param array<string, mixed>|null $paypalOrder
     * @param array<string, mixed>|PayPalApiException ...$executions the responses to the capture or authorize calls, in order
     */
    private function createOrderResource(?array $paypalOrder = null, array|PayPalApiException ...$executions): OrderResource
    {
        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('create')->willReturnCallback(function (Order $order): Order {
            $this->createdOrders[] = $order;

            return (new Order())->assign(CreateOrderCapture::get());
        });
        $orderResource->method('get')->willReturnCallback(static function (string $orderId) use ($paypalOrder): Order {
            static::assertNotNull($paypalOrder, 'PayPal order fetched unexpectedly');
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
        $orderResource->method('confirm')->willReturnCallback(function (string $orderId, PaymentSource $paymentSource) use ($paypalOrder): Order {
            static::assertSame($paypalOrder['id'] ?? null, $orderId);
            $this->confirmedPaymentSources[] = $paymentSource;

            return (new Order())->assign([
                'id' => $orderId,
                'status' => ConstantsV2::ORDER_PAYER_ACTION_REQUIRED,
                'links' => [['href' => self::CONFIRMED_APPROVAL_URL, 'rel' => Link::RELATION_PAYER_ACTION, 'method' => 'GET']],
            ]);
        });

        return $orderResource;
    }

    /**
     * An approved order whose capture PayPal rejects with `PAYER_ACTION_REQUIRED` (shopware/SwagPayPal#759)
     */
    private function createPayerActionRequiredOrderResource(): OrderResource
    {
        return $this->createOrderResource(
            GetOrderCapture::get(),
            new PayPalApiException('UNPROCESSABLE_ENTITY', 'Payer action required', Response::HTTP_UNPROCESSABLE_ENTITY, PayerActionRequiredException::ISSUE_PAYER_ACTION_REQUIRED),
        );
    }

    private function assertFinalizeRequest(
        OrderResource $orderResource,
        string $paypalOrderId,
        string $state = OrderTransactionStates::STATE_PAID,
        ?string $resourceId = null,
    ): string {
        $settings = $this->getDefaultConfigData();
        $handler = $this->createPayPalPaymentHandler($settings, orderResource: $orderResource);

        $context = Context::createDefaultContext();

        $transactionId = $this->getTransactionId($context, $this->getContainer());
        $this->getContainer()->get(OrderTransactionDefinition::ENTITY_NAME . '.repository')->update([[
            'id' => $transactionId,
            'customFields' => [
                SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => $paypalOrderId,
            ],
        ]], $context);

        $handler->finalize(
            new Request(),
            new PaymentTransactionStruct($transactionId),
            $context,
        );

        $this->assertOrderTransactionState($state, $transactionId, $context);

        if ($resourceId) {
            static::assertSame($resourceId, $this->getTransaction($transactionId, $this->getContainer(), $context)?->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID));
        }

        return $transactionId;
    }
}
