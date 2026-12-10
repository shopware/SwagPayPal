<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Pos\Api\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Currency\CurrencyEntity;
use Swag\PayPal\Pos\Api\Exception\PosConversionException;
use Swag\PayPal\Pos\Api\Product;
use Swag\PayPal\Pos\Api\Product\Variant\Option;
use Swag\PayPal\Pos\Api\Product\VariantOptionDefinitions\Definition;
use Swag\PayPal\Pos\Api\Service\Converter\CategoryConverter;
use Swag\PayPal\Pos\Api\Service\Converter\OptionGroupConverter;
use Swag\PayPal\Pos\Api\Service\Converter\PresentationConverter;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\Api\Service\Converter\VariantConverter;
use Swag\PayPal\Pos\Sync\Context\ProductContext;
use Swag\PayPal\Pos\Sync\Product\Util\ProductGrouping;
use Swag\PayPal\Pos\Sync\Product\Util\ProductGroupingCollection;
use Swag\PayPal\Util\Log\Log;

#[Package('checkout')]
class ProductConverter
{
    /**
     * @internal
     */
    public function __construct(
        private readonly UuidConverter $uuidConverter,
        private readonly CategoryConverter $categoryConverter,
        private readonly VariantConverter $variantConverter,
        private readonly OptionGroupConverter $optionGroupConverter,
        private readonly PresentationConverter $presentationConverter,
        private readonly MetadataGenerator $metadataGenerator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param ProductCollection $shopwareProducts containing SalesChannelProductEntity
     */
    public function convertShopwareProducts(ProductCollection $shopwareProducts, ?CurrencyEntity $currency, ProductContext $productContext): ProductGroupingCollection
    {
        $groupingCollection = new ProductGroupingCollection();
        $groupingCollection->addProducts($shopwareProducts);

        foreach ($groupingCollection as $grouping) {
            try {
                $product = $this->convertProductGrouping($grouping, $currency, $productContext);
                $grouping->setProduct($product);
            } catch (PosConversionException $e) {
                $groupingCollection->remove($grouping->getIdentifyingId());
                $this->logger->warning('Could not convert the product for PayPal POS, it\'s skipped', [Log::EXCEPTION => $e, 'product' => $grouping->getIdentifyingEntity()]);
            }
        }

        return $groupingCollection;
    }

    private function convertProductGrouping(ProductGrouping $productGrouping, ?CurrencyEntity $currency, ProductContext $productContext): Product
    {
        $shopwareProduct = $productGrouping->getIdentifyingEntity();

        $mainProductId = $this->uuidConverter->convertUuidToV1($shopwareProduct->getId());

        $product = new Product();
        $product->setUuid($mainProductId);
        $product->setName((string) ($shopwareProduct->getTranslation('name') ?? $shopwareProduct->getName()));
        $product->setDescription((string) ($shopwareProduct->getTranslation('description') ?? $shopwareProduct->getDescription()));
        if (\mb_strlen($product->getDescription()) > 1024) {
            $product->setDescription(\sprintf('%s...', \mb_substr($product->getDescription(), 0, 1021)));
            // no warning to produce, since it will also be added in VariantConverter
        }

        $tax = $shopwareProduct->getCalculatedPrice()->getTaxRules()->first();
        if ($tax !== null) {
            $product->setVatPercentage($tax->getTaxRate());
        }

        $categories = $shopwareProduct->getCategories();
        if ($categories !== null) {
            $category = $categories->first();
            if ($category !== null) {
                $product->setCategory($this->categoryConverter->convert($category));
            }
        }

        $presentation = $this->presentationConverter->convert($shopwareProduct->getCover(), $productContext);
        if ($presentation !== null) {
            $product->setPresentation($presentation);
        }

        foreach ($productGrouping->getVariantEntities() as $shopwareVariant) {
            $product->addVariant($this->variantConverter->convert($shopwareVariant, $currency, $productContext));
        }

        if (\count($product->getVariants()) > 1) {
            $configuratorSettings = $shopwareProduct->getConfiguratorSettings();
            if ($configuratorSettings && $configuratorSettings->count()) {
                $product->setVariantOptionDefinitions($this->optionGroupConverter->convert($configuratorSettings->getGroupedOptions()));
            } else {
                $product->setVariantOptionDefinitions($this->optionGroupConverter->convertFromVariants(...$product->getVariants()));
            }

            $this->removeUnusedOptionValues($product);
        }

        if (\count($product->getVariants()) === 0) {
            $product->addVariant($this->variantConverter->convert($shopwareProduct, $currency, $productContext));
        }

        if ($this->hasInvalidVariants($product)) {
            throw new PosConversionException('product', 'Variant options do not match the configurator options or are not unique');
        }

        $product->setMetadata($this->metadataGenerator->generate());

        return $product;
    }

    private function removeUnusedOptionValues(Product $product): void
    {
        $definitions = $product->getVariantOptionDefinitions();
        if ($definitions === null) {
            return;
        }

        $usedValues = [];
        foreach ($product->getVariants() as $variant) {
            foreach ($variant->getOptions() ?? [] as $option) {
                $usedValues[$option->getName()][$option->getValue()] = true;
            }
        }

        $remainingDefinitions = [];
        foreach ($definitions->getDefinitions() as $definition) {
            $used = $usedValues[$definition->getName()] ?? [];
            $seenValues = [];
            $properties = [];
            foreach ($definition->getProperties() as $property) {
                $value = $property->getValue();
                if (!isset($used[$value]) || isset($seenValues[$value])) {
                    continue;
                }

                $seenValues[$value] = true;
                $properties[] = $property;
            }

            $definition->setProperties($properties);

            if ($properties !== []) {
                $remainingDefinitions[] = $definition;
            }
        }

        $definitions->setDefinitions($remainingDefinitions);
    }

    private function hasInvalidVariants(Product $product): bool
    {
        if (\count($product->getVariants()) < 2) {
            return false;
        }

        $definitions = \array_values($product->getVariantOptionDefinitions()?->getDefinitions() ?? []);
        $knownValues = [];
        foreach ($definitions as $index => $definition) {
            $knownValues[$index] = [];
            foreach ($definition->getProperties() as $property) {
                $knownValues[$index][$property->getValue()] = true;
            }
        }

        $combinations = [];
        foreach ($product->getVariants() as $variant) {
            $options = $variant->getOptions() ?? [];
            if (\count($options) !== \count($definitions)) {
                return true;
            }

            $combination = $this->matchOptionsToDefinitions($options, $definitions, $knownValues);
            if ($combination === null) {
                return true;
            }

            \ksort($combination);
            $key = \json_encode($combination, \JSON_THROW_ON_ERROR);
            if (isset($combinations[$key])) {
                return true;
            }

            $combinations[$key] = true;
        }

        return false;
    }

    /**
     * @param Option[] $options
     * @param Definition[] $definitions
     * @param array<int, array<string, true>> $knownValues
     * @param array<int, string> $combination
     *
     * @return array<int, string>|null
     */
    private function matchOptionsToDefinitions(array $options, array $definitions, array $knownValues, array $combination = []): ?array
    {
        $option = \array_shift($options);
        if ($option === null) {
            return $combination;
        }

        foreach ($definitions as $index => $definition) {
            if (isset($combination[$index])
                || $definition->getName() !== $option->getName()
                || !isset($knownValues[$index][$option->getValue()])) {
                continue;
            }

            $match = $this->matchOptionsToDefinitions($options, $definitions, $knownValues, $combination + [$index => $option->getValue()]);
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }
}
