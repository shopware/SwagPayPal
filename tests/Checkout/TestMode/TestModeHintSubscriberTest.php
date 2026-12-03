<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\TestMode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Swag\PayPal\Checkout\TestMode\TestModeHintSubscriber;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SandboxCredentialsCheck;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\PaymentMethodUtil;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestModeHintSubscriber::class)]
class TestModeHintSubscriberTest extends TestCase
{
    public function testTestSessionWithoutSandboxAccountShowsTheHint(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber([])->addHintToConfirmPage(new CheckoutConfirmPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertTrue($page->hasExtension(TestModeHintSubscriber::EXTENSION_NAME));
    }

    public function testTestSessionWithSandboxAccountShowsNoHint(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber([
            Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id',
            Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret',
        ])->addHintToConfirmPage(new CheckoutConfirmPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertFalse($page->hasExtension(TestModeHintSubscriber::EXTENSION_NAME));
    }

    public function testOtherSessionsShowNoHint(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber([])->addHintToConfirmPage(new CheckoutConfirmPageLoadedEvent($page, $this->createContext(testSession: false), new Request()));

        static::assertFalse($page->hasExtension(TestModeHintSubscriber::EXTENSION_NAME));
    }

    public function testSalesChannelWithoutPayPalShowsNoHint(): void
    {
        $page = new CheckoutConfirmPage();

        $this->createSubscriber([], payPalActive: false)->addHintToConfirmPage(new CheckoutConfirmPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertFalse($page->hasExtension(TestModeHintSubscriber::EXTENSION_NAME));
    }

    public function testTestOrderPaidAgainInATestSessionShowsTheHint(): void
    {
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder());

        $this->createSubscriber([])->addHintToEditOrderPage(new AccountEditOrderPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertTrue($page->hasExtension(TestModeHintSubscriber::EXTENSION_NAME));
    }

    public function testTestOrderPaidAgainOutsideATestSessionShowsNoHint(): void
    {
        // e.g. the customer of a test order created in the Administration, who must not see test markers
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder());

        $this->createSubscriber([])->addHintToEditOrderPage(new AccountEditOrderPageLoadedEvent($page, $this->createContext(testSession: false), new Request()));

        static::assertFalse($page->hasExtension(TestModeHintSubscriber::EXTENSION_NAME));
    }

    public function testLiveOrderPaidAgainInATestSessionShowsNoHint(): void
    {
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder(false));

        $this->createSubscriber([])->addHintToEditOrderPage(new AccountEditOrderPageLoadedEvent($page, $this->createContext(testSession: true), new Request()));

        static::assertFalse($page->hasExtension(TestModeHintSubscriber::EXTENSION_NAME));
    }

    /**
     * @param array<string, string> $settings
     */
    private function createSubscriber(array $settings, bool $payPalActive = true): TestModeHintSubscriber
    {
        $paymentMethodUtil = $this->createMock(PaymentMethodUtil::class);
        $paymentMethodUtil->method('isPaymentMethodActive')->willReturn($payPalActive);

        return new TestModeHintSubscriber(
            new TestModeScope(),
            // keyed by the sales channel, as core 6.7.0.0's stub has no fallback to the default scope
            new SandboxCredentialsCheck(new StaticSystemConfigService([TestDefaults::SALES_CHANNEL => $settings])),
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
