<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Helper;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
trait CompatSchemaTrait
{
    /**
     * @param AbstractSchemaManager<AbstractPlatform> $manager
     * @param non-empty-string $table
     *
     * @throws Exception
     *
     * @return array<string, Column>
     */
    protected function getTableColumns(AbstractSchemaManager $manager, string $table): array
    {
        if (
            !Feature::isActive('v6.8.0.0')
            || !\method_exists($manager, 'introspectTableColumnsByUnquotedName') // @phpstan-ignore function.alreadyNarrowedType
        ) {
            /** @phpstan-ignore method.deprecated */
            return $manager->listTableColumns($table);
        }

        $columns = $manager->introspectTableColumnsByUnquotedName($table);

        $byName = [];
        foreach ($columns as $column) {
            $byName[$column->getObjectName()->getIdentifier()->getValue()] = $column;
        }

        return $byName;
    }

    /**
     * @param AbstractSchemaManager<AbstractPlatform> $manager
     * @param non-empty-string $table
     *
     * @throws Exception
     *
     * @return list<string>
     */
    protected function getTableIndexNames(AbstractSchemaManager $manager, string $table): array
    {
        if (
            !Feature::isActive('v6.8.0.0')
            || !\method_exists($manager, 'introspectTableIndexesByUnquotedName') // @phpstan-ignore function.alreadyNarrowedType
        ) {
            /** @phpstan-ignore method.deprecated */
            return \array_keys($manager->listTableIndexes($table));
        }

        $names = [];
        foreach ($manager->introspectTableIndexesByUnquotedName($table) as $index) {
            $names[] = $index->getObjectName()->getIdentifier()->getValue();
        }

        if ($manager->introspectTablePrimaryKeyConstraint(OptionallyQualifiedName::unquoted($table)) !== null) {
            $names[] = 'primary';
        }

        return $names;
    }
}
