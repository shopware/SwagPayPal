<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Storefront\Data;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\PageLoadedEvent;

/**
 * Decides which payment method the PayPal fields and buttons of a page belong to. The templates only show what was
 * added to the page for it.
 *
 * @internal
 */
#[Package('checkout')]
final class SelectedPaymentMethodContext
{
    /**
     * The edit-order page selects the payment method of the order, which may differ from the one of the session.
     *
     * @return SalesChannelContext|null null, if the page has no available payment method selected
     */
    public static function fromEvent(PageLoadedEvent $event): ?SalesChannelContext
    {
        $context = $event->getSalesChannelContext();
        if (!$event instanceof AccountEditOrderPageLoadedEvent) {
            return $context;
        }

        $page = $event->getPage();
        // @deprecated tag:v11.0.0 - remove early return with min-version of 6.7.15.0
        // @phpstan-ignore-next-line method may or may not exist depending on Shopware version
        if (!method_exists($page, 'getSelectedPaymentMethodId')) {
            return $context;
        }

        $paymentMethod = $page->getPaymentMethods()->get((string) $page->getSelectedPaymentMethodId());
        if ($paymentMethod === null) {
            return null;
        }

        return (clone $context)->assign(['paymentMethod' => $paymentMethod]);
    }
}
