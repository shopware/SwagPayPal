<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\Administration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Diagnostics\Administration\ExpressCallbackDiagnosticsController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ExpressCallbackDiagnosticsController::class)]
class ExpressCallbackDiagnosticsControllerKernelTest extends TestCase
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

    // The storage keeps what it loaded beyond the rolled back transactions, so a test can see recordings of another one
    #[Before]
    #[After]
    public function resetKeyValueStorage(): void
    {
        $storage = static::getContainer()->get(AbstractKeyValueStorage::class);
        if ($storage instanceof ResetInterface) {
            $storage->reset();
        }
    }

    public function testViewerGetsTheStateOfTheCallback(): void
    {
        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        $browser->request('GET', '/api/_action/paypal/diagnostics/express-callback/' . TestDefaults::SALES_CHANNEL);

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        // Without PayPal credentials the Sales Channel has no callback to check
        static::assertEquals([
            'status' => 'inactive',
            'lastCallback' => null,
            'findings' => [],
            'extensions' => [],
        ], \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testViewerGetsTheReachabilityOfTheCallbackUrls(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE sales_channel SET type_id = :typeId WHERE id = :id',
            ['typeId' => Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_STOREFRONT), 'id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)],
        );
        $this->addDomain('https://127.0.0.1');

        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        $browser->request('POST', '/api/_action/paypal/diagnostics/express-callback/' . TestDefaults::SALES_CHANNEL . '/reachability');

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $body = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $loopback = \array_values(\array_filter($body, static fn (array $result) => \str_starts_with($result['url'], 'https://127.0.0.1/')));
        static::assertCount(1, $loopback);
        static::assertStringStartsWith('https://127.0.0.1/paypal/express/shipping-callback/' . TestDefaults::SALES_CHANNEL . '/', $loopback[0]['url']);
        static::assertSame('host_local', $loopback[0]['error']);
    }

    #[DataProvider('endpointProvider')]
    public function testDeniesAUserWithoutTheViewerPrivilege(string $method, string $path): void
    {
        $browser = $this->createClient(permissions: ['sales_channel:read']);
        $browser->request($method, '/api/_action/paypal/diagnostics/express-callback/' . TestDefaults::SALES_CHANNEL . $path);

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());
    }

    #[DataProvider('endpointProvider')]
    public function testRespondsWithNotFoundForAnUnknownSalesChannel(string $method, string $path): void
    {
        $browser = $this->createClient(permissions: self::VIEWER_PRIVILEGES);
        $browser->request($method, '/api/_action/paypal/diagnostics/express-callback/' . Uuid::randomHex() . $path);

        static::assertSame(Response::HTTP_NOT_FOUND, $browser->getResponse()->getStatusCode());
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function endpointProvider(): \Generator
    {
        yield 'check' => ['GET', ''];
        yield 'reachability' => ['POST', '/reachability'];
    }

    // The probe sends no request to a loopback host, so the test needs no network
    private function addDomain(string $url): void
    {
        $snippetSetId = static::getContainer()->get(Connection::class)->fetchOne('SELECT LOWER(HEX(id)) FROM snippet_set LIMIT 1');

        static::getContainer()->get('sales_channel_domain.repository')->create([[
            'url' => $url,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'snippetSetId' => $snippetSetId,
        ]], Context::createDefaultContext());
    }
}
