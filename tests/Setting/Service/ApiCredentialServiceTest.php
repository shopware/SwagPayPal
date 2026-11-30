<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Setting\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Contract\Gateway\TokenGatewayInterface;
use Shopware\PayPalSDK\Gateway\CustomerGateway;
use Shopware\PayPalSDK\Struct\V1\MerchantIntegrations;
use Shopware\PayPalSDK\Struct\V1\Token;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\Setting\Service\ApiCredentialService;
use Swag\PayPal\Test\Helper\ConstantsForTesting;
use Swag\PayPal\Test\Mock\PayPalSDK\GatewayTestBehaviour;
use Swag\PayPal\Test\Mock\PayPalSDK\MockRequestHandler;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class ApiCredentialServiceTest extends TestCase
{
    use GatewayTestBehaviour;

    public function testValidApiCredentials(): void
    {
        $apiService = $this->createApiCredentialService();
        $clientId = ConstantsForTesting::VALID_CLIENT_ID;
        $clientSecret = ConstantsForTesting::VALID_CLIENT_SECRET;
        $sandboxActive = true;

        $apiCredentialsValid = $apiService->testApiCredentials($clientId, $clientSecret, $sandboxActive, null);

        static::assertTrue($apiCredentialsValid);
    }

    public function testApiCredentialsThrowsException(): void
    {
        $apiService = $this->createApiCredentialService();
        $clientId = ConstantsForTesting::VALID_CLIENT_ID;
        $clientSecret = ConstantsForTesting::INVALID_CLIENT_SECRET;
        $sandboxActive = false;

        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: ' . MockRequestHandler::GENERAL_CLIENT_EXCEPTION_MESSAGE, '/') . '\z/');
        $apiService->testApiCredentials($clientId, $clientSecret, $sandboxActive, null);
    }

    public function testApiCredentialsThrowsInvalidApiCredentialsException(): void
    {
        $apiService = $this->createApiCredentialService();
        $clientId = ConstantsForTesting::INVALID_CLIENT_ID;
        $clientSecret = ConstantsForTesting::VALID_CLIENT_SECRET;
        $sandboxActive = false;

        $this->expectException(PayPalApiException::class);
        $this->expectExceptionMessageMatches('/\A' . \preg_quote('The error "TEST" occurred with the following message: generalClientExceptionMessage', '/') . '\z/');
        $apiService->testApiCredentials($clientId, $clientSecret, $sandboxActive, null);
    }

    public function testValidApiCredentialsWithMerchantPayerId(): void
    {
        $tokenGateway = $this->createMock(TokenGatewayInterface::class);
        $tokenGateway->expects($this->once())->method('getToken')->willReturn(new Token());
        $customerGateway = $this->createMock(CustomerGateway::class);
        $customerGateway->expects($this->once())->method('getMerchantIntegrations')->willReturn(new MerchantIntegrations());

        $valid = (new ApiCredentialService($tokenGateway, $customerGateway))
            ->testApiCredentials(ConstantsForTesting::VALID_CLIENT_ID, ConstantsForTesting::VALID_CLIENT_SECRET, true, 'merchantPayerId');

        static::assertTrue($valid);
    }

    public function testUnauthorizedApiCredentialsAreReportedAsInvalidCredentials(): void
    {
        $previous = new PayPalApiException('invalid_client', 'Client Authentication failed', Response::HTTP_UNAUTHORIZED);
        $tokenGateway = $this->createMock(TokenGatewayInterface::class);
        $tokenGateway->method('getToken')->willThrowException($previous);
        $customerGateway = $this->createMock(CustomerGateway::class);
        $customerGateway->expects($this->never())->method('getMerchantIntegrations');

        try {
            (new ApiCredentialService($tokenGateway, $customerGateway))
                ->testApiCredentials(ConstantsForTesting::VALID_CLIENT_ID, ConstantsForTesting::INVALID_CLIENT_SECRET, false, 'merchantPayerId');
            static::fail('Expected a ' . PayPalApiException::class);
        } catch (PayPalApiException $e) {
            static::assertSame('SWAG_PAYPAL__API_INVALID_CREDENTIALS', $e->getErrorCode());
            static::assertSame(Response::HTTP_UNAUTHORIZED, $e->getStatusCode());
            static::assertSame('Client Authentication failed', $e->getParameter('message'));
            static::assertSame($previous, $e->getPrevious());
        }
    }

    public function testOtherTokenErrorsAreNotChanged(): void
    {
        $previous = new PayPalApiException('INTERNAL_SERVER_ERROR', 'PayPal is unavailable', Response::HTTP_SERVICE_UNAVAILABLE);
        $tokenGateway = $this->createMock(TokenGatewayInterface::class);
        $tokenGateway->method('getToken')->willThrowException($previous);

        $this->expectExceptionObject($previous);
        (new ApiCredentialService($tokenGateway, $this->createMock(CustomerGateway::class)))
            ->testApiCredentials(ConstantsForTesting::VALID_CLIENT_ID, ConstantsForTesting::VALID_CLIENT_SECRET, false, null);
    }

    #[DataProvider('merchantIntegrationsClientErrorProvider')]
    public function testRejectedMerchantPayerIdIsReportedAsInvalidMerchantId(int $statusCode): void
    {
        $previous = new PayPalApiException('INVALID_REQUEST', 'Account type is null', $statusCode);
        $tokenGateway = $this->createMock(TokenGatewayInterface::class);
        $tokenGateway->method('getToken')->willReturn(new Token());
        $customerGateway = $this->createMock(CustomerGateway::class);
        $customerGateway->method('getMerchantIntegrations')->willThrowException($previous);

        try {
            (new ApiCredentialService($tokenGateway, $customerGateway))
                ->testApiCredentials(ConstantsForTesting::VALID_CLIENT_ID, ConstantsForTesting::VALID_CLIENT_SECRET, false, 'wrongMerchantPayerId');
            static::fail('Expected a ' . PayPalApiException::class);
        } catch (PayPalApiException $e) {
            static::assertSame('SWAG_PAYPAL__API_INVALID_MERCHANT_ID', $e->getErrorCode());
            static::assertSame($statusCode, $e->getStatusCode());
            static::assertSame('Account type is null', $e->getParameter('message'));
            static::assertSame($previous, $e->getPrevious());
        }
    }

    public static function merchantIntegrationsClientErrorProvider(): \Generator
    {
        yield 'bad request' => [Response::HTTP_BAD_REQUEST];
        yield 'unauthorized' => [Response::HTTP_UNAUTHORIZED];
        yield 'forbidden' => [Response::HTTP_FORBIDDEN];
        yield 'not found' => [Response::HTTP_NOT_FOUND];
    }

    #[DataProvider('merchantIntegrationsTemporaryErrorProvider')]
    public function testTemporaryMerchantIntegrationsErrorsAreNotChanged(int $statusCode): void
    {
        $previous = new PayPalApiException('SERVICE_UNAVAILABLE', 'PayPal is unavailable', $statusCode);
        $tokenGateway = $this->createMock(TokenGatewayInterface::class);
        $tokenGateway->method('getToken')->willReturn(new Token());
        $customerGateway = $this->createMock(CustomerGateway::class);
        $customerGateway->method('getMerchantIntegrations')->willThrowException($previous);

        $this->expectExceptionObject($previous);
        (new ApiCredentialService($tokenGateway, $customerGateway))
            ->testApiCredentials(ConstantsForTesting::VALID_CLIENT_ID, ConstantsForTesting::VALID_CLIENT_SECRET, false, 'merchantPayerId');
    }

    public static function merchantIntegrationsTemporaryErrorProvider(): \Generator
    {
        yield 'too many requests' => [Response::HTTP_TOO_MANY_REQUESTS];
        yield 'internal server error' => [Response::HTTP_INTERNAL_SERVER_ERROR];
        yield 'service unavailable' => [Response::HTTP_SERVICE_UNAVAILABLE];
    }

    public function testGetApiCredentials(): void
    {
        $credentials = $this->createApiCredentialService()->getApiCredentials('authCode', 'sharedId', 'nonce', true);

        static::assertSame(ConstantsForTesting::VALID_CLIENT_ID, $credentials->getClientId());
        static::assertSame(ConstantsForTesting::VALID_CLIENT_SECRET, $credentials->getClientSecret());
    }

    private function createApiCredentialService(): ApiCredentialService
    {
        return new ApiCredentialService(
            self::tokenGateway(),
            self::customerGateway(),
        );
    }
}
