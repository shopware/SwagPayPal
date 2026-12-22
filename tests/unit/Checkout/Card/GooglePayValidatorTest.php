<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Checkout\Card;

use PHPUnit\Framework\Attributes\CoversClass;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Struct\V2\Order;
use Swag\PayPal\Checkout\Card\GooglePayValidator;
use Swag\PayPal\Checkout\Exception\MissingPayloadException;
use Swag\PayPal\Test\Unit\Mock\Setting\Service\SystemConfigServiceMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(GooglePayValidator::class)]
class GooglePayValidatorTest extends AbstractCardValidatorTestCase
{
    protected function setUp(): void
    {
        $this->systemConfigService = SystemConfigServiceMock::createWithoutCredentials();
        $this->validator = new GooglePayValidator($this->systemConfigService);
    }

    public function testValidationWithMissingCardResultWillThrowException(): void
    {
        $order = (new Order())->assign([
            'id' => 'paypalOrderId',
            'payment_source' => ['google_pay' => ['card' => null]],
        ]);

        $transaction = new OrderTransactionEntity();

        static::expectException(MissingPayloadException::class);
        static::expectExceptionMessageMatches('/\A' . \preg_quote('Missing request payload payment_source.google_pay.card to order "paypalOrderId" not found', '/') . '\z/');

        $this->validator->validate($order, $transaction, Context::createDefaultContext());
    }

    public function testValidationWithMissingAuthenticationResultWillReturnTrue(): void
    {
        $order = (new Order())->assign([
            'id' => 'paypalOrderId',
            'payment_source' => ['google_pay' => ['card' => ['authentication_result' => null]]],
        ]);

        $transaction = new OrderTransactionEntity();

        static::assertTrue($this->validator->validate($order, $transaction, Context::createDefaultContext()));
    }
}
