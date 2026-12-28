<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\TestMode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Checkout\TestMode\TestSessionHintSubscriber;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Util\PaymentMethodUtil;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionHintSubscriber::class)]
class TestSessionHintSubscriberTest extends TestCase
{
    public function testGetSubscribedEvents(): void
    {
        $events = TestSessionHintSubscriber::getSubscribedEvents();

        static::assertCount(3, $events);
        static::assertSame('addHintToConfirmPage', $events[CheckoutConfirmPageLoadedEvent::class]);
        static::assertSame('addHintToConfirmPage', $events['subscription.' . CheckoutConfirmPageLoadedEvent::class]);
        static::assertSame('addHintToEditOrderPage', $events[AccountEditOrderPageLoadedEvent::class]);
    }

    public function testTestSessionWithoutSandboxAccountShowsTheHint(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber([])->addHintToConfirmPage(new CheckoutConfirmPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertTrue($page->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    public function testTestSessionWithSandboxAccountShowsNoHint(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber([
            Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id',
            Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret',
        ])->addHintToConfirmPage(new CheckoutConfirmPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertFalse($page->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    public function testOtherSessionsShowNoHint(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber([])->addHintToConfirmPage(new CheckoutConfirmPageLoadedEvent($page, $this->createContext(testSession: false), new Request()));

        static::assertFalse($page->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    public function testSalesChannelWithoutPayPalShowsNoHint(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber([], payPalActive: false)->addHintToConfirmPage(new CheckoutConfirmPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertFalse($page->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    public function testTestOrderPaidAgainInATestSessionShowsTheHint(): void
    {
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder());

        $this->createSubscriber([])->addHintToEditOrderPage(new AccountEditOrderPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertTrue($page->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    public function testTestOrderPaidAgainWithSandboxAccountShowsNoHint(): void
    {
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder());

        $this->createSubscriber([
            Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id',
            Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret',
        ])->addHintToEditOrderPage(new AccountEditOrderPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertFalse($page->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    public function testTestOrderPaidAgainOutsideATestSessionShowsNoHint(): void
    {
        // e.g. the customer of a test order created in the Administration, who must not see test markers
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder());

        $this->createSubscriber([])->addHintToEditOrderPage(new AccountEditOrderPageLoadedEvent($page, $this->createContext(testSession: false), new Request()));

        static::assertFalse($page->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    public function testLiveOrderPaidAgainInATestSessionShowsNoHint(): void
    {
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder(false));

        $this->createSubscriber([])->addHintToEditOrderPage(new AccountEditOrderPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertFalse($page->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    /**
     * @param array<string, string> $settings
     */
    private function createSubscriber(array $settings, bool $payPalActive = true): TestSessionHintSubscriber
    {
        $paymentMethodUtil = static::createStub(PaymentMethodUtil::class);
        $paymentMethodUtil->method('isPaymentMethodActive')->willReturn($payPalActive);

        // the subscriber and the validation share the scope, as in the service container
        $testModeScope = new TestModeScope();

        return new TestSessionHintSubscriber(
            $testModeScope,
            new SettingsValidationService(SystemConfigServiceMock::createWithoutCredentials($settings), new NullLogger(), $testModeScope),
            $paymentMethodUtil,
        );
    }

    private function createContext(bool $testSession): SalesChannelContext
    {
        $context = Generator::generateSalesChannelContext();
        if ($testSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        return $context;
    }
}
