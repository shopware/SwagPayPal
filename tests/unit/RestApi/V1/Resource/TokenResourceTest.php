<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\V1\Resource;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\PayPalSDK\Test\Gateway\TestGateways;
use Shopware\PayPalSDK\Test\Request\TestClient;
use Swag\PayPal\RestApi\Context\VaultClaimOAuthContext;
use Swag\PayPal\RestApi\RequestService;
use Swag\PayPal\RestApi\V1\Resource\TokenResource;
use Swag\PayPal\Test\Unit\_fixtures\RestApi\V1\CreateTokenResponseFixture;
use Swag\PayPal\Test\Unit\Mock\RestApi\ApiContextFactoryMock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TokenResource::class)]
class TokenResourceTest extends TestCase
{
    private TestClient $client;

    public function testGetTokenReturnsATokenWhichExpiresInTheFuture(): void
    {
        $token = $this->getTokenResource(CreateTokenResponseFixture::get())->getToken('salesChannelId');

        $dateNow = new \DateTime('now');

        static::assertSame(CreateTokenResponseFixture::ACCESS_TOKEN, $token->getAccessToken());
        static::assertSame(CreateTokenResponseFixture::TOKEN_TYPE, $token->getTokenType());
        static::assertTrue($dateNow < $token->getExpireDateTime());
    }

    public function testGetVaultClientTokenRequestsAClientTokenWithTheVaultClaim(): void
    {
        $token = $this->getTokenResource(CreateTokenResponseFixture::get())->getVaultClientToken(Generator::generateSalesChannelContext(), 'vault-id');

        static::assertSame(CreateTokenResponseFixture::ACCESS_TOKEN, $token->getAccessToken());

        $oauthContext = $this->client->getLast()?->getContext()->getOAuthContext();
        static::assertInstanceOf(VaultClaimOAuthContext::class, $oauthContext);
        static::assertSame('client_token', $oauthContext->getBody()['response_type']);
        static::assertSame('vault_id:vault-id', $oauthContext->getBody()['claims[]']);
    }

    /**
     * @param array<mixed> $response
     */
    private function getTokenResource(array $response): TokenResource
    {
        $this->client = new TestClient([new Response(200, [], \json_encode($response, \JSON_THROW_ON_ERROR))]);
        $gateways = new TestGateways($this->client, new RequestService());

        return new TokenResource($gateways->tokenGateway(), new ApiContextFactoryMock());
    }
}
