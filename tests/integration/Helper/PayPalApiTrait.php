<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Helper;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Shopware\PayPalSDK\Test\Request\TestRequestContext;

/**
 * Answers the PayPal API calls of the services in the container, which all use the same client in the test environment.
 *
 * @internal
 */
#[Package('checkout')]
trait PayPalApiTrait
{
    private TestClient $payPalApi;

    /**
     * @var list<Response>
     */
    private array $payPalResponses = [];

    private bool $payPalRejectsCredentials = false;

    private \Closure $originalPayPalHandler;

    #[Before]
    protected function answerPayPalApi(): void
    {
        $client = static::getContainer()->get('paypal-sdk.client');
        static::assertInstanceOf(TestClient::class, $client);
        $client->resetRequests();
        $this->payPalApi = $client;
        $this->payPalResponses = [];
        $this->payPalRejectsCredentials = false;

        $handler = new \ReflectionProperty(TestClient::class, 'handler');
        $this->originalPayPalHandler = $handler->getValue($client);
        $handler->setValue($client, function (TestRequestContext $context): ?Response {
            if ($context->getRequest()->getUri()->getPath() === '/v1/oauth2/token') {
                if ($this->payPalRejectsCredentials) {
                    return new Response(401, [], \json_encode(['error' => 'invalid_client', 'error_description' => 'Client Authentication failed'], \JSON_THROW_ON_ERROR));
                }

                return new Response(200, [], \json_encode(['access_token' => 'ACCESS-TOKEN', 'token_type' => 'Bearer', 'expires_in' => 36000], \JSON_THROW_ON_ERROR));
            }

            return \array_shift($this->payPalResponses);
        });
    }

    #[After]
    protected function restorePayPalApi(): void
    {
        (new \ReflectionProperty(TestClient::class, 'handler'))->setValue($this->payPalApi, $this->originalPayPalHandler);
        $this->payPalApi->resetRequests();
    }

    /**
     * @param array<mixed> ...$responses
     */
    private function queuePayPalResponses(array ...$responses): void
    {
        foreach ($responses as $response) {
            $this->payPalResponses[] = new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param array<mixed> $response
     */
    private function queuePayPalError(int $status, array $response): void
    {
        $this->payPalResponses[] = new Response($status, [], \json_encode($response, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    private function sentPayPalRequests(): array
    {
        $requests = \array_map(
            static fn (TestRequestContext $context) => $context->getRequest()->getMethod() . ' ' . $context->getRequest()->getUri()->getPath(),
            $this->payPalApi->getAll(),
        );

        return \array_values(\array_filter($requests, static fn (string $request) => $request !== 'POST /v1/oauth2/token'));
    }

    /**
     * @return array<mixed>
     */
    private function sentPayPalRequestBody(string $method, string $path): array
    {
        return $this->sentPayPalRequest($method, $path)->getRequestBody() ?? [];
    }

    private function sentPayPalRequestHeader(string $method, string $path, string $header): string
    {
        return $this->sentPayPalRequest($method, $path)->getRequest()->getHeaderLine($header);
    }

    private function sentPayPalRequest(string $method, string $path): TestRequestContext
    {
        $context = $this->payPalApi->getLastWhere(
            static fn (TestRequestContext $context) => $context->getRequest()->getMethod() === $method && $context->getRequest()->getUri()->getPath() === $path,
        );
        static::assertNotNull($context, \sprintf('No request "%s %s" was sent to PayPal', $method, $path));

        return $context;
    }
}
