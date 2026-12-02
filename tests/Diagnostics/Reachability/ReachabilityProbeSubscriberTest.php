<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Diagnostics\Reachability;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Diagnostics\Reachability\ReachabilityProbe;
use Swag\PayPal\Diagnostics\Reachability\ReachabilityProbeSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ReachabilityProbeSubscriber::class)]
class ReachabilityProbeSubscriberTest extends TestCase
{
    use KernelTestBehaviour;

    public static function provideProbedUrls(): \Generator
    {
        yield 'webhook' => ['/api/_action/paypal/webhook/execute?sw-token=' . Uuid::randomHex()];
        yield 'shipping callback of the Store API' => ['/store-api/paypal/express/shipping-callback/' . TestDefaults::SALES_CHANNEL . '/' . Uuid::randomHex()];
    }

    #[DataProvider('provideProbedUrls')]
    public function testAnswersTheProbeWithoutRunningTheRoute(string $url): void
    {
        $this->assertProbeAnswered($url);
    }

    public function testAnswersTheProbeOnTheStorefrontShippingCallback(): void
    {
        $appUrl = (string) EnvironmentHelper::getVariable('APP_URL');
        $domain = static::getContainer()->get('sales_channel_domain.repository')
            ->search((new Criteria())->addFilter(new EqualsFilter('url', $appUrl)), Context::createDefaultContext())
            ->getEntities()
            ->first();
        static::assertInstanceOf(SalesChannelDomainEntity::class, $domain);

        $this->assertProbeAnswered($appUrl . '/paypal/express/shipping-callback/' . $domain->getSalesChannelId() . '/' . Uuid::randomHex());
    }

    public function testLeavesOtherRoutesAlone(): void
    {
        $request = new Request();
        $request->headers->set(ReachabilityProbe::HEADER, '1');
        $request->attributes->set('_route', 'api.info.openapi3');
        $controller = static fn () => new Response();
        $event = new ControllerEvent($this->getKernel(), $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        (new ReachabilityProbeSubscriber())->answerProbe($event);

        static::assertSame($controller, $event->getController());
    }

    public function testLeavesRequestsWithoutTheHeaderAlone(): void
    {
        $request = new Request();
        $request->attributes->set('_route', 'api.action.paypal.webhook.execute');
        $controller = static fn () => new Response();
        $event = new ControllerEvent($this->getKernel(), $controller, $request, HttpKernelInterface::MAIN_REQUEST);

        (new ReachabilityProbeSubscriber())->answerProbe($event);

        static::assertSame($controller, $event->getController());
    }

    private function assertProbeAnswered(string $url): void
    {
        $browser = KernelLifecycleManager::createBrowser($this->getKernel());
        $browser->request(Request::METHOD_POST, $url, server: ['HTTP_' . \strtoupper(\str_replace('-', '_', ReachabilityProbe::HEADER)) => '1']);

        static::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode());
        static::assertSame('1', $browser->getResponse()->headers->get(ReachabilityProbe::HEADER));
    }
}
