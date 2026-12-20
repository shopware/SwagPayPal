<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\Payment\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Order\SalesChannel\OrderService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;

/**
 * Remembers the PayPal orders created from a cart, until the shop has an order for them or PayPal no longer has them.
 * The row decides who places the order: the browser takes it, the scheduled task claims it, and only one of them can
 *
 * @internal
 *
 * @phpstan-type PendingCartOrder array{paypalOrderId: string, contextToken: string, salesChannelId: string, customerId: string, languageId: string, currencyId: string, domainId: string|null, paymentMethodId: string, cartHash: string, addressHash: string, orderData: string, approvedAt: string|null, createdAt: string}
 */
#[Package('checkout')]
class PendingCartOrderService
{
    // the browser usually finishes within minutes, so most rows are already done at their first check
    private const FIRST_CHECK_DELAY = 120;
    private const BATCH_SIZE = 200;

    // a claim older than this was interrupted, e.g. by a crash
    private const CLAIM_TIMEOUT = 600;

    // the inputs of the confirm form an order is validated with or keeps, core has no constants for the checkboxes
    private const ORDER_DATA_KEYS = ['tos', 'revocation', OrderService::CUSTOMER_COMMENT_KEY];

    private const TABLE = 'swag_paypal_pending_cart_order';

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly SystemConfigService $systemConfigService,
    ) {
    }

    /**
     * Changes with the active addresses of the customer and with their content
     */
    public static function getAddressHash(SalesChannelContext $context): string
    {
        $customer = $context->getCustomer();

        return $customer?->getActiveShippingAddress()?->getHash() . $customer?->getActiveBillingAddress()?->getHash();
    }

    public function isEnabled(string $salesChannelId): bool
    {
        return $this->systemConfigService->getBool(Settings::SPB_ORDER_COMPLETION_ENABLED, $salesChannelId);
    }

    /**
     * Never throws, as it must not fail a checkout
     *
     * @param Cart $cart the one the PayPal order was created from, its hash shows whether the buyer changed it afterwards
     * @param DataBag $confirmForm the inputs of the confirm page, sent along by the buttons
     */
    public function remember(string $paypalOrderId, Cart $cart, DataBag $confirmForm, SalesChannelContext $context): void
    {
        try {
            if (!$this->isEnabled($context->getSalesChannelId())) {
                return;
            }

            $this->connection->insert(self::TABLE, [
                'paypal_order_id' => $paypalOrderId,
                'context_token' => $context->getToken(),
                'sales_channel_id' => Uuid::fromHexToBytes($context->getSalesChannelId()),
                'customer_id' => Uuid::fromHexToBytes((string) $context->getCustomerId()),
                'language_id' => Uuid::fromHexToBytes($context->getLanguageId()),
                'currency_id' => Uuid::fromHexToBytes($context->getCurrencyId()),
                'domain_id' => $context->getDomainId() ? Uuid::fromHexToBytes($context->getDomainId()) : null,
                'payment_method_id' => Uuid::fromHexToBytes($context->getPaymentMethod()->getId()),
                'cart_hash' => $cart->getHash() ?: throw new \UnexpectedValueException('The cart has no hash'),
                'address_hash' => self::getAddressHash($context),
                'order_data' => \json_encode(\array_intersect_key($confirmForm->all(), \array_flip(self::ORDER_DATA_KEYS)), \JSON_THROW_ON_ERROR | \JSON_FORCE_OBJECT),
                'next_check_at' => $this->formatTimeIn(self::FIRST_CHECK_DELAY),
                'created_at' => $this->formatTimeIn(0),
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Could not remember PayPal order {paypalOrderId}, it isn\'t completed if the buyer doesn\'t return to the shop',
                Log::context(code: LogCode::CART_ORDER_REMEMBERING_FAILED, exception: $e, paypalOrderId: $paypalOrderId, salesChannelId: $context->getSalesChannelId()),
            );
        }
    }

    /**
     * The longest due come first, so the ones that are postponed again and again don't block the others
     *
     * @return list<PendingCartOrder>
     */
    public function getDue(): array
    {
        /** @var list<PendingCartOrder> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `paypal_order_id` AS `paypalOrderId`,
                    `context_token` AS `contextToken`,
                    LOWER(HEX(`sales_channel_id`)) AS `salesChannelId`,
                    LOWER(HEX(`customer_id`)) AS `customerId`,
                    LOWER(HEX(`language_id`)) AS `languageId`,
                    LOWER(HEX(`currency_id`)) AS `currencyId`,
                    LOWER(HEX(`domain_id`)) AS `domainId`,
                    LOWER(HEX(`payment_method_id`)) AS `paymentMethodId`,
                    `cart_hash` AS `cartHash`,
                    `address_hash` AS `addressHash`,
                    `order_data` AS `orderData`,
                    `approved_at` AS `approvedAt`,
                    `created_at` AS `createdAt`
             FROM `swag_paypal_pending_cart_order`
             WHERE `next_check_at` <= :now AND `claimed_at` IS NULL
             ORDER BY `next_check_at`
             LIMIT ' . self::BATCH_SIZE,
            ['now' => $this->formatTimeIn(0)],
        );

        return $rows;
    }

    /**
     * The other PayPal orders the buyer created later from the same cart. They are in progress if they are approved or
     * younger than the grace period, most of the others are abandoned.
     *
     * @param PendingCartOrder $pendingOrder
     *
     * @return list<array{paypalOrderId: string, isInProgress: int|string}>
     */
    public function getNewer(array $pendingOrder, int $gracePeriod): array
    {
        /** @var list<array{paypalOrderId: string, isInProgress: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `paypal_order_id` AS `paypalOrderId`,
                    `approved_at` IS NOT NULL OR `created_at` > :before AS `isInProgress`
             FROM `swag_paypal_pending_cart_order`
             WHERE `context_token` = :contextToken AND `created_at` > :createdAt',
            [
                'before' => $this->formatTimeIn(-$gracePeriod),
                'contextToken' => $pendingOrder['contextToken'],
                'createdAt' => $pendingOrder['createdAt'],
            ],
        );

        return $rows;
    }

    public function markApproved(string $paypalOrderId, int $checkDelay): void
    {
        $this->update($paypalOrderId, $checkDelay, ['approved_at' => $this->formatTimeIn(0)]);
    }

    public function postpone(string $paypalOrderId, int $checkDelay): void
    {
        $this->update($paypalOrderId, $checkDelay);
    }

    /**
     * The row stays while the order is placed, so an interrupted attempt leaves a trace and is never repeated
     *
     * @return bool false if the browser or another worker was faster
     */
    public function claim(string $paypalOrderId): bool
    {
        return $this->update($paypalOrderId, self::CLAIM_TIMEOUT, ['claimed_at' => $this->formatTimeIn(0)]);
    }

    public function isClaimed(string $paypalOrderId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1
             FROM `swag_paypal_pending_cart_order`
             WHERE `paypal_order_id` = :paypalOrderId AND `claimed_at` IS NOT NULL',
            ['paypalOrderId' => $paypalOrderId],
        );
    }

    /**
     * Ends a claim once its outcome is known
     */
    public function release(string $paypalOrderId): void
    {
        $this->connection->delete(self::TABLE, ['paypal_order_id' => $paypalOrderId]);
    }

    /**
     * @return bool false if the PayPal order isn't remembered or is claimed
     */
    public function take(string $paypalOrderId): bool
    {
        return (int) $this->connection->delete(self::TABLE, ['paypal_order_id' => $paypalOrderId, 'claimed_at' => null]) === 1;
    }

    /**
     * Removes interrupted claims of PayPal orders older than the given age
     *
     * @return list<array{paypalOrderId: string, salesChannelId: string, customerId: string}> the newly interrupted ones, each is returned once
     */
    public function handleInterruptedClaims(int $maxAge): array
    {
        $this->connection->executeStatement(
            'DELETE FROM `swag_paypal_pending_cart_order`
             WHERE `claimed_at` IS NOT NULL AND `next_check_at` IS NULL AND `created_at` <= :before',
            ['before' => $this->formatTimeIn(-$maxAge)],
        );

        /** @var list<array{paypalOrderId: string, salesChannelId: string, customerId: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `paypal_order_id` AS `paypalOrderId`,
                    LOWER(HEX(`sales_channel_id`)) AS `salesChannelId`,
                    LOWER(HEX(`customer_id`)) AS `customerId`
             FROM `swag_paypal_pending_cart_order`
             WHERE `claimed_at` IS NOT NULL AND `next_check_at` <= :now',
            ['now' => $this->formatTimeIn(0)],
        );

        return \array_values(\array_filter($rows, fn (array $row): bool => (int) $this->connection->executeStatement(
            'UPDATE `swag_paypal_pending_cart_order`
             SET `next_check_at` = NULL
             WHERE `paypal_order_id` = :paypalOrderId AND `next_check_at` IS NOT NULL',
            ['paypalOrderId' => $row['paypalOrderId']],
        ) === 1));
    }

    /**
     * Nothing removes the rows anymore once the plugin is deactivated, and they contain the context tokens of customers
     */
    public function clear(): void
    {
        try {
            $this->connection->executeStatement('DELETE FROM `swag_paypal_pending_cart_order`');
        } catch (TableNotFoundException) {
            // the plugin wasn't updated yet
        }
    }

    /**
     * @param array<string, string> $data
     */
    private function update(string $paypalOrderId, int $checkDelay, array $data = []): bool
    {
        return (int) $this->connection->update(
            self::TABLE,
            [...$data, 'next_check_at' => $this->formatTimeIn($checkDelay), 'updated_at' => $this->formatTimeIn(0)],
            ['paypal_order_id' => $paypalOrderId, 'claimed_at' => null],
        ) === 1;
    }

    private function formatTimeIn(int $seconds): string
    {
        return $this->clock->now()
            ->modify(\sprintf('%+d seconds', $seconds))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
