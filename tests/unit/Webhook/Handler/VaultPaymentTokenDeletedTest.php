<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Handler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Struct\V1\Webhook\Event;
use Swag\PayPal\Webhook\Exception\WebhookException;
use Swag\PayPal\Webhook\Handler\VaultPaymentTokenDeleted;
use Swag\PayPal\Webhook\WebhookEventTypes;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(VaultPaymentTokenDeleted::class)]
class VaultPaymentTokenDeletedTest extends TestCase
{
    public function testGetEventType(): void
    {
        $handler = new VaultPaymentTokenDeleted(
            static::createStub(EntityRepository::class),
            static::createStub(OrderTransactionStateHandler::class),
            static::createStub(EntityRepository::class),
        );

        static::assertSame(WebhookEventTypes::VAULT_PAYMENT_TOKEN_DELETED, $handler->getEventType());
    }

    public function testInvokeDeletesTheVaultTokenOfTheWebhookResource(): void
    {
        $context = Context::createDefaultContext();

        $vaultRepo = $this->createMock(EntityRepository::class);
        $vaultRepo
            ->expects($this->once())
            ->method('searchIds')
            ->with(static::equalTo((new Criteria())->addFilter(new EqualsFilter('token', 'hatoken'))))
            ->willReturn(new IdSearchResult(1, ['token-id' => ['primaryKey' => 'token-id', 'data' => []]], new Criteria(), $context));

        $vaultRepo
            ->expects($this->once())
            ->method('delete')
            ->with([['id' => 'token-id']], $context);

        $webhook = new Event();
        $webhook->assign(['resource_type' => 'payment_token', 'resource_version' => '3.0', 'resource' => ['id' => 'hatoken']]);

        $handler = new VaultPaymentTokenDeleted(
            static::createStub(EntityRepository::class),
            static::createStub(OrderTransactionStateHandler::class),
            $vaultRepo,
        );

        $handler->invoke($webhook, $context);
    }

    public function testInvokeWithoutExistingToken(): void
    {
        $context = Context::createDefaultContext();

        $vaultRepo = $this->createMock(EntityRepository::class);
        $vaultRepo
            ->expects($this->once())
            ->method('searchIds')
            ->with(static::equalTo((new Criteria())->addFilter(new EqualsFilter('token', 'hatoken'))))
            ->willReturn(new IdSearchResult(0, [], new Criteria(), $context));

        $vaultRepo
            ->expects($this->never())
            ->method('delete');

        $webhook = new Event();
        $webhook->assign(['resource_type' => 'payment_token', 'resource_version' => '3.0', 'resource' => ['id' => 'hatoken']]);

        $handler = new VaultPaymentTokenDeleted(
            static::createStub(EntityRepository::class),
            static::createStub(OrderTransactionStateHandler::class),
            $vaultRepo,
        );

        $handler->invoke($webhook, $context);
    }

    public function testInvokeWithoutValidWebhook(): void
    {
        $context = Context::createDefaultContext();

        $vaultRepo = $this->createMock(EntityRepository::class);
        $vaultRepo->expects($this->never())->method('searchIds');
        $vaultRepo->expects($this->never())->method('delete');

        $webhook = new Event();
        $handler = new VaultPaymentTokenDeleted(
            static::createStub(EntityRepository::class),
            static::createStub(OrderTransactionStateHandler::class),
            $vaultRepo,
        );

        $this->expectException(WebhookException::class);
        $handler->invoke($webhook, $context);
    }
}
