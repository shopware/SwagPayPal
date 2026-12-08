<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\TestMode;

use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Loads the order a customer pays again, e.g. on the edit order page, by an ID of the request:
 * that order, not the visitor's session, decides about the test mode
 */
#[Package('checkout')]
class CustomerOrderLoader
{
    /**
     * @internal
     *
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private readonly EntityRepository $orderRepository,
    ) {
    }

    /**
     * Only an order of the logged-in customer, nothing for an unknown, malformed or foreign ID
     */
    public function load(string $orderId, SalesChannelContext $salesChannelContext): ?OrderEntity
    {
        $customerId = $salesChannelContext->getCustomerId();
        if (!Uuid::isValid($orderId) || $customerId === null) {
            return null;
        }

        $criteria = (new Criteria([$orderId]))->addFilter(new EqualsFilter('orderCustomer.customerId', $customerId));

        return $this->orderRepository->search($criteria, $salesChannelContext->getContext())->getEntities()->first();
    }
}
