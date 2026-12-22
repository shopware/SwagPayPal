<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\InvoicePayment;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodDefinition;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\Checkout\Cart\Service\CartPriceService;
use Swag\PayPal\Checkout\Cart\Service\ExcludedProductValidator;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\SalesChannel\FilteredPaymentMethodRoute;
use Swag\PayPal\Checkout\SalesChannel\MethodEligibilityStateService;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Test\Unit\_fixtures\TestOrderFactory;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Util\Availability\AvailabilityService;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(FilteredPaymentMethodRoute::class)]
class FilteredPaymentMethodRouteTest extends TestCase
{
    /**
     * @param string[] $expectedIds
     */
    #[DataProvider('dataProviderExistingOrder')]
    public function testExistingOrderDecidesWhetherPayPalIsShown(bool $testOrder, bool $testSession, array $expectedIds): void
    {
        $order = TestOrderFactory::createOrder($testOrder);
        $order->setId(Uuid::randomHex());

        $context = Generator::generateSalesChannelContext();
        if ($testSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        $payPal = new PaymentMethodEntity();
        $payPal->setId('paypal');
        $payPal->setHandlerIdentifier(PayPalPaymentHandler::class);
        $invoice = new PaymentMethodEntity();
        $invoice->setId('invoice');
        $invoice->setHandlerIdentifier(InvoicePayment::class);

        $decorated = static::createStub(AbstractPaymentMethodRoute::class);
        $decorated->method('load')->willReturn(new PaymentMethodRouteResponse(new EntitySearchResult(
            PaymentMethodDefinition::ENTITY_NAME,
            2,
            new PaymentMethodCollection([$payPal, $invoice]),
            null,
            new Criteria(),
            $context->getContext(),
        )));

        $methodDataRegistry = static::createStub(PaymentMethodDataRegistry::class);
        $methodDataRegistry->method('isPayPalPaymentMethod')->willReturnCallback(static fn (PaymentMethodEntity $method): bool => $method === $payPal);

        $cartService = static::createStub(CartService::class);
        $cartService->method('getCart')->willReturn(new Cart('token'));

        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository([new OrderCollection([$order])]);

        // only the live credentials are complete
        $testModeScope = new TestModeScope();
        $route = new FilteredPaymentMethodRoute(
            $decorated,
            $methodDataRegistry,
            new SettingsValidationService(SystemConfigServiceMock::createWithCredentials(), new NullLogger(), $testModeScope),
            $cartService,
            static::createStub(CartPriceService::class),
            static::createStub(ExcludedProductValidator::class),
            new RequestStack(),
            static::createStub(AvailabilityService::class),
            $orderRepository,
            static::createStub(MethodEligibilityStateService::class),
            $testModeScope,
        );

        $request = new Request(['onlyAvailable' => true], [], ['orderId' => $order->getId()]);

        static::assertSame($expectedIds, \array_values($route->load($request, $context, new Criteria())->getPaymentMethods()->getIds()));
    }

    /**
     * @return iterable<string, array{bool, bool, string[]}>
     */
    public static function dataProviderExistingOrder(): iterable
    {
        yield 'test order outside a test session' => [true, false, ['invoice']];
        yield 'live order in a test session' => [false, true, ['paypal', 'invoice']];
    }
}
