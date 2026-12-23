<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Unit\Checkout\Payment\_fixtures\PendingCartOrderFixture;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PendingCartOrderService::class)]
class PendingCartOrderServiceTest extends TestCase
{
    use PayPalLogTrait;

    private Connection&MockObject $connection;

    private SystemConfigServiceMock $systemConfig;

    private PendingCartOrderService $service;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->systemConfig = SystemConfigServiceMock::createWithoutCredentials();
        // stored times are UTC, whatever the timezone of the clock is
        $this->service = new PendingCartOrderService(
            $this->connection,
            new MockClock('2026-12-01 13:00:00', 'Europe/Berlin'),
            $this->createPayPalLogger(),
            $this->systemConfig,
        );
    }

    #[DataProvider('domainProvider')]
    public function testRemembersPayPalOrderWithItsContext(?string $domainId): void
    {
        $this->connection
            ->expects($this->once())
            ->method('insert')
            ->with('swag_paypal_pending_cart_order', [
                'paypal_order_id' => PendingCartOrderFixture::PAYPAL_ORDER_ID,
                'context_token' => PendingCartOrderFixture::CONTEXT_TOKEN,
                'sales_channel_id' => Uuid::fromHexToBytes(PendingCartOrderFixture::SALES_CHANNEL_ID),
                'customer_id' => Uuid::fromHexToBytes(PendingCartOrderFixture::CUSTOMER_ID),
                'language_id' => Uuid::fromHexToBytes(PendingCartOrderFixture::LANGUAGE_ID),
                'currency_id' => Uuid::fromHexToBytes(PendingCartOrderFixture::CURRENCY_ID),
                'domain_id' => $domainId !== null ? Uuid::fromHexToBytes($domainId) : null,
                'payment_method_id' => Uuid::fromHexToBytes(PendingCartOrderFixture::PAYMENT_METHOD_ID),
                'cart_hash' => PendingCartOrderFixture::CART_HASH,
                'address_hash' => PendingCartOrderFixture::SHIPPING_ADDRESS_HASH . PendingCartOrderFixture::BILLING_ADDRESS_HASH,
                'order_data' => '{"tos":"on","revocation":"on","customerComment":"Please ring twice"}',
                'next_check_at' => '2026-12-01 12:02:00.000',
                'created_at' => '2026-12-01 12:00:00.000',
            ]);

        $confirmForm = new DataBag([
            'tos' => 'on',
            'revocation' => 'on',
            'customerComment' => 'Please ring twice',
            'product' => 'spb',
            'hash' => 'hash-of-the-browser',
        ]);
        $this->service->remember(PendingCartOrderFixture::PAYPAL_ORDER_ID, $this->createCart(), $confirmForm, $this->createContext($domainId));
    }

    public static function domainProvider(): \Generator
    {
        yield 'storefront' => [PendingCartOrderFixture::DOMAIN_ID];
        yield 'headless without a domain' => [null];
    }

    public function testRememberingNeverThrows(): void
    {
        $this->connection->method('insert')->willThrowException(new \RuntimeException('table is missing'));

        $this->service->remember(PendingCartOrderFixture::PAYPAL_ORDER_ID, $this->createCart(), new DataBag(), $this->createContext(null));

        $this->assertPayPalLogged(LogCode::CART_ORDER_REMEMBERING_FAILED, Level::Warning, [Log::PAYPAL_ORDER_ID => PendingCartOrderFixture::PAYPAL_ORDER_ID]);
    }

    #[DataProvider('cartWithoutHashProvider')]
    public function testDoesNotRememberPayPalOrderOfCartWithoutHash(?string $hash): void
    {
        $this->connection->expects($this->never())->method('insert');

        $this->service->remember(PendingCartOrderFixture::PAYPAL_ORDER_ID, $this->createCart($hash), new DataBag(), $this->createContext(null));

        $this->assertPayPalLogged(LogCode::CART_ORDER_REMEMBERING_FAILED, Level::Warning);
    }

    public static function cartWithoutHashProvider(): \Generator
    {
        yield 'never calculated' => [null];
        yield 'empty' => [''];
    }

    public function testRemembersNothingIfTurnedOff(): void
    {
        $this->systemConfig->set(Settings::SPB_ORDER_COMPLETION_ENABLED, false, PendingCartOrderFixture::SALES_CHANNEL_ID);

        $this->connection->expects($this->never())->method('insert');

        $this->service->remember(PendingCartOrderFixture::PAYPAL_ORDER_ID, $this->createCart(), new DataBag(), $this->createContext(null));

        static::assertFalse($this->service->isEnabled(PendingCartOrderFixture::SALES_CHANNEL_ID));
        static::assertTrue($this->service->isEnabled('another-sales-channel'));
        static::assertSame([], $this->getPayPalLogRecords());
    }

    public function testClearingDoesNotFailBeforeTheTableExists(): void
    {
        $this->connection
            ->expects($this->once())
            ->method('executeStatement')
            ->willThrowException(new TableNotFoundException(static::createStub(DriverException::class), null));

        $this->service->clear();
    }

    private function createCart(?string $hash = PendingCartOrderFixture::CART_HASH): Cart
    {
        $cart = new Cart(PendingCartOrderFixture::CONTEXT_TOKEN);
        $cart->setHash($hash);

        return $cart;
    }

    private function createContext(?string $domainId): SalesChannelContext
    {
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getToken')->willReturn(PendingCartOrderFixture::CONTEXT_TOKEN);
        $context->method('getSalesChannelId')->willReturn(PendingCartOrderFixture::SALES_CHANNEL_ID);
        $context->method('getCustomerId')->willReturn(PendingCartOrderFixture::CUSTOMER_ID);
        $context->method('getCustomer')->willReturn((new CustomerEntity())->assign([
            'activeShippingAddress' => (new CustomerAddressEntity())->assign(['hash' => PendingCartOrderFixture::SHIPPING_ADDRESS_HASH]),
            'activeBillingAddress' => (new CustomerAddressEntity())->assign(['hash' => PendingCartOrderFixture::BILLING_ADDRESS_HASH]),
        ]));
        $context->method('getLanguageId')->willReturn(PendingCartOrderFixture::LANGUAGE_ID);
        $context->method('getCurrencyId')->willReturn(PendingCartOrderFixture::CURRENCY_ID);
        $context->method('getPaymentMethod')->willReturn((new PaymentMethodEntity())->assign(['id' => PendingCartOrderFixture::PAYMENT_METHOD_ID]));
        $context->method('getDomainId')->willReturn($domainId);

        return $context;
    }
}
