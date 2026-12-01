<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\ExpressCallback\Recording;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Struct\V2\OrderShippingCallback;
use Swag\PayPal\Checkout\ExpressCheckout\ExpressShippingCallbackException;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\CallbackRejectionReason;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CallbackRejectionReason::class)]
class CallbackRejectionReasonTest extends TestCase
{
    #[DataProvider('exceptionProvider')]
    public function testOfTheException(ExpressShippingCallbackException $exception, ?CallbackRejectionReason $expected): void
    {
        static::assertSame($expected, CallbackRejectionReason::of($exception));
    }

    public static function exceptionProvider(): \Generator
    {
        $callback = (new OrderShippingCallback())->assign(['id' => 'paypal-order-id', 'shipping_address' => ['country_code' => 'DE']]);

        yield 'country' => [ExpressShippingCallbackException::countryError($callback), CallbackRejectionReason::CountryError];
        yield 'address' => [ExpressShippingCallbackException::addressError($callback), CallbackRejectionReason::AddressError];
        yield 'shipping method' => [ExpressShippingCallbackException::methodUnavailable($callback, new ShippingMethodBlockedError('Express')), CallbackRejectionReason::MethodUnavailable];
        yield 'another issue' => [new ExpressShippingCallbackException(422, 'EXPRESS_SHIPPING_CALLBACK_OTHER', 'Other'), null];
    }
}
