<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\PUI\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Loader\InitialStateIdLoader;
use Shopware\Core\Test\TestDefaults;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Payment\Service\TransactionDataService;
use Swag\PayPal\Checkout\PUI\Exception\MissingPaymentInstructionsException;
use Swag\PayPal\Checkout\PUI\Exception\PaymentInstructionsNotReadyException;
use Swag\PayPal\Checkout\PUI\Service\PUIInstructionsFetchService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\V2\Resource\OrderResource;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Integration\Helper\OrderTransactionTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderPUIApproved;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderPUICompleted;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderPUIPending;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetOrderPUIVoided;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\GetRefundedOrderCapture;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\Method\PUIMethodData;

/**
 * @internal
 */
#[Package('checkout')]
class PUIInstructionsFetchServiceTest extends TestCase
{
    use IntegrationTestBehaviour;
    use OrderTransactionTrait;

    private EntityRepository $orderTransactionRepository;

    protected function setUp(): void
    {
        $this->orderTransactionRepository = $this->getContainer()->get('order_transaction.repository');
    }

    public function testFetchPUIInstructionsOfATestOrderFetchesThePayPalOrderInTestMode(): void
    {
        $testModeScope = new TestModeScope();
        $orderResource = $this->createMock(OrderResource::class);
        $orderResource
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function () use ($testModeScope): Order {
                static::assertTrue($testModeScope->isActive(), 'The instructions of a test order must come from the sandbox');

                return (new Order())->assign(GetOrderPUIPending::get());
            });

        $service = new PUIInstructionsFetchService(
            $this->orderTransactionRepository,
            $orderResource,
            $this->getContainer()->get(OrderTransactionStateHandler::class),
            $this->getContainer()->get(TransactionDataService::class),
            $testModeScope,
        );

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setCustomFields([SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => GetOrderPUIPending::ID]);
        $transaction->setOrder(TestOrderFactory::createOrder());

        $this->expectException(PaymentInstructionsNotReadyException::class);

        $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
    }

    public function testFetchPUIInstructionsPending(): void
    {
        $transaction = $this->createOrderTransaction(GetOrderPUIPending::ID);
        $service = $this->createService(GetOrderPUIPending::ID, GetOrderPUIPending::get());

        try {
            $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
        } catch (PaymentInstructionsNotReadyException $e) {
            $this->assertOrderTransactionState(OrderTransactionStates::STATE_IN_PROGRESS, $transaction->getId(), Context::createDefaultContext());
        }
    }

    public function testFetchPUIInstructionsApproved(): void
    {
        $transaction = $this->createOrderTransaction(GetOrderPUIApproved::ID);
        $service = $this->createService(GetOrderPUIApproved::ID, GetOrderPUIApproved::get());

        try {
            $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
        } catch (PaymentInstructionsNotReadyException $e) {
            $this->assertOrderTransactionState(OrderTransactionStates::STATE_AUTHORIZED, $transaction->getId(), Context::createDefaultContext());
        }
    }

    public function testFetchPUIInstructionsDuplicateApproved(): void
    {
        $transaction = $this->createOrderTransaction(GetOrderPUIApproved::ID);
        $service = $this->createService(GetOrderPUIApproved::ID, GetOrderPUIApproved::get());

        try {
            $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
        } catch (PaymentInstructionsNotReadyException $e) {
            $this->assertOrderTransactionState(OrderTransactionStates::STATE_AUTHORIZED, $transaction->getId(), Context::createDefaultContext());
        }

        try {
            $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
        } catch (PaymentInstructionsNotReadyException $e) {
            $this->assertOrderTransactionState(OrderTransactionStates::STATE_AUTHORIZED, $transaction->getId(), Context::createDefaultContext());
        }
    }

    public function testFetchPUIInstructionsCompleted(): void
    {
        $transaction = $this->createOrderTransaction(GetOrderPUICompleted::ID);
        $service = $this->createService(GetOrderPUICompleted::ID, GetOrderPUICompleted::get());

        $response = $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
        $this->assertOrderTransactionState(OrderTransactionStates::STATE_PAID, $transaction->getId(), Context::createDefaultContext());
        static::assertSame(GetOrderPUICompleted::BANK_IBAN, $response->getDepositBankDetails()->getIban());

        /** @var OrderTransactionEntity|null $transaction */
        $transaction = $this->orderTransactionRepository->search(new Criteria([$transaction->getId()]), Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($transaction);
        static::assertSame(GetOrderPUICompleted::BANK_IBAN, ($transaction->getCustomFields() ?? [])[SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_PUI_INSTRUCTION]['deposit_bank_details']['iban']);
        static::assertSame(GetOrderPUICompleted::CAPTURE_ID, ($transaction->getCustomFields() ?? [])[SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_RESOURCE_ID]);
    }

    public function testFetchPUIInstructionsExisting(): void
    {
        $transactionId = $this->createOrderTransaction(GetOrderPUIPending::ID, ['deposit_bank_details' => ['iban' => GetOrderPUICompleted::BANK_IBAN]]);
        $service = $this->createService(GetOrderPUIPending::ID, GetOrderPUIPending::get());

        $response = $service->fetchPUIInstructions($transactionId, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
        static::assertSame(GetOrderPUICompleted::BANK_IBAN, $response->getDepositBankDetails()->getIban());
    }

    public function testFetchPUIInstructionsInvalidOrder(): void
    {
        $transaction = $this->createOrderTransaction(GetRefundedOrderCapture::ID);
        $service = $this->createService(GetRefundedOrderCapture::ID, GetRefundedOrderCapture::get());

        try {
            $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
        } catch (MissingPaymentInstructionsException $e) {
            $this->assertOrderTransactionState(OrderTransactionStates::STATE_IN_PROGRESS, $transaction->getId(), Context::createDefaultContext());
        }
    }

    public function testFetchPUIInstructionsApprovedNonPUIOrder(): void
    {
        // a PayPal order the buyer approved elsewhere and passed with the PUI checkout
        $transaction = $this->createOrderTransaction(GetOrderCapture::ID);
        $service = $this->createService(GetOrderCapture::ID, GetOrderCapture::get());

        try {
            $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
            static::fail('Payment instructions of a non PUI order were returned');
        } catch (MissingPaymentInstructionsException) {
            $this->assertOrderTransactionState(OrderTransactionStates::STATE_IN_PROGRESS, $transaction->getId(), Context::createDefaultContext());
        }
    }

    public function testFetchPUIInstructionsVoided(): void
    {
        $transaction = $this->createOrderTransaction(GetOrderPUIVoided::ID);
        $service = $this->createService(GetOrderPUIVoided::ID, GetOrderPUIVoided::get());

        try {
            $service->fetchPUIInstructions($transaction, TestDefaults::SALES_CHANNEL, Context::createDefaultContext());
        } catch (PaymentInstructionsNotReadyException $e) {
            $this->assertOrderTransactionState(OrderTransactionStates::STATE_FAILED, $transaction->getId(), Context::createDefaultContext());
        }
    }

    /**
     * @param array<string, mixed> $paypalOrder
     */
    private function createService(string $paypalOrderId, array $paypalOrder): PUIInstructionsFetchService
    {
        $orderResource = static::createStub(OrderResource::class);
        $orderResource->method('get')->willReturnCallback(static function (string $orderId) use ($paypalOrderId, $paypalOrder): Order {
            static::assertSame($paypalOrderId, $orderId);

            return (new Order())->assign($paypalOrder);
        });

        return new PUIInstructionsFetchService(
            $this->orderTransactionRepository,
            $orderResource,
            $this->getContainer()->get(OrderTransactionStateHandler::class),
            $this->getContainer()->get(TransactionDataService::class),
            new TestModeScope(),
        );
    }

    private function createOrderTransaction(string $paypalOrderId, ?array $instructions = null): OrderTransactionEntity
    {
        $transactionId = Uuid::randomHex();
        $addressId = Uuid::randomHex();

        $initialStateIdLoader = $this->getContainer()->get(InitialStateIdLoader::class);
        $orderStateId = $initialStateIdLoader->get(OrderStates::STATE_MACHINE);
        $transactionStateId = $initialStateIdLoader->get(OrderTransactionStates::STATE_MACHINE);

        $paymentMethodDataRegistry = $this->getContainer()->get(PaymentMethodDataRegistry::class);
        $paymentMethodId = $paymentMethodDataRegistry->getEntityIdFromData($paymentMethodDataRegistry->getPaymentMethod(PUIMethodData::class), Context::createDefaultContext());

        $order = [
            'orderNumber' => Uuid::randomHex(),
            'orderDateTime' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'price' => new CartPrice(10, 10, 10, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_NET),
            'shippingCosts' => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()),
            'orderCustomer' => [
                'email' => 'test@example.com',
                'salutationId' => $this->getValidSalutationId(),
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'customer' => [
                    'email' => 'test@example.com',
                    'salutationId' => $this->getValidSalutationId(),
                    'firstName' => 'Max',
                    'lastName' => 'Mustermann',
                    'title' => 'Doc',
                    'customerNumber' => 'Test',
                    'guest' => true,
                    'group' => ['name' => 'testse2323'],
                    'defaultPaymentMethodId' => $paymentMethodId,
                    'salesChannelId' => TestDefaults::SALES_CHANNEL,
                    'defaultBillingAddressId' => $addressId,
                    'defaultShippingAddressId' => $addressId,
                    'addresses' => [
                        [
                            'id' => $addressId,
                            'salutationId' => $this->getValidSalutationId(),
                            'firstName' => 'Floy',
                            'lastName' => 'Glover',
                            'zipcode' => '59438-0403',
                            'city' => 'Stellaberg',
                            'street' => 'street',
                            'countryId' => $this->getValidCountryId(),
                        ],
                    ],
                ],
            ],
            'stateId' => $orderStateId,
            'paymentMethodId' => $paymentMethodId,
            'currencyId' => Defaults::CURRENCY,
            'currencyFactor' => 1.0,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'billingAddressId' => $addressId,
            'addresses' => [
                [
                    'id' => $addressId,
                    'salutationId' => $this->getValidSalutationId(),
                    'firstName' => 'Max',
                    'lastName' => 'Mustermann',
                    'street' => 'Ebbinghoff 10',
                    'zipcode' => '48624',
                    'city' => 'Schöppingen',
                    'countryId' => $this->getValidCountryId(),
                ],
            ],
            'lineItems' => [],
            'deliveries' => [],
            'transactions' => [
                [
                    'id' => $transactionId,
                    'paymentMethodId' => $paymentMethodId,
                    'stateId' => $transactionStateId,
                    'amount' => new CalculatedPrice(100, 100, new CalculatedTaxCollection(), new TaxRuleCollection(), 1),
                    'customFields' => [
                        SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_ORDER_ID => $paypalOrderId,
                        SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_PUI_INSTRUCTION => $instructions,
                    ],
                ],
            ],
            'context' => '{}',
            'payload' => '{}',
            'itemRounding' => (new CashRoundingConfig(2, 0.01, true))->jsonSerialize(),
            'totalRounding' => (new CashRoundingConfig(2, 0.01, true))->jsonSerialize(),
        ];

        /** @var EntityRepository $orderRepository */
        $orderRepository = $this->getContainer()->get('order.repository');
        $orderRepository->upsert([$order], Context::createDefaultContext());

        $this->getContainer()->get(OrderTransactionStateHandler::class)->process($transactionId, Context::createDefaultContext());

        /** @var OrderTransactionEntity|null $transaction */
        $transaction = $this->orderTransactionRepository->search(new Criteria([$transactionId]), Context::createDefaultContext())->getEntities()->first();

        static::assertNotNull($transaction);

        return $transaction;
    }
}
