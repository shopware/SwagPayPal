<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\OrdersApi\Builder\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Commercial\SwagCommercial;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\PluginCollection;
use Shopware\Core\Framework\Plugin\PluginDefinition;
use Shopware\Core\Framework\Plugin\PluginEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\OrdersApi\Builder\Util\CustomIdProvider;
use Swag\PayPal\SwagPayPal;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CustomIdProvider::class)]
class CustomIdProviderTest extends TestCase
{
    public function testCustomIdContainsTransactionPluginAndShopwareVersion(): void
    {
        $plugin = new PluginEntity();
        $plugin->setId(Uuid::randomHex());
        $plugin->setVersion('7.1.0');
        $plugin->setBaseClass(SwagPayPal::class);
        /** @var StaticEntityRepository<PluginCollection> $pluginRepository */
        $pluginRepository = new StaticEntityRepository([new PluginCollection([$plugin])], new PluginDefinition());
        $provider = new CustomIdProvider($pluginRepository, '6.5.0.0');
        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());

        $result = $provider->createCustomId($transaction, Context::createDefaultContext());
        $expected = \json_encode([
            'orderTransactionId' => $transaction->getId(),
            'pluginVersion' => '7.1.0',
            'shopwareVersion' => '6.5.0.0',
        ]) ?: '[]';

        static::assertJsonStringEqualsJsonString($expected, $result);
    }

    public function testCustomIdWithCommercial(): void
    {
        $plugin = new PluginEntity();
        $plugin->setId(Uuid::randomHex());
        $plugin->setVersion('9.4.0');
        $plugin->setBaseClass(SwagPayPal::class);
        $commercial = new PluginEntity();
        $commercial->setId(Uuid::randomHex());
        $commercial->setVersion('6.6.0');
        $commercial->setBaseClass(SwagCommercial::class);
        $commercial->setActive(true);
        /** @var StaticEntityRepository<PluginCollection> $pluginRepository */
        $pluginRepository = new StaticEntityRepository([new PluginCollection([$plugin, $commercial])], new PluginDefinition());
        $provider = new CustomIdProvider($pluginRepository, '6.5.0.0');
        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());

        $result = $provider->createCustomId($transaction, Context::createDefaultContext());
        $expected = \json_encode([
            'orderTransactionId' => $transaction->getId(),
            'pluginVersion' => '9.4.0-c',
            'shopwareVersion' => '6.5.0.0',
        ]) ?: '[]';

        static::assertJsonStringEqualsJsonString($expected, $result);
    }

    public function testCustomIdWithInvalidVersion(): void
    {
        $plugin = new PluginEntity();
        $plugin->setId(Uuid::randomHex());
        $plugin->setVersion('this-may-be-a-custom-branch-name');
        $plugin->setBaseClass(SwagPayPal::class);
        /** @var StaticEntityRepository<PluginCollection> $pluginRepository */
        $pluginRepository = new StaticEntityRepository([new PluginCollection([$plugin])], new PluginDefinition());
        $provider = new CustomIdProvider($pluginRepository, '6.5.0.0');
        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());

        $result = $provider->createCustomId($transaction, Context::createDefaultContext());
        $expected = \json_encode([
            'orderTransactionId' => $transaction->getId(),
            'pluginVersion' => '0.0.0',
            'shopwareVersion' => '6.5.0.0',
        ]) ?: '[]';

        static::assertJsonStringEqualsJsonString($expected, $result);
    }

    public function testCustomIdWithoutPlugin(): void
    {
        /** @var StaticEntityRepository<PluginCollection> $pluginRepository */
        $pluginRepository = new StaticEntityRepository([new PluginCollection()], new PluginDefinition());

        $provider = new CustomIdProvider($pluginRepository, '6.5.0.0');
        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());

        $result = $provider->createCustomId($transaction, Context::createDefaultContext());
        $expected = \json_encode([
            'orderTransactionId' => $transaction->getId(),
            'pluginVersion' => '0.0.0',
            'shopwareVersion' => '6.5.0.0',
        ]) ?: '[]';

        static::assertJsonStringEqualsJsonString($expected, $result);
    }
}
