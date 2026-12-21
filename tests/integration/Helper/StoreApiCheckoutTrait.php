<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Helper;

use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\Lifecycle\Method\AbstractMethodData;
use Swag\PayPal\Util\Lifecycle\Method\PaymentMethodDataRegistry;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A logged-in customer who shops over the Store API in a sales channel with PayPal credentials, while PayPal itself is answered by {@see PayPalApiTrait}.
 *
 * @internal
 */
#[Package('checkout')]
trait StoreApiCheckoutTrait
{
    use FullCheckoutTrait;
    use PayPalApiTrait;
    use SalesChannelApiTestBehaviour;

    private const FINISH_URL = 'https://shop.example/checkout/finish';
    private const ERROR_URL = 'https://shop.example/account/order/edit';

    private KernelBrowser $browser;

    private string $salesChannelId;

    private string $customerId;

    /**
     * @var array<class-string<AbstractMethodData>, string>
     */
    private array $paymentMethodIds;

    /**
     * @param class-string<AbstractMethodData> ...$methodDataClasses the first one is the default of the sales channel
     */
    private function startCheckout(string ...$methodDataClasses): void
    {
        $this->startGuestCheckout(...$methodDataClasses);
        $this->customerId = $this->login($this->browser);
    }

    /**
     * @param class-string<AbstractMethodData> ...$methodDataClasses the first one is the default of the sales channel
     */
    private function startGuestCheckout(string ...$methodDataClasses): void
    {
        $registry = static::getContainer()->get(PaymentMethodDataRegistry::class);
        $context = Context::createDefaultContext();
        $this->paymentMethodIds = [];
        foreach ($methodDataClasses as $methodDataClass) {
            $this->paymentMethodIds[$methodDataClass] = (string) $registry->getEntityIdFromData($registry->getPaymentMethod($methodDataClass), $context);
        }

        $this->salesChannelId = Uuid::randomHex();
        // Shopware 6.7.0.0 assigns neither its default shipping method nor the customer's country to the sales channel
        $shippingMethodId = $this->getAvailableShippingMethod()->getId();
        $countryIds = \array_values(\array_unique([$this->getValidCountryId(null), $this->getValidCountryId()]));
        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->salesChannelId,
            'shippingMethodId' => $shippingMethodId,
            'shippingMethods' => [['id' => $shippingMethodId]],
            'countries' => \array_map(static fn (string $id) => ['id' => $id], $countryIds),
            'paymentMethodId' => \array_values($this->paymentMethodIds)[0],
            'paymentMethods' => \array_map(static fn (string $id) => ['id' => $id, 'active' => true, 'availabilityRuleId' => null], \array_values($this->paymentMethodIds)),
        ]);
        $systemConfig = static::getContainer()->get(SystemConfigService::class);
        $systemConfig->set(Settings::CLIENT_ID, 'TestClientId');
        $systemConfig->set(Settings::CLIENT_SECRET, 'TestClientSecret');
        $systemConfig->set(Settings::MERCHANT_PAYER_ID, 'TestMerchantPayerId');
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function storeApi(string $path, array $body = [], int $expectedStatus = Response::HTTP_OK, string $method = Request::METHOD_POST): array
    {
        $this->browser->request($method, $path, [], [], ['CONTENT_TYPE' => 'application/json'], \json_encode($body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->browser->getResponse()->getContent();
        static::assertSame($expectedStatus, $this->browser->getResponse()->getStatusCode(), $content);

        $content = \json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($content);

        return $content;
    }

    /**
     * @param class-string<AbstractMethodData> $methodDataClass
     */
    private function selectPaymentMethod(string $methodDataClass): void
    {
        $this->storeApi('/store-api/context', ['paymentMethodId' => $this->paymentMethodIds[$methodDataClass]], Response::HTTP_OK, Request::METHOD_PATCH);
    }

    /**
     * @param array<string, mixed> $product
     */
    private function addProductToCart(array $product = [], int $quantity = 2): string
    {
        $productId = $this->createProduct(['visibilities' => [['salesChannelId' => $this->salesChannelId, 'visibility' => 30]], ...$product]);

        $this->storeApi('/store-api/checkout/cart/line-item', [
            'items' => [['type' => LineItem::PRODUCT_LINE_ITEM_TYPE, 'referencedId' => $productId, 'quantity' => $quantity]],
        ]);

        return $productId;
    }

    /**
     * @param class-string<AbstractMethodData> $methodDataClass
     *
     * @return array<string, mixed>
     */
    private function placeOrderOverStoreApi(string $methodDataClass = PayPalMethodData::class): array
    {
        $this->selectPaymentMethod($methodDataClass);
        $this->addProductToCart();

        return $this->storeApi('/store-api/checkout/order');
    }

    /**
     * @param array<string, string> $paymentDetails
     *
     * @return array<string, mixed>
     */
    private function handlePayment(string $orderId, array $paymentDetails = []): array
    {
        return $this->storeApi('/store-api/handle-payment', [
            'orderId' => $orderId,
            'finishUrl' => self::FINISH_URL,
            'errorUrl' => self::ERROR_URL,
            ...$paymentDetails,
        ]);
    }

    private function fetchTransaction(string $orderId): OrderTransactionEntity
    {
        /** @var EntityRepository<OrderTransactionCollection> $repository */
        $repository = static::getContainer()->get('order_transaction.repository');
        $criteria = (new Criteria())->addFilter(new EqualsFilter('orderId', $orderId))->addAssociation('stateMachineState');
        $transaction = $repository->search($criteria, Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($transaction);

        return $transaction;
    }
}
