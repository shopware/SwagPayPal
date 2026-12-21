<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Converter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Currency\CurrencyEntity;
use Swag\PayPal\Pos\Api\Service\Converter\PriceConverter;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PriceConverter::class)]
class PriceConverterTest extends TestCase
{
    public static function dataProviderPriceConversion(): array
    {
        return [
            [100.02, 10002, 'EUR'],
            [0.0, 0, 'USD'],
            [-51.97, -5197, 'XXX'],
        ];
    }

    #[DataProvider('dataProviderPriceConversion')]
    public function testConvertTurnsTheCalculatedPriceIntoMinorUnits(float $floatValue, int $intValue, string $currencyCode): void
    {
        $shopwarePrice = new CalculatedPrice($floatValue, $floatValue, new CalculatedTaxCollection(), new TaxRuleCollection());
        $currency = new CurrencyEntity();
        $currency->setIsoCode($currencyCode);
        $price = $this->createPriceConverter()->convert($shopwarePrice, $currency);
        static::assertSame($intValue, $price->getAmount());
        static::assertSame($currency->getIsoCode(), $price->getCurrencyId());
    }

    #[DataProvider('dataProviderPriceConversion')]
    public function testConvertFloatTurnsTheValueIntoMinorUnits(float $floatValue, int $intValue, string $currencyCode): void
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode($currencyCode);
        $price = $this->createPriceConverter()->convertFloat($floatValue, $currency);
        static::assertSame($intValue, $price->getAmount());
        static::assertSame($currency->getIsoCode(), $price->getCurrencyId());
    }

    private function createPriceConverter(): PriceConverter
    {
        return new PriceConverter();
    }
}
