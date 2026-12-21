<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\RestApi\Context;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\PayPalSDK\Context\ApiContext;
use Shopware\PayPalSDK\Context\CredentialsOAuthContext;
use Swag\PayPal\RestApi\Context\UncachedOAuthContext;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(UncachedOAuthContext::class)]
class UncachedOAuthContextTest extends TestCase
{
    public function testDelegatesToTheWrappedContext(): void
    {
        $wrapped = new CredentialsOAuthContext('clientId', 'clientSecret');
        $context = new UncachedOAuthContext($wrapped);

        static::assertSame('clientId', $context->getClientId());
        static::assertSame($wrapped->getBody(), $context->getBody());
        static::assertSame($wrapped->getHeaders(), $context->getHeaders());
    }

    public function testHasNoCacheKey(): void
    {
        $wrapped = new CredentialsOAuthContext('clientId', 'clientSecret');

        static::assertNotNull($wrapped->getCacheKey(new ApiContext($wrapped, true)));
        static::assertNull((new UncachedOAuthContext($wrapped))->getCacheKey(new ApiContext($wrapped, true)));
    }

    public function testHidesTheCredentialsFromDebugOutput(): void
    {
        static::assertSame([], (new UncachedOAuthContext(new CredentialsOAuthContext('clientId', 'clientSecret')))->__debugInfo());
    }
}
