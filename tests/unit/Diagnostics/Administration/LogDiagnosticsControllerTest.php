<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Diagnostics\Administration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Diagnostics\Administration\LogDiagnosticsController;
use Swag\PayPal\Diagnostics\Log\Recording\DatabaseLogHandler;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(LogDiagnosticsController::class)]
class LogDiagnosticsControllerTest extends TestCase
{
    public function testReportsWhetherTheLogIsEnabled(): void
    {
        foreach ([true, false] as $enabled) {
            $handler = static::createStub(DatabaseLogHandler::class);
            $handler->method('isEnabled')->willReturn($enabled);

            $response = (new LogDiagnosticsController($handler))->check();

            static::assertSame(['enabled' => $enabled], \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
        }
    }
}
