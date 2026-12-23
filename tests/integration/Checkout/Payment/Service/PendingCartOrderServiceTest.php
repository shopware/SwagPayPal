<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Checkout\Payment\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;
use Swag\PayPal\Test\Unit\Util\Log\PayPalLogTrait;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('checkout')]
class PendingCartOrderServiceTest extends TestCase
{
    use IntegrationTestBehaviour;
    use PayPalLogTrait;

    private const FIRST = 'FIRSTPAYPALORDER';
    private const SECOND = 'SECONDPAYPALORDER';
    private const SIX_HOURS = 21600;

    private Connection $connection;

    private MockClock $clock;

    private SalesChannelContext $context;

    private PendingCartOrderService $service;

    protected function setUp(): void
    {
        $this->connection = $this->getContainer()->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM `swag_paypal_pending_cart_order`');
        // stored times are UTC, whatever the timezone of the clock is
        $this->clock = new MockClock('2026-12-01 13:00:00', 'Europe/Berlin');
        $this->context = Generator::generateSalesChannelContext(
            customer: (new CustomerEntity())->assign([
                'id' => Uuid::randomHex(),
                'activeShippingAddress' => (new CustomerAddressEntity())->assign(['hash' => 'shipping-address-hash']),
                'activeBillingAddress' => (new CustomerAddressEntity())->assign(['hash' => 'billing-address-hash']),
            ]),
            domainId: Uuid::randomHex(),
        );
        $this->service = $this->createService();
    }

    public function testDueOrderKeepsWhatIsNeededToPlaceIt(): void
    {
        $this->remember(self::FIRST);
        static::assertSame([], $this->service->getDue());

        $this->clock->sleep(120);

        $due = $this->service->getDue();
        static::assertCount(1, $due);
        static::assertSame(['tos' => 'on'], \json_decode($due[0]['orderData'], true));
        unset($due[0]['orderData']);
        static::assertSame([
            'paypalOrderId' => self::FIRST,
            'contextToken' => $this->context->getToken(),
            'salesChannelId' => $this->context->getSalesChannelId(),
            'customerId' => $this->context->getCustomerId(),
            'languageId' => $this->context->getLanguageId(),
            'currencyId' => $this->context->getCurrencyId(),
            'domainId' => $this->context->getDomainId(),
            'paymentMethodId' => $this->context->getPaymentMethod()->getId(),
            'cartHash' => 'cart-hash',
            'addressHash' => 'shipping-address-hashbilling-address-hash',
            'approvedAt' => null,
            'createdAt' => '2026-12-01 12:00:00.000',
        ], $due[0]);
    }

    public function testLongestDueOrdersComeFirst(): void
    {
        $this->remember(self::FIRST);
        $this->remember(self::SECOND);
        $this->service->markApproved(self::FIRST, 300);

        $this->clock->sleep(299);
        static::assertSame([self::SECOND], $this->getDueIds());

        $this->clock->sleep(1);
        static::assertSame([self::SECOND, self::FIRST], $this->getDueIds(), 'approved orders that are postponed again and again must not block the others');

        $this->service->postpone(self::SECOND, 600);
        static::assertSame([self::FIRST], $this->getDueIds());

        $this->clock->sleep(600);
        static::assertSame([self::FIRST, self::SECOND], $this->getDueIds());
    }

    public function testOnlyOneWorkerGetsTheClaim(): void
    {
        $this->remember(self::FIRST);
        static::assertFalse($this->service->isClaimed(self::FIRST));

        static::assertTrue($this->service->claim(self::FIRST));
        static::assertFalse($this->createService()->claim(self::FIRST));
        static::assertTrue($this->service->isClaimed(self::FIRST));

        $this->service->release(self::FIRST);
        static::assertFalse($this->service->isClaimed(self::FIRST));
        static::assertFalse($this->service->claim(self::FIRST));
    }

    public function testEitherTheBrowserOrTheTaskGetsThePayPalOrder(): void
    {
        $this->remember(self::FIRST);
        $this->remember(self::SECOND);

        static::assertTrue($this->service->take(self::FIRST));
        static::assertFalse($this->service->take(self::FIRST));
        static::assertFalse($this->service->claim(self::FIRST));

        static::assertTrue($this->service->claim(self::SECOND));
        static::assertFalse($this->service->take(self::SECOND));
        static::assertTrue($this->service->isClaimed(self::SECOND));
    }

    public function testNewerPayPalOrderOfTheSameCartIsInProgressWhileYoungOrOnceApproved(): void
    {
        $this->remember(self::FIRST);
        $this->clock->sleep(1);
        $this->remember(self::SECOND);
        $otherContext = Generator::generateSalesChannelContext(token: 'other-token', domainId: Uuid::randomHex(), customer: $this->context->getCustomer());
        $cart = new Cart('other-token');
        $cart->setHash('cart-hash');
        $this->service->remember('OTHERCARTORDER', $cart, new DataBag(), $otherContext);

        $this->clock->sleep(299);
        [$first, $second] = $this->service->getDue();
        static::assertSame(self::FIRST, $first['paypalOrderId']);
        static::assertEquals([['paypalOrderId' => self::SECOND, 'isInProgress' => 1]], $this->service->getNewer($first, 300));
        static::assertSame([], $this->service->getNewer($second, 300), 'the newest one waits for nothing');

        $this->clock->sleep(1);
        static::assertEquals([['paypalOrderId' => self::SECOND, 'isInProgress' => 0]], $this->service->getNewer($first, 300));

        $this->service->markApproved(self::SECOND, 300);
        static::assertEquals([['paypalOrderId' => self::SECOND, 'isInProgress' => 1]], $this->service->getNewer($first, 300));

        $this->service->take(self::SECOND);
        static::assertSame([], $this->service->getNewer($first, 300));
    }

    public function testClearRemovesClaimedOrdersToo(): void
    {
        $this->remember(self::FIRST);
        $this->remember(self::SECOND);
        $this->service->claim(self::SECOND);

        $this->service->clear();

        static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `swag_paypal_pending_cart_order`'));
    }

    public function testInterruptedClaimIsReportedOnceAndNeverRepeated(): void
    {
        $this->remember(self::FIRST);
        $this->service->claim(self::FIRST);

        $this->clock->sleep(599);
        static::assertSame([], $this->service->handleInterruptedClaims(self::SIX_HOURS));

        $this->clock->sleep(1);
        static::assertSame([], $this->getDueIds());
        // another worker must neither make it due again nor delay the report
        $this->service->markApproved(self::FIRST, 0);
        $this->service->postpone(self::FIRST, 600);
        static::assertSame([[
            'paypalOrderId' => self::FIRST,
            'salesChannelId' => $this->context->getSalesChannelId(),
            'customerId' => $this->context->getCustomerId(),
        ]], $this->service->handleInterruptedClaims(self::SIX_HOURS));
        static::assertSame([], $this->service->handleInterruptedClaims(self::SIX_HOURS));

        $this->clock->sleep(self::SIX_HOURS - 601);
        static::assertSame([], $this->service->handleInterruptedClaims(self::SIX_HOURS));
        static::assertTrue($this->service->isClaimed(self::FIRST));
        static::assertFalse($this->service->claim(self::FIRST));
        static::assertSame([], $this->getDueIds());

        $this->clock->sleep(1);
        static::assertSame([], $this->service->handleInterruptedClaims(self::SIX_HOURS));
        static::assertFalse($this->service->isClaimed(self::FIRST));
    }

    public function testInterruptedClaimIsReportedEvenIfTheTaskDidNotRunForHours(): void
    {
        $this->remember(self::FIRST);
        $this->service->claim(self::FIRST);

        $this->clock->sleep(self::SIX_HOURS * 2);

        static::assertCount(1, $this->service->handleInterruptedClaims(self::SIX_HOURS));
        static::assertSame([], $this->service->handleInterruptedClaims(self::SIX_HOURS));
        static::assertFalse($this->service->isClaimed(self::FIRST));
    }

    private function remember(string $paypalOrderId): void
    {
        $cart = new Cart($this->context->getToken());
        $cart->setHash('cart-hash');

        $this->service->remember($paypalOrderId, $cart, new DataBag(['tos' => 'on', 'product' => 'spb']), $this->context);
        static::assertSame([], $this->getPayPalLogRecords());
    }

    /**
     * @return list<string>
     */
    private function getDueIds(): array
    {
        return \array_column($this->service->getDue(), 'paypalOrderId');
    }

    private function createService(): PendingCartOrderService
    {
        return new PendingCartOrderService($this->connection, $this->clock, $this->createPayPalLogger(), SystemConfigServiceMock::createWithoutCredentials());
    }
}
