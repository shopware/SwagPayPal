<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\TestMode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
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
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionHintSubscriber::class)]
class TestSessionHintSubscriberTest extends TestCase
{
    #[DataProvider('dataProviderHint')]
    public function testHint(
        bool $expected,
        ?bool $testOrder = null,
        bool $testSession = true,
        bool $sandboxAccount = false,
        bool $payPalActive = true,
        string $eventPrefix = '',
    ): void {
        $context = Generator::generateSalesChannelContext();
        if ($testSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        $event = new CheckoutConfirmPageLoadedEvent(new CheckoutConfirmPage(), $context, new Request());
        if ($testOrder !== null) {
            $page = new AccountEditOrderPage();
            $page->setOrder(TestOrderFactory::createOrder($testOrder));
            $event = new AccountEditOrderPageLoadedEvent($page, $context, new Request());
        }

        $settings = $sandboxAccount ? [Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id', Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret'] : [];
        $paymentMethodUtil = static::createStub(PaymentMethodUtil::class);
        $paymentMethodUtil->method('isPaymentMethodActive')->willReturn($payPalActive);

        // the subscriber and the validation share the scope, as in the service container
        $testModeScope = new TestModeScope();
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addSubscriber(new TestSessionHintSubscriber(
            $testModeScope,
            new SettingsValidationService(SystemConfigServiceMock::createWithoutCredentials($settings), new NullLogger(), $testModeScope),
            $paymentMethodUtil,
        ));
        $eventDispatcher->dispatch($event, $eventPrefix . $event::class);

        static::assertSame($expected, $event->getPage()->hasExtension(TestSessionHintSubscriber::EXTENSION_NAME));
    }

    /**
     * @return iterable<string, array<string, bool|string>>
     */
    public static function dataProviderHint(): iterable
    {
        yield 'new order' => ['expected' => true];
        yield 'new order in the subscription checkout' => ['expected' => true, 'eventPrefix' => 'subscription.'];
        yield 'new order with a sandbox account' => ['expected' => false, 'sandboxAccount' => true];
        yield 'new order without PayPal in the sales channel' => ['expected' => false, 'payPalActive' => false];
        yield 'new order outside a test session' => ['expected' => false, 'testSession' => false];
        yield 'test order paid again' => ['expected' => true, 'testOrder' => true];
        yield 'test order paid again with a sandbox account' => ['expected' => false, 'testOrder' => true, 'sandboxAccount' => true];
        // e.g. the customer of a test order created in the Administration, who must not see test markers
        yield 'test order paid again outside a test session' => ['expected' => false, 'testOrder' => true, 'testSession' => false];
        yield 'live order paid again' => ['expected' => false, 'testOrder' => false];
    }
}
