<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Storefront\Template;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\InvoicePayment;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPage;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenCollection;
use Swag\PayPal\DataAbstractionLayer\VaultToken\VaultTokenEntity;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Test\Integration\Helper\StoreApiCheckoutTrait;
use Swag\PayPal\Util\Lifecycle\Method\ACDCMethodData;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Swag\PayPal\Util\Lifecycle\Method\PUIMethodData;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class EditOrderPageTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StoreApiCheckoutTrait;

    private const PAYPAL = 'paypal';
    private const CARD = 'card';
    private const INVOICE = 'invoice';

    private const ELEMENTS = [
        'JS SDK v5' => [self::PAYPAL => '[data-swag-paypal-smart-payment-buttons]', self::CARD => '[data-swag-paypal-acdc-fields]'],
        'JS SDK v6' => [self::PAYPAL => '[data-swag-paypal-checkout-paypal]', self::CARD => '[data-swag-paypal-checkout-card-fields]'],
    ];

    /**
     * @var array<string, string>
     */
    private array $methodIds;

    private KernelBrowser $storefront;

    protected function setUp(): void
    {
        $this->startCheckout(PayPalMethodData::class, ACDCMethodData::class);
        $this->methodIds = [
            self::PAYPAL => $this->paymentMethodIds[PayPalMethodData::class],
            self::CARD => $this->paymentMethodIds[ACDCMethodData::class],
            self::INVOICE => $this->assignInvoice(),
        ];
    }

    #[DataProvider('dataProviderMethods')]
    public function testShowsPayPalForTheSelectedMethodOnly(string $sdk, string $orderMethod, string $sessionMethod): void
    {
        static::getContainer()->get(SystemConfigService::class)->set(Settings::SDK_V6_ENABLED, $sdk === 'JS SDK v6');
        $page = $this->openEditOrderPage($this->placeOrder($orderMethod), $sessionMethod);

        $this->assertSelected($orderMethod, $sessionMethod, $page);
        foreach (self::ELEMENTS[$sdk] as $method => $selector) {
            static::assertCount($this->methodIds[$method] === $this->selectedMethodId($page) ? 1 : 0, $page->filter($selector), $selector);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function dataProviderMethods(): iterable
    {
        foreach (\array_keys(self::ELEMENTS) as $sdk) {
            yield $sdk . ', order on card, session on PayPal' => [$sdk, self::CARD, self::PAYPAL];
            yield $sdk . ', order on PayPal, session on card' => [$sdk, self::PAYPAL, self::CARD];
            yield $sdk . ', order on invoice, session on PayPal' => [$sdk, self::INVOICE, self::PAYPAL];
        }
    }

    public function testRemovesTheSavedCardThatIsShown(): void
    {
        static::getContainer()->get(SystemConfigService::class)->set(Settings::VAULTING_ENABLED_ACDC, true);
        static::getContainer()->get(SystemConfigService::class)->set(Settings::VAULTING_ENABLED_WALLET, true);
        $this->saveForFuturePurchases(self::PAYPAL, 'payer@example.com');
        $this->saveForFuturePurchases(self::CARD, 'Visa **1881');

        $page = $this->openEditOrderPage($this->placeOrder(self::CARD), self::PAYPAL);
        $this->assertSelected(self::CARD, self::PAYPAL, $page);
        $selectedMethodId = $this->selectedMethodId($page);

        $page = $this->storefront->submit($page->filter('#swagPayPalVaultClearForm')->form());

        static::assertSame($selectedMethodId, $this->selectedMethodId($page));
        static::assertCount(0, $page->filter('#swagPayPalVaultClearForm'));
        static::assertSame($selectedMethodId === $this->methodIds[self::CARD] ? ['payer@example.com'] : ['Visa **1881'], $this->savedIdentifiers());
    }

    public function testExplainsWhyTheInvoiceOfTheOrderWasDeclined(): void
    {
        $orderId = $this->placeOrder(self::PAYPAL);
        $registry = static::getContainer()->get(PaymentMethodDataRegistry::class);
        static::getContainer()->get('order_transaction.repository')->update([[
            'id' => $this->fetchTransaction($orderId)->getId(),
            'paymentMethodId' => $registry->getEntityIdFromData($registry->getPaymentMethod(PUIMethodData::class), Context::createDefaultContext()),
        ]], Context::createDefaultContext());

        $page = $this->openEditOrderPage($orderId, self::PAYPAL, '?error-code=SWAG_PAYPAL__API_PAYMENT_SOURCE_DECLINED_BY_PROCESSOR');

        static::assertStringContainsString('Ratepay', $page->filter('.alert-danger')->text());
    }

    private function assertSelected(string $orderMethod, string $sessionMethod, Crawler $page): void
    {
        // @deprecated tag:v11.0.0 - always the method of the order with min-version of 6.7.15.0
        // @phpstan-ignore-next-line method may or may not exist depending on Shopware version
        $expected = method_exists(AccountEditOrderPage::class, 'getSelectedPaymentMethodId') ? $orderMethod : $sessionMethod;

        static::assertSame($this->methodIds[$expected], $this->selectedMethodId($page));
    }

    private function selectedMethodId(Crawler $page): ?string
    {
        return $page->filter('input[name="paymentMethodId"][checked]')->attr('value');
    }

    private function assignInvoice(): string
    {
        /** @var EntityRepository<PaymentMethodCollection> $repository */
        $repository = static::getContainer()->get('payment_method.repository');
        $id = $repository->searchIds((new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', InvoicePayment::class)), Context::createDefaultContext())->firstId();
        static::assertNotNull($id);
        $repository->update([['id' => $id, 'active' => true, 'availabilityRuleId' => null, 'salesChannels' => [['id' => $this->salesChannelId]]]], Context::createDefaultContext());

        return $id;
    }

    private function selectMethod(string $method): void
    {
        $this->storeApi('/store-api/context', ['paymentMethodId' => $this->methodIds[$method]], Response::HTTP_OK, Request::METHOD_PATCH);
    }

    private function placeOrder(string $method): string
    {
        $this->selectMethod($method);
        $this->addProductToCart();

        return $this->storeApi('/store-api/checkout/order')['id'];
    }

    private function openEditOrderPage(string $orderId, string $sessionMethod, string $query = ''): Crawler
    {
        // the login of the storefront takes over the session of the Store API
        $this->selectMethod($sessionMethod);
        /** @var EntityRepository<CustomerCollection> $repository */
        $repository = static::getContainer()->get('customer.repository');
        $customer = $repository->search(new Criteria([$this->customerId]), Context::createDefaultContext())->getEntities()->first();

        $this->storefront = KernelLifecycleManager::createBrowser(static::getKernel());
        $this->storefront->followRedirects();
        $this->storefront->request(Request::METHOD_POST, 'http://localhost/account/login', ['username' => $customer?->getEmail(), 'password' => 'shopware']);
        $page = $this->storefront->request(Request::METHOD_GET, 'http://localhost/account/order/edit/' . $orderId . $query);
        static::assertSame(Response::HTTP_OK, $this->storefront->getResponse()->getStatusCode(), (string) $this->storefront->getResponse()->getContent());

        return $page;
    }

    private function saveForFuturePurchases(string $method, string $identifier): void
    {
        $id = Uuid::randomHex();
        $mapping = ['customerId' => $this->customerId, 'paymentMethodId' => $this->methodIds[$method]];
        static::getContainer()->get('swag_paypal_vault_token.repository')->create([['id' => $id, 'token' => $id, 'identifier' => $identifier, ...$mapping]], Context::createDefaultContext());
        static::getContainer()->get('swag_paypal_vault_token_mapping.repository')->create([['tokenId' => $id, ...$mapping]], Context::createDefaultContext());
    }

    /**
     * @return list<string>
     */
    private function savedIdentifiers(): array
    {
        /** @var EntityRepository<VaultTokenCollection> $repository */
        $repository = static::getContainer()->get('swag_paypal_vault_token.repository');
        $criteria = (new Criteria())->addFilter(new EqualsFilter('mainMapping.customerId', $this->customerId));

        return \array_values($repository->search($criteria, Context::createDefaultContext())->getEntities()->map(static fn (VaultTokenEntity $token) => $token->getIdentifier()));
    }
}
