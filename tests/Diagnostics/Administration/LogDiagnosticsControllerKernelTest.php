<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\Administration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Swag\PayPal\Diagnostics\Administration\LogDiagnosticsController;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(LogDiagnosticsController::class)]
class LogDiagnosticsControllerKernelTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testAUserWhoMayReadTheLogGetsItsState(): void
    {
        $browser = $this->createClient(permissions: ['swag_paypal_log:read']);
        $browser->request('GET', '/api/_action/paypal/diagnostics/log');

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(['enabled'], \array_keys($body));
        static::assertIsBool($body['enabled']);
    }

    public function testDeniesAUserWithoutTheReadPrivilegeOfTheLog(): void
    {
        $browser = $this->createClient(permissions: ['sales_channel:read']);
        $browser->request('GET', '/api/_action/paypal/diagnostics/log');

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());
    }
}
