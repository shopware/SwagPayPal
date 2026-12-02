<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Setting\Service;

use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Context\ApiContext;
use Shopware\PayPalSDK\Context\AuthorizationCodeOAuthContext;
use Shopware\PayPalSDK\Context\CredentialsOAuthContext;
use Shopware\PayPalSDK\Contract\Gateway\TokenGatewayInterface;
use Shopware\PayPalSDK\Gateway\CustomerGateway;
use Shopware\PayPalSDK\Struct\V1\MerchantIntegrations\Credentials;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\RestApi\PartnerAttributionId;
use Swag\PayPal\RestApi\PartnerId;
use Symfony\Component\HttpFoundation\Response;

#[Package('checkout')]
class ApiCredentialService
{
    /**
     * @internal
     */
    public function __construct(
        private readonly TokenGatewayInterface $tokenGateway,
        private readonly CustomerGateway $customerGateway,
    ) {
    }

    /**
     * @throws PayPalApiException
     */
    public function testApiCredentials(string $clientId, string $clientSecret, bool $sandboxActive, ?string $merchantPayerId): bool
    {
        $context = (new ApiContext(
            new CredentialsOAuthContext($clientId, $clientSecret),
            $sandboxActive,
        ))->withPartnerAttributionId(PartnerAttributionId::PAYPAL_PPCP);

        try {
            $this->tokenGateway->getToken($context);
        } catch (PayPalApiException $e) {
            if ($e->getStatusCode() === Response::HTTP_UNAUTHORIZED) {
                throw $this->withIssue($e, PayPalApiException::ERROR_CODE_INVALID_CREDENTIALS);
            }

            throw $e;
        }

        if (!$merchantPayerId) {
            return true;
        }

        try {
            // the token is cached, so only the merchant ID is checked here
            $this->customerGateway->getMerchantIntegrations($sandboxActive ? PartnerId::SANDBOX : PartnerId::LIVE, $merchantPayerId, $context);
        } catch (PayPalApiException $e) {
            // PayPal answers an unknown or foreign merchant ID with cryptic messages like "Account type is null"
            if ($e->getStatusCode() < Response::HTTP_INTERNAL_SERVER_ERROR && $e->getStatusCode() !== Response::HTTP_TOO_MANY_REQUESTS) {
                throw $this->withIssue($e, PayPalApiException::ERROR_CODE_INVALID_MERCHANT_ID);
            }

            throw $e;
        }

        return true;
    }

    public function getApiCredentials(string $authCode, string $sharedId, string $nonce, bool $sandboxActive): Credentials
    {
        $context = (new ApiContext(
            new AuthorizationCodeOAuthContext($authCode, $sharedId, $nonce),
            $sandboxActive,
        ))->withPartnerAttributionId(PartnerAttributionId::PAYPAL_PPCP);

        return $this->customerGateway->getCredentials($sandboxActive ? PartnerId::SANDBOX : PartnerId::LIVE, $context);
    }

    private function withIssue(PayPalApiException $e, string $issue): PayPalApiException
    {
        $message = $e->getParameter('message');

        return new PayPalApiException(
            $e->getName(),
            \is_string($message) ? $message : $e->getMessage(),
            $e->getStatusCode(),
            $issue,
            null,
            $e,
        );
    }
}
