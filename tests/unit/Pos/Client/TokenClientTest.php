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
use Swag\PayPal\Pos\Api\Authentication\OAuthCredentials;
use Swag\PayPal\Pos\Api\Exception\PosTokenException;
use Swag\PayPal\Pos\Client\TokenClient;
use Swag\PayPal\Pos\Setting\Exception\PosInvalidApiCredentialsException;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\Pos\Client\_fixtures\TokenClientStub;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TokenClient::class)]
class TokenClientTest extends TestCase
{
    /**
     * @var list<RequestInterface>
     */
    private array $requests = [];

    public function testGetTokenSendsJwtBearerGrantAndReturnsResponse(): void
    {
        $client = $this->createClient(new Response(200, [], '{"access_token":"token","expires_in":7200}'));

        static::assertSame(['access_token' => 'token', 'expires_in' => 7200], $client->getToken($this->createCredentials()));

        static::assertCount(1, $this->requests);
        $request = $this->requests[0];
        static::assertSame('POST', $request->getMethod());
        \parse_str((string) $request->getBody(), $form);
        static::assertSame([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'client_id' => SwagPayPal::POS_PARTNER_CLIENT_ID,
            'assertion' => 'api-key',
        ], $form);
    }

    public function testEmptyResponseMeansInvalidCredentials(): void
    {
        $client = $this->createClient(new Response(200, [], 'null'));

        $this->expectException(PosInvalidApiCredentialsException::class);
        $client->getToken($this->createCredentials());
    }

    public function testErrorResponseBecomesTokenException(): void
    {
        $body = ['error' => 'invalid_grant', 'error_description' => 'The assertion is invalid'];
        $client = $this->createClient(new Response(400, [], \json_encode($body, \JSON_THROW_ON_ERROR)));

        try {
            $client->getToken($this->createCredentials());
            static::fail('Expected a PosTokenException');
        } catch (PosTokenException $exception) {
            static::assertSame(400, $exception->getStatusCode());
            static::assertSame('invalid_grant', $exception->getTokenError()->getError());
            static::assertSame('The assertion is invalid', $exception->getTokenError()->getErrorDescription());
            static::assertSame('SWAG_PAYPAL__POS_TOKEN_EXCEPTION_invalid_grant', $exception->getErrorCode());
        }
    }

    private function createCredentials(): OAuthCredentials
    {
        $credentials = new OAuthCredentials();
        $credentials->setApiKey('api-key');

        return $credentials;
    }

    private function createClient(Response $response): TokenClientStub
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));

        return new TokenClientStub(new Client(['handler' => $stack]));
    }
}
