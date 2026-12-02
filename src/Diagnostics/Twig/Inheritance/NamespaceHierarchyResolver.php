<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\Twig\Inheritance;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\BundleHierarchyBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Shopware\Storefront\Theme\ThemeCollection;
use Shopware\Storefront\Theme\ThemeEntity;
use Shopware\Storefront\Theme\Twig\ThemeInheritanceBuilderInterface;

/**
 * Shopware builds the order only while rendering, so this combines its public builders.
 * Hierarchy builders of other extensions aren't applied.
 *
 * @internal
 */
#[Package('checkout')]
class NamespaceHierarchyResolver
{
    private const STOREFRONT_THEME = 'Storefront';

    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     * @param EntityRepository<ThemeCollection>|null $themeRepository
     */
    public function __construct(
        private readonly EntityRepository $salesChannelRepository,
        private readonly ?EntityRepository $themeRepository,
        private readonly BundleHierarchyBuilder $bundleHierarchyBuilder,
        private readonly ?ThemeInheritanceBuilderInterface $themeInheritanceBuilder,
    ) {
    }

    /**
     * @return list<string>|null
     */
    public function resolveForStorefront(string $salesChannelId, Context $context): ?array
    {
        if ($this->themeRepository === null) {
            return null;
        }

        if ($this->loadSalesChannel($salesChannelId, $context)->getTypeId() !== Defaults::SALES_CHANNEL_TYPE_STOREFRONT) {
            return null;
        }

        // A storefront request without theme keeps the bundle order
        $themeName = $this->getStorefrontThemeName($salesChannelId, $context);

        return $this->build($themeName === null ? [] : [$themeName => true, self::STOREFRONT_THEME => true]);
    }

    /**
     * Like Shopware's document rendering, the Storefront theme stands in when the Sales Channel has no theme.
     *
     * @return list<string>
     */
    public function resolveForDocuments(string $salesChannelId, Context $context): array
    {
        if ($this->salesChannelRepository->searchIds(new Criteria([$salesChannelId]), $context)->firstId() === null) {
            throw SalesChannelException::salesChannelNotFound($salesChannelId);
        }

        $themeName = $this->getDocumentThemeName($salesChannelId, $context);

        return $this->build($themeName === null ? [self::STOREFRONT_THEME => true] : [$themeName => true, self::STOREFRONT_THEME => true]);
    }

    /**
     * @param array<string, bool> $themes
     *
     * @return list<string>
     */
    private function build(array $themes): array
    {
        $hierarchy = $this->bundleHierarchyBuilder->buildNamespaceHierarchy([]);

        if ($themes !== [] && $this->themeInheritanceBuilder !== null) {
            $hierarchy = $this->themeInheritanceBuilder->build($hierarchy, $themes);
        }

        return \array_map(static fn (int|string $namespace) => (string) $namespace, \array_keys($hierarchy));
    }

    private function loadSalesChannel(string $salesChannelId, Context $context): SalesChannelEntity
    {
        $salesChannel = $this->salesChannelRepository->search(new Criteria([$salesChannelId]), $context)->getEntities()->first();

        if ($salesChannel === null) {
            throw SalesChannelException::salesChannelNotFound($salesChannelId);
        }

        return $salesChannel;
    }

    /**
     * Like the Storefront's domain loader: the theme's technical name, else its direct parent's.
     * A copy of a copy has none.
     */
    private function getStorefrontThemeName(string $salesChannelId, Context $context): ?string
    {
        $theme = $this->findSalesChannelTheme($salesChannelId, $context);

        if ($theme?->getTechnicalName() !== null) {
            return $theme->getTechnicalName();
        }

        return $this->findTheme($theme?->getParentThemeId(), $context)?->getTechnicalName();
    }

    /**
     * Like Shopware's document rendering: the first technical name up the whole chain of parent themes.
     */
    private function getDocumentThemeName(string $salesChannelId, Context $context): ?string
    {
        $theme = $this->findSalesChannelTheme($salesChannelId, $context);

        $visited = [];
        while ($theme !== null && !isset($visited[$theme->getId()])) {
            if ($theme->getTechnicalName() !== null) {
                return $theme->getTechnicalName();
            }

            $visited[$theme->getId()] = true;
            $theme = $this->findTheme($theme->getParentThemeId(), $context);
        }

        return null;
    }

    private function findSalesChannelTheme(string $salesChannelId, Context $context): ?ThemeEntity
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('salesChannels.id', $salesChannelId));

        return $this->themeRepository?->search($criteria, $context)->getEntities()->first();
    }

    private function findTheme(?string $themeId, Context $context): ?ThemeEntity
    {
        if ($themeId === null) {
            return null;
        }

        return $this->themeRepository?->search(new Criteria([$themeId]), $context)->getEntities()->first();
    }
}
