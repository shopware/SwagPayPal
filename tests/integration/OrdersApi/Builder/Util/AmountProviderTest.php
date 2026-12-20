<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\OrdersApi\Builder\Util;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\PayPalSDK\Struct\V2\Common\Money;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Amount;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\Item;
use Shopware\PayPalSDK\Struct\V2\Order\PurchaseUnit\ItemCollection;
use Swag\PayPal\OrdersApi\Builder\Util\AmountProvider;
use Swag\PayPal\Test\Integration\Helper\CheckoutRouteTrait;
use Swag\PayPal\Util\PriceFormatter;

/**
 * @internal
 */
#[Package('checkout')]
class AmountProviderTest extends TestCase
{
    use CheckoutRouteTrait;
    use IntegrationTestBehaviour;

    private PriceFormatter $priceFormatter;

    private AmountProvider $amountProvider;

    protected function setUp(): void
    {
        $this->priceFormatter = new PriceFormatter();
        $this->amountProvider = new AmountProvider($this->priceFormatter);
    }

    public function testPositiveMismatchIsReportedAsHandling(): void
    {
        $purchaseUnit = new PurchaseUnit();
        $purchaseUnit->setItems(new ItemCollection([
            $this->getItem(10, 0.503, 0.0, 19.0),
        ]));

        $breakdown = $this->createAmount($purchaseUnit, 10.03, 5.0)->getBreakdown();

        static::assertNotNull($breakdown);
        static::assertSame('5.00', $breakdown->getItemTotal()->getValue());
        static::assertSame('0.03', $breakdown->getHandling()->getValue());
        static::assertSame('0.00', $breakdown->getDiscount()->getValue());
    }

    public function testNegativeMismatchIsReportedAsDiscount(): void
    {
        $purchaseUnit = new PurchaseUnit();
        $purchaseUnit->setItems(new ItemCollection([
            $this->getItem(10, 0.496, 0.0, 19.0),
        ]));

        $breakdown = $this->createAmount($purchaseUnit, 9.96, 5.0)->getBreakdown();

        static::assertNotNull($breakdown);
        static::assertSame('5.00', $breakdown->getItemTotal()->getValue());
        static::assertSame('0.00', $breakdown->getHandling()->getValue());
        static::assertSame('0.04', $breakdown->getDiscount()->getValue());
    }

    public function testNegativeItemIsReportedAsDiscount(): void
    {
        $purchaseUnit = new PurchaseUnit();
        $purchaseUnit->setItems(new ItemCollection([
            $this->getItem(1, 10, 0.0, 19.0),
            $this->getItem(1, -5, 0.0, 19.0),
        ]));

        $breakdown = $this->createAmount($purchaseUnit, 10, 5.0)->getBreakdown();

        static::assertNotNull($breakdown);
        static::assertSame('10.00', $breakdown->getItemTotal()->getValue());
        static::assertSame('0.00', $breakdown->getHandling()->getValue());
        static::assertSame('5.00', $breakdown->getDiscount()->getValue());
    }

    public function testNetTaxesWithShipping(): void
    {
        $purchaseUnit = new PurchaseUnit();
        $purchaseUnit->setItems(new ItemCollection([
            $this->getItem(1, 10, 1.9, 19.0),
            $this->getItem(1, 50, 9.5, 19.0),
        ]));

        $breakdown = $this->createAmount($purchaseUnit, 77.35, 5.0, true)->getBreakdown();
        static::assertNotNull($breakdown);

        $taxTotal = $breakdown->getTaxTotal();
        static::assertSame('60.00', $breakdown->getItemTotal()->getValue());
        static::assertSame('11.40', $taxTotal !== null ? $taxTotal->getValue() : '0.0');
        static::assertSame('5.95', $breakdown->getShipping()->getValue());
        static::assertSame('0.00', $breakdown->getHandling()->getValue());
        static::assertSame('0.00', $breakdown->getDiscount()->getValue());
    }

    public function testNetTaxesWithDiscount(): void
    {
        $purchaseUnit = new PurchaseUnit();
        $purchaseUnit->setItems(new ItemCollection([
            $this->getItem(1, 10, 1.9, 19.0),
            $this->getItem(1, -1, -0.19, 19.0),
        ]));

        $breakdown = $this->createAmount($purchaseUnit, 10.71, 0.0, true)->getBreakdown();
        static::assertNotNull($breakdown);

        $taxTotal = $breakdown->getTaxTotal();
        static::assertSame('10.00', $breakdown->getItemTotal()->getValue());
        static::assertSame('1.90', $taxTotal !== null ? $taxTotal->getValue() : '0.0');
        static::assertSame('0.00', $breakdown->getShipping()->getValue());
        static::assertSame('0.00', $breakdown->getHandling()->getValue());
        static::assertSame('1.19', $breakdown->getDiscount()->getValue());
    }

    private function createAmount(PurchaseUnit $purchaseUnit, float $total, float $shipping, bool $isNet = false): Amount
    {
        return $this->amountProvider->createAmountFromPrice(
            new CartPrice($total, $total, $total, new CalculatedTaxCollection([new CalculatedTax($total - ($total / 1.19), 19.0, $total)]), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS),
            new CalculatedPrice($shipping, $shipping, new CalculatedTaxCollection([new CalculatedTax($shipping * 0.19, 19.0, $shipping)]), new TaxRuleCollection()),
            $this->getCurrency(),
            $purchaseUnit,
            $isNet
        );
    }

    private function getItem(int $quantity, float $unitAmount, float $taxAmount, float $taxRate): Item
    {
        $item = new Item();

        $unit = new Money();
        $unit->setValue($this->priceFormatter->formatPrice($unitAmount, 'EUR'));
        $unit->setCurrencyCode('EUR');
        $item->setUnitAmount($unit);

        $tax = new Money();
        $tax->setValue($this->priceFormatter->formatPrice($taxAmount, 'EUR'));
        $tax->setCurrencyCode('EUR');
        $item->setTax($tax);

        $item->setTaxRate($taxRate);
        $item->setQuantity($quantity);

        return $item;
    }
}
