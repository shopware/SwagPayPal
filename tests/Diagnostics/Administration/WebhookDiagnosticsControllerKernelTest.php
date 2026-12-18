<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\Administration;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Diagnostics\Administration\WebhookDiagnosticsController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookDiagnosticsController::class)]
class WebhookDiagnosticsControllerKernelTest extends TestCase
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

    private const BASE_PATH = '/api/_action/paypal/diagnostics/webhook/';

    // The storage keeps what it loaded beyond the rolled back transactions, so a test can see recordings of another one
    #[Before]
    public function resetKeyValueStorage(): void
    {
        $storage = static::getContainer()->get(AbstractKeyValueStorage::class);
        if ($storage instanceof ResetInterface) {
            $storage->reset();
        }
    }

    public function testViewerGetsTheStateOfTheRegistration(): void
    {
        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        $browser->request('GET', self::BASE_PATH . TestDefaults::SALES_CHANNEL);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame('missing', $body['registration']);
        static::assertEquals([['type' => 'registration_missing', 'severity' => 'error', 'extensions' => []]], $body['findings']);
    }

    public function testViewerGetsTheReachabilityOfTheWebhookUrl(): void
    {
        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        // The probe sends no request to a loopback host, so the test needs no network
        $browser->setServerParameter('HTTP_HOST', '127.0.0.1');
        $browser->request('POST', self::BASE_PATH . TestDefaults::SALES_CHANNEL . '/reachability');

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertCount(1, $body);
        static::assertSame('host_local', $body[0]['error']);
    }

    public function testViewerGetsWhetherTheTestWebhookArrived(): void
    {
        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        $browser->request('GET', self::BASE_PATH . TestDefaults::SALES_CHANNEL . '/test');

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(['arrived' => false], \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('endpointProvider')]
    public function testDeniesAUserWithoutTheViewerPrivilege(string $method, string $path, array $parameters): void
    {
        $browser = $this->createClient(permissions: ['sales_channel:read']);
        $browser->request($method, self::BASE_PATH . TestDefaults::SALES_CHANNEL . $path, $parameters);

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());
    }

    #[DataProvider('endpointProvider')]
    public function testRespondsWithNotFoundForAnUnknownSalesChannel(string $method, string $path, array $parameters): void
    {
        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        $browser->request($method, self::BASE_PATH . Uuid::randomHex() . $path, $parameters);

        static::assertSame(Response::HTTP_NOT_FOUND, $browser->getResponse()->getStatusCode());
    }

    /**
     * @return \Generator<string, array{string, string, array<string, string>}>
     */
    public static function endpointProvider(): \Generator
    {
        yield 'check' => ['GET', '', []];
        yield 'reachability' => ['POST', '/reachability', []];
        yield 'send test webhook' => ['POST', '/test', ['target' => 'registered']];
        yield 'test webhook arrival' => ['GET', '/test', []];
    }
}
