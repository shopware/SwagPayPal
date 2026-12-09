<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Checkout\TestMode;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Swag\PayPal\Checkout\Payment\PayPalPaymentHandler;
use Swag\PayPal\Checkout\TestMode\TestModeScope;
use Swag\PayPal\RestApi\ApiContextFactoryInterface;
use Swag\PayPal\Setting\Service\CredentialsUtil;
use Swag\PayPal\Setting\Service\SettingsValidationService;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;

/**
 * A service with its own scope would never see a test order or test session, so a test order would use live PayPal
 *
 * @internal
 */
#[Package('checkout')]
#[CoversNothing]
class TestModeScopeWiringTest extends TestCase
{
    use KernelTestBehaviour;

    public function testTheCredentialsAndTheHandlersShareTheScope(): void
    {
        $container = static::getContainer();
        $scope = $container->get(TestModeScope::class);

        foreach ([CredentialsUtil::class, SettingsValidationService::class, ApiContextFactoryInterface::class, PayPalPaymentHandler::class] as $serviceId) {
            static::assertSame($scope, $this->getScope($container->get($serviceId)), $serviceId);
        }
    }

    public function testEveryPluginServiceSharesTheScope(): void
    {
        $container = static::getContainer();
        static::assertInstanceOf(TestContainer::class, $container);
        $scope = $container->get(TestModeScope::class);

        $checked = [];
        foreach ($container->getServiceIds() as $serviceId) {
            if (!\str_starts_with($serviceId, 'Swag\\PayPal\\')) {
                continue;
            }

            $service = $container->get($serviceId);
            if (!\is_object($service) || ($serviceScope = $this->getScope($service)) === null) {
                continue;
            }

            static::assertSame($scope, $serviceScope, $serviceId);
            $checked[] = $serviceId;
        }

        // most consumers are private and inlined, so only some are reachable here
        static::assertNotSame([], $checked);
    }

    private function getScope(object $service): ?TestModeScope
    {
        for ($class = new \ReflectionClass($service); $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty('testModeScope') && $class->getProperty('testModeScope')->getDeclaringClass()->getName() === $class->getName()) {
                $scope = $class->getProperty('testModeScope')->getValue($service);

                return $scope instanceof TestModeScope ? $scope : null;
            }
        }

        return null;
    }
}
