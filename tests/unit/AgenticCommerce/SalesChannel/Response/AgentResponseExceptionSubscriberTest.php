<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\AgenticCommerce\SalesChannel\Response;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RouteScopeRegistry;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Integration\PaymentHandler\TestPaymentHandler;
use Shopware\Core\Test\Stub\Symfony\StubKernel;
use Shopware\PayPalSDK\Struct\AgenticCommerce\V1\AgentError;
use Shopware\PayPalSDK\Struct\AgenticCommerce\V1\AgentErrorDetail;
use Shopware\PayPalSDK\Struct\Struct;
use Swag\PayPal\AgenticCommerce\Exception\AgentException;
use Swag\PayPal\AgenticCommerce\Routing\AgentRouteScope;
use Swag\PayPal\AgenticCommerce\Routing\AgentSource;
use Swag\PayPal\AgenticCommerce\SalesChannel\Response\AgentResponseExceptionSubscriber;
use Swag\PayPal\Checkout\CheckoutException;
use Swag\PayPal\Test\Unit\Util\Log\Stub\PayPalLogRecorder;
use Swag\PayPal\Util\Log\Log;
use Swag\PayPal\Util\Log\LogCode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(AgentResponseExceptionSubscriber::class)]
class AgentResponseExceptionSubscriberTest extends TestCase
{
    private PayPalLogRecorder $payPalLogs;

    protected function setUp(): void
    {
        $this->payPalLogs = new PayPalLogRecorder();
    }

    public function testSubscribedEvents(): void
    {
        static::assertSame(
            [
                KernelEvents::EXCEPTION => [
                    ['onKernelException', 0],
                ],
            ],
            AgentResponseExceptionSubscriber::getSubscribedEvents()
        );
    }

    public function testOnKernelExceptionWithoutContext(): void
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $event = self::createEvent($request, new \Exception('Test exception'));

        $subscriber = new AgentResponseExceptionSubscriber(new NullLogger(), new RouteScopeRegistry([new AgentRouteScope()]));
        $subscriber->onKernelException($event);

        static::assertNotNull($event->getResponse());

        $response = $event->getResponse();
        static::assertNotFalse($response->getContent());

        $content = \json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $error = Struct::from(AgentError::class, $content);

        static::assertNull($error->getDebugId());
    }

    public function testOnKernelExceptionWithNonContextObject(): void
    {
        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, new \stdClass());
        $event = self::createEvent($request, new \Exception('Test exception'));

        $subscriber = new AgentResponseExceptionSubscriber(new NullLogger(), new RouteScopeRegistry([new AgentRouteScope()]));
        $subscriber->onKernelException($event);

        static::assertNotNull($event->getResponse());

        $response = $event->getResponse();
        static::assertNotFalse($response->getContent());

        $content = \json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $error = Struct::from(AgentError::class, $content);

        static::assertNull($error->getDebugId());
    }

    public function testOnKernelExceptionWithNonPayPalAgentSource(): void
    {
        $request = new Request();
        $context = Context::createDefaultContext(new SystemSource());
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);
        $event = self::createEvent($request, new \Exception('Test exception'));

        $subscriber = new AgentResponseExceptionSubscriber(new NullLogger(), new RouteScopeRegistry([new AgentRouteScope()]));
        $subscriber->onKernelException($event);

        static::assertNull($event->getResponse());
    }

    public function testOnKernelExceptionPayPalAgentException(): void
    {
        $source = new AgentSource('MERCHANT_ID', new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'), ['cart'], 'sales-channel-id', 'debug-id');

        $request = new Request();
        $context = Context::createDefaultContext($source);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);
        $event = self::createEvent($request, AgentException::requiredFieldsMissing('foo', 'bar'));

        $subscriber = new AgentResponseExceptionSubscriber(new NullLogger(), new RouteScopeRegistry([new AgentRouteScope()]));
        $subscriber->onKernelException($event);

        static::assertNotNull($event->getResponse());

        $response = $event->getResponse();
        static::assertNotFalse($response->getContent());

        $content = \json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $error = Struct::from(AgentError::class, $content);

        static::assertInstanceOf(AgentError::class, $error);
        static::assertSame('INVALID_REQUEST', $error->getName());
        static::assertSame('Required field \'foo, bar\' is missing', $error->getMessage());
        static::assertSame(400, $error->getCode());
        static::assertSame('debug-id', $error->getDebugId());

        $details = $error->getDetails();

        static::assertNotNull($details);
        static::assertContainsOnlyInstancesOf(AgentErrorDetail::class, $details);
        static::assertCount(2, $details);

        static::assertSame('foo', $details->first()?->getField());
        static::assertSame('MISSING_REQUIRED_FIELD', $details->first()->getIssue());
        static::assertSame('The field \'foo\' is required and cannot be empty', $details->first()->getDescription());

        static::assertSame('bar', $details->last()?->getField());
        static::assertSame('MISSING_REQUIRED_FIELD', $details->last()->getIssue());
        static::assertSame('The field \'bar\' is required and cannot be empty', $details->last()->getDescription());
    }

    public function testOnKernelExceptionHttpException(): void
    {
        $source = new AgentSource('MERCHANT_ID', new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'), ['cart'], 'sales-channel-id', 'debug-id');

        $request = new Request();
        $context = Context::createDefaultContext($source);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);
        $event = self::createEvent($request, CheckoutException::preparedOrderRequired(TestPaymentHandler::class));

        $subscriber = new AgentResponseExceptionSubscriber($this->payPalLogs->createLogger(), new RouteScopeRegistry([new AgentRouteScope()]));
        $subscriber->onKernelException($event);

        static::assertNotNull($event->getResponse());

        $response = $event->getResponse();
        static::assertNotFalse($response->getContent());

        $content = \json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $error = Struct::from(AgentError::class, $content);

        static::assertInstanceOf(AgentError::class, $error);
        static::assertSame('PREPARED_ORDER_REQUIRED', $error->getName());
        $this->payPalLogs->assertLogged(
            LogCode::AGENTIC_REQUEST_REJECTED,
            Level::Notice,
            [Log::HTTP_STATUS => 400],
            'Rejected a request of an AI agent: {errorCode}',
        );
        static::assertSame('PayPal Order ID does not exist in the request. The payment method Shopware\Core\Test\Integration\PaymentHandler\TestPaymentHandler requires a prepared PayPal order.', $error->getMessage());
        static::assertSame(400, $error->getCode());
        static::assertSame('debug-id', $error->getDebugId());
    }

    public function testOnKernelExceptionGenericThrowable(): void
    {
        $source = new AgentSource('MERCHANT_ID', new \DateTimeImmutable(), new \DateTimeImmutable('+1 hour'), ['cart'], 'sales-channel-id', 'debug-id');

        $request = new Request();
        $context = Context::createDefaultContext($source);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [AgentRouteScope::ID]);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);
        $event = self::createEvent($request, new \Exception('Generic error'));

        $subscriber = new AgentResponseExceptionSubscriber($this->payPalLogs->createLogger(), new RouteScopeRegistry([new AgentRouteScope()]));
        $subscriber->onKernelException($event);

        static::assertNotNull($event->getResponse());

        $response = $event->getResponse();
        static::assertNotFalse($response->getContent());

        $content = \json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $error = Struct::from(AgentError::class, $content);

        static::assertInstanceOf(AgentError::class, $error);
        static::assertSame('UNKNOWN_ERROR', $error->getName());
        $record = $this->payPalLogs->assertLogged(
            LogCode::AGENTIC_REQUEST_FAILED,
            Level::Error,
            [Log::HTTP_STATUS => 500],
            'Could not answer a request of an AI agent: {errorCode}',
        );
        static::assertSame(\Exception::class, $record->context[Log::EXCEPTION]['class'] ?? null);
        static::assertSame('Generic error', $record->context[Log::EXCEPTION]['message'] ?? null);
        static::assertSame(500, $error->getCode());
        static::assertSame('debug-id', $error->getDebugId());
    }

    private static function createEvent(Request $request, \Throwable $e): ExceptionEvent
    {
        return new ExceptionEvent(new StubKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $e);
    }
}
