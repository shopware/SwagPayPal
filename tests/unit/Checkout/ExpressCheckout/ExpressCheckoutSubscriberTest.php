<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\ExpressCheckout;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Storefront\Event\SwitchBuyBoxVariantEvent;
use Shopware\Storefront\Page\Navigation\NavigationPage;
use Shopware\Storefront\Page\Navigation\NavigationPageLoadedEvent;
use Shopware\Storefront\Pagelet\Wishlist\GuestWishlistPagelet;
use Shopware\Storefront\Pagelet\Wishlist\GuestWishlistPageletLoadedEvent;
use Swag\PayPal\Checkout\Cart\Service\ExcludedProductValidator;
use Swag\PayPal\Checkout\ExpressCheckout\ExpressCheckoutButtonData;
use Swag\PayPal\Checkout\ExpressCheckout\ExpressCheckoutSubscriber;
use Swag\PayPal\Checkout\ExpressCheckout\Service\PayPalExpressCheckoutDataService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Util\PaymentMethodUtil;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ExpressCheckoutSubscriber::class)]
class ExpressCheckoutSubscriberTest extends TestCase
{
    #[DataProvider('eventProvider')]
    public function testTestSessionUsesTheSandboxExceptOnCacheablePages(NavigationPageLoadedEvent|GuestWishlistPageletLoadedEvent|SwitchBuyBoxVariantEvent $event): void
    {
        $testModeScope = new TestModeScope();
        $usesSandbox = [];
        $dataService = static::createStub(PayPalExpressCheckoutDataService::class);
        $dataService->method('buildExpressCheckoutButtonData')->willReturnCallback(static function () use ($testModeScope, &$usesSandbox): ?ExpressCheckoutButtonData {
            $usesSandbox[] = $testModeScope->isActive();

            return null;
        });
        $paymentMethodUtil = static::createStub(PaymentMethodUtil::class);
        $paymentMethodUtil->method('isPaymentMethodActive')->willReturn(true);
        /** @var StaticEntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ExpressCheckoutSubscriber(
            $dataService,
            static::createStub(SettingsValidationServiceInterface::class),
            SystemConfigServiceMock::createWithoutCredentials([Settings::ECS_LISTING_ENABLED => true]),
            $paymentMethodUtil,
            static::createStub(ExcludedProductValidator::class),
            $customerRepository,
            $testModeScope,
        ));

        $dispatcher->dispatch($event);
        $event->getRequest()->attributes->set(PlatformRequest::ATTRIBUTE_HTTP_CACHE, true);
        $dispatcher->dispatch($event);

        static::assertSame([true, false], $usesSandbox);
    }

    public static function eventProvider(): \Generator
    {
        $testSession = Generator::generateSalesChannelContext();
        $testSession->addState(TestModeScope::CONTEXT_STATE);

        yield 'page' => [new NavigationPageLoadedEvent(new NavigationPage(), $testSession, new Request())];
        yield 'pagelet' => [new GuestWishlistPageletLoadedEvent(new GuestWishlistPagelet(), $testSession, new Request())];
        yield 'variant switch' => [new SwitchBuyBoxVariantEvent('element-id', new SalesChannelProductEntity(), null, new Request(), $testSession)];
    }
}
