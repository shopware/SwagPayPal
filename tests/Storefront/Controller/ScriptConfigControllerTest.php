<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Checkout\TestMode\CustomerOrderLoader;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SandboxCredentialsCheck;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Storefront\Controller\ScriptConfigController;
use Swag\PayPal\Test\Checkout\TestMode\TestOrderFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ScriptConfigController::class)]
class ScriptConfigControllerTest extends TestCase
{
    private const LIVE_ACCOUNT = [
        Settings::CLIENT_ID => 'live-client-id',
        Settings::CLIENT_SECRET => 'live-client-secret',
        Settings::MERCHANT_PAYER_ID => 'live-merchant-id',
        Settings::SANDBOX => false,
    ];

    private const SANDBOX_ACCOUNT = [
        Settings::CLIENT_ID_SANDBOX => 'sandbox-client-id',
        Settings::CLIENT_SECRET_SANDBOX => 'sandbox-client-secret',
        Settings::MERCHANT_PAYER_ID_SANDBOX => 'sandbox-merchant-id',
    ];

    public function testTestSessionGetsTheSandboxAccount(): void
    {
        $config = $this->getConfig([...self::LIVE_ACCOUNT, ...self::SANDBOX_ACCOUNT], testSession: true);

        static::assertSame([
            'available' => true,
            'clientId' => 'sandbox-client-id',
            'environment' => 'sandbox',
            'merchantPayerId' => 'sandbox-merchant-id',
            'partnerAttributionId' => PartnerAttributionId::PAYPAL_PPCP,
        ], $config);
    }

    public function testTestSessionWithoutSandboxAccountHasNoPayPal(): void
    {
        static::assertSame(['available' => false], $this->getConfig(self::LIVE_ACCOUNT, testSession: true));
    }

    public function testOtherSessionsGetTheConfiguredAccount(): void
    {
        $config = $this->getConfig([...self::LIVE_ACCOUNT, ...self::SANDBOX_ACCOUNT], testSession: false);

        static::assertSame('live-client-id', $config['clientId'] ?? null);
        static::assertSame('production', $config['environment'] ?? null);
    }

    public function testLiveOrderPaidAgainInATestSessionGetsTheConfiguredAccount(): void
    {
        $order = TestOrderFactory::createOrder(false);
        $order->setId(Uuid::randomHex());

        // the order decides, not the session
        $config = $this->getConfig([...self::LIVE_ACCOUNT, ...self::SANDBOX_ACCOUNT], testSession: true, orders: new OrderCollection([$order]), orderId: $order->getId());

        static::assertSame('live-client-id', $config['clientId'] ?? null);
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private function getConfig(array $settings, bool $testSession, ?OrderCollection $orders = null, ?string $orderId = null): array
    {
        $testModeScope = new TestModeScope();
        // keyed by the sales channel, as core 6.7.0.0's stub has no fallback to the default scope
        $systemConfigService = new StaticSystemConfigService([TestDefaults::SALES_CHANNEL => $settings]);
        /** @var StaticEntityRepository<OrderCollection> $orderRepository */
        $orderRepository = new StaticEntityRepository($orders !== null ? [$orders] : []);

        $controller = new ScriptConfigController(
            $testModeScope,
            new CustomerOrderLoader($orderRepository),
            new SettingsValidationService($systemConfigService, new NullLogger(), $testModeScope, new SandboxCredentialsCheck($systemConfigService)),
            new CredentialsUtil($systemConfigService, $testModeScope),
        );

        $request = new Request($orderId !== null ? ['orderId' => $orderId] : []);
        $content = $controller->scriptConfig($request, $this->createContext($testSession))->getContent();
        static::assertIsString($content);

        $config = \json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($config);

        return $config;
    }

    private function createContext(bool $testSession): SalesChannelContext
    {
        $customer = new CustomerEntity();
        $customer->setId('customer-id');

        $context = Generator::generateSalesChannelContext(customer: $customer);
        if ($testSession) {
            $context->addState(TestModeScope::CONTEXT_STATE);
        }

        return $context;
    }
}
