<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Diagnostics\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Diagnostics\Util\UntrustedProxy;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(UntrustedProxy::class)]
class UntrustedProxyTest extends TestCase
{
    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('proxyProvider')]
    public function testDetectsAnHttpsProxyThatSymfonyDoesNotTrust(string $url, array $headers, bool $untrusted): void
    {
        $request = Request::create($url, server: ['REMOTE_ADDR' => '203.0.113.10']);
        $request->headers->add($headers);

        static::assertSame($untrusted, UntrustedProxy::isBehind($request));
    }

    public static function proxyProvider(): \Generator
    {
        yield 'plain HTTP without proxy' => ['http://shop.example/api', [], false];
        yield 'HTTPS without proxy' => ['https://shop.example/api', [], false];
        yield 'untrusted HTTPS proxy, Symfony sees plain HTTP' => ['http://shop.example/api', ['X-Forwarded-Proto' => 'https'], true];
        yield 'trusted HTTPS proxy, Symfony sees HTTPS' => ['https://shop.example/api', ['X-Forwarded-Proto' => 'https'], false];
        yield 'HTTP proxy' => ['http://shop.example/api', ['X-Forwarded-Proto' => 'http'], false];
        yield 'untrusted HTTPS proxy with the Forwarded header' => ['http://shop.example/api', ['Forwarded' => 'for=192.0.2.60;proto=https;by=203.0.113.43'], true];
        yield 'quoted proto in the Forwarded header' => ['http://shop.example/api', ['Forwarded' => 'for="[2001:db8::1]";proto="HTTPS"'], true];
        yield 'HTTP proxy with the Forwarded header' => ['http://shop.example/api', ['Forwarded' => 'for=192.0.2.60;proto=http'], false];
    }
}
