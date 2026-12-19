<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\AgenticCommerce\Routing;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportDefinition;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\JWT\JWTDecoder;
use Shopware\Core\Framework\JWT\Struct\JWKCollection;
use Shopware\Core\Framework\JWT\Struct\JWKStruct;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RouteScope;
use Shopware\Core\Framework\Routing\RouteScopeRegistry;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\PayPal\AgenticCommerce\Exception\AgentException;
use Swag\PayPal\AgenticCommerce\Routing\AgentRequestContextResolver;
use Swag\PayPal\AgenticCommerce\Routing\AgentRouteScope;
use Swag\PayPal\AgenticCommerce\Routing\AgentSource;
use Swag\PayPal\AgenticCommerce\Security\AbstractPayPalJwksProvider;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 *
 * @phpstan-import-type JSONWebKey from JWKStruct
 */
#[Package('checkout')]
#[CoversClass(AgentRequestContextResolver::class)]
class AgentRequestContextResolverTest extends TestCase
{
    private const JWT_PUBLIC = '-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAu1SU1LfVLPHCozMxH2Mo
4lgOEePzNm0tRgeLezV6ffAt0gunVTLw7onLRnrq0/IzW7yWR7QkrmBL7jTKEn5u
+qKhbwKfBstIs+bMY2Zkp18gnTxKLxoS2tFczGkPLPgizskuemMghRniWaoLcyeh
kd3qqGElvW/VDL5AaWTg0nLVkjRo9z+40RQzuVaE8AkAFmxZzow3x+VJYKdjykkJ
0iT9wCS0DRTXu269V264Vf/3jvredZiKRkgwlL9xNAwxXFg0x/XFw005UWVRIkdg
cKWTjpBP2dPwVZ4WWC+9aGVd+Gyn1o0CLelf4rEjGoXbAAEgAqeGUxrcIlbjXfbc
mwIDAQAB
-----END PUBLIC KEY-----';

    private const JWT_PRIVATE = '-----BEGIN PRIVATE KEY-----
MIIEvwIBADANBgkqhkiG9w0BAQEFAASCBKkwggSlAgEAAoIBAQC7VJTUt9Us8cKj
MzEfYyjiWA4R4/M2bS1GB4t7NXp98C3SC6dVMvDuictGeurT8jNbvJZHtCSuYEvu
NMoSfm76oqFvAp8Gy0iz5sxjZmSnXyCdPEovGhLa0VzMaQ8s+CLOyS56YyCFGeJZ
qgtzJ6GR3eqoYSW9b9UMvkBpZODSctWSNGj3P7jRFDO5VoTwCQAWbFnOjDfH5Ulg
p2PKSQnSJP3AJLQNFNe7br1XbrhV//eO+t51mIpGSDCUv3E0DDFcWDTH9cXDTTlR
ZVEiR2BwpZOOkE/Z0/BVnhZYL71oZV34bKfWjQIt6V/isSMahdsAASACp4ZTGtwi
VuNd9tybAgMBAAECggEBAKTmjaS6tkK8BlPXClTQ2vpz/N6uxDeS35mXpqasqskV
laAidgg/sWqpjXDbXr93otIMLlWsM+X0CqMDgSXKejLS2jx4GDjI1ZTXg++0AMJ8
sJ74pWzVDOfmCEQ/7wXs3+cbnXhKriO8Z036q92Qc1+N87SI38nkGa0ABH9CN83H
mQqt4fB7UdHzuIRe/me2PGhIq5ZBzj6h3BpoPGzEP+x3l9YmK8t/1cN0pqI+dQwY
dgfGjackLu/2qH80MCF7IyQaseZUOJyKrCLtSD/Iixv/hzDEUPfOCjFDgTpzf3cw
ta8+oE4wHCo1iI1/4TlPkwmXx4qSXtmw4aQPz7IDQvECgYEA8KNThCO2gsC2I9PQ
DM/8Cw0O983WCDY+oi+7JPiNAJwv5DYBqEZB1QYdj06YD16XlC/HAZMsMku1na2T
N0driwenQQWzoev3g2S7gRDoS/FCJSI3jJ+kjgtaA7Qmzlgk1TxODN+G1H91HW7t
0l7VnL27IWyYo2qRRK3jzxqUiPUCgYEAx0oQs2reBQGMVZnApD1jeq7n4MvNLcPv
t8b/eU9iUv6Y4Mj0Suo/AU8lYZXm8ubbqAlwz2VSVunD2tOplHyMUrtCtObAfVDU
AhCndKaA9gApgfb3xw1IKbuQ1u4IF1FJl3VtumfQn//LiH1B3rXhcdyo3/vIttEk
48RakUKClU8CgYEAzV7W3COOlDDcQd935DdtKBFRAPRPAlspQUnzMi5eSHMD/ISL
DY5IiQHbIH83D4bvXq0X7qQoSBSNP7Dvv3HYuqMhf0DaegrlBuJllFVVq9qPVRnK
xt1Il2HgxOBvbhOT+9in1BzA+YJ99UzC85O0Qz06A+CmtHEy4aZ2kj5hHjECgYEA
mNS4+A8Fkss8Js1RieK2LniBxMgmYml3pfVLKGnzmng7H2+cwPLhPIzIuwytXywh
2bzbsYEfYx3EoEVgMEpPhoarQnYPukrJO4gwE2o5Te6T5mJSZGlQJQj9q4ZB2Dfz
et6INsK0oG8XVGXSpQvQh3RUYekCZQkBBFcpqWpbIEsCgYAnM3DQf3FJoSnXaMhr
VBIovic5l0xFkEHskAjFTevO86Fsz1C2aSeRKSqGFoOQ0tmJzBEs1R6KqnHInicD
TQrKhArgLXX4v3CddjfTRJkFWDbE/CkvKZNOrcf1nhaGCPspRJj2KUkj1Fhl9Cnc
dn/RsYEONbwQSjIfMPkvxF+8HQ==
-----END PRIVATE KEY-----';

    private const JWT_KEY_ID = 'paypal-test-key';
    private const JWT_PUBLIC_N = 'u1SU1LfVLPHCozMxH2Mo4lgOEePzNm0tRgeLezV6ffAt0gunVTLw7onLRnrq0_IzW7yWR7QkrmBL7jTKEn5u-qKhbwKfBstIs-bMY2Zkp18gnTxKLxoS2tFczGkPLPgizskuemMghRniWaoLcyehkd3qqGElvW_VDL5AaWTg0nLVkjRo9z-40RQzuVaE8AkAFmxZzow3x-VJYKdjykkJ0iT9wCS0DRTXu269V264Vf_3jvredZiKRkgwlL9xNAwxXFg0x_XFw005UWVRIkdgcKWTjpBP2dPwVZ4WWC-9aGVd-Gyn1o0CLelf4rEjGoXbAAEgAqeGUxrcIlbjXfbcmw';
    private const JWT_PUBLIC_E = 'AQAB';
    private const OTHER_JWT_PUBLIC_N = 'vv7Pi1nWWrJj4n5-6gX9B7BQpctaPEg9VdVK1kzc9xBNwZobeWEgEmiUGtkrn8S5R6Q4NmB4hnb8F5jeCX5OkyA49mgzw4wNXUPGTGMY5Eoxt9zu1Heaivkljh4-wN6d01oIFkHT6E7VjEJOG2RA49t7fgQ1phJIUK39B0RAXIG2pYicbujeiiJ12iQipMjY_TVD0KZgUc2Vj2apk7Dv1YBqFG-HlSG5hWu880IzGQE9Pds5qekIawJJyed08otq29hDHlFd28B0fFhdzcu8cN83NxddXBlh77b8-a7gaWC5_Iw45THRpIsiG41uX0r0INEDcnR3qCUkz6m9LOVWkQ';

    public function testResolveWithContextIsSkipped(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            self::createEmptyProductExportRepository(),
            new JWTDecoder(),
            new RouteScopeRegistry([]),
            static::createStub(SalesChannelContextService::class),
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );

        $resolver->resolve($request);

        static::assertSame($context, $request->attributes->get(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT));
    }

    public function testResolveWithWrongScopeDoesNothing(): void
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['wrong-scope']);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $wrongScope = static::createStub(RouteScope::class);
        $wrongScope
            ->method('getId')
            ->willReturn('wrong-scope');

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            self::createEmptyProductExportRepository(),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope(), $wrongScope]),
            static::createStub(SalesChannelContextService::class),
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );

        $resolver->resolve($request);

        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT));
    }

    public function testResolveWithMissingAuthorizationHeader(): void
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            self::createEmptyProductExportRepository(),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            static::createStub(SalesChannelContextService::class),
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );

        $this->expectExceptionObject(AgentException::unauthorized('Missing Authorization header'));

        $resolver->resolve($request);
    }

    public function testResolveWithWrongPublicJWT(): void
    {
        $jwt = self::encodeJWT(
            ['PayPal:MERCHANT_ID'],
            new \DateTimeImmutable(),
            new \DateTimeImmutable('+1 hour'),
            ['cart', 'checkout'],
            'SALES_CHANNEL_ID'
        );

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $export = new ProductExportEntity();
        $export->setId(Uuid::randomHex());
        $export->setProductStreamId(Uuid::randomHex());
        $export->setStorefrontSalesChannelId(Uuid::randomHex());
        /** @var StaticEntityRepository<ProductExportCollection> $entityRepository */
        $entityRepository = new StaticEntityRepository([self::createSearchResult($export)], new ProductExportDefinition());

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            $entityRepository,
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            static::createStub(SalesChannelContextService::class),
            $this->createJwksProvider(self::createJwks('wrong-key')),
            $this->createCredentialsUtil(),
        );

        $this->expectExceptionObject(AgentException::unauthorized('Invalid JWT token'));

        $resolver->resolve($request);
    }

    public function testResolveRefreshesJwksWhenKidIsMissingFromCache(): void
    {
        $iat = new \DateTimeImmutable();
        $exp = new \DateTimeImmutable('+1 hour');

        $jwt = self::encodeJWT(['PayPal:MERCHANT_ID'], $iat, $exp, ['cart', 'checkout'], 'SALES_CHANNEL_ID');

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $export = new ProductExportEntity();
        $export->setId(Uuid::randomHex());
        $export->setProductStreamId(Uuid::randomHex());
        $export->setStorefrontSalesChannelId(Uuid::randomHex());
        /** @var StaticEntityRepository<ProductExportCollection> $entityRepository */
        $entityRepository = new StaticEntityRepository([self::createSearchResult($export)], new ProductExportDefinition());

        $salesChannelContext = Generator::generateSalesChannelContext();

        $salesChannelMock = $this->createMock(SalesChannelContextService::class);
        $salesChannelMock
            ->expects($this->once())
            ->method('get')
            ->willReturn($salesChannelContext);

        $jwksProvider = $this->createMock(AbstractPayPalJwksProvider::class);
        $jwksProvider
            ->expects($this->exactly(2))
            ->method('getJwks')
            ->willReturnCallback(static function (bool $refresh = false): JWKCollection {
                if (!$refresh) {
                    return self::createJwks('stale-key');
                }

                return self::createJwks();
            });

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            $entityRepository,
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            $salesChannelMock,
            $jwksProvider,
            $this->createCredentialsUtil(),
        );

        $resolver->resolve($request);

        static::assertSame($salesChannelContext, $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT));
    }

    /**
     * @param non-empty-string|null $keyId
     */
    #[DataProvider('nonRotationJwksFailureProvider')]
    public function testResolveDoesNotRefreshJwksWithoutKeyRotation(?string $keyId, JWKCollection $jwks): void
    {
        $salesChannelId = Uuid::randomHex();

        $jwt = self::encodeJWT(['PayPal:MERCHANT_ID'], new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'), ['cart', 'checkout'], $salesChannelId, $keyId);

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $jwksProvider = $this->createMock(AbstractPayPalJwksProvider::class);
        $jwksProvider
            ->expects($this->once())
            ->method('getJwks')
            ->with(false)
            ->willReturn($jwks);

        $resolver = new AgentRequestContextResolver(
            new DataValidator(Validation::createValidator()),
            $this->createProductExportRepository(self::createProductExport($salesChannelId)),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            static::createStub(SalesChannelContextService::class),
            $jwksProvider,
            $this->createCredentialsUtil(),
        );

        $this->expectExceptionObject(AgentException::unauthorized('Invalid JWT token'));

        $resolver->resolve($request);
    }

    public static function nonRotationJwksFailureProvider(): \Generator
    {
        yield 'signature mismatch' => [self::JWT_KEY_ID, self::createJwks(publicN: self::OTHER_JWT_PUBLIC_N)];
        yield 'missing key ID' => [null, self::createJwks()];
    }

    public function testResolveWithUnknownSalesChannelDoesNotFetchJwks(): void
    {
        $jwt = self::encodeJWT(['PayPal:MERCHANT_ID'], new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'), ['cart', 'checkout'], Uuid::randomHex());

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $jwksProvider = $this->createMock(AbstractPayPalJwksProvider::class);
        $jwksProvider
            ->expects($this->never())
            ->method('getJwks');

        $resolver = new AgentRequestContextResolver(
            new DataValidator(Validation::createValidator()),
            $this->createProductExportRepository(self::createProductExport(Uuid::randomHex())),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            static::createStub(SalesChannelContextService::class),
            $jwksProvider,
            $this->createCredentialsUtil(),
        );

        $this->expectExceptionObject(AgentException::unauthorized('Sales channel not found'));

        $resolver->resolve($request);
    }

    public function testResolveWithExpiredToken(): void
    {
        $iat = new \DateTimeImmutable('-2 hours');
        $exp = new \DateTimeImmutable('-1 hour');
        $salesChannelId = Uuid::randomHex();

        $jwt = self::encodeJWT(
            ['PayPal:MERCHANT_ID'],
            $iat,
            $exp,
            ['cart', 'checkout'],
            $salesChannelId,
        );

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $this->expectExceptionObject(AgentException::unauthorized('Invalid JWT token'));

        $resolver = new AgentRequestContextResolver(
            new DataValidator(Validation::createValidator()),
            $this->createProductExportRepository(self::createProductExport($salesChannelId)),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            static::createStub(SalesChannelContextService::class),
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );
        $resolver->resolve($request);
    }

    public function testResolveWithWrongJWTHeader(): void
    {
        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ey.wrong.jwt');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            self::createEmptyProductExportRepository(),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            static::createStub(SalesChannelContextService::class),
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );

        $this->expectExceptionObject(AgentException::unauthorized('Invalid JWT token'));

        $resolver->resolve($request);
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('malformedJWTProvider')]
    public function testResolveWithMalformedJWTClaims(array $claims): void
    {
        $token = self::encodeJWT(
            $claims['paypalMerchantId'] ?? null,
            $claims['iat'] ?? null,
            $claims['exp'] ?? null,
            $claims['scope'] ?? null,
            $claims['shopwareMerchantId'] ?? null
        );

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $this->expectExceptionObject(AgentException::unauthorized('Invalid JWT token'));

        $resolver = $this->createResolver();

        $resolver->resolve($request);
    }

    public static function malformedJWTProvider(): \Generator
    {
        yield 'Missing all' => [[]];

        yield 'Missing paypalMerchantId' => [['iat' => new \DateTimeImmutable(), 'exp' => new \DateTimeImmutable('+1 hour'), 'scope' => ['cart', 'checkout'], 'shopwareMerchantId' => Uuid::randomHex()]];
        yield 'Missing paypalMerchant no array' => [['paypalMerchantId' => 'PayPal:MERCHANT_ID', 'exp' => new \DateTimeImmutable('+1 hour'), 'scope' => ['cart', 'checkout'], 'shopwareMerchantId' => Uuid::randomHex()]];
        yield 'Missing paypalMerchant no PayPal' => [['paypalMerchantId' => ['Pay Pay:MERCHANT_ID'], 'exp' => new \DateTimeImmutable('+1 hour'), 'scope' => ['cart', 'checkout'], 'shopwareMerchantId' => Uuid::randomHex()]];
        yield 'Missing iat' => [['paypalMerchantId' => ['PayPal:MERCHANT_ID'], 'exp' => new \DateTimeImmutable('+1 hour'), 'scope' => ['cart', 'checkout'], 'shopwareMerchantId' => Uuid::randomHex()]];
        yield 'Missing exp' => [['paypalMerchantId' => ['PayPal:MERCHANT_ID'], 'iat' => new \DateTimeImmutable(), 'scope' => ['cart', 'checkout'], 'shopwareMerchantId' => Uuid::randomHex()]];

        yield 'Empty salesChannelId' => [['paypalMerchantId' => ['PayPal:MERCHANT_ID'], 'iat' => new \DateTimeImmutable(), 'exp' => new \DateTimeImmutable('+1 hour'), 'scope' => []]];
        yield 'salesChannelId not valid uuid' => [['paypalMerchantId' => ['PayPal:MERCHANT_ID'], 'iat' => new \DateTimeImmutable(), 'exp' => new \DateTimeImmutable('+1 hour'), 'scope' => [], 'shopwareMerchantId' => 'random_string']];
    }

    public function testResolveWithWrongAgentScopeInRoute(): void
    {
        $jwt = self::encodeJWT(
            ['PayPal:MERCHANT_ID'],
            new \DateTimeImmutable(),
            new \DateTimeImmutable('+1 hour'),
            ['cart', 'checkout'],
            'SALES_CHANNEL_ID'
        );

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['wrong-scope']);

        $export = new ProductExportEntity();
        $export->setId(Uuid::randomHex());
        $export->setProductStreamId(Uuid::randomHex());
        $export->setStorefrontSalesChannelId(Uuid::randomHex());
        /** @var StaticEntityRepository<ProductExportCollection> $entityRepository */
        $entityRepository = new StaticEntityRepository([self::createSearchResult($export)], new ProductExportDefinition());

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            $entityRepository,
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            static::createStub(SalesChannelContextService::class),
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );

        $this->expectExceptionObject(AgentException::unauthorized('Invalid JWT token'));

        $resolver->resolve($request);
    }

    public function testResolveWithWrongAgentScopeInRequest(): void
    {
        $streamId = Uuid::randomHex();
        $iat = new \DateTimeImmutable();
        $exp = new \DateTimeImmutable('+1 hour');

        $jwt = self::encodeJWT(
            ['PayPal:MERCHANT_ID'],
            $iat,
            $exp,
            ['these', 'are', 'wrong', 'scopes'],
            'SALES_CHANNEL_ID'
        );

        $request = Request::create('/CART-12345678912345678912345678912345/foo-bar');
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['wrong-scope']);

        $expectedSource = new AgentSource(
            'MERCHANT_ID',
            $iat,
            $exp,
            ['these', 'are', 'wrong', 'scopes'],
            'SALES_CHANNEL_ID',
        );

        $expectedContext = new Context($expectedSource);

        $productExport = new ProductExportEntity();
        $productExport->setId(Uuid::randomHex());
        $productExport->setProductStreamId($streamId);
        $productExport->setSalesChannelId('SALES_CHANNEL_ID');
        $productExport->setStorefrontSalesChannelId('SALES_CHANNEL_ID');

        $productExportResult = new EntitySearchResult(
            ProductExportDefinition::ENTITY_NAME,
            1,
            new ProductExportCollection([$productExport]),
            null,
            new Criteria(),
            $expectedContext
        );

        /** @var StaticEntityRepository<ProductExportCollection> $repo */
        $repo = new StaticEntityRepository([
            static function (Criteria $criteria, Context $context) use ($expectedContext, $productExportResult): EntitySearchResult {
                static::assertEquals($expectedContext, $context);

                return $productExportResult;
            },
        ], new ProductExportDefinition());

        $contextService = $this->createMock(SalesChannelContextService::class);
        $contextService
            ->expects($this->never())
            ->method('get')
            ->willReturn(
                Generator::generateSalesChannelContext($expectedContext)
            );

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            $repo,
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            $contextService,
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );

        $this->expectExceptionObject(AgentException::unauthorized('Invalid JWT token'));

        $resolver->resolve($request);
    }

    public function testResolve(): void
    {
        $iat = new \DateTimeImmutable();
        $exp = new \DateTimeImmutable('+1 hour');

        $jwt = self::encodeJWT(['PayPal:MERCHANT_ID'], $iat, $exp, ['cart', 'checkout'], 'SALES_CHANNEL_ID');

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $export = new ProductExportEntity();
        $export->setId(Uuid::randomHex());
        $export->setProductStreamId(Uuid::randomHex());
        $export->setStorefrontSalesChannelId(Uuid::randomHex());
        /** @var StaticEntityRepository<ProductExportCollection> $entityRepository */
        $entityRepository = new StaticEntityRepository([self::createSearchResult($export)], new ProductExportDefinition());

        $salesChannelContext = Generator::generateSalesChannelContext();

        $salesChannelMock = $this->createMock(SalesChannelContextService::class);
        $salesChannelMock
            ->expects($this->once())
            ->method('get')
            ->willReturn($salesChannelContext);

        $resolver = new AgentRequestContextResolver(
            static::createStub(DataValidator::class),
            $entityRepository,
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            $salesChannelMock,
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );

        $resolver->resolve($request);

        static::assertTrue($request->attributes->has(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT));

        $resultedSalesChannelContext = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

        static::assertInstanceOf(SalesChannelContext::class, $resultedSalesChannelContext);
        static::assertSame($salesChannelContext, $resultedSalesChannelContext);
    }

    public function testResolveUsesAgenticSalesChannelFromSub(): void
    {
        $salesChannelId = Uuid::randomHex();
        $otherExport = self::createProductExport(Uuid::randomHex());
        $export = self::createProductExport($salesChannelId);

        $jwt = self::encodeJWT(['PayPal:MERCHANT_ID'], new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'), ['cart', 'checkout'], $salesChannelId);

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $salesChannelContext = Generator::generateSalesChannelContext();

        $contextService = $this->createMock(SalesChannelContextService::class);
        $contextService
            ->expects($this->once())
            ->method('get')
            ->with(static::callback(static fn (SalesChannelContextServiceParameters $parameters): bool => $parameters->getSalesChannelId() === $export->getStorefrontSalesChannelId()))
            ->willReturn($salesChannelContext);

        $resolver = new AgentRequestContextResolver(
            new DataValidator(Validation::createValidator()),
            $this->createProductExportRepository($otherExport, $export),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            $contextService,
            $this->createJwksProvider(),
            $this->createCredentialsUtil([
                $otherExport->getStorefrontSalesChannelId() => 'OTHER_MERCHANT_ID',
                $export->getStorefrontSalesChannelId() => 'MERCHANT_ID',
            ]),
        );

        $resolver->resolve($request);

        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT);
        static::assertInstanceOf(Context::class, $context);
        $source = $context->getSource();
        static::assertInstanceOf(AgentSource::class, $source);
        static::assertSame($export->getProductStreamId(), $source->getStreamId());
        static::assertSame($salesChannelContext, $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT));
    }

    /**
     * @param non-empty-string $sub
     */
    #[DataProvider('mismatchingSourceProvider')]
    public function testResolveWithMismatchingSource(string $salesChannelId, string $sub, string $paypalMerchantId, string $expectedMessage): void
    {
        $otherExport = self::createProductExport(Uuid::randomHex());
        $export = self::createProductExport($salesChannelId);

        $jwt = self::encodeJWT([\sprintf('PayPal:%s', $paypalMerchantId)], new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'), ['cart', 'checkout'], $sub);

        $request = new Request();
        $request->headers->set('Authorization', 'Bearer ' . $jwt);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(AgentRouteScope::ATTRIBUTE_PAYPAL_AGENT_SCOPE, ['cart', 'checkout']);

        $contextService = $this->createMock(SalesChannelContextService::class);
        $contextService
            ->expects($this->never())
            ->method('get');

        $resolver = new AgentRequestContextResolver(
            new DataValidator(Validation::createValidator()),
            $this->createProductExportRepository($otherExport, $export),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            $contextService,
            $this->createJwksProvider(),
            $this->createCredentialsUtil([
                $otherExport->getStorefrontSalesChannelId() => 'OTHER_MERCHANT_ID',
                $export->getStorefrontSalesChannelId() => 'MERCHANT_ID',
            ]),
        );

        $this->expectExceptionObject(AgentException::unauthorized($expectedMessage));

        $resolver->resolve($request);
    }

    public static function mismatchingSourceProvider(): \Generator
    {
        $salesChannelId = Uuid::randomHex();

        yield 'sub of an unknown sales channel' => [$salesChannelId, Uuid::randomHex(), 'MERCHANT_ID', 'Sales channel not found'];
        yield 'merchant ID of another sales channel' => [$salesChannelId, $salesChannelId, 'OTHER_MERCHANT_ID', 'PayPal merchant ID mismatch'];
    }

    /**
     * @param non-empty-string|non-empty-string[]|null $paypalMerchantId
     * @param list<string>|null $scopes
     * @param non-empty-string|null $salesChannelId
     * @param non-empty-string|null $keyId
     */
    private static function encodeJWT(mixed $paypalMerchantId = null, ?\DateTimeImmutable $iat = null, ?\DateTimeImmutable $exp = null, ?array $scopes = null, ?string $salesChannelId = null, ?string $keyId = self::JWT_KEY_ID): string
    {
        $configuration = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText(self::JWT_PRIVATE),
            InMemory::plainText(self::JWT_PUBLIC),
        );

        $builder = $configuration->builder();
        $builder = $builder->issuedBy(AgentRequestContextResolver::JWT_EXPECTED_ISSUER);

        if ($keyId !== null) {
            $builder = $builder->withHeader('kid', $keyId);
        }

        if ($paypalMerchantId !== null) {
            $builder = $builder->withClaim('external_id', $paypalMerchantId);
        }

        if ($scopes !== null) {
            $builder = $builder->withClaim('scope', $scopes);
        }

        if ($iat !== null) {
            $builder = $builder->issuedAt($iat);
        }

        if ($exp !== null) {
            $builder = $builder->expiresAt($exp);
        }

        if ($salesChannelId !== null) {
            $builder = $builder->relatedTo($salesChannelId);
        }

        return $builder
            ->getToken($configuration->signer(), $configuration->signingKey())
            ->toString();
    }

    /**
     * @return EntitySearchResult<ProductExportCollection>
     */
    private static function createSearchResult(?ProductExportEntity $productExport): EntitySearchResult
    {
        return new EntitySearchResult(
            ProductExportDefinition::ENTITY_NAME,
            $productExport ? 0 : 1,
            new ProductExportCollection($productExport ? [$productExport] : []),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        );
    }

    private static function createProductExport(string $salesChannelId): ProductExportEntity
    {
        $productExport = new ProductExportEntity();
        $productExport->setId(Uuid::randomHex());
        $productExport->setSalesChannelId($salesChannelId);
        $productExport->setStorefrontSalesChannelId(Uuid::randomHex());
        $productExport->setProductStreamId(Uuid::randomHex());

        return $productExport;
    }

    /**
     * Behaves like the database: returns all given exports, narrowed down by a `salesChannelId` filter
     *
     * @return StaticEntityRepository<ProductExportCollection>
     */
    private function createProductExportRepository(ProductExportEntity ...$productExports): StaticEntityRepository
    {
        /** @var StaticEntityRepository<ProductExportCollection> $repository */
        $repository = new StaticEntityRepository([
            static function (Criteria $criteria, Context $context) use ($productExports): EntitySearchResult {
                foreach ($criteria->getFilters() as $filter) {
                    if ($filter instanceof EqualsFilter && $filter->getField() === 'salesChannelId') {
                        $productExports = \array_filter($productExports, static fn (ProductExportEntity $productExport): bool => $productExport->getSalesChannelId() === $filter->getValue());
                    }
                }

                return new EntitySearchResult(ProductExportDefinition::ENTITY_NAME, \count($productExports), new ProductExportCollection($productExports), null, $criteria, $context);
            },
        ], new ProductExportDefinition());

        return $repository;
    }

    private function createResolver(): AgentRequestContextResolver
    {
        return new AgentRequestContextResolver(
            new DataValidator(Validation::createValidator()),
            self::createEmptyProductExportRepository(),
            new JWTDecoder(),
            new RouteScopeRegistry([new AgentRouteScope()]),
            $this->createMock(SalesChannelContextService::class),
            $this->createJwksProvider(),
            $this->createCredentialsUtil(),
        );
    }

    private function createJwksProvider(?JWKCollection $jwks = null): AbstractPayPalJwksProvider
    {
        $provider = static::createStub(AbstractPayPalJwksProvider::class);
        $provider
            ->method('getJwks')
            ->willReturn($jwks ?? self::createJwks());

        return $provider;
    }

    /**
     * @param array<string, string> $merchantPayerIds keyed by storefront sales channel ID, any other storefront has `MERCHANT_ID`
     */
    private function createCredentialsUtil(array $merchantPayerIds = []): CredentialsUtil
    {
        $credentialsUtil = static::createStub(CredentialsUtil::class);
        $credentialsUtil
            ->method('getMerchantPayerId')
            ->willReturnCallback(static fn (string $salesChannelId): string => $merchantPayerIds[$salesChannelId] ?? 'MERCHANT_ID');

        return $credentialsUtil;
    }

    /**
     * @param non-empty-string $keyId
     */
    private static function createJwks(string $keyId = self::JWT_KEY_ID, string $publicN = self::JWT_PUBLIC_N): JWKCollection
    {
        /** @var array{keys: array<int, JSONWebKey>} $jwks */
        $jwks = [
            'keys' => [
                [
                    'kty' => 'RSA',
                    'kid' => $keyId,
                    'use' => 'sig',
                    'alg' => 'RS256',
                    'n' => $publicN,
                    'e' => self::JWT_PUBLIC_E,
                ],
            ],
        ];

        return JWKCollection::fromArray($jwks);
    }

    /**
     * @return StaticEntityRepository<ProductExportCollection>
     */
    private static function createEmptyProductExportRepository(): StaticEntityRepository
    {
        /** @var StaticEntityRepository<ProductExportCollection> $repository */
        $repository = new StaticEntityRepository([], new ProductExportDefinition());

        return $repository;
    }
}
