<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\OrdersApi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\PayPal\Test\Integration\Helper\StoreApiCheckoutTrait;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V2\CreateOrderCapture;
use Swag\PayPal\Util\Lifecycle\Method\PayPalMethodData;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class CheckoutPayloadTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StoreApiCheckoutTrait;

    protected function setUp(): void
    {
        $this->startCheckout(PayPalMethodData::class);
    }

    /**
     * @param list<array{gross: float, taxRate: float, quantity: int}> $products
     * @param array{type: string, value: float}|null $promotion
     */
    #[DataProvider('dataProviderCarts')]
    public function testPayPalReceivesTheTotalsShopwareCalculated(
        array $products,
        bool $netCustomer = false,
        ?float $shippingCosts = null,
        ?array $promotion = null,
        ?float $cashRounding = null,
        ?string $compensation = null,
    ): void {
        if ($netCustomer) {
            $this->moveCustomerToANetGroup();
        }
        if ($shippingCosts !== null) {
            $this->chargeShippingCosts($shippingCosts);
        }
        if ($promotion !== null) {
            $this->createAutomaticPromotion($promotion['type'], $promotion['value']);
        }
        if ($cashRounding !== null) {
            $this->roundTotalsTo($cashRounding);
        }
        foreach ($products as $product) {
            $this->addProductToCart([
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $product['gross'], 'net' => \round($product['gross'] / (1 + $product['taxRate'] / 100), 2), 'linked' => true]],
                'tax' => ['id' => Uuid::randomHex(), 'name' => 'tax', 'taxRate' => $product['taxRate']],
            ], $product['quantity']);
        }

        $cart = $this->storeApi('/store-api/checkout/cart', [], Response::HTTP_OK, Request::METHOD_GET);
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->storeApi('/store-api/paypal/create-order');
        $fromCart = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['purchase_units'][0];

        $order = $this->storeApi('/store-api/checkout/order');
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        $fromOrder = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['purchase_units'][0];

        $breakdown = \array_map(static fn (array $money) => $money['value'], $fromOrder['amount']['breakdown']);
        $money = static fn (float $value) => \number_format($value, 2, '.', '');
        $isNet = $order['taxStatus'] === 'net';
        static::assertSame($netCustomer, $isNet);
        static::assertSame($money($order['amountTotal']), $fromOrder['amount']['value']);
        static::assertSame($money(\array_sum(\array_filter(\array_column($order['lineItems'], 'totalPrice'), static fn (float $price) => $price >= 0.0))), $breakdown['item_total']);
        static::assertSame($money($order['shippingCosts']['totalPrice'] + ($isNet ? \array_sum(\array_column($order['shippingCosts']['calculatedTaxes'], 'tax')) : 0.0)), $breakdown['shipping']);
        static::assertSame($isNet, $breakdown['tax_total'] !== '0.00');
        static::assertSame($compensation === 'discount', $breakdown['discount'] !== '0.00');
        static::assertSame($compensation === 'handling', $breakdown['handling'] !== '0.00');
        static::assertSame(\number_format($cart['price']['totalPrice'], 2, '.', ''), $fromCart['amount']['value']);
        $this->assertAmountAddsUp($fromCart);
        $this->assertAmountAddsUp($fromOrder);
        static::assertSame($fromCart['amount'], $fromOrder['amount']);
        static::assertSame($this->withoutNames($fromCart['items']), $this->withoutNames($fromOrder['items']));
    }

    public function testDownloadIsDeclaredAsDigitalGoodsForTheCartAndTheOrder(): void
    {
        $this->addProductToCart([
            'downloads' => [['media' => ['fileName' => 'e-book', 'fileExtension' => 'pdf', 'private' => true]]],
            ...(Feature::isActive('v6.8.0.0') ? ['type' => 'digital'] : []),
        ], 1);
        $this->addProductToCart([], 1);

        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->storeApi('/store-api/paypal/create-order');
        $fromCart = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['purchase_units'][0];

        $order = $this->storeApi('/store-api/checkout/order');
        $this->queuePayPalResponses(CreateOrderCapture::get());
        $this->handlePayment($order['id']);
        $fromOrder = $this->sentPayPalRequestBody('POST', '/v2/checkout/orders')['purchase_units'][0];

        static::assertSame(['DIGITAL_GOODS', 'PHYSICAL_GOODS'], \array_column($fromCart['items'], 'category'));
        static::assertSame(['DIGITAL_GOODS', 'PHYSICAL_GOODS'], \array_column($fromOrder['items'], 'category'));
    }

    public static function dataProviderCarts(): \Generator
    {
        yield 'gross prices' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 3]],
        ];

        yield 'two tax rates and shipping costs' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 3], ['gross' => 2.49, 'taxRate' => 7.0, 'quantity' => 7]],
            'shippingCosts' => 4.99,
        ];

        yield 'percentage promotion' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 3], ['gross' => 2.49, 'taxRate' => 7.0, 'quantity' => 7]],
            'shippingCosts' => 4.99,
            'promotion' => ['type' => 'percentage', 'value' => 13.0],
            'compensation' => 'discount',
        ];

        yield 'absolute promotion' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 3]],
            'promotion' => ['type' => 'absolute', 'value' => 5.0],
            'compensation' => 'discount',
        ];

        yield 'net customer' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 3], ['gross' => 2.49, 'taxRate' => 7.0, 'quantity' => 7]],
            'netCustomer' => true,
            'shippingCosts' => 4.99,
        ];

        yield 'net customer with a promotion' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 3], ['gross' => 2.49, 'taxRate' => 7.0, 'quantity' => 7]],
            'netCustomer' => true,
            'shippingCosts' => 4.99,
            'promotion' => ['type' => 'percentage', 'value' => 13.0],
            'compensation' => 'discount',
        ];

        yield 'total rounded down to five cents' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 3], ['gross' => 2.49, 'taxRate' => 7.0, 'quantity' => 6]],
            'cashRounding' => 0.05,
            'compensation' => 'discount',
        ];

        yield 'total rounded up to five cents' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 1], ['gross' => 2.49, 'taxRate' => 7.0, 'quantity' => 1]],
            'cashRounding' => 0.05,
            'compensation' => 'handling',
        ];

        yield 'net customer with a total rounded to five cents' => [
            [['gross' => 19.99, 'taxRate' => 19.0, 'quantity' => 3], ['gross' => 2.49, 'taxRate' => 7.0, 'quantity' => 7]],
            'netCustomer' => true,
            'cashRounding' => 0.05,
            'compensation' => 'handling',
        ];
    }

    /**
     * PayPal rejects an order whose breakdown or items do not add up to its amount.
     *
     * @param array<string, mixed> $purchaseUnit
     */
    private function assertAmountAddsUp(array $purchaseUnit): void
    {
        $cents = static fn (string $value): int => (int) \round((float) $value * 100);
        $breakdown = $purchaseUnit['amount']['breakdown'];

        static::assertSame(
            $cents($purchaseUnit['amount']['value']),
            $cents($breakdown['item_total']['value']) + $cents($breakdown['tax_total']['value']) + $cents($breakdown['shipping']['value']) + $cents($breakdown['handling']['value']) - $cents($breakdown['discount']['value']),
            'The breakdown does not add up to the amount',
        );

        $itemTotal = 0;
        $taxTotal = 0;
        foreach ($purchaseUnit['items'] as $item) {
            $itemTotal += $cents($item['unit_amount']['value']) * $item['quantity'];
            $taxTotal += $cents($item['tax']['value']) * $item['quantity'];
        }
        static::assertSame($cents($breakdown['item_total']['value']), $itemTotal, 'The items do not add up to the item total');
        static::assertSame($cents($breakdown['tax_total']['value']), $taxTotal, 'The item taxes do not add up to the tax total');

        foreach ($breakdown as $name => $money) {
            static::assertMatchesRegularExpression('/^\d+\.\d{2}$/', $money['value'], $name);
        }
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function withoutNames(array $items): array
    {
        return \array_map(static fn (array $item) => \array_diff_key($item, ['name' => true]), $items);
    }

    private function moveCustomerToANetGroup(): void
    {
        static::getContainer()->get('customer.repository')->update([[
            'id' => $this->customerId,
            'group' => ['id' => Uuid::randomHex(), 'name' => 'Net customers', 'displayGross' => false],
        ]], Context::createDefaultContext());
    }

    private function chargeShippingCosts(float $gross): void
    {
        $prices = $this->getAvailableShippingMethod($this->salesChannelId)->getPrices();
        static::assertNotSame(0, $prices->count());

        static::getContainer()->get('shipping_method_price.repository')->update(\array_values($prices->map(static fn (ShippingMethodPriceEntity $price) => [
            'id' => $price->getId(),
            'currencyPrice' => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => \round($gross / 1.19, 2), 'linked' => false]],
        ])), Context::createDefaultContext());
    }

    private function createAutomaticPromotion(string $type, float $value): void
    {
        static::getContainer()->get('promotion.repository')->create([[
            'name' => 'Automatic promotion',
            'active' => true,
            'useCodes' => false,
            'useSetGroups' => false,
            'salesChannels' => [['salesChannelId' => $this->salesChannelId, 'priority' => 1]],
            'discounts' => [['scope' => 'cart', 'type' => $type, 'value' => $value, 'considerAdvancedRules' => false]],
        ]], Context::createDefaultContext());
    }

    private function roundTotalsTo(float $interval): void
    {
        static::getContainer()->get('currency.repository')->update([[
            'id' => Defaults::CURRENCY,
            'totalRounding' => ['decimals' => 2, 'interval' => $interval, 'roundForNet' => true],
        ]], Context::createDefaultContext());
    }
}
