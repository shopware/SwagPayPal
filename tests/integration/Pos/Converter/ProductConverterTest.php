<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Converter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingCollection;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Content\Property\PropertyGroupEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Pos\Api\Product;
use Swag\PayPal\Pos\Api\Product\Category;
use Swag\PayPal\Pos\Api\Product\Variant;
use Swag\PayPal\Pos\Api\Product\Variant\Option;
use Swag\PayPal\Pos\Api\Service\Converter\CategoryConverter;
use Swag\PayPal\Pos\Api\Service\Converter\OptionGroupConverter;
use Swag\PayPal\Pos\Api\Service\Converter\PresentationConverter;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\Api\Service\Converter\VariantConverter;
use Swag\PayPal\Pos\Api\Service\MetadataGenerator;
use Swag\PayPal\Pos\Api\Service\ProductConverter;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelMediaCollection;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelProductCollection;
use Swag\PayPal\Pos\Sync\Context\ProductContext;
use Swag\PayPal\SwagPayPal;

/**
 * @internal
 */
#[Package('checkout')]
class ProductConverterTest extends TestCase
{
    use KernelTestBehaviour;

    private const PRODUCT_NAME = 'Product Name';
    private const PRODUCT_DESCRIPTION = 'Product Description';
    private const PRODUCT_NUMBER = 'Product Description';
    private const PRODUCT_PRICE = 11.11;
    private const TRANSLATION_MARK = '_t';

    public function testConvertProductWithOnlyRequiredFields(): void
    {
        $productEntity = $this->createProductEntity();

        $converted = $this->createProductConverter()->convertShopwareProducts(
            new ProductCollection([$productEntity]),
            $this->getCurrency(),
            $this->createProductContext()
        );
        $convertedGrouping = $converted->first();

        $product = $this->createProduct();
        $product->setUuid($this->createUuidConverter()->convertUuidToV1($productEntity->getId()));

        static::assertNotNull($convertedGrouping);
        static::assertEquals($product, $convertedGrouping->getProduct());
    }

    public function testConvertProductWithTranslationsAndCategory(): void
    {
        $productEntity = $this->createProductEntity();
        $productEntity->addTranslated('name', self::PRODUCT_NAME . self::TRANSLATION_MARK);
        $productEntity->addTranslated('description', self::PRODUCT_DESCRIPTION . self::TRANSLATION_MARK);
        $productEntity->setCategories(new CategoryCollection([$this->getCategory()]));

        $converted = $this->createProductConverter()->convertShopwareProducts(
            new ProductCollection([$productEntity]),
            $this->getCurrency(),
            $this->createProductContext()
        );
        $convertedGrouping = $converted->first();

        $product = $this->createProduct();
        $product->setUuid($this->createUuidConverter()->convertUuidToV1($productEntity->getId()));
        $product->setName(self::PRODUCT_NAME . self::TRANSLATION_MARK);
        $product->setDescription(self::PRODUCT_DESCRIPTION . self::TRANSLATION_MARK);
        $product->setCategory(new Category());

        static::assertNotNull($convertedGrouping);
        static::assertEquals($product, $convertedGrouping->getProduct());
    }

    public function testConvertWithVariantOptionDefinitions(): void
    {
        $product = $this->convertVariantFamily(
            ['Size' => ['S', 'L']],
            [['Size' => 'S'], ['Size' => 'L']],
        );

        static::assertNotNull($product);
        static::assertCount(2, $product->getVariants());
        static::assertSame(['Size' => ['S', 'L']], $this->getDefinitionValues($product));
    }

    public function testConvertWithSparseVariantCombinations(): void
    {
        $product = $this->convertVariantFamily(
            ['Size' => ['S', 'L'], 'Color' => ['Red', 'Blue']],
            [['Size' => 'S', 'Color' => 'Red'], ['Size' => 'S', 'Color' => 'Blue'], ['Size' => 'L', 'Color' => 'Red']],
        );

        static::assertNotNull($product);
        static::assertCount(3, $product->getVariants());
        static::assertSame(['Size' => ['S', 'L'], 'Color' => ['Red', 'Blue']], $this->getDefinitionValues($product));
    }

    public function testConvertOmitsOptionValuesWithoutVariants(): void
    {
        $product = $this->convertVariantFamily(
            ['Size' => ['S', 'M', 'L']],
            [['Size' => 'S'], ['Size' => 'L']],
        );

        static::assertNotNull($product);
        static::assertSame(['Size' => ['S', 'L']], $this->getDefinitionValues($product));
    }

    public function testConvertWithVariantOptionOutsideOfConfiguratorSettings(): void
    {
        $product = $this->convertVariantFamily(
            ['Size' => ['S']],
            [['Size' => 'S'], ['Size' => 'M']],
        );

        static::assertNull($product);
    }

    public function testConvertWithVariantMissingOptionOfUsedGroup(): void
    {
        $product = $this->convertVariantFamily(
            ['Size' => ['S', 'L'], 'Color' => ['Red', 'Blue']],
            [['Size' => 'S', 'Color' => 'Red'], ['Size' => 'L']],
        );

        static::assertNull($product);
    }

    public function testConvertWithDuplicateOptionValuesInGroup(): void
    {
        $product = $this->convertVariantFamily(
            ['Color' => ['Red', 'Red', 'Blue']],
            [['Color' => 'Red'], ['Color' => 'Red'], ['Color' => 'Blue']],
        );

        static::assertNotNull($product);
        static::assertCount(3, $product->getVariants());
        static::assertSame(['Color' => ['Red', 'Blue']], $this->getDefinitionValues($product));
    }

    public function testConvertWithTwoGroupsSharingSameName(): void
    {
        $group1 = new PropertyGroupEntity();
        $group1->setId(Uuid::randomHex());
        $group1->setName('Size');
        $group2 = new PropertyGroupEntity();
        $group2->setId(Uuid::randomHex());
        $group2->setName('Size');

        $g1S = $this->createOptionForGroup($group1, 'S');
        $g1L = $this->createOptionForGroup($group1, 'L');
        $g2S = $this->createOptionForGroup($group2, 'S');
        $g2M = $this->createOptionForGroup($group2, 'M');

        $settings = new ProductConfiguratorSettingCollection();
        foreach ([$g1S, $g1L, $g2S, $g2M] as $option) {
            $setting = new ProductConfiguratorSettingEntity();
            $setting->setId(Uuid::randomHex());
            $setting->setOption($option);
            $settings->add($setting);
        }

        $parent = $this->createProductEntity();
        $parent->setConfiguratorSettings($settings);
        $products = new ProductCollection([$parent]);

        foreach ([[$g2S, $g1S], [$g2M, $g1S], [$g2S, $g1L], [$g2M, $g1L]] as $pair) {
            $variant = $this->createProductEntity();
            $variant->setParentId($parent->getId());
            $variant->setOptions(new PropertyGroupOptionCollection($pair));
            $products->add($variant);
        }

        $converted = $this->createProductConverter()->convertShopwareProducts(
            $products,
            $this->getCurrency(),
            $this->createProductContext()
        );
        static::assertNull($converted->first());
    }

    public static function dataProviderWithOtherGroup(): \Generator
    {
        yield 'other group without option' => [true];
        yield 'no other group' => [false];
    }

    #[DataProvider('dataProviderWithOtherGroup')]
    public function testConvertWithVariantHavingTwoOptionsFromSameGroup(bool $withOtherGroup): void
    {
        $sizeGroup = new PropertyGroupEntity();
        $sizeGroup->setId(Uuid::randomHex());
        $sizeGroup->setName('Size');
        $colorGroup = new PropertyGroupEntity();
        $colorGroup->setId(Uuid::randomHex());
        $colorGroup->setName('Color');

        $sizeS = $this->createOptionForGroup($sizeGroup, 'S');
        $sizeL = $this->createOptionForGroup($sizeGroup, 'L');
        $colorRed = $this->createOptionForGroup($colorGroup, 'Red');

        $settings = new ProductConfiguratorSettingCollection();
        foreach ($withOtherGroup ? [$sizeS, $sizeL, $colorRed] : [$sizeS, $sizeL] as $option) {
            $setting = new ProductConfiguratorSettingEntity();
            $setting->setId(Uuid::randomHex());
            $setting->setOption($option);
            $settings->add($setting);
        }

        $parent = $this->createProductEntity();
        $parent->setConfiguratorSettings($settings);

        $variant1 = $this->createProductEntity();
        $variant1->setParentId($parent->getId());
        $variant1->setOptions(new PropertyGroupOptionCollection($withOtherGroup ? [$sizeS, $colorRed] : [$sizeL]));

        $variant2 = $this->createProductEntity();
        $variant2->setParentId($parent->getId());
        $variant2->setOptions(new PropertyGroupOptionCollection([$sizeS, $sizeL]));

        $converted = $this->createProductConverter()->convertShopwareProducts(
            new ProductCollection([$parent, $variant1, $variant2]),
            $this->getCurrency(),
            $this->createProductContext()
        );

        static::assertNull($converted->first());
    }

    public function testConvertWithInvalidNumberOfVariantOptionDefinitions(): void
    {
        $productEntityParent = $this->createProductEntity(1);
        $productEntityChild1 = $this->createProductEntity();
        $productEntityChild1->setParentId($productEntityParent->getId());
        $productEntityChild2 = $this->createProductEntity();
        $productEntityChild2->setParentId($productEntityParent->getId());

        $converted = $this->createProductConverter()->convertShopwareProducts(
            new ProductCollection([$productEntityParent, $productEntityChild1, $productEntityChild2]),
            $this->getCurrency(),
            $this->createProductContext()
        );
        $convertedGrouping = $converted->first();

        static::assertNull($convertedGrouping);
    }

    public function testConvertWithNoCurrency(): void
    {
        $productEntity = $this->createProductEntity();

        $converted = $this->createProductConverter()->convertShopwareProducts(
            new ProductCollection([$productEntity]),
            null,
            $this->createProductContext()
        );
        $convertedGrouping = $converted->first();

        $product = $this->createProduct();
        $product->setUuid($this->createUuidConverter()->convertUuidToV1($productEntity->getId()));

        static::assertNotNull($convertedGrouping);
        static::assertEquals($product, $convertedGrouping->getProduct());
    }

    public function testConvertOversizedDescription(): void
    {
        $productEntity = $this->createProductEntity();
        $productEntity->addTranslated('description', \str_repeat(self::PRODUCT_DESCRIPTION, 100));
        static::assertGreaterThan(1024, \mb_strlen($productEntity->getTranslation('description') ?? ''));

        $converted = $this->createProductConverter()->convertShopwareProducts(
            new ProductCollection([$productEntity]),
            $this->getCurrency(),
            $this->createProductContext()
        );
        $convertedGrouping = $converted->first();

        $product = $this->createProduct();
        $product->setDescription(\sprintf('%s...', \mb_substr(\str_repeat(self::PRODUCT_DESCRIPTION, 100), 0, 1021)));
        $product->setUuid($this->createUuidConverter()->convertUuidToV1($productEntity->getId()));

        static::assertNotNull($convertedGrouping);
        static::assertEquals($product, $convertedGrouping->getProduct());
    }

    /**
     * @param array<string, list<string>> $configuratorOptions
     * @param list<array<string, string>> $variantCombinations
     */
    private function convertVariantFamily(array $configuratorOptions, array $variantCombinations): ?Product
    {
        $options = [];
        $settings = new ProductConfiguratorSettingCollection();
        foreach ($configuratorOptions as $groupName => $values) {
            $group = new PropertyGroupEntity();
            $group->setId(Uuid::randomHex());
            $group->setName($groupName);
            foreach ($values as $value) {
                $option = new PropertyGroupOptionEntity();
                $option->setId(Uuid::randomHex());
                $option->setName($value);
                $option->setGroupId($group->getId());
                $option->setGroup($group);
                $options[$groupName][$value] = $option;

                $setting = new ProductConfiguratorSettingEntity();
                $setting->setId(Uuid::randomHex());
                $setting->setOption($option);
                $settings->add($setting);
            }
        }

        $parent = $this->createProductEntity();
        $parent->setConfiguratorSettings($settings);
        $products = new ProductCollection([$parent]);

        foreach ($variantCombinations as $combination) {
            $variant = $this->createProductEntity();
            $variant->setParentId($parent->getId());
            $variantOptions = new PropertyGroupOptionCollection();
            foreach ($combination as $groupName => $value) {
                $option = $options[$groupName][$value] ?? $this->createOption($groupName, $value);
                $variantOptions->add($option);
            }
            $variant->setOptions($variantOptions);
            $products->add($variant);
        }

        $converted = $this->createProductConverter()->convertShopwareProducts(
            $products,
            $this->getCurrency(),
            $this->createProductContext()
        );

        return $converted->first()?->getProduct();
    }

    private function createOption(string $groupName, string $value): PropertyGroupOptionEntity
    {
        $group = new PropertyGroupEntity();
        $group->setId(Uuid::randomHex());
        $group->setName($groupName);

        return $this->createOptionForGroup($group, $value);
    }

    private function createOptionForGroup(PropertyGroupEntity $group, string $value): PropertyGroupOptionEntity
    {
        $option = new PropertyGroupOptionEntity();
        $option->setId(Uuid::randomHex());
        $option->setName($value);
        $option->setGroupId($group->getId());
        $option->setGroup($group);

        return $option;
    }

    /**
     * @return array<string, list<string>>
     */
    private function getDefinitionValues(Product $product): array
    {
        $values = [];
        foreach ($product->getVariantOptionDefinitions()?->getDefinitions() ?? [] as $definition) {
            foreach ($definition->getProperties() as $property) {
                $values[$definition->getName()][] = $property->getValue();
            }
        }

        return $values;
    }

    private function createProductEntity(int $optionCount = 0): SalesChannelProductEntity
    {
        $productEntity = new SalesChannelProductEntity();
        $productEntity->setId(Uuid::randomHex());
        $productEntity->setName(self::PRODUCT_NAME);
        $productEntity->setDescription(self::PRODUCT_DESCRIPTION);
        $productEntity->setProductNumber(self::PRODUCT_NUMBER);
        $shopwarePrice = new CalculatedPrice(self::PRODUCT_PRICE, self::PRODUCT_PRICE, new CalculatedTaxCollection(), new TaxRuleCollection([new TaxRule(19.0)]));
        $productEntity->setCalculatedPrice($shopwarePrice);

        if ($optionCount > 0) {
            $propertyGroupEntity = new PropertyGroupEntity();
            $propertyGroupEntity->setId(Uuid::randomHex());
            $productConfiguratorSettingCollection = new ProductConfiguratorSettingCollection();
            for ($i = 0; $i < $optionCount; ++$i) {
                $productConfiguratorSettingEntity = new ProductConfiguratorSettingEntity();
                $productConfiguratorSettingEntity->setId(Uuid::randomHex());
                $propertyGroupOptionEntity = new PropertyGroupOptionEntity();
                $propertyGroupOptionEntity->setId(Uuid::randomHex());
                $propertyGroupOptionEntity->setGroupId($propertyGroupEntity->getId());
                $propertyGroupOptionEntity->setGroup($propertyGroupEntity);
                $productConfiguratorSettingEntity->setOption($propertyGroupOptionEntity);
                $productConfiguratorSettingCollection->add($productConfiguratorSettingEntity);
            }
            $productEntity->setConfiguratorSettings($productConfiguratorSettingCollection);
        }

        return $productEntity;
    }

    private function createProduct(): Product
    {
        $product = new Product();
        $product->setName(self::PRODUCT_NAME);
        $product->setDescription(self::PRODUCT_DESCRIPTION);
        $product->setVatPercentage(19.0);
        $product->addVariant(new Variant());
        $product->assign([
            'metadata' => [
                'inPos' => true,
                'source' => [
                    'external' => true,
                    'name' => SwagPayPal::POS_PARTNER_IDENTIFIER,
                ],
            ],
        ]);

        return $product;
    }

    private function createProductConverter(): ProductConverter
    {
        $variantConverter = static::createStub(VariantConverter::class);
        $variantConverter->method('convert')->willReturnCallback(static function (SalesChannelProductEntity $entity): Variant {
            $variant = new Variant();
            foreach ($entity->getOptions() ?? [] as $shopwareOption) {
                $option = new Option();
                $option->setName($shopwareOption->getGroup()?->getName() ?? '');
                $option->setValue($shopwareOption->getName() ?? '');
                $variant->addOption($option);
            }

            return $variant;
        });

        $categoryConverter = static::createStub(CategoryConverter::class);
        $categoryConverter->method('convert')->willReturn(new Category());

        return new ProductConverter(
            $this->createUuidConverter(),
            $categoryConverter,
            $variantConverter,
            new OptionGroupConverter(),
            new PresentationConverter(),
            new MetadataGenerator(),
            new NullLogger(),
        );
    }

    private function createUuidConverter(): UuidConverter
    {
        return new UuidConverter();
    }

    private function getCurrency(): ?CurrencyEntity
    {
        $criteria = new Criteria();
        $criteria->setIds([Defaults::CURRENCY]);

        /** @var EntityRepository $currencyRepository */
        $currencyRepository = $this->getContainer()->get('currency.repository');

        /** @var CurrencyEntity|null $currency */
        $currency = $currencyRepository->search($criteria, Context::createDefaultContext())->getEntities()->first();

        return $currency;
    }

    private function getCategory(): CategoryEntity
    {
        $criteria = new Criteria();
        $criteria->addAssociation('translation');

        /** @var EntityRepository $categoryRepository */
        $categoryRepository = $this->getContainer()->get('category.repository');

        /** @var CategoryEntity|null $category */
        $category = $categoryRepository->search($criteria, Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($category);

        return $category;
    }

    private function createProductContext(): ProductContext
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(TestDefaults::SALES_CHANNEL);

        return new ProductContext(
            $salesChannel,
            new PosSalesChannelProductCollection(),
            new PosSalesChannelMediaCollection(),
            Context::createDefaultContext(),
        );
    }
}
