<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Webhook;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Swag\PayPal\Pos\Api\Error\PosApiError;
use Swag\PayPal\Pos\Api\Exception\PosApiException;
use Swag\PayPal\Pos\Api\Service\Converter\UuidConverter;
use Swag\PayPal\Pos\Api\Webhook\Subscription\SubscriptionResponse;
use Swag\PayPal\Pos\DataAbstractionLayer\Entity\PosSalesChannelEntity;
use Swag\PayPal\Pos\Exception\InvalidContactEmailException;
use Swag\PayPal\Pos\Resource\SubscriptionResource;
use Swag\PayPal\Pos\Webhook\Exception\WebhookIdInvalidException;
use Swag\PayPal\Pos\Webhook\Exception\WebhookNotRegisteredException;
use Swag\PayPal\Pos\Webhook\WebhookRegistry;
use Swag\PayPal\Pos\Webhook\WebhookService;
use Swag\PayPal\SwagPayPal;
use Swag\PayPal\Test\Unit\Pos\Helper\PosSalesChannelFactory;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookService::class)]
class WebhookServiceTest extends TestCase
{
    private const SIGNING_KEY = 'new-signing-key';

    private Context $context;

    /**
     * @var StaticEntityRepository<SalesChannelCollection>
     */
    private StaticEntityRepository $salesChannelRepository;

    private string $salesChannelId;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->salesChannelRepository = new StaticEntityRepository([], new SalesChannelDefinition());
        $this->salesChannelId = PosSalesChannelFactory::create()->getId();
    }

    public function testRegisterRecoversWhenSubscriptionAlreadyExists(): void
    {
        $this->queueSalesChannel(withSigningKey: false);

        $subscriptionExists = true;
        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->once())
            ->method('removeWebhook')
            ->with(static::isInstanceOf(PosSalesChannelEntity::class), (new UuidConverter())->convertUuidToV1($this->salesChannelId))
            ->willReturnCallback(static function () use (&$subscriptionExists): void {
                $subscriptionExists = false;
            });
        $resource->expects($this->exactly(2))
            ->method('createWebhook')
            ->willReturnCallback(function () use (&$subscriptionExists): SubscriptionResponse {
                if ($subscriptionExists) {
                    throw $this->createApiException(PosApiError::ERROR_TYPE_SUBSCRIPTION_EXISTS);
                }

                return $this->createSubscriptionResponse();
            });

        $this->createService($resource)->registerWebhook($this->salesChannelId, $this->context);

        static::assertSame(self::SIGNING_KEY, $this->getWrittenSigningKey(0));
    }

    public function testRegisterRethrowsOtherApiErrors(): void
    {
        $this->queueSalesChannel(withSigningKey: false);

        $exception = $this->createApiException(PosApiError::ERROR_TYPE_ENTITY_NOT_FOUND);
        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->once())->method('createWebhook')->willThrowException($exception);
        $resource->expects($this->never())->method('removeWebhook');

        try {
            $this->createService($resource)->registerWebhook($this->salesChannelId, $this->context);
            static::fail('Expected the API exception');
        } catch (PosApiException $thrown) {
            static::assertSame($exception, $thrown);
        }

        static::assertSame([], $this->salesChannelRepository->updates);
    }

    public function testRegisterFailsWhenNoSubscriptionIsReturned(): void
    {
        $this->queueSalesChannel(withSigningKey: false);

        $resource = static::createStub(SubscriptionResource::class);
        $resource->method('createWebhook')->willReturn(null);

        $this->expectExceptionObject(new WebhookNotRegisteredException($this->salesChannelId));
        $this->createService($resource)->registerWebhook($this->salesChannelId, $this->context);
    }

    public function testRegisterFailsWithoutContactEmail(): void
    {
        $this->queueSalesChannel(withSigningKey: false);

        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->never())->method('createWebhook');

        $this->expectExceptionObject(new InvalidContactEmailException($this->salesChannelId));
        $this->createService($resource, contactEmail: null)->registerWebhook($this->salesChannelId, $this->context);
    }

    public function testRegisterFailsForUnknownSalesChannel(): void
    {
        $this->salesChannelRepository->addSearch(new SalesChannelCollection());

        $this->expectExceptionObject(new WebhookIdInvalidException($this->salesChannelId));
        $this->createService(static::createStub(SubscriptionResource::class))->registerWebhook($this->salesChannelId, $this->context);
    }

    public function testRegisteredSalesChannelIsUpdatedInsteadOfRegisteredAgain(): void
    {
        $this->queueSalesChannel();
        $this->queueSalesChannel();

        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->once())
            ->method('updateWebhook')
            ->with(static::anything(), (new UuidConverter())->convertUuidToV1($this->salesChannelId), static::anything());
        $resource->expects($this->never())->method('createWebhook');

        $this->createService($resource)->registerWebhook($this->salesChannelId, $this->context);

        static::assertSame([], $this->salesChannelRepository->updates);
    }

    public function testUpdateRegistersAgainWhenSubscriptionNoLongerExists(): void
    {
        $this->queueSalesChannel();
        $this->queueSalesChannel();
        $this->queueSalesChannel(withSigningKey: false);

        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->once())
            ->method('updateWebhook')
            ->willThrowException($this->createApiException(PosApiError::ERROR_TYPE_SUBSCRIPTION_NOT_EXISTS));
        $resource->expects($this->once())
            ->method('createWebhook')
            ->willReturn($this->createSubscriptionResponse());

        $this->createService($resource)->registerWebhook($this->salesChannelId, $this->context);

        static::assertCount(2, $this->salesChannelRepository->updates);
        static::assertNull($this->getWrittenSigningKey(0));
        static::assertSame(self::SIGNING_KEY, $this->getWrittenSigningKey(1));
    }

    public function testUpdateRethrowsOtherApiErrors(): void
    {
        $this->queueSalesChannel();
        $this->queueSalesChannel();

        $exception = $this->createApiException(PosApiError::ERROR_TYPE_ENTITY_NOT_FOUND);
        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->once())->method('updateWebhook')->willThrowException($exception);
        $resource->expects($this->never())->method('createWebhook');

        try {
            $this->createService($resource)->registerWebhook($this->salesChannelId, $this->context);
            static::fail('Expected the API exception');
        } catch (PosApiException $thrown) {
            static::assertSame($exception, $thrown);
        }

        static::assertSame([], $this->salesChannelRepository->updates);
    }

    public function testUpdateFailsWhenSigningKeyVanishedMeanwhile(): void
    {
        $this->queueSalesChannel();
        $this->queueSalesChannel(withSigningKey: false);

        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->never())->method('updateWebhook');

        $this->expectExceptionObject(new WebhookIdInvalidException($this->salesChannelId));
        $this->createService($resource)->registerWebhook($this->salesChannelId, $this->context);
    }

    public function testUpdateFailsWithoutContactEmail(): void
    {
        $this->queueSalesChannel();
        $this->queueSalesChannel();

        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->never())->method('updateWebhook');

        $this->expectExceptionObject(new InvalidContactEmailException($this->salesChannelId));
        $this->createService($resource, contactEmail: null)->registerWebhook($this->salesChannelId, $this->context);
    }

    public function testUnregisterWithoutSigningKeyDoesNothing(): void
    {
        $this->queueSalesChannel(withSigningKey: false);

        $resource = $this->createMock(SubscriptionResource::class);
        $resource->expects($this->never())->method('removeWebhook');

        $this->createService($resource)->unregisterWebhook($this->salesChannelId, $this->context);

        static::assertSame([], $this->salesChannelRepository->updates);
    }

    #[DataProvider('invalidContactEmailProvider')]
    public function testContactEmailMustBeAString(mixed $contactEmail): void
    {
        $this->queueSalesChannel(withSigningKey: false);

        $this->expectException(InvalidContactEmailException::class);
        $this->createService(static::createStub(SubscriptionResource::class), $contactEmail)->registerWebhook($this->salesChannelId, $this->context);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidContactEmailProvider(): iterable
    {
        yield 'not configured' => [null];
        yield 'array' => [['shop@example.com']];
        yield 'integer' => [42];
    }

    private function queueSalesChannel(bool $withSigningKey = true): void
    {
        $salesChannel = PosSalesChannelFactory::create();
        if (!$withSigningKey) {
            $posSalesChannel = $salesChannel->getExtension(SwagPayPal::SALES_CHANNEL_POS_EXTENSION);
            static::assertInstanceOf(PosSalesChannelEntity::class, $posSalesChannel);
            $posSalesChannel->setWebhookSigningKey(null);
        }

        $this->salesChannelRepository->addSearch(new SalesChannelCollection([$salesChannel]));
    }

    private function createService(SubscriptionResource $resource, mixed $contactEmail = 'shop@example.com'): WebhookService
    {
        $router = static::createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('generate')->willReturn('https://shop.example.com/webhook');

        return new WebhookService(
            $resource,
            new WebhookRegistry(new \ArrayObject([])),
            $this->salesChannelRepository,
            new StaticSystemConfigService([$this->salesChannelId => ['core.basicInformation.email' => $contactEmail]]),
            new UuidConverter(),
            $router,
        );
    }

    private function createApiException(string $errorType): PosApiException
    {
        $error = new PosApiError();
        $error->setDeveloperMessage('Developer message');
        $error->setErrorType($errorType);

        return new PosApiException($error, 400);
    }

    private function createSubscriptionResponse(): SubscriptionResponse
    {
        $response = new SubscriptionResponse();
        $response->setSigningKey(self::SIGNING_KEY);

        return $response;
    }

    private function getWrittenSigningKey(int $update): ?string
    {
        $extension = $this->salesChannelRepository->updates[$update][0][SwagPayPal::SALES_CHANNEL_POS_EXTENSION] ?? null;
        static::assertIsArray($extension);
        static::assertArrayHasKey('webhookSigningKey', $extension);
        static::assertTrue($extension['webhookSigningKey'] === null || \is_string($extension['webhookSigningKey']));

        return $extension['webhookSigningKey'];
    }
}
