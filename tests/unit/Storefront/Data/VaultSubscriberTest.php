<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Storefront\Data;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Storefront\Data\Service\VaultDataService;
use Swag\PayPal\Storefront\Data\Struct\VaultData;
use Swag\PayPal\Storefront\Data\VaultSubscriber;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(VaultSubscriber::class)]
class VaultSubscriberTest extends TestCase
{
    #[DataProvider('pageProvider')]
    public function testOnlyLiveOrdersOfferSavedPaymentMethods(CheckoutConfirmPageLoadedEvent|AccountEditOrderPageLoadedEvent $event, bool $isOffered): void
    {
        $vaultDataService = static::createStub(VaultDataService::class);
        $vaultDataService->method('buildData')->willReturn(new VaultData());

        (new VaultSubscriber(static::createStub(SettingsValidationServiceInterface::class), $vaultDataService, new TestModeScope()))->addVaultData($event);

        static::assertSame($isOffered, $event->getPage()->hasExtension(VaultSubscriber::VAULT_EXTENSION));
    }

    public static function pageProvider(): \Generator
    {
        $normalSession = Generator::generateSalesChannelContext();
        $testSession = Generator::generateSalesChannelContext();
        $testSession->addState(TestModeScope::CONTEXT_STATE);
        $testOrderPage = new AccountEditOrderPage();
        $testOrderPage->setOrder(TestOrderFactory::createOrder());
        $liveOrderPage = new AccountEditOrderPage();
        $liveOrderPage->setOrder(TestOrderFactory::createOrder(false));

        yield 'checkout' => [new CheckoutConfirmPageLoadedEvent(new CheckoutConfirmPage(), $normalSession, new Request()), true];
        yield 'checkout of a test session' => [new CheckoutConfirmPageLoadedEvent(new CheckoutConfirmPage(), $testSession, new Request()), false];
        yield 'live order paid again in a test session' => [new AccountEditOrderPageLoadedEvent($liveOrderPage, $testSession, new Request()), true];
        yield 'test order paid again outside a test session' => [new AccountEditOrderPageLoadedEvent($testOrderPage, $normalSession, new Request()), false];
    }
}
