<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Pos\Mock\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Client\PosClient;
use Swag\PayPal\Pos\Client\PosClientFactory;

/**
 * @internal
 */
#[Package('checkout')]
class PosClientFactoryMock extends PosClientFactory
{
    /**
     * @var list<RequestInterface>
     */
    private array $requests = [];

    private readonly MockHandler $responses;

    private readonly PosClient $posClient;

    /**
     * @param (callable(RequestInterface, array<string, mixed>): PromiseInterface)|null $handler answers instead of the queued responses
     */
    public function __construct(?callable $handler = null)
    {
        $this->responses = new MockHandler();

        $handlerStack = HandlerStack::create($handler ?? $this->responses);
        $handlerStack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));

        $this->posClient = new PosClientMock(new Client(['handler' => $handlerStack]));
    }

    /**
     * @param array<mixed> ...$bodies
     */
    public static function withResponses(array ...$bodies): self
    {
        $posClientFactory = new self();
        foreach ($bodies as $body) {
            $posClientFactory->addResponse($body);
        }

        return $posClientFactory;
    }

    /**
     * @param array<mixed> $body
     */
    public function addResponse(array $body): void
    {
        $this->responses->append(new Response(200, [], \json_encode($body, \JSON_THROW_ON_ERROR)));
    }

    public function getPosClient(string $baseUri, string $apiKey): PosClient
    {
        return $this->posClient;
    }

    /**
     * @return list<RequestInterface>
     */
    public function getRequests(?string $method = null): array
    {
        return \array_values(\array_filter($this->requests, static fn (RequestInterface $request) => $method === null || $request->getMethod() === $method));
    }

    /**
     * @return list<array<mixed>>
     */
    public function getJsonBodies(string $method): array
    {
        return \array_map(
            static fn (RequestInterface $request): array => (array) \json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR),
            $this->getRequests($method),
        );
    }
}
