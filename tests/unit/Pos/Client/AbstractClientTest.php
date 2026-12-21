<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Api\Exception\PosException;
use Swag\PayPal\Pos\Client\AbstractClient;
use Swag\PayPal\Test\Unit\Pos\Client\_fixtures\AbstractClientStub;
use Swag\PayPal\Util\Log\Log;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AbstractClient::class)]
class AbstractClientTest extends TestCase
{
    #[DataProvider('httpMethodProvider')]
    public function testDecodesJsonResponse(string $method): void
    {
        $client = $this->createClient(new Response(200, [], '{"foo":"bar"}'));

        static::assertSame(['foo' => 'bar'], $client->send($method));
    }

    #[DataProvider('httpMethodProvider')]
    public function testReturnsNullForNonJsonResponse(string $method): void
    {
        $client = $this->createClient(new Response(204));

        static::assertNull($client->send($method));
    }

    #[DataProvider('httpMethodProvider')]
    public function testRequestWithoutResponseIsLoggedAndBecomesGeneralError(string $method): void
    {
        $requestException = new RequestException('Connection reset', new Request('GET', '/'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Could not reach the PayPal POS API', [Log::EXCEPTION => $requestException]);

        $client = $this->createClient($requestException, $logger);

        try {
            $client->send($method);
            static::fail('Expected a PosException');
        } catch (PosException $exception) {
            static::assertSame('SWAG_PAYPAL__POS_EXCEPTION', $exception->getErrorCode());
            static::assertSame(['name' => 'General Error', 'message' => 'Connection reset'], $exception->getParameters());
        }
    }

    #[DataProvider('httpMethodProvider')]
    public function testErrorResponseWithoutJsonRethrowsOriginalException(string $method): void
    {
        $client = $this->createClient(new Response(502, [], '<html>Bad Gateway</html>'));

        try {
            $client->send($method);
            static::fail('Expected a ServerException');
        } catch (ServerException $exception) {
            static::assertSame(502, $exception->getResponse()->getStatusCode());
        }
    }

    #[DataProvider('httpMethodProvider')]
    public function testErrorResponseWithJsonIsHandledBySubclass(string $method): void
    {
        $client = $this->createClient(new Response(500, [], '{"message":"kaputt"}'));

        try {
            $client->send($method);
            static::fail('Expected a PosException');
        } catch (PosException $exception) {
            static::assertSame(['name' => 'handled', 'message' => 'kaputt'], $exception->getParameters());
            static::assertSame(500, $exception->getStatusCode());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function httpMethodProvider(): iterable
    {
        yield 'post' => ['post'];
        yield 'get' => ['get'];
        yield 'put' => ['put'];
        yield 'delete' => ['delete'];
    }

    private function createClient(Response|RequestException $result, ?LoggerInterface $logger = null): AbstractClientStub
    {
        $guzzle = new Client(['handler' => HandlerStack::create(new MockHandler([$result]))]);

        return new AbstractClientStub($guzzle, $logger ?? static::createStub(LoggerInterface::class));
    }
}
