<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\PUI;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\Error\PaymentMethodBlockedError;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\PayPalSDK\Struct\V2\Order\PaymentSource\PayUponInvoice;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Finish\CheckoutFinishPage;
use Shopware\Storefront\Page\Checkout\Finish\CheckoutFinishPageLoadedEvent;
use Swag\PayPal\Checkout\Payment\Method\PUIHandler;
use Swag\PayPal\Checkout\PUI\PUIFraudNetData;
use Swag\PayPal\Checkout\PUI\PUIPaymentInstructionData;
use Swag\PayPal\Checkout\PUI\PUISubscriber;
use Swag\PayPal\Checkout\PUI\Service\PUIFraudNetDataService;
use Swag\PayPal\Checkout\PUI\Service\PUIPaymentInstructionDataService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Exception\PayPalSettingsInvalidException;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PUISubscriber::class)]
class PUISubscriberTest extends TestCase
{
    private PUISubscriber $subscriber;

    /**
     * @var SettingsValidationServiceInterface&MockObject
     */
    private SettingsValidationServiceInterface $settingsValidationService;

    /**
     * @var PUIFraudNetDataService&MockObject
     */
    private PUIFraudNetDataService $puiFraudNetDataService;

    /**
     * @var PUIPaymentInstructionDataService&MockObject
     */
    private PUIPaymentInstructionDataService $puiPaymentInstructionDataService;

    private SalesChannelContext $salesChannelContext;

    private TestModeScope $testModeScope;

    protected function setUp(): void
    {
        $this->testModeScope = new TestModeScope();
        $this->settingsValidationService = $this->createMock(SettingsValidationServiceInterface::class);
        $this->puiFraudNetDataService = $this->createMock(PUIFraudNetDataService::class);
        $this->puiPaymentInstructionDataService = $this->createMock(PUIPaymentInstructionDataService::class);

        $this->salesChannelContext = Generator::generateSalesChannelContext();

        $this->subscriber = new PUISubscriber(
            $this->settingsValidationService,
            $this->puiFraudNetDataService,
            $this->puiPaymentInstructionDataService,
            $this->testModeScope,
        );
    }

    public function testGetSubscribedEvents(): void
    {
        $expectedEvents = [
            AccountEditOrderPageLoadedEvent::class => 'onAccountOrderEditLoaded',
            CheckoutConfirmPageLoadedEvent::class => 'onCheckoutConfirmLoaded',
            CheckoutFinishPageLoadedEvent::class => 'onCheckoutFinishLoaded',
        ];

        $actualEvents = PUISubscriber::getSubscribedEvents();

        static::assertEquals($expectedEvents, $actualEvents);
    }

    public function testOnAccountOrderEditLoadedWithValidSettings(): void
    {
        $paymentMethod = $this->salesChannelContext->getPaymentMethod();
        $paymentMethod->setHandlerIdentifier(PUIHandler::class);
        $this->settingsValidationService->expects($this->once())->method('validate');
        $fraudNetData = new PUIFraudNetData();
        $this->puiFraudNetDataService->method('buildCheckoutData')->willReturn($fraudNetData);

        $page = new AccountEditOrderPage();
        $page->setOrder(new OrderEntity());
        $event = new AccountEditOrderPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onAccountOrderEditLoaded($event);
        $extension = $page->getExtension(PUISubscriber::PAYPAL_PUI_FRAUDNET_PAGE_EXTENSION_ID);
        static::assertSame($fraudNetData, $extension);
    }

    #[DataProvider('editedOrderProvider')]
    public function testEditedOrderDecidesTheEnvironment(bool $isTestOrder, bool $isTestSession): void
    {
        $this->salesChannelContext->getPaymentMethod()->setHandlerIdentifier(PUIHandler::class);
        if ($isTestSession) {
            $this->salesChannelContext->addState(TestModeScope::CONTEXT_STATE);
        }

        $usesSandbox = null;
        $this->puiFraudNetDataService->expects($this->once())->method('buildCheckoutData')->willReturnCallback(function () use (&$usesSandbox): PUIFraudNetData {
            $usesSandbox = $this->testModeScope->isActive();

            return new PUIFraudNetData();
        });

        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder($isTestOrder));
        $this->subscriber->onAccountOrderEditLoaded(new AccountEditOrderPageLoadedEvent($page, $this->salesChannelContext, new Request()));

        static::assertSame($isTestOrder, $usesSandbox);
    }

    public static function editedOrderProvider(): \Generator
    {
        yield 'test order outside a test session' => [true, false];
        yield 'live order in a test session' => [false, true];
    }

    public function testOnAccountOrderEditLoadedWithInvalidPaymentMethod(): void
    {
        $paymentMethod = $this->salesChannelContext->getPaymentMethod();
        $paymentMethod->setHandlerIdentifier('InvalidHandler');
        $this->puiFraudNetDataService->expects($this->never())->method('buildCheckoutData');

        $page = new AccountEditOrderPage();
        $page->setOrder(new OrderEntity());
        $event = new AccountEditOrderPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onAccountOrderEditLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_FRAUDNET_PAGE_EXTENSION_ID));
    }

    public function testOnAccountOrderEditLoadedWithInvalidSettings(): void
    {
        $paymentMethod = $this->salesChannelContext->getPaymentMethod();
        $paymentMethod->setHandlerIdentifier(PUIHandler::class);
        $this->settingsValidationService->method('validate')->willThrowException(new PayPalSettingsInvalidException('Invalid settings'));
        $this->puiFraudNetDataService->expects($this->never())->method('buildCheckoutData');

        $page = new AccountEditOrderPage();
        $page->setOrder(new OrderEntity());
        $event = new AccountEditOrderPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onAccountOrderEditLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_FRAUDNET_PAGE_EXTENSION_ID));
    }

    public function testOnCheckoutConfirmLoadedWithValidSettings(): void
    {
        $paymentMethod = $this->salesChannelContext->getPaymentMethod();
        $paymentMethod->setHandlerIdentifier(PUIHandler::class);
        $this->settingsValidationService->expects($this->once())->method('validate');
        $fraudNetData = new PUIFraudNetData();
        $this->puiFraudNetDataService->method('buildCheckoutData')->willReturn($fraudNetData);

        $cart = new Cart('test');
        $cart->setErrors(new ErrorCollection());
        $page = new CheckoutConfirmPage();
        $page->setCart($cart);
        $event = new CheckoutConfirmPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutConfirmLoaded($event);
        $extension = $page->getExtension(PUISubscriber::PAYPAL_PUI_FRAUDNET_PAGE_EXTENSION_ID);
        static::assertSame($fraudNetData, $extension);
    }

    public function testConfirmPageOfATestSessionUsesTheSandbox(): void
    {
        $this->salesChannelContext->getPaymentMethod()->setHandlerIdentifier(PUIHandler::class);
        $this->salesChannelContext->addState(TestModeScope::CONTEXT_STATE);

        $usesSandbox = null;
        $this->puiFraudNetDataService->expects($this->once())->method('buildCheckoutData')->willReturnCallback(function () use (&$usesSandbox): PUIFraudNetData {
            $usesSandbox = $this->testModeScope->isActive();

            return new PUIFraudNetData();
        });

        $page = new CheckoutConfirmPage();
        $page->setCart(new Cart('test'));
        $this->subscriber->onCheckoutConfirmLoaded(new CheckoutConfirmPageLoadedEvent($page, $this->salesChannelContext, new Request()));

        static::assertTrue($usesSandbox);
    }

    public function testOnCheckoutConfirmLoadedWithInvalidPaymentMethod(): void
    {
        $paymentMethod = $this->salesChannelContext->getPaymentMethod();
        $paymentMethod->setHandlerIdentifier('InvalidHandler');
        $this->puiFraudNetDataService->expects($this->never())->method('buildCheckoutData');

        $cart = new Cart('test');
        $cart->setErrors(new ErrorCollection());
        $page = new CheckoutConfirmPage();
        $page->setCart($cart);
        $event = new CheckoutConfirmPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutConfirmLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_FRAUDNET_PAGE_EXTENSION_ID));
    }

    public function testOnCheckoutConfirmLoadedWithInvalidSettings(): void
    {
        $paymentMethod = $this->salesChannelContext->getPaymentMethod();
        $paymentMethod->setHandlerIdentifier(PUIHandler::class);
        $this->settingsValidationService->method('validate')->willThrowException(new PayPalSettingsInvalidException('Invalid settings'));
        $this->puiFraudNetDataService->expects($this->never())->method('buildCheckoutData');

        $cart = new Cart('test');
        $cart->setErrors(new ErrorCollection());
        $page = new CheckoutConfirmPage();
        $page->setCart($cart);
        $event = new CheckoutConfirmPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutConfirmLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_FRAUDNET_PAGE_EXTENSION_ID));
    }

    public function testOnCheckoutConfirmLoadedWithBlockingErrors(): void
    {
        $paymentMethod = $this->salesChannelContext->getPaymentMethod();
        $paymentMethod->setHandlerIdentifier(PUIHandler::class);
        $this->settingsValidationService->expects($this->once())->method('validate');
        $this->puiFraudNetDataService->expects($this->never())->method('buildCheckoutData');

        $cart = new Cart('test');
        $errors = new ErrorCollection();
        /** @deprecated tag:v11.0.0 - The order of parameters will be changed to: $id, $name, $reason */
        $errors->add(new PaymentMethodBlockedError('test-payment-method', 'test', $paymentMethod->getId()));
        $cart->setErrors($errors);
        $page = new CheckoutConfirmPage();
        $page->setCart($cart);
        $event = new CheckoutConfirmPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutConfirmLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_FRAUDNET_PAGE_EXTENSION_ID));
    }

    public function testOnCheckoutFinishLoadedWithValidSettings(): void
    {
        $this->settingsValidationService->expects($this->once())->method('validate');
        $paymentInstructionData = new PUIPaymentInstructionData();
        $paymentInstructionData->setPaymentInstructions(new PayUponInvoice());
        $this->puiPaymentInstructionDataService->method('buildFinishData')->willReturn($paymentInstructionData);

        $page = $this->createFinishPage();
        $event = new CheckoutFinishPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutFinishLoaded($event);
        $extension = $page->getExtension(PUISubscriber::PAYPAL_PUI_PAYMENT_INSTRUCTIONS_PAGE_EXTENSION_ID);
        static::assertSame($paymentInstructionData, $extension);

        // @deprecated tag:v11.0.0 - remove if condition with min-version of 6.7.2.0, keep content
        // @phpstan-ignore-next-line method may or may not exist depending on Shopware version
        if (method_exists($page, 'isLogoutCustomer')) {
            static::assertTrue($page->isLogoutCustomer());
        }
    }

    public function testOnCheckoutFinishLoadedDefersGuestLogoutWhilePolling(): void
    {
        $this->settingsValidationService->expects($this->once())->method('validate');
        $paymentInstructionData = new PUIPaymentInstructionData();
        $this->puiPaymentInstructionDataService->method('buildFinishData')->willReturn($paymentInstructionData);

        $page = $this->createFinishPage();
        $event = new CheckoutFinishPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutFinishLoaded($event);
        static::assertSame($paymentInstructionData, $page->getExtension(PUISubscriber::PAYPAL_PUI_PAYMENT_INSTRUCTIONS_PAGE_EXTENSION_ID));

        // @deprecated tag:v11.0.0 - remove if condition with min-version of 6.7.2.0, keep content
        // @phpstan-ignore-next-line method may or may not exist depending on Shopware version
        if (method_exists($page, 'isLogoutCustomer')) {
            static::assertFalse($page->isLogoutCustomer());
        }
    }

    public function testFinishPageOfATestOrderUsesTheSandbox(): void
    {
        $usesSandbox = null;
        $this->puiPaymentInstructionDataService->expects($this->once())->method('buildFinishData')->willReturnCallback(function () use (&$usesSandbox): ?PUIPaymentInstructionData {
            $usesSandbox = $this->testModeScope->isActive();

            return null;
        });

        $page = $this->createFinishPage(TestOrderFactory::createOrder());
        $this->subscriber->onCheckoutFinishLoaded(new CheckoutFinishPageLoadedEvent($page, $this->salesChannelContext, new Request()));

        static::assertTrue($usesSandbox);
    }

    public function testOnCheckoutFinishLoadedWithInvalidSettings(): void
    {
        $this->settingsValidationService->method('validate')->willThrowException(new PayPalSettingsInvalidException('Invalid settings'));
        $this->puiPaymentInstructionDataService->expects($this->never())->method('buildFinishData');

        $transaction = new OrderTransactionEntity();
        $transaction->setId('test-id');
        $transactions = new OrderTransactionCollection([$transaction]);
        $order = new OrderEntity();
        $order->setTransactions($transactions);
        $page = new CheckoutFinishPage();
        $page->setOrder($order);
        $event = new CheckoutFinishPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutFinishLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_PAYMENT_INSTRUCTIONS_PAGE_EXTENSION_ID));
    }

    public function testOnCheckoutFinishLoadedWithNoTransactions(): void
    {
        $this->settingsValidationService->expects($this->once())->method('validate');
        $this->puiPaymentInstructionDataService->expects($this->never())->method('buildFinishData');

        $order = new OrderEntity();
        $page = new CheckoutFinishPage();
        $page->setOrder($order);
        $event = new CheckoutFinishPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutFinishLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_PAYMENT_INSTRUCTIONS_PAGE_EXTENSION_ID));
    }

    public function testOnCheckoutFinishLoadedWithEmptyTransactions(): void
    {
        $this->settingsValidationService->expects($this->once())->method('validate');
        $this->puiPaymentInstructionDataService->expects($this->never())->method('buildFinishData');

        $transactions = new OrderTransactionCollection([]);
        $order = new OrderEntity();
        $order->setTransactions($transactions);
        $page = new CheckoutFinishPage();
        $page->setOrder($order);
        $event = new CheckoutFinishPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutFinishLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_PAYMENT_INSTRUCTIONS_PAGE_EXTENSION_ID));
    }

    public function testOnCheckoutFinishLoadedWithNoPaymentInstructionData(): void
    {
        $this->settingsValidationService->expects($this->once())->method('validate');
        $this->puiPaymentInstructionDataService->method('buildFinishData')->willReturn(null);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('test-id');
        $transactions = new OrderTransactionCollection([$transaction]);
        $order = new OrderEntity();
        $order->setTransactions($transactions);
        $page = new CheckoutFinishPage();
        $page->setOrder($order);
        $event = new CheckoutFinishPageLoadedEvent($page, $this->salesChannelContext, new Request());

        $this->subscriber->onCheckoutFinishLoaded($event);
        static::assertNull($page->getExtension(PUISubscriber::PAYPAL_PUI_PAYMENT_INSTRUCTIONS_PAGE_EXTENSION_ID));
    }

    private function createFinishPage(OrderEntity $order = new OrderEntity()): CheckoutFinishPage
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId('test-id');
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        $page = new CheckoutFinishPage();
        $page->setOrder($order);

        // @deprecated tag:v11.0.0 - remove if condition with min-version of 6.7.2.0, keep content
        // @phpstan-ignore-next-line method may or may not exist depending on Shopware version
        if (method_exists($page, 'setLogoutCustomer')) {
            $page->setLogoutCustomer(true);
        }

        return $page;
    }
}
