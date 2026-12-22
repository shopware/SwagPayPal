<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\OrdersApi\Builder\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\State;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Item;
use Swag\PayPal\OrdersApi\Builder\Util\ItemListProvider;
use Swag\PayPal\Util\PriceFormatter;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ItemListProvider::class)]
class ItemListProviderTest extends TestCase
{
    public function testNestedLineItems(): void
    {
        $order = $this->createOrder('Test Product Name', 10);

        $childLineItem = $this->createOrderLineItem('Test Child Product', 10);
        $orderLineItems = $order->getLineItems();
        static::assertNotNull($orderLineItems);
        $firstOrderLineItem = $orderLineItems->first();
        static::assertNotNull($firstOrderLineItem);
        $childLineItem->setParentId($firstOrderLineItem->getId());
        $orderLineItems->add($childLineItem);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);
        static::assertCount(1, $itemList);
    }

    public function testDigitalProductHasTheDigitalGoodsCategory(): void
    {
        $order = $this->createOrder('Test Product Name', 10);

        $lineItem = $order->getLineItems()?->first();
        if ($lineItem) {
            if (!Feature::isActive('v6.8.0.0')) {
                /** @deprecated tag:v11.0.0 - state will be removed without replacement */
                /** @phpstan-ignore classConstant.deprecatedClass, method.deprecated */
                $lineItem->setStates([State::IS_DOWNLOAD]);
            }

            if (\defined(ProductDefinition::class . '::TYPE_DIGITAL') && method_exists($lineItem, 'setPayloadValue')) {
                $lineItem->setPayloadValue('productType', ProductDefinition::TYPE_DIGITAL);
            }
        }

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);
        static::assertCount(1, $itemList);
        static::assertSame(Item::CATEGORY_DIGITAL_GOODS, $itemList->first()?->getCategory());
    }

    /**
     * @deprecated tag:v11.0.0 - Will be removed
     */
    public function testLegacyDigitalProduct(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $order = $this->createOrder('Test Product Name', 10);
        $order->getLineItems()?->first()?->setStates([State::IS_DOWNLOAD]);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);
        static::assertCount(1, $itemList);
        static::assertSame(Item::CATEGORY_DIGITAL_GOODS, $itemList->first()?->getCategory());
    }

    public function testDigitalProductOfAnOrderIsRecognisedByItsProductTypeWithTheNextMajor(): void
    {
        $order = $this->createOrder('Test Product Name', 10);
        $lineItem = $order->getLineItems()?->first();
        static::assertNotNull($lineItem);
        if (!\defined(ProductDefinition::class . '::TYPE_DIGITAL') || !method_exists($lineItem, 'setPayloadValue')) {
            static::markTestSkipped('The product type does not exist in this Shopware version');
        }
        $lineItem->setPayloadValue('productType', ProductDefinition::TYPE_DIGITAL);

        $itemList = Feature::fake(['v6.8.0.0'], fn () => $this->createItemListProvider()->getItemList($this->createCurrency(), $order));

        static::assertSame(Item::CATEGORY_DIGITAL_GOODS, $itemList->first()?->getCategory());
    }

    public function testPhysicalProductOfAnOrderIsRecognisedWithTheNextMajor(): void
    {
        $order = $this->createOrder('Test Product Name', 10);

        $itemList = Feature::fake(['v6.8.0.0'], fn () => $this->createItemListProvider()->getItemList($this->createCurrency(), $order));

        static::assertSame(Item::CATEGORY_PHYSICAL_GOODS, $itemList->first()?->getCategory());
    }

    public function testDigitalProductOfACartIsRecognisedByItsProductTypeWithTheNextMajor(): void
    {
        if (!\defined(ProductDefinition::class . '::TYPE_DIGITAL')) {
            static::markTestSkipped('The product type does not exist in this Shopware version');
        }
        $digital = $this->createCartLineItem('digital', 10.00);
        $digital->setPayloadValue('productType', ProductDefinition::TYPE_DIGITAL);
        $cart = new Cart(Uuid::randomHex());
        $cart->setLineItems(new LineItemCollection([$digital, $this->createCartLineItem('physical', 10.00)]));

        $itemList = Feature::fake(['v6.8.0.0'], fn () => $this->createItemListProvider()->getItemListFromCart($this->createCurrency(), $cart));

        static::assertSame(
            [Item::CATEGORY_DIGITAL_GOODS, Item::CATEGORY_PHYSICAL_GOODS],
            \array_values($itemList->map(static fn (Item $item) => $item->getCategory())),
        );
    }

    #[DataProvider('dataProviderTaxConstellation')]
    public function testOrderLineItemTaxFollowsTheTaxStatus(bool $hasTaxes): void
    {
        $lineItem = $this->createOrderLineItem('test', 10.00, null, $hasTaxes);
        $lineItems = new OrderLineItemCollection([$lineItem]);

        $order = new OrderEntity();
        $order->setLineItems($lineItems);
        $order->setTaxStatus($hasTaxes ? CartPrice::TAX_STATE_NET : CartPrice::TAX_STATE_GROSS);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);
        $item = $itemList->first();
        static::assertInstanceOf(Item::class, $item);
        static::assertSame($hasTaxes ? 19.0 : 0.0, $item->getTaxRate());
        static::assertSame($hasTaxes ? '1.90' : '0.00', $item->getTax()->getValue());
    }

    #[DataProvider('dataProviderTaxConstellation')]
    public function testCartLineItemTaxFollowsTheTaxStatus(bool $hasTaxes): void
    {
        $lineItem = $this->createCartLineItem('test', 10.00, null, $hasTaxes);
        $lineItems = new LineItemCollection([$lineItem]);

        $cart = new Cart(Uuid::randomHex());
        $cart->setLineItems($lineItems);
        $cart->getPrice()->assign(['taxStatus' => $hasTaxes ? CartPrice::TAX_STATE_NET : CartPrice::TAX_STATE_GROSS]);

        $itemList = $this->createItemListProvider()->getItemListFromCart($this->createCurrency(), $cart);
        $item = $itemList->first();
        static::assertInstanceOf(Item::class, $item);
        static::assertSame($hasTaxes ? 19.0 : 0.0, $item->getTaxRate());
        static::assertSame($hasTaxes ? '1.90' : '0.00', $item->getTax()->getValue());
    }

    #[DataProvider('dataProviderQuantityConstellation')]
    public function testOrderLineItemsAreFoldedIntoOneItemWhenRoundingBreaksTheTotal(float $productPrice, int $quantity, string $title, int $expectedQuantity, string $expectedUnitPrice, string $expectedTaxValue, bool $hasTaxes): void
    {
        $lineItem = $this->createOrderLineItem('test', $productPrice, null, $hasTaxes, $quantity);
        $lineItems = new OrderLineItemCollection([$lineItem]);

        $order = new OrderEntity();
        $order->setLineItems($lineItems);
        $order->setTaxStatus($hasTaxes ? CartPrice::TAX_STATE_NET : CartPrice::TAX_STATE_GROSS);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);
        $item = $itemList->first();
        static::assertInstanceOf(Item::class, $item);
        static::assertSame($title, $item->getName());
        static::assertSame($expectedQuantity, $item->getQuantity());
        static::assertSame($expectedUnitPrice, $item->getUnitAmount()->getValue());
        static::assertSame($hasTaxes ? 19.0 : 0.0, $item->getTaxRate());
        static::assertSame($expectedTaxValue, $item->getTax()->getValue());
    }

    #[DataProvider('dataProviderQuantityConstellation')]
    public function testRoundingErrorCart(float $productPrice, int $quantity, string $title, int $expectedQuantity, string $expectedUnitPrice, string $expectedTaxValue, bool $hasTaxes): void
    {
        $lineItem = $this->createCartLineItem('test', $productPrice, null, $hasTaxes, $quantity);
        $lineItems = new LineItemCollection([$lineItem]);

        $cart = new Cart(Uuid::randomHex());
        $cart->setLineItems($lineItems);
        $cart->getPrice()->assign(['taxStatus' => $hasTaxes ? CartPrice::TAX_STATE_NET : CartPrice::TAX_STATE_GROSS]);

        $itemList = $this->createItemListProvider()->getItemListFromCart($this->createCurrency(), $cart);
        $item = $itemList->first();
        static::assertInstanceOf(Item::class, $item);
        static::assertSame($title, $item->getName());
        static::assertSame($expectedQuantity, $item->getQuantity());
        static::assertSame($expectedUnitPrice, $item->getUnitAmount()->getValue());
        static::assertSame($hasTaxes ? 19.0 : 0.0, $item->getTaxRate());
        static::assertSame($expectedTaxValue, $item->getTax()->getValue());
    }

    public function testLineItemLabelTooLongIsTruncated(): void
    {
        $productName = 'Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam volu';
        $order = $this->createOrder($productName, 12.34);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);

        $expectedItemName = 'Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magn';
        static::assertSame($expectedItemName, $itemList->first()?->getName());
    }

    public function testLineItemLabelTooLongIsTruncatedWithPriceMismatch(): void
    {
        $lineItem = $this->createOrderLineItem(\str_repeat('a', Item::MAX_LENGTH_NAME + 10), 10, quantity: 10);

        // provoke a price mismatch
        $lineItem->getPrice()?->assign(['totalPrice' => 5]);

        $order = (new OrderEntity())->assign([
            'lineItems' => new OrderLineItemCollection([$lineItem]),
            'taxStatus' => CartPrice::TAX_STATE_GROSS,
        ]);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);
        static::assertCount(1, $itemList);

        $name = $itemList->getElements()[0]->getName();
        static::assertStringStartsWith('10 x ', $name);
        static::assertCount(Item::MAX_LENGTH_NAME, \mb_str_split($name));
    }

    #[DataProvider('dataProviderLineBreakLabels')]
    public function testLineItemLabelWhitespaceIsCollapsed(string $label, string $expectedItemName): void
    {
        $order = $this->createOrder($label, 12.34);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);

        static::assertSame($expectedItemName, $itemList->first()?->getName());
    }

    #[DataProvider('dataProviderLineBreakLabels')]
    public function testLineItemLabelWhitespaceIsCollapsedFromCart(string $label, string $expectedItemName): void
    {
        $cart = new Cart(Uuid::randomHex());
        $cart->setLineItems(new LineItemCollection([$this->createCartLineItem($label, 12.34)]));
        $cart->getPrice()->assign(['taxStatus' => CartPrice::TAX_STATE_GROSS]);

        $itemList = $this->createItemListProvider()->getItemListFromCart($this->createCurrency(), $cart);

        static::assertSame($expectedItemName, $itemList->first()?->getName());
    }

    public function testLineItemLabelIsTruncatedAfterWhitespaceIsCollapsed(): void
    {
        $productName = \str_repeat("a\n", Item::MAX_LENGTH_NAME + 10);
        $order = $this->createOrder($productName, 12.34);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);

        $name = $itemList->first()?->getName();
        static::assertNotNull($name);
        static::assertCount(Item::MAX_LENGTH_NAME, \mb_str_split($name));
        static::assertDoesNotMatchRegularExpression('/\s\s|[\r\n]/', $name);
    }

    public function testLineItemProductNumberTooLongIsTruncated(): void
    {
        $productNumber = 'SW-100000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000';
        $order = $this->createOrder('Test Product Name', 12.34, $productNumber);

        $itemList = $this->createItemListProvider()->getItemList($this->createCurrency(), $order);
        $expectedItemSku = 'SW-1000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000';
        static::assertSame($expectedItemSku, $itemList->first()?->getSku());
    }

    /**
     * PayPal answers with `422 UNPROCESSABLE_ENTITY` / `INVALID_PARAMETER_SYNTAX` on
     * `/purchase_units/0/items/0/name` for every one of these line terminators.
     *
     * @return array<string, array{string, string}>
     */
    public static function dataProviderLineBreakLabels(): array
    {
        return [
            'line feed' => ["Keim Twinstar\n5kg", 'Keim Twinstar 5kg'],
            'carriage return' => ["Keim Twinstar\r5kg", 'Keim Twinstar 5kg'],
            'carriage return line feed' => ["Keim Twinstar\r\n5kg", 'Keim Twinstar 5kg'],
            'next line' => ["Keim Twinstar\u{0085}5kg", 'Keim Twinstar 5kg'],
            'line separator' => ["Keim Twinstar\u{2028}5kg", 'Keim Twinstar 5kg'],
            'paragraph separator' => ["Keim Twinstar\u{2029}5kg", 'Keim Twinstar 5kg'],
            'tab' => ["Keim Twinstar\t5kg", 'Keim Twinstar 5kg'],
            'leading and trailing line breaks' => ["\nKeim Twinstar 5kg\n", 'Keim Twinstar 5kg'],
            'consecutive line breaks' => ["Keim Twinstar\n\n\n5kg", 'Keim Twinstar 5kg'],
            'line break next to space' => ["Keim Twinstar: \n5kg", 'Keim Twinstar: 5kg'],
            'label without whitespace to collapse' => ['Keim Twinstar 5kg', 'Keim Twinstar 5kg'],
            'multibyte characters are kept' => ['Keim Grün Weiß 5kg', 'Keim Grün Weiß 5kg'],
        ];
    }

    /**
     * @return array<string, bool[]>
     */
    public static function dataProviderTaxConstellation(): array
    {
        return [
            'gross' => [false],
            'net' => [true],
        ];
    }

    /**
     * @return array<array{float, int, string, int, string, string, bool}>
     */
    public static function dataProviderQuantityConstellation(): array
    {
        return [
            [10.002, 1, 'test', 1, '10.00', '1.90', true],
            [10.002, 1, 'test', 1, '10.00', '0.00', false],
            [10.002, 2, 'test', 2, '10.00', '1.90', true],
            [10.002, 2, 'test', 2, '10.00', '0.00', false],
            [10.002, 4, '4 x test', 1, '40.01', '7.60', true],
            [10.002, 4, '4 x test', 1, '40.01', '0.00', false],
            [10.002, 55, '55 x test', 1, '550.11', '104.52', true],
            [10.002, 55, '55 x test', 1, '550.11', '0.00', false],
            [1, 10, 'test', 10, '1.00', '0.19', true],
            [1.2, 10, '10 x test', 1, '12.00', '2.28', true],
        ];
    }

    private function createItemListProvider(): ItemListProvider
    {
        return new ItemListProvider(
            new PriceFormatter(),
            $this->createMock(EventDispatcher::class),
            new NullLogger()
        );
    }

    private function createCurrency(): CurrencyEntity
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');

        return $currency;
    }

    private function createOrder(string $productName, float $productPrice, ?string $productNumber = null): OrderEntity
    {
        $lineItem = $this->createOrderLineItem($productName, $productPrice, $productNumber);

        $lineItems = new OrderLineItemCollection([$lineItem]);

        $order = new OrderEntity();
        $order->setLineItems($lineItems);
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);

        return $order;
    }

    private function createOrderLineItem(
        string $productName,
        float $productPrice,
        ?string $productNumber = null,
        ?bool $withTaxes = false,
        int $quantity = 1,
    ): OrderLineItemEntity {
        $lineItem = new OrderLineItemEntity();
        $lineItem->setId(Uuid::randomHex());
        $lineItem->setLabel($productName);
        $lineItem->setQuantity($quantity);

        if ($productNumber !== null) {
            $lineItem->setPayload(['productNumber' => $productNumber]);
        }

        $price = new CalculatedPrice(
            $productPrice,
            $productPrice * $quantity,
            new CalculatedTaxCollection([new CalculatedTax($withTaxes ? $productPrice * $quantity * 0.19 : 0.0, $withTaxes ? 19.0 : 0.0, $productPrice)]),
            new TaxRuleCollection()
        );
        $lineItem->setPrice($price);

        return $lineItem;
    }

    private function createCartLineItem(
        string $productName,
        float $productPrice,
        ?string $productNumber = null,
        ?bool $withTaxes = false,
        int $quantity = 1,
    ): LineItem {
        $id = Uuid::randomHex();
        $lineItem = new LineItem($id, LineItem::PRODUCT_LINE_ITEM_TYPE, $id, $quantity);
        $lineItem->setLabel($productName);

        if ($productNumber !== null) {
            $lineItem->setPayload(['productNumber' => $productNumber]);
        }

        $price = new CalculatedPrice(
            $productPrice,
            $productPrice * $quantity,
            new CalculatedTaxCollection([new CalculatedTax($withTaxes ? $productPrice * $quantity * 0.19 : 0.0, $withTaxes ? 19.0 : 0.0, $productPrice)]),
            new TaxRuleCollection()
        );
        $lineItem->setPrice($price);

        return $lineItem;
    }
}
