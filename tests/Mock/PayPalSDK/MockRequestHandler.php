<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Mock\PayPalSDK;

use GuzzleHttp\Psr7\Response;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Context\CredentialsOAuthContext;
use Shopware\PayPalSDK\Gateway\CustomerGateway;
use Shopware\PayPalSDK\Gateway\OrderGateway;
use Shopware\PayPalSDK\Gateway\PaymentGateway;
use Shopware\PayPalSDK\Gateway\PaymentV1Gateway;
use Shopware\PayPalSDK\Gateway\TokenGateway;
use Shopware\PayPalSDK\Gateway\WebhookGateway;
use Shopware\PayPalSDK\Struct\V1\Webhook;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Shopware\PayPalSDK\Test\Request\TestRequestContext;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\CaptureAuthorizationResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\CreateTokenResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetDispute;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetDisputesList;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetPaymentAuthorizeResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetPaymentCapturedOrderResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetPaymentOrderResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetPaymentSaleResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetPaymentSaleWithRefundResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetResourceAuthorizeResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetResourceMerchantIntegrations;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetResourceOrderResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V1\GetResourceSaleResponseFixture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\AuthorizeOrderAuthorization;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CaptureAuthorization;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CaptureOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\CreateOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetAuthorization;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetCapturedOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetRefund;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\GetRefundedOrderCapture;
use Swag\PayPal\Test\Mock\PayPal\Client\_fixtures\V2\RefundCapture;
use Swag\PayPal\Test\Unit\_fixtures\ConstantsForTesting;
use Swag\PayPal\Test\Unit\RestApi\V1\Resource\PaymentResourceTest;
use Swag\PayPal\Test\Unit\RestApi\V1\Resource\WebhookResourceTest;
use Symfony\Component\HttpFoundation\Response as SymResponse;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;

/**
 * @internal
 */
#[Package('checkout')]
class MockRequestHandler
{
    public const GENERAL_CLIENT_EXCEPTION_MESSAGE = 'generalClientExceptionMessage';

    public const GET_WEBHOOK_URL = 'testWebhookUrl';
    public const TEST_WEBHOOK_ID = 'testWebhookId';

    public static function createClient(): TestClient
    {
        return new TestClient(handler: (new self())->handle(...));
    }

    public static function createGateways(?TestClient $client = null): TestGateways
    {
        return new TestGateways($client ?? self::createClient(), new RequestService());
    }

    public function handle(TestRequestContext $context): Response
    {
        $request = $context->getRequest();
        $uri = $request->getUri()->getPath();

        return match (\mb_strtolower($request->getMethod())) {
            'get' => match (true) {
                \str_starts_with($uri, '/v1') => $this->handleApiV1GetRequests($uri),
                \str_starts_with($uri, '/v2') => $this->handleApiV2GetRequests($uri),
                default => throw new \RuntimeException('No fixture defined for GET ' . $uri),
            },
            'post' => match (true) {
                \str_starts_with($uri, '/v1') => $this->handleApiV1PostRequests($uri, $context),
                \str_starts_with($uri, '/v2') => $this->handleApiV2PostRequests($uri, $context),
                default => throw new \RuntimeException('No fixture defined for POST ' . $uri),
            },
            'patch' => $this->handlePatchRequests($uri),
            'delete' => $this->handleDeleteRequests($uri),
            default => throw new MethodNotAllowedException(['get', 'post', 'patch', 'delete']),
        };
    }

    private function handleApiV1GetRequests(string $resourceUri): Response
    {
        if (\mb_strpos($resourceUri, WebhookGateway::GATEWAY_URL) !== false) {
            if (\mb_strpos($resourceUri, WebhookResourceTest::THROW_EXCEPTION_WITH_RESPONSE) !== false) {
                return $this->createClientExceptionWithResponse();
            }

            if (\mb_strpos($resourceUri, WebhookResourceTest::THROW_EXCEPTION_INVALID_ID) !== false) {
                return $this->createClientExceptionWithInvalidId();
            }

            return $this->createResponse(SymResponse::HTTP_OK, ['url' => self::GET_WEBHOOK_URL]);
        }

        if (\mb_strpos($resourceUri, PaymentV1Gateway::GATEWAY_URL . '/payment') !== false) {
            if (\mb_strpos($resourceUri, PaymentResourceTest::ORDER_PAYMENT_ID) !== false) {
                return $this->createResponse(SymResponse::HTTP_OK, GetPaymentOrderResponseFixture::get());
            }

            if (\mb_strpos($resourceUri, PaymentResourceTest::CAPTURED_ORDER_PAYMENT_ID) !== false) {
                return $this->createResponse(SymResponse::HTTP_OK, GetPaymentCapturedOrderResponseFixture::get());
            }

            if (\mb_strpos($resourceUri, PaymentResourceTest::AUTHORIZE_PAYMENT_ID) !== false) {
                return $this->createResponse(SymResponse::HTTP_OK, GetPaymentAuthorizeResponseFixture::get());
            }

            if (\mb_strpos($resourceUri, PaymentResourceTest::SALE_WITH_REFUND_PAYMENT_ID) !== false) {
                return $this->createResponse(SymResponse::HTTP_OK, GetPaymentSaleWithRefundResponseFixture::get());
            }

            return $this->createResponse(SymResponse::HTTP_OK, GetPaymentSaleResponseFixture::get());
        }

        if (\mb_strpos($resourceUri, PaymentV1Gateway::GATEWAY_URL . '/authorization') !== false) {
            return $this->createResponse(SymResponse::HTTP_OK, GetResourceAuthorizeResponseFixture::get());
        }

        if (\mb_strpos($resourceUri, PaymentV1Gateway::GATEWAY_URL . '/capture') !== false) {
            return $this->createResponse(SymResponse::HTTP_OK, CaptureAuthorizationResponseFixture::get());
        }

        if (\mb_strpos($resourceUri, PaymentV1Gateway::GATEWAY_URL . '/orders') !== false) {
            return $this->createResponse(SymResponse::HTTP_OK, GetResourceOrderResponseFixture::get());
        }

        if (\mb_strpos($resourceUri, PaymentV1Gateway::GATEWAY_URL . '/sale') !== false) {
            return $this->createResponse(SymResponse::HTTP_OK, GetResourceSaleResponseFixture::get());
        }

        if (\mb_strpos($resourceUri, 'customer/partners/') !== false) {
            if (\mb_strpos($resourceUri, '/merchant-integrations/credentials')) {
                return $this->createResponse(SymResponse::HTTP_OK, [
                    'client_id' => ConstantsForTesting::VALID_CLIENT_ID,
                    'client_secret' => ConstantsForTesting::VALID_CLIENT_SECRET,
                ]);
            }

            return $this->createResponse(SymResponse::HTTP_OK, GetResourceMerchantIntegrations::get());
        }

        if (\mb_strpos($resourceUri, CustomerGateway::GATEWAY_URL . '/disputes') !== false) {
            if (\mb_strpos($resourceUri, '/PP-') !== false) {
                return $this->createResponse(SymResponse::HTTP_OK, GetDispute::get());
            }

            return $this->createResponse(SymResponse::HTTP_OK, GetDisputesList::get());
        }

        throw new \RuntimeException('No fixture defined for GET ' . $resourceUri);
    }

    private function handleApiV2GetRequests(string $resourceUri): Response
    {
        if (\mb_strpos($resourceUri, OrderGateway::GATEWAY_URL) !== false) {
            if (\mb_substr($resourceUri, -17) === GetCapturedOrderCapture::ID) {
                return $this->createResponse(SymResponse::HTTP_OK, GetCapturedOrderCapture::get());
            }

            if (\mb_substr($resourceUri, -17) === GetRefundedOrderCapture::ID) {
                return $this->createResponse(SymResponse::HTTP_OK, GetRefundedOrderCapture::get());
            }

            if (\mb_substr($resourceUri, -17) === GetOrderCapture::ID) {
                return $this->createResponse(SymResponse::HTTP_OK, GetOrderCapture::get());
            }
        }

        if (\mb_strpos($resourceUri, PaymentGateway::GATEWAY_URL . '/captures') !== false) {
            return $this->createResponse(SymResponse::HTTP_OK, GetCapture::get());
        }

        if (\mb_strpos($resourceUri, PaymentGateway::GATEWAY_URL . '/refunds') !== false) {
            return $this->createResponse(SymResponse::HTTP_OK, GetRefund::get());
        }

        if (\mb_strpos($resourceUri, PaymentGateway::GATEWAY_URL . '/authorizations') !== false) {
            return $this->createResponse(SymResponse::HTTP_OK, GetAuthorization::get());
        }

        throw new \RuntimeException('No fixture defined for GET ' . $resourceUri);
    }

    private function handleApiV1PostRequests(string $resourceUri, TestRequestContext $context): Response
    {
        if (\str_contains($resourceUri, TokenGateway::GATEWAY_URL)) {
            $authHeader = $context->getContext()->getOAuthContext()->getHeaders()['Authorization'] ?? '';
            $validClientIdInvalidSecret = $this->getAuthenticationHeader(ConstantsForTesting::VALID_CLIENT_ID, ConstantsForTesting::INVALID_CLIENT_SECRET);
            $invalidClientIdInvalidSecret = $this->getAuthenticationHeader(ConstantsForTesting::INVALID_CLIENT_ID, ConstantsForTesting::INVALID_CLIENT_SECRET);
            $invalidClientIdValidSecret = $this->getAuthenticationHeader(ConstantsForTesting::INVALID_CLIENT_ID, ConstantsForTesting::VALID_CLIENT_SECRET);

            if ($authHeader === $validClientIdInvalidSecret || $authHeader === $invalidClientIdInvalidSecret) {
                return $this->createClientExceptionWithResponse();
            }

            if ($authHeader === $invalidClientIdValidSecret) {
                return $this->createOAuthException(SymResponse::HTTP_UNAUTHORIZED);
            }

            return $this->createResponse(SymResponse::HTTP_OK, CreateTokenResponseFixture::get());
        }

        if (\mb_strpos($resourceUri, WebhookGateway::GATEWAY_URL) !== false) {
            $data = $context->getRequestBody();

            if ($data === null) {
                throw new \RuntimeException('Create webhook request needs valid Webhook struct');
            }

            $data = (new Webhook())->assign($data);

            if ($data->isset('url')) {
                if (\mb_strpos($data->getUrl(), WebhookResourceTest::TEST_URL) !== false) {
                    return $this->createClientExceptionWithResponse();
                }

                if (\mb_strpos($data->getUrl(), WebhookResourceTest::TEST_URL_ALREADY_EXISTS) !== false) {
                    return $this->createClientExceptionWebhookAlreadyExists();
                }

                if (\mb_strpos($data->getUrl(), WebhookResourceTest::TEST_URL_INVALID) !== false) {
                    return $this->createClientExceptionWebhookIsInvalid();
                }
            }

            return $this->createResponse(SymResponse::HTTP_OK, ['id' => self::TEST_WEBHOOK_ID]);
        }

        throw new \RuntimeException('No fixture defined for POST ' . $resourceUri);
    }

    private function handleApiV2PostRequests(string $resourceUri, TestRequestContext $context): Response
    {
        if (\mb_strpos($resourceUri, OrderGateway::GATEWAY_URL) !== false) {
            if (\mb_substr($resourceUri, -8) === '/capture') {
                return $this->createResponse(SymResponse::HTTP_OK, CaptureOrderCapture::get());
            }

            if (\mb_substr($resourceUri, -10) === '/authorize') {
                return $this->createResponse(SymResponse::HTTP_OK, AuthorizeOrderAuthorization::get());
            }

            if ($context->getRequestBody()) {
                return $this->createResponse(SymResponse::HTTP_OK, CreateOrderCapture::get());
            }
        }

        if (\mb_strpos($resourceUri, PaymentGateway::GATEWAY_URL . '/captures') !== false) {
            return $this->createResponse(SymResponse::HTTP_OK, RefundCapture::get());
        }

        if (\mb_strpos($resourceUri, PaymentGateway::GATEWAY_URL . '/authorizations') !== false) {
            if (\mb_substr($resourceUri, -5) === '/void') {
                return $this->createResponse(SymResponse::HTTP_OK, []);
            }

            if (\mb_substr($resourceUri, -8) === '/capture') {
                return $this->createResponse(SymResponse::HTTP_OK, CaptureAuthorization::get());
            }
        }

        throw new \RuntimeException('No fixture defined for POST ' . $resourceUri);
    }

    private function handlePatchRequests(string $resourceUri): Response
    {
        if (\mb_strpos($resourceUri, WebhookResourceTest::THROW_EXCEPTION_INVALID_ID) !== false) {
            return $this->createClientExceptionWithInvalidId();
        }

        if (\mb_strpos($resourceUri, WebhookResourceTest::THROW_EXCEPTION_INVALID_URL) !== false) {
            return $this->createClientExceptionWebhookIsInvalid();
        }

        if (\mb_strpos($resourceUri, self::TEST_WEBHOOK_ID) !== false) {
            return $this->createClientExceptionWithResponse();
        }

        return $this->createResponse(SymResponse::HTTP_OK, []);
    }

    private function handleDeleteRequests(string $resourceUri): Response
    {
        if (\mb_strpos($resourceUri, WebhookResourceTest::THROW_EXCEPTION_INVALID_ID) !== false) {
            return $this->createClientExceptionWithInvalidId();
        }

        return $this->createResponse(SymResponse::HTTP_NO_CONTENT, null);
    }

    private function getAuthenticationHeader(string $restId, string $restSecret): string
    {
        $context = new CredentialsOAuthContext($restId, $restSecret);

        return (string) $context->getHeaders()['Authorization'];
    }

    private function createOAuthException(int $errorCode = SymResponse::HTTP_UNAUTHORIZED): Response
    {
        return $this->createResponse($errorCode, [
            'error' => 'TEST',
            'error_description' => self::GENERAL_CLIENT_EXCEPTION_MESSAGE,
        ]);
    }

    private function createClientExceptionWithResponse(int $errorCode = SymResponse::HTTP_BAD_REQUEST): Response
    {
        return $this->createResponse($errorCode, [
            'name' => 'TEST',
            'message' => self::GENERAL_CLIENT_EXCEPTION_MESSAGE,
        ]);
    }

    private function createClientExceptionWithInvalidId(): Response
    {
        return $this->createResponse(SymResponse::HTTP_BAD_REQUEST, [
            'name' => 'INVALID_RESOURCE_ID',
            'message' => self::GENERAL_CLIENT_EXCEPTION_MESSAGE,
        ]);
    }

    private function createClientExceptionWebhookAlreadyExists(): Response
    {
        return $this->createResponse(SymResponse::HTTP_BAD_REQUEST, [
            'name' => 'WEBHOOK_URL_ALREADY_EXISTS',
            'message' => self::GENERAL_CLIENT_EXCEPTION_MESSAGE,
        ]);
    }

    private function createClientExceptionWebhookIsInvalid(): Response
    {
        return $this->createResponse(SymResponse::HTTP_BAD_REQUEST, [
            'name' => 'VALIDATION_ERROR',
            'message' => self::GENERAL_CLIENT_EXCEPTION_MESSAGE,
        ]);
    }

    private function createResponse(int $statusCode, array|\JsonSerializable|null $body): Response
    {
        if ($body !== null) {
            $body = \json_encode($body, \JSON_THROW_ON_ERROR);
        }

        return new Response($statusCode, [], $body);
    }
}
