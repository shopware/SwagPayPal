<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Api\Error\PosApiError;
use Swag\PayPal\Pos\Api\Exception\PosApiException;
use Swag\PayPal\Pos\Api\Webhook\Subscription\UpdateSubscription;
use Swag\PayPal\Pos\Client\PosClient;
use Swag\PayPal\Test\Unit\Pos\Client\_fixtures\PosClientStub;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PosClient::class)]
class PosClientTest extends TestCase
{
    /**
     * @var list<RequestInterface>
     */
    private array $requests = [];

    public function testErrorResponseBecomesApiException(): void
    {
        $body = [
            'developerMessage' => 'Subscription exists',
            'errorType' => PosApiError::ERROR_TYPE_SUBSCRIPTION_EXISTS,
        ];
        $client = $this->createClient(new Response(409, [], \json_encode($body, \JSON_THROW_ON_ERROR)));

        try {
            $client->sendGetRequest('uri');
            static::fail('Expected a PosApiException');
        } catch (PosApiException $exception) {
            static::assertSame(409, $exception->getStatusCode());
            static::assertSame('Subscription exists', $exception->getApiError()->getDeveloperMessage());
            static::assertSame(PosApiError::ERROR_TYPE_SUBSCRIPTION_EXISTS, $exception->getApiError()->getErrorType());
            static::assertSame('SWAG_PAYPAL__POS_API_EXCEPTION_SUBSCRIPTION_ALREADY_EXIST', $exception->getErrorCode());
        }
    }

    public function testPutSendsIfMatchHeaderAndBody(): void
    {
        $client = $this->createClient(new Response(200, [], '{}'));

        $client->sendPutRequest('uri', $this->createStruct());

        $request = $this->getSingleRequest();
        static::assertSame('PUT', $request->getMethod());
        static::assertSame('*', $request->getHeaderLine('If-Match'));
        static::assertSame('{"eventNames":["a"],"destination":"d","contactEmail":"e"}', (string) $request->getBody());
    }

    public function testDeleteWithQuery(): void
    {
        $client = $this->createClient(new Response(200, [], '{}'));

        $client->sendDeleteRequest('uri', 'foo=bar');

        $request = $this->getSingleRequest();
        static::assertSame('DELETE', $request->getMethod());
        static::assertSame('foo=bar', $request->getUri()->getQuery());
        static::assertSame('application/json', $request->getHeaderLine('Content-Type'));
    }

    public function testDeleteWithoutQuery(): void
    {
        $client = $this->createClient(new Response(200, [], '{}'));

        $client->sendDeleteRequest('uri');

        $request = $this->getSingleRequest();
        static::assertSame('', $request->getUri()->getQuery());
        static::assertSame('', $request->getHeaderLine('Content-Type'));
    }

    public function testPostAndGetSendBody(): void
    {
        $client = $this->createClient(new Response(200, [], '{}'), new Response(200, [], '{}'));

        $client->sendPostRequest('uri', $this->createStruct());
        $client->sendGetRequest('uri', $this->createStruct());

        static::assertCount(2, $this->requests);
        foreach ($this->requests as $request) {
            static::assertSame('{"eventNames":["a"],"destination":"d","contactEmail":"e"}', (string) $request->getBody());
        }
        static::assertSame('POST', $this->requests[0]->getMethod());
        static::assertSame('GET', $this->requests[1]->getMethod());
    }

    private function createStruct(): UpdateSubscription
    {
        $struct = new UpdateSubscription();
        $struct->setEventNames(['a']);
        $struct->setDestination('d');
        $struct->setContactEmail('e');

        return $struct;
    }

    private function getSingleRequest(): RequestInterface
    {
        static::assertCount(1, $this->requests);

        return $this->requests[0];
    }

    private function createClient(Response ...$responses): PosClientStub
    {
        $stack = HandlerStack::create(new MockHandler(\array_values($responses)));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));

        return new PosClientStub(new Client(['handler' => $stack, 'base_uri' => 'https://pos.example.com/']));
    }
}
