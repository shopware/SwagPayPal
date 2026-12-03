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
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Diagnostics\Administration\TwigDiagnosticsController;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TwigDiagnosticsController::class)]
class TwigDiagnosticsControllerKernelTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const VIEWER_PRIVILEGES = [
        'swag_paypal.viewer',
        'sales_channel:read',
        'sales_channel_payment_method:read',
        'system_config:read',
    ];

    public function testViewerGetsTheCheckOfBothAreas(): void
    {
        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        $browser->request('GET', '/api/_action/paypal/diagnostics/twig/' . TestDefaults::SALES_CHANNEL);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsBool($body['storefront']['applicable']);
        static::assertEqualsCanonicalizing(['storefront', 'documents', 'extensions'], \array_keys($body));
        static::assertTrue($body['documents']['applicable']);
        static::assertIsArray($body['storefront']['overrides']);
        static::assertIsArray($body['documents']['overrides']);
    }

    public function testDeniesAUserWithoutTheViewerPrivilege(): void
    {
        $browser = $this->createClient(permissions: ['sales_channel:read']);
        $browser->request('GET', '/api/_action/paypal/diagnostics/twig/' . TestDefaults::SALES_CHANNEL);

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());
    }

    public function testRespondsWithNotFoundForAnUnknownSalesChannel(): void
    {
        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        $browser->request('GET', '/api/_action/paypal/diagnostics/twig/' . Uuid::randomHex());

        static::assertSame(Response::HTTP_NOT_FOUND, $browser->getResponse()->getStatusCode());
    }
}
