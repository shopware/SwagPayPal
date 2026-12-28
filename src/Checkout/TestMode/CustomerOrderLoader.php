<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\TestMode;

use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Loads the order a customer pays again, which decides about the sandbox instead of the session
 *
 * @internal
 */
#[Package('checkout')]
class CustomerOrderLoader
{
    /**
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private readonly EntityRepository $orderRepository,
    ) {
    }

    /**
     * Only an order of the logged-in customer in this sales channel, nothing without an ID
     *
     * @throws OrderException when the ID is unknown, malformed or of another customer or sales channel
     */
    public function load(string $orderId, SalesChannelContext $salesChannelContext): ?OrderEntity
    {
        if ($orderId === '') {
            return null;
        }

        $customerId = $salesChannelContext->getCustomerId();
        if (!Uuid::isValid($orderId) || $customerId === null) {
            throw OrderException::orderNotFound($orderId);
        }

        $criteria = (new Criteria([$orderId]))->addFilter(
            new EqualsFilter('orderCustomer.customerId', $customerId),
            new EqualsFilter('salesChannelId', $salesChannelContext->getSalesChannelId()),
        );

        return $this->orderRepository->search($criteria, $salesChannelContext->getContext())->getEntities()->first()
            ?? throw OrderException::orderNotFound($orderId);
    }
}
