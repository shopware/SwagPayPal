<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Setting\Service;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\Setting\Service\ApiCredentialService;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\CreateTokenResponseFixture;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ApiCredentialService::class)]
class ApiCredentialServiceTest extends TestCase
{
    private const ERROR_MESSAGE = 'generalClientExceptionMessage';

    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = new TestClient();
    }

    public function testValidApiCredentials(): void
    {
        $this->client->addResponse(self::createJsonResponse(200, CreateTokenResponseFixture::get()));

        $apiCredentialsValid = $this->createApiCredentialService()->testApiCredentials('clientId', 'clientSecret', true, null);

        static::assertTrue($apiCredentialsValid);
        static::assertSame(
            'Basic ' . \base64_encode('clientId:clientSecret'),
            $this->client->getLast()?->getRequest()->getHeaderLine('Authorization'),
        );
    }

    public function testApiCredentialsThrowsException(): void
    {
        $this->client->addResponse(self::createJsonResponse(400, ['name' => 'TEST', 'message' => self::ERROR_MESSAGE]));

        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . self::ERROR_MESSAGE, '/') . '\z/');
        $this->createApiCredentialService()->testApiCredentials('clientId', 'invalidSecret', false, null);
    }

    public function testApiCredentialsThrowsInvalidApiCredentialsException(): void
    {
        $this->client->addResponse(self::createJsonResponse(401, ['error' => 'TEST', 'error_description' => self::ERROR_MESSAGE]));

        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . self::ERROR_MESSAGE, '/') . '\z/');
        $this->createApiCredentialService()->testApiCredentials('invalidId', 'clientSecret', false, null);
    }

    public function testGetApiCredentials(): void
    {
        $this->client->addResponse(self::createJsonResponse(200, CreateTokenResponseFixture::get()));
        $this->client->addResponse(self::createJsonResponse(200, ['client_id' => 'clientId', 'client_secret' => 'clientSecret']));

        $credentials = $this->createApiCredentialService()->getApiCredentials('authCode', 'sharedId', 'nonce', true);

        static::assertSame('clientId', $credentials->getClientId());
        static::assertSame('clientSecret', $credentials->getClientSecret());
    }

    private function createApiCredentialService(): ApiCredentialService
    {
        $gateways = new TestGateways($this->client, new RequestService());

        return new ApiCredentialService(
            $gateways->tokenGateway(),
            $gateways->customerGateway(),
        );
    }

    /**
     * @param array<mixed> $body
     */
    private static function createJsonResponse(int $status, array $body): Response
    {
        return new Response($status, [], \json_encode($body, \JSON_THROW_ON_ERROR));
    }
}
