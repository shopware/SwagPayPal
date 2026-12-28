<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Storefront\Data;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Swag\PayPal\Checkout\Payment\Method\ACDCHandler;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\CredentialsUtilInterface;
use Swag\PayPal\Setting\Service\SettingsValidationServiceInterface;
use Swag\PayPal\Storefront\Data\CheckoutDataMethodInterface;
use Swag\PayPal\Storefront\Data\CheckoutDataSubscriber;
use Swag\PayPal\Storefront\Data\Service\AbstractCheckoutDataService;
use Swag\PayPal\Storefront\Data\Service\ScriptConfigService;
use Swag\PayPal\Storefront\Data\Struct\AbstractCheckoutData;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CheckoutDataSubscriber::class)]
class CheckoutDataSubscriberTest extends TestCase
{
    private TestModeScope $testModeScope;

    private ?bool $usesSandbox = null;

    private ?string $scriptConfigUrl = null;

    protected function setUp(): void
    {
        $this->testModeScope = new TestModeScope();
    }

    #[DataProvider('editedOrderProvider')]
    public function testEditedOrderDecidesTheEnvironment(bool $isTestOrder, bool $isTestSession): void
    {
        $page = new AccountEditOrderPage();
        $page->setOrder(TestOrderFactory::createOrder($isTestOrder));

        $this->createSubscriber()->onAccountOrderEditLoaded(new AccountEditOrderPageLoadedEvent($page, $this->createContext($isTestSession), new Request()));

        static::assertSame($isTestOrder, $this->usesSandbox);
        static::assertNull($this->scriptConfigUrl);
    }

    public static function editedOrderProvider(): \Generator
    {
        yield 'test order outside a test session' => [true, false];
        yield 'live order in a test session' => [false, true];
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testConfirmPageFollowsTheSession(bool $isTestSession): void
    {
        $page = new CheckoutConfirmPage();
        $page->setCart(new Cart(Uuid::randomHex()));

        $this->createSubscriber()->onCheckoutConfirmLoaded(new CheckoutConfirmPageLoadedEvent($page, $this->createContext($isTestSession), new Request(attributes: [PlatformRequest::ATTRIBUTE_NO_STORE => true])));

        static::assertSame($isTestSession, $this->usesSandbox);
        static::assertNull($this->scriptConfigUrl);
    }

    private function createSubscriber(): CheckoutDataSubscriber
    {
        $dataService = static::createStub(AbstractCheckoutDataService::class);
        $dataService->method('buildCheckoutData')->willReturnCallback(function (): ?AbstractCheckoutData {
            $this->usesSandbox = $this->testModeScope->isActive();
            $this->scriptConfigUrl = (new ScriptConfigService(static::createStub(CredentialsUtilInterface::class), static::createStub(RouterInterface::class), $this->testModeScope))->getUrl();

            return null;
        });

        $method = static::createStub(CheckoutDataMethodInterface::class);
        $method->method('getHandler')->willReturn(ACDCHandler::class);
        $method->method('getCheckoutDataService')->willReturn($dataService);

        return new CheckoutDataSubscriber(
            static::createStub(SettingsValidationServiceInterface::class),
            new RequestStack(),
            new EventDispatcher(),
            $this->testModeScope,
            [$method],
        );
    }

    private function createContext(bool $isTestSession): SalesChannelContext
    {
        $context = Generator::generateSalesChannelContext();
        $context->getPaymentMethod()->setHandlerIdentifier(ACDCHandler::class);
        if ($isTestSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        return $context;
    }
}
