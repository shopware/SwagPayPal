<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Payment\_fixtures;

use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Checkout\Payment\Service\PendingCartOrderService;

/**
 * @internal
 *
 * @phpstan-import-type PendingCartOrder from PendingCartOrderService
 */
#[Package('checkout')]
class PendingCartOrderFixture
{
    public const PAYPAL_ORDER_ID = 'PAYPALORDERID';
    public const CONTEXT_TOKEN = 'context-token';
    public const SALES_CHANNEL_ID = '019b0000000070008000000000000001';
    public const CUSTOMER_ID = '019b0000000070008000000000000002';
    public const LANGUAGE_ID = '019b0000000070008000000000000003';
    public const CURRENCY_ID = '019b0000000070008000000000000004';
    public const DOMAIN_ID = '019b0000000070008000000000000005';
    public const PAYMENT_METHOD_ID = '019b0000000070008000000000000006';
    public const CART_HASH = 'cart-hash';
    public const SHIPPING_ADDRESS_HASH = 'shipping-address-hash';
    public const BILLING_ADDRESS_HASH = 'billing-address-hash';
    public const CREATED_AT = '2026-12-01 12:00:00.000';

    /**
     * @return PendingCartOrder
     */
    public static function get(string $paypalOrderId = self::PAYPAL_ORDER_ID, ?string $approvedAt = null): array
    {
        return [
            'paypalOrderId' => $paypalOrderId,
            'contextToken' => self::CONTEXT_TOKEN,
            'salesChannelId' => self::SALES_CHANNEL_ID,
            'customerId' => self::CUSTOMER_ID,
            'languageId' => self::LANGUAGE_ID,
            'currencyId' => self::CURRENCY_ID,
            'domainId' => self::DOMAIN_ID,
            'paymentMethodId' => self::PAYMENT_METHOD_ID,
            'cartHash' => self::CART_HASH,
            'addressHash' => self::SHIPPING_ADDRESS_HASH . self::BILLING_ADDRESS_HASH,
            'orderData' => '{"tos":"on","customerComment":"Please ring twice"}',
            'approvedAt' => $approvedAt,
            'createdAt' => self::CREATED_AT,
        ];
    }
}
