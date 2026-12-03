<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\AgenticCommerce\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\JWT\JWTException;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\AgenticCommerce\Security\PayPalJwksProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PayPalJwksProvider::class)]
class PayPalJwksProviderTest extends TestCase
{
    private const JWKS = <<<'JSON'
        {
            "keys": [
                {
                    "kty": "RSA",
                    "n": "vv7Pi1nWWrJj4n5-6gX9B7BQpctaPEg9VdVK1kzc9xBNwZobeWEgEmiUGtkrn8S5R6Q4NmB4hnb8F5jeCX5OkyA49mgzw4wNXUPGTGMY5Eoxt9zu1Heaivkljh4-wN6d01oIFkHT6E7VjEJOG2RA49t7fgQ1phJIUK39B0RAXIG2pYicbujeiiJ12iQipMjY_TVD0KZgUc2Vj2apk7Dv1YBqFG-HlSG5hWu880IzGQE9Pds5qekIawJJyed08otq29hDHlFd28B0fFhdzcu8cN83NxddXBlh77b8-a7gaWC5_Iw45THRpIsiG41uX0r0INEDcnR3qCUkz6m9LOVWkQ",
                    "e": "AQAB",
                    "use": "sig",
                    "alg": "RS256",
                    "kid": "5874bc103b80920f"
                }
            ]
        }
        JSON;

    // the filesystem cache stores the expiry in whole seconds and checks it against the real time
    private const NOW = '2100-01-01 00:00:00';

    private ?string $cacheDirectory = null;

    protected function setUp(): void
    {
        if (!\class_exists(JWTException::class)) {
            static::markTestSkipped('Shopware\Core\Framework\JWT is only available for >=6.6.x (In App Purchases)');
        }
    }

    protected function tearDown(): void
    {
        if ($this->cacheDirectory !== null) {
            (new Filesystem())->remove($this->cacheDirectory);
        }
    }

    public function testGetJwksFetchesAndCachesResponse(): void
    {
        $requests = 0;

        $provider = new PayPalJwksProvider(
            new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
                ++$requests;

                static::assertSame('GET', $method);
                static::assertSame('https://www.paypal.ai/.well-known/jwks.json', $url);

                return new MockResponse(self::JWKS);
            }),
            new ArrayAdapter(),
            new MockClock(),
        );

        $jwks = $provider->getJwks();
        $cachedJwks = $provider->getJwks();

        static::assertSame(1, $requests);
        static::assertSame('5874bc103b80920f', \array_values($jwks->getElements())[0]->kid);
        static::assertSame('5874bc103b80920f', \array_values($cachedJwks->getElements())[0]->kid);
    }

    public function testGetJwksRefreshesCache(): void
    {
        $responses = [
            self::JWKS,
            \str_replace('5874bc103b80920f', 'refreshed-key', self::JWKS),
        ];

        $clock = new MockClock(self::NOW);
        $provider = new PayPalJwksProvider(
            new MockHttpClient(static function () use (&$responses): MockResponse {
                $response = \array_shift($responses);
                static::assertIsString($response);

                return new MockResponse($response);
            }),
            $this->createCache(),
            $clock,
        );

        $provider->getJwks();
        $clock->sleep(300);
        $jwks = $provider->getJwks(true);

        static::assertSame('refreshed-key', \array_values($jwks->getElements())[0]->kid);
        static::assertSame([], $responses);
    }

    public function testGetJwksDoesNotRefreshRecentlyFetchedJwks(): void
    {
        $requests = 0;

        $clock = new MockClock(self::NOW);
        $provider = new PayPalJwksProvider(
            new MockHttpClient(static function () use (&$requests): MockResponse {
                ++$requests;

                return new MockResponse(\str_replace('5874bc103b80920f', \sprintf('key-%d', $requests), self::JWKS));
            }),
            $this->createCache(),
            $clock,
        );

        $provider->getJwks(true);
        $provider->getJwks(true);
        $clock->sleep(299);
        $jwks = $provider->getJwks(true);

        static::assertSame(1, $requests);
        static::assertSame('key-1', \array_values($jwks->getElements())[0]->kid);
    }

    public function testGetJwksKeepsLastKnownJwksOnFailedRefresh(): void
    {
        $requests = 0;

        $clock = new MockClock(self::NOW);
        $provider = new PayPalJwksProvider(
            new MockHttpClient(static function () use (&$requests): MockResponse {
                return ++$requests === 1 ? new MockResponse(self::JWKS) : new MockResponse('', ['http_code' => 500]);
            }),
            $this->createCache(),
            $clock,
        );

        $provider->getJwks();
        $clock->sleep(300);
        $jwks = $provider->getJwks(true);
        // the failed refresh restarts the refresh interval
        $throttledJwks = $provider->getJwks(true);

        static::assertSame(2, $requests);
        static::assertSame('5874bc103b80920f', \array_values($jwks->getElements())[0]->kid);
        static::assertSame('5874bc103b80920f', \array_values($throttledJwks->getElements())[0]->kid);
    }

    public function testGetJwksThrowsOnInvalidJson(): void
    {
        $provider = new PayPalJwksProvider(
            new MockHttpClient(new MockResponse('invalid-json')),
            new ArrayAdapter(),
            new MockClock(),
        );

        $this->expectExceptionObject(JWTException::invalidJwk('PayPal JWKS response is invalid JSON'));

        $provider->getJwks();
    }

    public function testGetJwksDoesNotCacheInvalidJson(): void
    {
        $responses = [
            'invalid-json',
            self::JWKS,
        ];

        $provider = new PayPalJwksProvider(
            new MockHttpClient(static function () use (&$responses): MockResponse {
                $response = \array_shift($responses);
                static::assertIsString($response);

                return new MockResponse($response);
            }),
            new ArrayAdapter(),
            new MockClock(),
        );

        try {
            $provider->getJwks();
            static::fail('Invalid JWKS response should throw.');
        } catch (JWTException $e) {
            static::assertSame(JWTException::invalidJwk('PayPal JWKS response is invalid JSON')->getMessage(), $e->getMessage());
        }

        $jwks = $provider->getJwks();

        static::assertSame('5874bc103b80920f', \array_values($jwks->getElements())[0]->kid);
        static::assertSame([], $responses);
    }

    public function testGetJwksThrowsOnHttpError(): void
    {
        $provider = new PayPalJwksProvider(
            new MockHttpClient(new MockResponse('', ['http_code' => 500])),
            new ArrayAdapter(),
            new MockClock(),
        );

        $this->expectExceptionObject(JWTException::invalidJwk('Could not fetch PayPal JWKS. Status code: 500'));

        $provider->getJwks();
    }

    /**
     * The adapter of `cache.app`, the ArrayAdapter only exposes the expiry since Symfony 7.4
     */
    private function createCache(): FilesystemAdapter
    {
        $this->cacheDirectory = \sys_get_temp_dir() . '/swag-paypal-jwks-' . \bin2hex(\random_bytes(8));

        return new FilesystemAdapter('', 0, $this->cacheDirectory);
    }
}
